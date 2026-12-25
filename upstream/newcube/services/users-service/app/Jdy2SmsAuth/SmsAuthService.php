<?php

namespace App\Jdy2SmsAuth;

use App\Domain\Auth\AuthConstants;
use App\Domain\Auth\AuthService;
use App\Models\User;
use App\Support\Jdy2\GatewayAuthCache;
use App\Support\Jdy2\PasswordPolicy;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * jdy2 overlay 新增文件（SL 包）：短信验证码登录、短信找回密码。
 *
 * 安全要点（每一条在测试 Jdy2SmsAuthTest 里都有用例）：
 *  - 验证码 6 位随机数（random_int），5 分钟有效，只存 HMAC；同一条最多错 5 次，错满立即作废；新发一条会作废同号同场景的旧码。
 *  - 不读 SMS_FIXED_CODE：固定验证码对这条链路无效（审计 Z-001）。
 *  - 发码频控：同号 60 秒冷却（两个场景合计）、同号滚动 24 小时上限、同 IP 滚动 1 小时上限；验错按 IP 每小时上限。
 *  - 不泄露手机号是否注册：未注册的号码同样落一条记录（ghost，永远验不过、不发短信），
 *    返回同一句「如该手机号已注册，将收到短信验证码」，冷却 / 上限 / 错误次数的表现完全一致；真正调通道放在响应发出之后，响应时间也一致。
 *  - 重置密码后删掉该用户全部 token，并通知网关清鉴权缓存。
 *  - 每一步写审计（SmsAuthAudit）。异常只记分类码（SmsAuthAudit::describeFailure），不落原始异常文案（XS / RS P1-1）。
 *  - 同号滚动 24 小时验错总数上限（两个场景合计、跨验证码累计，默认 10 次）：到了就冻结该号的短信登录 / 找回 24 小时，
 *    发码、验码都回同一个 429 SMS_MOBILE_LOCKED；未注册号码（ghost）走同一套计数，表现一致（XS / RS P1-3）。
 *  - IP 频控按「IPv4 整个地址 / IPv6 前 64 位」分桶（XS / RS P2-1）。
 *  - 平台企业（默认 company 1，JDY2_SMS_LOGIN_EXCLUDE_COMPANIES）不能只凭短信进入；其成员不能用短信找回密码（XS / RS P2-5）。
 *  - 注册场景（PR2 包，服务商推广）：开关 JDY2_REGISTER_MODE（closed 关；invite_only / open 开，邀请票据由网关校验）。
 *    ghost 规则反过来：**已注册**的号码落 ghost（不发短信、永远验不过），未注册的号码才真发；两种号码的回包同一句话。
 *    验证码通过后 register() 建账号（字段与上游 AuthService::register 一致），已注册 / 用户名占用回 422。
 */
final class SmsAuthService
{
    public const SCENE_LOGIN = 'login';

    public const SCENE_RESET = 'reset_password';

    public const SCENE_REGISTER = 'register';

    public const REGISTER_SENT_MESSAGE = '如该手机号未注册，将收到短信验证码；已注册的手机号请直接登录';

    public const CODE_LENGTH = 6;

    public const SENT_MESSAGE = '如该手机号已注册，将收到短信验证码';

    private const TABLE = 'jdy2_sms_auth_codes';

    public function __construct(
        private readonly SmsAuthChannel $channel,
        private readonly AuthService $auth,
    ) {}

    /** @return array<string, mixed> */
    public function options(): array
    {
        return [
            'sms_login' => (bool) config('jdy2_sms_auth.login_enabled', false),
            'sms_reset_password' => (bool) config('jdy2_sms_auth.reset_enabled', false),
            'sms_register' => (bool) config('jdy2_sms_auth.register_enabled', false),
            'channel_ready' => $this->channel->ready(),
            'code_length' => self::CODE_LENGTH,
            'resend_seconds' => $this->resendSeconds(),
        ];
    }

    /**
     * @param  array{ip: string, user_agent?: ?string}  $req
     * @return array<string, mixed>
     */
    public function requestCode(string $mobile, string $scene, array $req): array
    {
        $this->assertEnabled($scene);
        if (! $this->channel->ready()) {
            SmsAuthAudit::log('send', 'channel_unavailable', ['scene' => $scene, 'mobile' => $mobile] + $this->ctx($req));
            throw SmsAuthError::channelUnavailable();
        }

        $ip = self::ipBucket($req['ip']);
        $ttl = $this->ttl();

        try {
            [$code, $ghost, $userId] = Cache::lock('jdy2:smsauth:send:'.SmsAuthAudit::mobileHash($mobile), 10)
                ->block(5, fn () => $this->createCode($mobile, $scene, $ip, $ttl, $req));
        } catch (LockTimeoutException) {
            throw SmsAuthError::tooMany('SMS_TOO_FREQUENT', '操作过于频繁，请稍后再试', 5);
        }

        SmsAuthAudit::log('send', $ghost ? ($scene === self::SCENE_REGISTER ? 'accepted_registered' : 'accepted_unregistered') : 'accepted', ['scene' => $scene, 'mobile' => $mobile, 'user_id' => $userId] + $this->ctx($req));

        if (! $ghost) {
            $job = function () use ($mobile, $scene, $code, $userId, $req): void {
                try {
                    $this->channel->deliver($mobile, $scene, $code);
                    SmsAuthAudit::log('deliver', 'sent', ['scene' => $scene, 'mobile' => $mobile, 'user_id' => $userId] + $this->ctx($req));
                } catch (Throwable $e) {
                    // 通道拒绝 / 网络失败：作废这条码（冷却照算，防止靠失败绕过频控），原因进审计
                    DB::table(self::TABLE)->where('mobile', $mobile)->where('scene', $scene)->whereNull('used_at')->update(['used_at' => now()]);
                    SmsAuthAudit::log('deliver', 'failed', ['scene' => $scene, 'mobile' => $mobile, 'user_id' => $userId, 'detail' => SmsAuthAudit::describeFailure($e)] + $this->ctx($req));
                }
            };
            if ((bool) config('jdy2_sms_auth.send_after_response', true) && ! app()->runningInConsole()) {
                app()->terminating($job);
            } else {
                $job();
            }
        }

        $this->maybePrune();

        return [
            'message' => $scene === self::SCENE_REGISTER ? self::REGISTER_SENT_MESSAGE : self::SENT_MESSAGE,
            'expires_in' => $ttl,
            'resend_in' => $this->resendSeconds(),
            'code_length' => self::CODE_LENGTH,
        ];
    }

    /**
     * 验证码登录第一步：手机号 + 验证码 → 可进入的企业 + 一次性票据。
     *
     * @param  array{ip: string, user_agent?: ?string}  $req
     * @return array<string, mixed>
     *
     * @throws \Illuminate\Validation\ValidationException 账号冻结 / 待激活（上游 assertUserAccountLoginable）
     */
    public function companies(string $mobile, string $code, array $req): array
    {
        $this->assertEnabled(self::SCENE_LOGIN);
        $user = $this->verify($mobile, self::SCENE_LOGIN, $code, $req);

        try {
            $payload = $this->auth->companiesForUser($user);
        } catch (Throwable $e) {
            SmsAuthAudit::log('login', 'account_blocked', ['scene' => self::SCENE_LOGIN, 'mobile' => $mobile, 'user_id' => (int) $user->id] + $this->ctx($req));
            throw $e;
        }

        // 平台企业（运营后台）不能只凭短信进入：从可选列表和票据里一起去掉，这类账号请用账号密码登录
        $excluded = self::excludedCompanyIds();
        if ($excluded !== []) {
            $keep = static fn (array $c): bool => ! in_array((int) ($c['company_id'] ?? 0), $excluded, true);
            $payload['companies'] = array_values(array_filter($payload['companies'], $keep));
            if (isset($payload['suspended_companies']) && is_array($payload['suspended_companies'])) {
                $payload['suspended_companies'] = array_values(array_filter($payload['suspended_companies'], $keep));
            }
        }

        $ticket = Str::random(48);
        $ttl = (int) config('jdy2_sms_auth.ticket_ttl_seconds', 300);
        $ids = array_map(static fn (array $c): int => (int) $c['company_id'], $payload['companies']);
        Cache::put($this->ticketKey($ticket), [
            'user_id' => (int) $user->id,
            'mobile' => $mobile,
            'company_ids' => $ids,
            'expires_at' => now()->addSeconds($ttl)->getTimestamp(),
        ], $ttl);

        SmsAuthAudit::log('login', 'ticket_issued', ['scene' => self::SCENE_LOGIN, 'mobile' => $mobile, 'user_id' => (int) $user->id, 'detail' => 'companies='.count($ids)] + $this->ctx($req));

        return $payload + ['sms_login_ticket' => $ticket, 'ticket_expires_in' => $ttl];
    }

    /**
     * 验证码登录第二步：票据 + 企业 → token。票据一次性：成功即作废；企业不对 / 企业状态不对时放回，用户可以换一家再试。
     *
     * @param  array{ip: string, user_agent?: ?string}  $req
     * @return array<string, mixed>
     */
    public function login(string $ticket, int $companyId, string $client, array $req): array
    {
        $this->assertEnabled(self::SCENE_LOGIN);
        $key = $this->ticketKey($ticket);
        $data = Cache::pull($key);
        if (! is_array($data) || (int) ($data['user_id'] ?? 0) <= 0) {
            SmsAuthAudit::log('login', 'ticket_invalid', ['scene' => self::SCENE_LOGIN, 'company_id' => $companyId, 'client' => $client] + $this->ctx($req));
            throw new SmsAuthError('SMS_LOGIN_TICKET_INVALID', '登录已超时，请重新获取验证码', 422, 'sms_login_ticket');
        }
        $putBack = static function () use ($key, $data): void {
            $left = (int) ($data['expires_at'] ?? 0) - now()->getTimestamp();
            if ($left > 0) {
                Cache::put($key, $data, $left);
            }
        };
        $ctx = ['scene' => self::SCENE_LOGIN, 'mobile' => (string) ($data['mobile'] ?? ''), 'user_id' => (int) $data['user_id'], 'company_id' => $companyId, 'client' => $client] + $this->ctx($req);

        if (! in_array($companyId, array_map('intval', (array) ($data['company_ids'] ?? [])), true)) {
            $putBack();
            SmsAuthAudit::log('login', 'company_not_allowed', $ctx);
            throw new SmsAuthError('AUTH_NOT_IN_COMPANY', '无法进入该企业，请重新选择', 422, 'company_id');
        }

        $user = User::query()->find((int) $data['user_id']);
        if ($user === null || (string) $user->mobile !== (string) ($data['mobile'] ?? '')) {
            SmsAuthAudit::log('login', 'user_changed', $ctx);
            throw new SmsAuthError('SMS_LOGIN_TICKET_INVALID', '登录已超时，请重新获取验证码', 422, 'sms_login_ticket');
        }

        try {
            $this->auth->assertUserAccountLoginable($user);
            $payload = $this->auth->issueCompanySessionToken($user, $companyId, null, $client);
        } catch (Throwable $e) {
            $putBack();
            SmsAuthAudit::log('login', 'refused', $ctx + ['detail' => SmsAuthAudit::describeFailure($e)]);
            throw $e;
        }

        SmsAuthAudit::log('login', 'token_issued', $ctx);

        return $payload;
    }

    /**
     * 短信找回密码：验证码通过后改密码、清强制改密标记、删掉该用户全部 token、通知网关清缓存。
     *
     * @param  array{ip: string, user_agent?: ?string}  $req
     * @return array<string, mixed>
     */
    public function resetPassword(string $mobile, string $code, string $password, array $req): array
    {
        $this->assertEnabled(self::SCENE_RESET);
        $this->assertPassword($password);
        $user = $this->verify($mobile, self::SCENE_RESET, $code, $req);

        // 平台企业成员（运营账号）不允许只凭短信改密码：验证码已经过了才说（不会被拿来探测号码），请走人工流程
        $excluded = self::excludedCompanyIds();
        if ($excluded !== [] && DB::table('user_companies')->where('user_id', (int) $user->id)->whereIn('company_id', $excluded)->exists()) {
            SmsAuthAudit::log('reset', 'refused_platform_member', ['scene' => self::SCENE_RESET, 'mobile' => $mobile, 'user_id' => (int) $user->id] + $this->ctx($req));
            throw new SmsAuthError('SMS_RESET_NOT_ALLOWED', '该账号不支持短信找回密码，请联系平台管理员重置', 403);
        }

        $revoked = 0;
        DB::transaction(function () use ($user, $password, &$revoked): void {
            $user->forceFill(['password' => $password, 'must_change_password' => false])->save();
            $revoked = (int) $user->tokens()->delete();
        });
        GatewayAuthCache::revokeUser((int) $user->id);

        SmsAuthAudit::log('reset', 'password_reset', ['scene' => self::SCENE_RESET, 'mobile' => $mobile, 'user_id' => (int) $user->id, 'detail' => 'tokens_revoked='.$revoked] + $this->ctx($req));

        return [
            'message' => '密码已重置，请使用新密码登录',
            // 只给网关用（网关据此立即清自己的鉴权缓存，再把这个字段从响应里去掉）
            'revoked_user_id' => (int) $user->id,
        ];
    }

    /**
     * 短信注册（PR2 包）：验证码通过后建平台账号，返回 {user_id, username, mobile}（与上游 /auth/register 同形）。
     * 用户名不给时用手机号。网关只在 201 时把新用户挂到推广票据上（Jdy2ReferralCapture）。
     *
     * @param  array{ip: string, user_agent?: ?string}  $req
     * @return array{user_id: int, username: string, mobile: string}
     */
    public function register(string $mobile, string $code, string $password, ?string $username, array $req): array
    {
        $this->assertEnabled(self::SCENE_REGISTER);
        $this->assertPassword($password);
        $username = ($username === null || trim($username) === '') ? $mobile : trim($username);
        $ctx = ['scene' => self::SCENE_REGISTER, 'mobile' => $mobile] + $this->ctx($req);
        // 用户名占用在验码之前说（不消耗验证码）；手机号是否已注册只在验码之后说（已注册的号码拿不到真码，不会成为探测口）。
        // RP R-15：用户名缺省就是手机号，验码前查「用户名占用」等于查「手机号已注册」——这种情况挪到验码之后；
        // 自填的用户名也不许是手机号格式（否则一样能拿来探测别人的号码）。
        if ($username !== $mobile) {
            if (preg_match('/^1\d{10}$/', $username)) {
                SmsAuthAudit::log('register', 'username_mobile_like', $ctx);
                throw new SmsAuthError('AUTH_USERNAME_INVALID', '用户名不能是手机号，请换一个或留空（留空即用本机号码）', 422, 'username');
            }
            if (User::query()->where('username', $username)->exists()) {
                SmsAuthAudit::log('register', 'username_taken', $ctx);
                throw new SmsAuthError('AUTH_USERNAME_TAKEN', '用户名已被占用，请换一个', 422, 'username');
            }
        }

        $this->verify($mobile, self::SCENE_REGISTER, $code, $req, false);

        try {
            $user = DB::transaction(function () use ($mobile, $username, $password): User {
                if (User::query()->where('mobile', $mobile)->lockForUpdate()->exists()) {
                    throw new SmsAuthError('AUTH_MOBILE_REGISTERED', '该手机号已注册，请直接登录', 422);
                }
                if (User::query()->where('username', $username)->lockForUpdate()->exists()) {
                    throw new SmsAuthError('AUTH_USERNAME_TAKEN', '用户名已被占用，请换一个', 422, 'username');
                }

                return User::query()->create([
                    'username' => $username,
                    'mobile' => $mobile,
                    'name' => $username,
                    'email' => $mobile.'@register.newcube.local',
                    'password' => $password,
                    'status' => AuthConstants::USER_ACCOUNT_NORMAL,
                ]);
            });
        } catch (SmsAuthError $e) {
            SmsAuthAudit::log('register', $e->errorCode === 'AUTH_USERNAME_TAKEN' ? 'username_taken' : 'mobile_registered', $ctx);
            throw $e;
        } catch (\Illuminate\Database\QueryException $e) {
            // 并发：唯一索引兜底（手机号 / 用户名同时被别人注册）
            SmsAuthAudit::log('register', 'conflict', $ctx + ['detail' => 'sqlstate='.(string) $e->getCode()]);
            throw new SmsAuthError('AUTH_MOBILE_REGISTERED', '该手机号或用户名已注册，请直接登录', 422);
        }

        SmsAuthAudit::log('register', 'created', $ctx + ['user_id' => (int) $user->id]);

        return [
            'user_id' => (int) $user->id,
            'username' => (string) $user->username,
            'mobile' => (string) $user->mobile,
        ];
    }

    /**
     * 校验并消费验证码，返回对应的平台账号。任何失败都只有两种对外表现：验证码错误 / 错误次数过多。
     * $needUser=false（注册场景）：验证码记录本来就不挂账号，通过时返回 null。
     *
     * @param  array{ip: string, user_agent?: ?string}  $req
     */
    private function verify(string $mobile, string $scene, string $code, array $req, bool $needUser = true): ?User
    {
        $ip = self::ipBucket($req['ip']);
        $ipKey = 'jdy2:smsauth:verify-ip:'.sha1($ip);
        $ipMax = (int) config('jdy2_sms_auth.verify_ip_hourly_max', 60);
        if ($ip !== '' && RateLimiter::tooManyAttempts($ipKey, $ipMax)) {
            SmsAuthAudit::log('verify', 'ip_limited', ['scene' => $scene, 'mobile' => $mobile] + $this->ctx($req));
            throw SmsAuthError::tooMany('SMS_VERIFY_TOO_MANY', '验证码错误次数过多，请稍后再试', RateLimiter::availableIn($ipKey));
        }

        // 同号 24 小时验错总数到上限：冻结期内连正确的码也不认（防止分布式慢速撞码累积命中率）
        $locked = $this->mobileLockedFor($mobile);
        if ($locked !== null) {
            SmsAuthAudit::log('verify', 'mobile_locked', ['scene' => $scene, 'mobile' => $mobile] + $this->ctx($req));
            throw SmsAuthError::mobileLocked($locked);
        }

        $max = $this->maxAttempts();
        $outcome = 'invalid';
        $userId = null;
        $hash = $this->hashCode($mobile, $scene, $code);

        DB::transaction(function () use ($mobile, $scene, $hash, $max, &$outcome, &$userId): void {
            $row = DB::table(self::TABLE)
                ->where('mobile', $mobile)
                ->where('scene', $scene)
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            if ($row === null) {
                return;
            }
            $attempts = (int) $row->failed_attempts;
            if ($attempts >= $max) {
                DB::table(self::TABLE)->where('id', $row->id)->update(['used_at' => now()]);
                $outcome = 'exceeded';

                return;
            }
            if (! (bool) $row->ghost && hash_equals((string) $row->code_hash, $hash)) {
                DB::table(self::TABLE)->where('id', $row->id)->update(['used_at' => now()]);
                $outcome = 'ok';
                $userId = $row->user_id !== null ? (int) $row->user_id : null;

                return;
            }
            $attempts++;
            $update = ['failed_attempts' => $attempts];
            if ($attempts >= $max) {
                $update['used_at'] = now();
                $outcome = 'exceeded';
            }
            DB::table(self::TABLE)->where('id', $row->id)->update($update);
        });

        $user = null;
        if ($outcome === 'ok' && $needUser && $userId === null) {
            $outcome = 'invalid';
        }
        if ($outcome === 'ok' && $userId !== null) {
            $user = User::query()->find($userId);
            if ($user === null || (string) $user->mobile !== $mobile) {
                // 发码之后账号被删 / 换了手机号：当作验证码失效
                $outcome = 'invalid';
                $user = null;
            }
        }

        if ($outcome !== 'ok') {
            if ($ip !== '') {
                RateLimiter::hit($ipKey, 3600);
            }
            SmsAuthAudit::log('verify', $outcome === 'exceeded' ? 'attempts_exceeded' : 'invalid', ['scene' => $scene, 'mobile' => $mobile] + $this->ctx($req));
            if ($this->mobileLockedFor($mobile) !== null) {
                // 这一次正好到上限：作废该号所有未用的码，审计 + 告警日志（按 mobile_hash 聚合即可查到同一个号）
                DB::table(self::TABLE)->where('mobile', $mobile)->whereNull('used_at')->update(['used_at' => now()]);
                SmsAuthAudit::log('verify', 'mobile_locked_now', ['scene' => $scene, 'mobile' => $mobile] + $this->ctx($req));
                Log::warning('jdy2_sms_auth.mobile_locked', ['mobile' => SmsAuthAudit::mask($mobile), 'mobile_hash' => SmsAuthAudit::mobileHash($mobile)]);
            }
            throw $outcome === 'exceeded' ? SmsAuthError::attemptsExceeded() : SmsAuthError::codeInvalid();
        }

        SmsAuthAudit::log('verify', 'ok', ['scene' => $scene, 'mobile' => $mobile, 'user_id' => $user !== null ? (int) $user->id : null] + $this->ctx($req));

        return $user;
    }

    /**
     * 在「同号」锁里做频控检查并落一条验证码记录。
     *
     * @param  array{ip: string, user_agent?: ?string}  $req
     * @return array{0: string, 1: bool, 2: ?int}  [验证码, 是否 ghost, user_id]
     */
    private function createCode(string $mobile, string $scene, string $ip, int $ttl, array $req): array
    {
        $now = now();
        $base = ['scene' => $scene, 'mobile' => $mobile] + $this->ctx($req);

        if ($ip !== '') {
            $ipMax = (int) config('jdy2_sms_auth.ip_hourly_max', 20);
            $since = $now->copy()->subHour();
            $ipCount = DB::table(self::TABLE)->where('client_ip', $ip)->where('created_at', '>=', $since)->count();
            if ($ipCount >= $ipMax) {
                $oldest = DB::table(self::TABLE)->where('client_ip', $ip)->where('created_at', '>=', $since)->min('created_at');
                SmsAuthAudit::log('send', 'ip_limited', $base);
                throw SmsAuthError::tooMany('SMS_IP_LIMIT', '获取验证码过于频繁，请稍后再试', $this->retryAfter($oldest, 3600));
            }
        }

        $locked = $this->mobileLockedFor($mobile);
        if ($locked !== null) {
            SmsAuthAudit::log('send', 'mobile_locked', $base);
            throw SmsAuthError::mobileLocked($locked);
        }

        $last = DB::table(self::TABLE)->where('mobile', $mobile)->orderByDesc('id')->value('created_at');
        $resend = $this->resendSeconds();
        if ($last !== null && $now->getTimestamp() - $this->ts($last) < $resend) {
            $wait = $this->retryAfter($last, $resend);
            SmsAuthAudit::log('send', 'cooldown', $base);
            throw SmsAuthError::tooMany('SMS_TOO_FREQUENT', "发送太频繁，请 {$wait} 秒后再试", $wait);
        }

        $dailyMax = (int) config('jdy2_sms_auth.mobile_daily_max', 10);
        $since = $now->copy()->subDay();
        if (DB::table(self::TABLE)->where('mobile', $mobile)->where('created_at', '>=', $since)->count() >= $dailyMax) {
            $oldest = DB::table(self::TABLE)->where('mobile', $mobile)->where('created_at', '>=', $since)->min('created_at');
            SmsAuthAudit::log('send', 'daily_limited', $base);
            throw SmsAuthError::tooMany('SMS_DAILY_LIMIT', '该手机号获取验证码次数已达今日上限，请明天再试', $this->retryAfter($oldest, 86400));
        }

        $user = User::query()->where('mobile', $mobile)->first(['id']);
        // 注册场景反过来：已注册的号码是 ghost；验证码记录也不挂账号
        $ghost = $scene === self::SCENE_REGISTER ? $user !== null : $user === null;
        if ($scene === self::SCENE_REGISTER) {
            $user = null;
        }
        $code = str_pad((string) random_int(0, 999999), self::CODE_LENGTH, '0', STR_PAD_LEFT);
        // ghost 的哈希用一个随机串算：表里看不出差别，也不可能被任何 6 位数撞上（校验时另有 ghost 判断兜底）
        $hash = $ghost ? $this->hashCode($mobile, $scene, Str::random(40)) : $this->hashCode($mobile, $scene, $code);

        DB::transaction(function () use ($mobile, $scene, $hash, $ghost, $user, $ip, $ttl, $now): void {
            DB::table(self::TABLE)->where('mobile', $mobile)->where('scene', $scene)->whereNull('used_at')->update(['used_at' => $now]);
            DB::table(self::TABLE)->insert([
                'mobile' => $mobile,
                'scene' => $scene,
                'code_hash' => $hash,
                'ghost' => $ghost,
                'user_id' => $user?->id,
                'failed_attempts' => 0,
                'client_ip' => $ip !== '' ? $ip : null,
                'expires_at' => $now->copy()->addSeconds($ttl),
                'used_at' => null,
                'created_at' => $now,
            ]);
        });

        return [$code, $ghost, $user !== null ? (int) $user->id : null];
    }

    /**
     * 同号滚动 24 小时内的验错总数（所有场景、所有验证码累计，ghost 记录同样计入）到没到上限。
     * 到了返回还要等几秒（最早的几次错误滚出窗口、总数降到上限以下的时刻），没到返回 null。
     */
    private function mobileLockedFor(string $mobile): ?int
    {
        $max = (int) config('jdy2_sms_auth.mobile_verify_daily_max', 10);
        if ($max <= 0) {
            return null;
        }
        $rows = DB::table(self::TABLE)
            ->where('mobile', $mobile)
            ->where('created_at', '>=', now()->subDay())
            ->where('failed_attempts', '>', 0)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['failed_attempts', 'created_at']);
        $sum = (int) $rows->sum('failed_attempts');
        if ($sum < $max) {
            return null;
        }
        foreach ($rows as $row) {
            $sum -= (int) $row->failed_attempts;
            if ($sum < $max) {
                return $this->retryAfter($row->created_at, 86400);
            }
        }

        return 86400;
    }

    /** @return list<int> 不允许只凭短信进入 / 找回密码的企业（默认平台企业 1） */
    public static function excludedCompanyIds(): array
    {
        $raw = config('jdy2_sms_auth.exclude_company_ids', [1]);
        $list = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_unique(array_filter(array_map(static fn ($v): int => (int) trim((string) $v), $list), static fn (int $v): bool => $v > 0)));
    }

    /**
     * IP 频控的分桶：IPv4 用整个地址；IPv6 取前 64 位（一个 /64 通常就是一户 / 一台机器，攻击者却能在里面换 2^64 个地址）。
     * IPv4 映射地址（::ffff:a.b.c.d）按 IPv4 处理。非法值原样返回（只用来计数）。
     */
    public static function ipBucket(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '' || ! str_contains($ip, ':')) {
            return $ip;
        }
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return $ip;
        }
        if (str_starts_with($bin, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($bin, 12));
        }

        return inet_ntop(substr($bin, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /** 密码太简单就拒绝，在验码之前说（不消耗验证码）。开关 WEAK_PASSWORD_GUARD，缺省关（XC，S02 低-1） */
    private function assertPassword(string $password): void
    {
        $reason = (bool) config('jdy2.weak_password_guard', false) ? PasswordPolicy::check($password) : null;
        if ($reason !== null) {
            throw new SmsAuthError('AUTH_PASSWORD_WEAK', $reason, 422, 'password');
        }
    }

    private function assertEnabled(string $scene): void
    {
        $key = match ($scene) {
            self::SCENE_LOGIN => 'jdy2_sms_auth.login_enabled',
            self::SCENE_REGISTER => 'jdy2_sms_auth.register_enabled',
            default => 'jdy2_sms_auth.reset_enabled',
        };
        if (! (bool) config($key, false)) {
            throw SmsAuthError::featureDisabled($scene);
        }
    }

    private function hashCode(string $mobile, string $scene, string $code): string
    {
        return hash_hmac('sha256', $scene.'|'.$mobile.'|'.$code, (string) config('app.key', ''));
    }

    private function ticketKey(string $ticket): string
    {
        return 'jdy2:smsauth:ticket:'.hash('sha256', $ticket);
    }

    private function ttl(): int
    {
        return max(60, min(300, (int) config('jdy2_sms_auth.code_ttl_seconds', 300)));
    }

    private function maxAttempts(): int
    {
        return max(1, min(5, (int) config('jdy2_sms_auth.max_verify_attempts', 5)));
    }

    private function resendSeconds(): int
    {
        return max(60, (int) config('jdy2_sms_auth.resend_seconds', 60));
    }

    private function ts(mixed $value): int
    {
        return $value instanceof \DateTimeInterface ? $value->getTimestamp() : (int) strtotime((string) $value);
    }

    private function retryAfter(mixed $oldest, int $window): int
    {
        if ($oldest === null) {
            return $window;
        }

        return max(1, $this->ts($oldest) + $window - now()->getTimestamp());
    }

    /**
     * @param  array{ip: string, user_agent?: ?string}  $req
     * @return array{ip: string, user_agent: ?string}
     */
    private function ctx(array $req): array
    {
        return ['ip' => $req['ip'], 'user_agent' => $req['user_agent'] ?? null];
    }

    /** 约 1% 的发码请求顺手清理过期记录，不单独加定时任务 */
    private function maybePrune(): void
    {
        if (random_int(1, 100) !== 1) {
            return;
        }
        try {
            DB::table(self::TABLE)->where('created_at', '<', now()->subDays((int) config('jdy2_sms_auth.code_retention_days', 2)))->delete();
            DB::table('jdy2_sms_auth_logs')->where('created_at', '<', now()->subDays((int) config('jdy2_sms_auth.audit_retention_days', 180)))->delete();
        } catch (Throwable $e) {
            Log::warning('jdy2_sms_auth.prune_failed', ['error' => SmsAuthAudit::errorClass($e)]);
        }
    }
}

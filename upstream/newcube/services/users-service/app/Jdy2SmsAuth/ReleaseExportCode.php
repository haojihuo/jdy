<?php

namespace App\Jdy2SmsAuth;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * 整包导出前确认本人的短信验证码（契约 product/67 §18.9）。只给网关调。
 *
 * 和登录、找回密码共用同一张表，所以同一个手机号的发送间隔、每天上限、错误锁定是合在一起算的；但用途是独立的 release_export，
 * 哈希里还编进了人和企业：登录的码不能拿来导出，甲企业的码不能用在乙企业。手机号由这里按人取，页面不传。
 */
final class ReleaseExportCode
{
    public const SCENE = 'release_export';

    private const TABLE = 'jdy2_sms_auth_codes';

    /** 验过之后，同一次发起（同一个键）多久内重试仍算通过 */
    private const REPLAY_SECONDS = 300;

    public function __construct(private readonly SmsAuthChannel $channel) {}

    /** @return array<string, mixed> */
    public function send(int $userId, int $companyId, string $ip): array
    {
        $mobile = $this->mobile($userId, $companyId);
        $ctx = $this->ctx($userId, $companyId, $mobile, $ip);
        if (! $this->channel->ready()) {
            SmsAuthAudit::log('send', 'channel_unavailable', $ctx);
            throw self::unavailable('CHANNEL', '短信服务现在不能用，暂时不能导出，请联系客服');
        }
        $ttl = max(60, min(300, (int) config('jdy2_sms_auth.code_ttl_seconds', 300)));
        try {
            $code = Cache::lock('jdy2:smsauth:send:'.SmsAuthAudit::mobileHash($mobile), 10)->block(5, fn (): string => $this->create($userId, $companyId, $mobile, SmsAuthService::ipBucket($ip), $ttl, $ctx));
        } catch (LockTimeoutException) {
            throw SmsAuthError::tooMany('SMS_TOO_FREQUENT', '操作过于频繁，请稍后再试', 5);
        }
        SmsAuthAudit::log('send', 'accepted', $ctx);
        try {
            $this->channel->deliver($mobile, self::SCENE, $code);
            SmsAuthAudit::log('deliver', 'sent', $ctx);
        } catch (Throwable $e) {
            // 发不出去：这条码作废，间隔照算
            $this->mine($mobile)->update(['used_at' => now()]);
            SmsAuthAudit::log('deliver', 'failed', ['detail' => SmsAuthAudit::describeFailure($e)] + $ctx);
            throw self::unavailable('CHANNEL', '短信没有发出去，请稍后再试');
        }

        return ['mobile_masked' => SmsAuthAudit::mask($mobile), 'expires_in' => $ttl, 'resend_in' => $this->resend(), 'code_length' => SmsAuthService::CODE_LENGTH];
    }

    /** 验过就作废。同一次发起的重试（人、企业、键、码都一样）5 分钟内仍算通过：网关验过了、计费超时，页面会重试 */
    public function verify(int $userId, int $companyId, string $code, string $key, string $ip): void
    {
        $mobile = $this->mobile($userId, $companyId);
        $ctx = $this->ctx($userId, $companyId, $mobile, $ip);
        $hash = $this->hash($userId, $companyId, $mobile, $code);
        $replay = 'jdy2:relexport:ok:'.hash('sha256', $userId.'|'.$companyId.'|'.$key);
        $passed = Cache::get($replay);
        if (is_string($passed) && hash_equals($passed, $hash)) {
            return;
        }
        $bucket = SmsAuthService::ipBucket($ip);
        $ipKey = 'jdy2:smsauth:verify-ip:'.sha1($bucket);
        if ($bucket !== '' && RateLimiter::tooManyAttempts($ipKey, (int) config('jdy2_sms_auth.verify_ip_hourly_max', 60))) {
            SmsAuthAudit::log('verify', 'ip_limited', $ctx);
            throw SmsAuthError::tooMany('SMS_VERIFY_TOO_MANY', '验证码错误次数过多，请稍后再试', RateLimiter::availableIn($ipKey));
        }
        $this->assertNotLocked($mobile, $ctx, 'verify');

        $max = max(1, min(5, (int) config('jdy2_sms_auth.max_verify_attempts', 5)));
        $outcome = DB::transaction(function () use ($mobile, $hash, $max): string {
            $row = $this->mine($mobile)->where('expires_at', '>', now())->orderByDesc('id')->lockForUpdate()->first();
            if ($row === null) {
                return 'invalid';
            }
            if ((int) $row->failed_attempts < $max && hash_equals((string) $row->code_hash, $hash)) {
                DB::table(self::TABLE)->where('id', $row->id)->update(['used_at' => now()]);

                return 'ok';
            }
            $n = (int) $row->failed_attempts + 1;
            DB::table(self::TABLE)->where('id', $row->id)->update(['failed_attempts' => $n] + ($n >= $max ? ['used_at' => now()] : []));

            return $n >= $max ? 'exceeded' : 'invalid';
        });
        if ($outcome === 'ok') {
            Cache::put($replay, $hash, self::REPLAY_SECONDS);
            SmsAuthAudit::log('verify', 'ok', $ctx);

            return;
        }
        if ($bucket !== '') {
            RateLimiter::hit($ipKey, 3600);
        }
        SmsAuthAudit::log('verify', $outcome === 'exceeded' ? 'attempts_exceeded' : 'invalid', $ctx);
        // 码已经作废，等够间隔就能重新获取
        throw $outcome === 'exceeded' ? SmsAuthError::tooMany('SMS_CODE_ATTEMPTS_EXCEEDED', '验证码错误次数过多，请重新获取验证码', $this->wait($mobile))
            : new SmsAuthError('SMS_CODE_INVALID', '验证码不对或已过期，请核对后再输，或重新获取', 422, 'code');
    }

    /** 计费在停用企业之前来问：通道开着，而且最近 30 天真的发出去过、最后一次没有失败 */
    public function ready(): bool
    {
        if (! $this->channel->ready()) {
            return false;
        }

        return DB::table('jdy2_sms_auth_logs')->where('event', 'deliver')->where('created_at', '>', now()->subDays(30))->orderByDesc('id')->value('result') === 'sent';
    }

    /** 是这家在职的超级管理员，才有手机号可发 */
    private function mobile(int $userId, int $companyId): string
    {
        $m = DB::table('user_companies')->where('user_id', $userId)->where('company_id', $companyId)->first(['member_status', 'permission_level']);
        if ($m === null || $m->member_status !== 'active' || $m->permission_level !== 'super_admin') {
            throw new SmsAuthError('EXPORT_FORBIDDEN', '只有企业超级管理员本人能导出整包数据', 403, 'user_id');
        }
        $mobile = trim((string) DB::table('users')->where('id', $userId)->value('mobile'));
        if (preg_match('/^1\d{10}$/', $mobile) !== 1) {
            throw self::unavailable('NO_MOBILE', '你的账号没有绑定手机号，请先在个人资料里绑定');
        }

        return $mobile;
    }

    /** @param array<string, mixed> $ctx */
    private function create(int $userId, int $companyId, string $mobile, string $ip, int $ttl, array $ctx): string
    {
        $now = now();
        $t = static fn () => DB::table(self::TABLE);
        if ($ip !== '') {
            $q = static fn () => $t()->where('client_ip', $ip)->where('created_at', '>=', $now->copy()->subHour());
            if ($q()->count() >= (int) config('jdy2_sms_auth.ip_hourly_max', 20)) {
                SmsAuthAudit::log('send', 'ip_limited', $ctx);
                throw SmsAuthError::tooMany('SMS_IP_LIMIT', '获取验证码过于频繁，请稍后再试', self::left($q()->min('created_at'), 3600));
            }
        }
        $this->assertNotLocked($mobile, $ctx, 'send');
        $wait = $this->wait($mobile);
        if ($wait > 0) {
            SmsAuthAudit::log('send', 'cooldown', $ctx);
            throw SmsAuthError::tooMany('SMS_TOO_FREQUENT', "发送太频繁，请 {$wait} 秒后再试", $wait);
        }
        $q = static fn () => $t()->where('mobile', $mobile)->where('created_at', '>=', $now->copy()->subDay());
        if ($q()->count() >= (int) config('jdy2_sms_auth.mobile_daily_max', 10)) {
            SmsAuthAudit::log('send', 'daily_limited', $ctx);
            throw SmsAuthError::tooMany('SMS_DAILY_LIMIT', '今天获取验证码的次数已到上限，请明天再试', self::left($q()->min('created_at'), 86400));
        }
        $code = str_pad((string) random_int(0, 999999), SmsAuthService::CODE_LENGTH, '0', STR_PAD_LEFT);
        DB::transaction(function () use ($t, $mobile, $userId, $companyId, $code, $ip, $ttl, $now): void {
            $this->mine($mobile)->update(['used_at' => $now]);
            $t()->insert(['mobile' => $mobile, 'scene' => self::SCENE, 'code_hash' => $this->hash($userId, $companyId, $mobile, $code), 'ghost' => false, 'user_id' => $userId, 'failed_attempts' => 0,
                'client_ip' => $ip !== '' ? $ip : null, 'expires_at' => $now->copy()->addSeconds($ttl), 'used_at' => null, 'created_at' => $now]);
        });

        return $code;
    }

    /** 同一个手机号 24 小时内所有用途一共错了多少次；到上限就冻结（和登录、找回密码同一套） @param array<string, mixed> $ctx */
    private function assertNotLocked(string $mobile, array $ctx, string $event): void
    {
        $max = (int) config('jdy2_sms_auth.mobile_verify_daily_max', 10);
        $rows = DB::table(self::TABLE)->where('mobile', $mobile)->where('created_at', '>=', now()->subDay())->where('failed_attempts', '>', 0)->orderBy('created_at')->orderBy('id')->get(['failed_attempts', 'created_at']);
        $sum = (int) $rows->sum('failed_attempts');
        if ($max <= 0 || $sum < $max) {
            return;
        }
        SmsAuthAudit::log($event, 'mobile_locked', $ctx);
        foreach ($rows as $r) {
            $sum -= (int) $r->failed_attempts;
            if ($sum < $max) {
                throw SmsAuthError::tooMany('SMS_MOBILE_LOCKED', '验证码错误次数过多，已暂停 24 小时，请稍后再试', self::left($r->created_at, 86400));
            }
        }
    }

    /** 这个手机号、这个用途还没用掉的码 */
    private function mine(string $mobile): \Illuminate\Database\Query\Builder
    {
        return DB::table(self::TABLE)->where('mobile', $mobile)->where('scene', self::SCENE)->whereNull('used_at');
    }

    private function hash(int $userId, int $companyId, string $mobile, string $code): string
    {
        return hash_hmac('sha256', self::SCENE.'|'.$userId.'|'.$companyId.'|'.$mobile.'|'.$code, (string) config('app.key', ''));
    }

    private function resend(): int
    {
        return max(60, (int) config('jdy2_sms_auth.resend_seconds', 60));
    }

    /** 还要等几秒才能再发；0 = 现在就能 */
    private function wait(string $mobile): int
    {
        $last = DB::table(self::TABLE)->where('mobile', $mobile)->orderByDesc('id')->value('created_at');

        return $last === null ? 0 : max(0, strtotime((string) $last) + $this->resend() - now()->getTimestamp());
    }

    private static function left(mixed $since, int $window): int
    {
        return $since === null ? $window : max(1, strtotime((string) $since) + $window - now()->getTimestamp());
    }

    /** @return array<string, mixed> */
    private function ctx(int $userId, int $companyId, string $mobile, string $ip): array
    {
        return ['scene' => self::SCENE, 'mobile' => $mobile, 'user_id' => $userId, 'company_id' => $companyId, 'ip' => $ip];
    }

    private static function unavailable(string $reason, string $message): SmsAuthError
    {
        return new SmsAuthError('EXPORT_VERIFY_UNAVAILABLE', $message, 503, 'mobile', ['reason' => $reason]);
    }
}

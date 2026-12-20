<?php

namespace App\Support\Jdy2;

use App\Http\Controllers\Jdy2SmsAuthController;
use App\Jdy2SmsAuth\SmsAuthService;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（XG，RT1 发现）：输错密码的限制。要挡住猜密码，又不能让外人拿它把别人锁在门外。
 * 原来只按账号数：谁都可以故意输错 10 次，本人拿着正确密码也进不来。
 *
 *  - 失败次数按「账号 + 来源」数。来源 = 本人登录过的设备（网关发的随机设备号），没有就是 IP（IPv6 按 /64）。
 *  - 换很多 IP 猜同一个账号，另有一个高得多的账号总量。满了只挡「没见过的设备和网络」：
 *    本人 90 天内登录过的设备、30 天内登录过的网段不受影响；短信登录、找回密码不经过这里，也不受影响。
 *  - 平台企业的成员更严：没见过的来源错 5 次、总量到一个低得多的数之后，对方拿正确密码来也只会得到「账号或密码错误」。
 *    故意不另给提示，免得从提示看出这是平台账号；代价是本人用新设备时也会这样，要用常用设备，或请运维执行 jdy2:login-unlock。
 *    平台账号不认网段，只认设备。
 *  - 上限（N = login_max_failures，缺省 10，15 分钟窗口）：没见过的来源每个 IP N 次；本人登录过的设备 3N 次、一天 10N 次；
 *    本人登录过的网段（没带那台设备的人，比如同一办公室）2N 次、一天 5N 次。设备和网段各算各的，同网段的人锁不到本人的设备。
 *  - 本机地址（127.0.0.1、::1）永远不算「登录过的网段」：那说明 users 服务没拿到网关转来的真实地址，人人都是这个地址（RT3）。
 *  - 账号存不存在，计数、上限、提示都一样。改了密码，计数从头来。
 *  - 先占名额再验密码，不是「密码错」就退回，同时发很多请求也多猜不了。
 * 缓存坏了就不限，不能让所有人登不上。缓存键里没有手机号。
 */
final class LoginGuard
{
    /** 网关带过来的设备号（只有网关会带；客户端自己写的到不了这里，写了也要本人在上面登录成功过才算数） */
    public const DEVICE_HEADER = 'X-Jdy2-Device';

    private const PREFIX = 'jdy2:login:';

    private const DEVICE_TRUST = 7776000;

    private const NET_TRUST = 2592000;

    /** @var list<array{0: string, 1: int}> 已占的名额 */
    private array $held = [];

    /** @var list<string> 成功后清零的键 */
    private array $own = [];

    private bool $refused = false;

    private function __construct(
        private readonly Request $request,
        private readonly string $field,
        private readonly ?User $user,
        private readonly string $account,
        private readonly string $ip,
        private readonly string $device,
    ) {}

    /** 不是一次像样的密码登录（没给账号或密码）返回 null */
    public static function for(Request $request, string $field): ?self
    {
        $raw = $request->input($field);
        $password = $request->input('password');
        $account = is_string($raw) || is_int($raw) ? self::canonical((string) $raw) : '';
        if ((int) config('jdy2.login_max_failures', 10) <= 0 || $account === '' || ! is_string($password) || $password === '') {
            return null;
        }
        try {
            $user = preg_match('/^1\d{10}$/', $account) === 1 ? User::query()->where('mobile', $account)->first() : null;

            return new self($request, $field, $user, self::accountKey($user, $account), self::bucket(Jdy2SmsAuthController::clientIp($request)), self::device($request));
        } catch (Throwable $e) {
            return self::unavailable($e);
        }
    }

    /** 要拦就返回 429 */
    public function enter(): ?Response
    {
        try {
            $knownDevice = $this->device !== '' && $this->trusted('dev:'.$this->device);
            $strict = $this->user !== null && self::isStrict($this->user);
            $loopback = self::isLoopback($this->ip);
            if ($loopback && Cache::add(self::PREFIX.'loopback-warned', 1, 3600)) {
                Log::warning('jdy2.login_guard.no_client_ip', ['hint' => 'users 服务看到的登录来源是本机地址：网关没转真实地址，或内部令牌不一致。按 IP 和网段的限制会合成一个']);
            }
            $knownNet = ! $knownDevice && ! $loopback && ($this->trusted('ip:'.$this->ip) || (! $strict && $this->trusted('net:'.self::net($this->ip))));
            $max = (int) config('jdy2.login_max_failures', 10);
            $window = 60 * (int) config('jdy2.login_lock_minutes', 15);

            if ($knownDevice) {
                // 本人登录过的设备：别人填满的来源锁管不到它；拿着这台设备猜也有上限（RT3：原来 5 倍太宽）
                $this->hold('dev:'.$this->device, $window, 3 * $max, true);
                $this->hold('dev:'.$this->device, 86400, 10 * $max, true);
            } elseif ($knownNet) {
                // 本人登录过的网络：陌生来源的按 IP 锁不连累它；网络本身另有一个较宽的上限，自己登录成功会清零
                $this->hold('net:'.self::net($this->ip), $window, 2 * $max, true);
                $this->hold('net:'.self::net($this->ip), 86400, 5 * $max, true);
            } else {
                // 没见过的来源：这个 IP 自己的次数 + 整个账号所有陌生来源合计
                $tries = $this->hold('ip:'.$this->ip, $window, $max, true);
                $total = 0;
                foreach ((array) config('jdy2.login_account_limits', []) as $i => [$seconds, $limit]) {
                    $total = $this->hold('all', (int) $seconds, (int) $limit);
                    $tight = (int) (config('jdy2.login_strict_account_limits', [])[$i] ?? 0);
                    $this->refused = $this->refused || ($strict && $tight > 0 && $total > $tight);
                }
                $this->refused = $this->refused || ($strict && $tries > (int) config('jdy2.login_strict_max_failures', 5));
                if ($this->refused) {
                    $this->refuseQuietly();
                }
            }
        } catch (LoginGuardFull $full) {
            $this->release();
            Log::warning('jdy2.login_guard.blocked', ['scope' => Str::before($full->scope, ':'), 'ip' => $this->ip, 'user_id' => $this->user?->id, 'retry_after' => $full->retryAfter]);

            return $this->tooMany($full->retryAfter);
        } catch (Throwable $e) {
            $this->held = [];
            self::unavailable($e);
        }

        return null;
    }

    public function leave(Response $response): void
    {
        $status = $response->getStatusCode();
        $body = $status === 422 ? (string) $response->getContent() : '';
        if (str_contains($body, 'AUTH_INVALID_CREDENTIALS') || str_contains($body, 'WECHAT_MOBILE_OR_PASSWORD_WRONG')) {
            return; // 名额用掉了
        }
        // 参数不全、企业已暂停、服务出错这类没说密码错，不算
        $this->release();
        if ($status < 200 || $status >= 300 || $this->user === null) {
            return;
        }
        foreach ($this->own as $key) {
            RateLimiter::clear($key);
        }
        // 还是初始密码的账号不算「本人登录过」：初始密码人人都知道
        if (! $this->user->must_change_password) {
            self::trust($this->user, $this->ip, $this->device);
        }
    }

    /** 短信验证码通过、短信找回密码成功：也说明是本人。以后在这个设备和网络上照常用密码 */
    public static function trustAfterSms(Request $request, Response $response): void
    {
        $body = $response->getStatusCode() === 200 ? json_decode((string) $response->getContent(), true) : null;
        $user = is_array($body) ? User::query()->find((int) ($body['user_id'] ?? $body['revoked_user_id'] ?? 0)) : null;
        if ($user !== null) {
            self::trust($user, self::bucket(Jdy2SmsAuthController::clientIp($request)), self::device($request));
        }
    }

    /** 运维解锁：失败次数清零；给了 IP 就让这个 IP 一天内不受账号总量限制 */
    public static function unlock(User $user, ?string $ip): void
    {
        Cache::put(self::PREFIX.'epoch:'.$user->id, (string) Str::uuid(), 2 * 86400);
        if ($ip !== null) {
            Cache::put(self::trustKey($user, 'ip:'.self::bucket($ip)), 1, 86400);
        }
    }

    /**
     * 同一个账号的各种写法算成一个：全角和别的文字的数字、零宽字符、各种空白、组合符号。
     * 有的写法数据库会当成同一个手机号，有的登不上，这里都按同一个账号计数。
     */
    public static function canonical(string $v): string
    {
        $v = mb_scrub(mb_substr($v, 0, 128));
        $v = \Normalizer::normalize($v, \Normalizer::FORM_KC) ?: $v;
        $v = (string) preg_replace('/[\p{C}\p{Z}\p{M}\s]+/u', '', $v);
        $v = (string) preg_replace_callback('/[^\x00-\x7F]/u', static function (array $m): string {
            if (preg_match('/^\p{Nd}$/u', $m[0]) !== 1) {
                return $m[0];
            }
            // 每种文字的 0 到 9 连着排，从 ×××0 或 ×××6 开始
            $low = mb_ord($m[0]) & 0xF;
            $zero = (string) mb_chr(mb_ord($m[0]) - $low);

            return (string) (preg_match('/^\p{Nd}$/u', $zero) === 1 ? $low : $low - 6);
        }, $v);

        return mb_strtolower($v);
    }

    /** 占一个名额，返回占上以后的个数；满了抛 LoginGuardFull */
    private function hold(string $scope, int $window, int $max, bool $own = false): int
    {
        $key = self::PREFIX.'fail:'.$this->account.':'.$window.':'.$scope;
        if ($max <= 0) {
            return 0;
        }
        $n = RateLimiter::hit($key, $window);
        $this->held[] = [$key, $window];
        if ($own) {
            $this->own[] = $key;
        }
        if ($n > $max) {
            throw new LoginGuardFull($scope, max(1, RateLimiter::availableIn($key)));
        }

        return $n;
    }

    private function release(): void
    {
        foreach ($this->held as [$key, $window]) {
            RateLimiter::decrement($key, $window);
        }
        $this->held = [];
    }

    /** 换成一个肯定不对的密码再往下走：返回的内容、花的时间和真输错一样 */
    private function refuseQuietly(): void
    {
        // 公众号绑定入口对密码格式有要求，格式不对的照原样让它报格式错
        if ($this->field === 'mobile' && preg_match('/^\w{6,18}$/', (string) $this->request->input('password')) !== 1) {
            return;
        }
        $this->request->merge(['password' => Str::random(18)]);
        if (Cache::add(self::PREFIX.'alerted:'.$this->account, 1, 3600)) {
            Log::critical('jdy2.login_guard.platform_account_guarded', ['user_id' => $this->user?->id, 'ip' => $this->ip, 'hint' => '平台账号输错次数过多，没见过的设备暂时一律按密码错误处理；本人用常用设备登录，或执行 jdy2:login-unlock']);
        }
    }

    private function tooMany(int $seconds): JsonResponse
    {
        $minutes = (int) ceil($seconds / 60);
        $wait = $minutes > 90 ? ceil($minutes / 60).' 小时' : $minutes.' 分钟';
        $ways = array_keys(array_filter([
            '用短信验证码登录' => (bool) config('jdy2_sms_auth.login_enabled', false),
            '点「忘记密码」重新设置' => (bool) config('jdy2_sms_auth.reset_enabled', false),
        ]));
        $ways[] = '换成平时登录用的手机或电脑';
        $message = "密码输错次数过多，请 {$wait}后再试。着急的话，可以".implode('，或者', $ways).'；还是不行请联系企业管理员';

        return new JsonResponse([
            'code' => 'AUTH_TOO_MANY_ATTEMPTS', 'message' => $message, 'retry_after' => $seconds, 'errors' => [$this->field => [$message]],
        ], 429, ['Retry-After' => (string) $seconds], JSON_UNESCAPED_UNICODE);
    }

    private function trusted(string $scope): bool
    {
        return $this->user !== null && Cache::has(self::trustKey($this->user, $scope));
    }

    private static function trust(User $user, string $ip, string $device): void
    {
        try {
            if ($device !== '') {
                Cache::put(self::trustKey($user, 'dev:'.$device), 1, self::DEVICE_TRUST);
            }
            if (! self::isLoopback($ip)) {
                Cache::put(self::trustKey($user, 'net:'.self::net($ip)), 1, self::NET_TRUST);
            }
        } catch (Throwable $e) {
            self::unavailable($e);
        }
    }

    private static function trustKey(User $user, string $scope): string
    {
        return self::PREFIX.'trust:'.$user->id.':'.$scope;
    }

    /** 平台企业的成员：不许只凭短信进入的那几家企业（缺省平台企业 1） */
    private static function isStrict(User $user): bool
    {
        $ids = SmsAuthService::excludedCompanyIds();

        return $ids !== [] && DB::table('user_companies')->where('user_id', (int) $user->id)->whereIn('company_id', $ids)->exists();
    }

    /** 密码改了、运维解锁了，键就换一个，原来的计数自然作废 */
    private static function accountKey(?User $user, string $account): string
    {
        return $user === null
            ? 'x'.substr(hash('sha256', $account), 0, 32)
            : 'x'.substr(hash('sha256', $user->id.'|'.$user->getAuthPassword().'|'.Cache::get(self::PREFIX.'epoch:'.$user->id, '')), 0, 32);
    }

    private static function device(Request $request): string
    {
        $v = (string) $request->headers->get(self::DEVICE_HEADER, '');

        return preg_match('/^[a-f0-9]{32,64}$/', $v) === 1 ? substr(hash('sha256', $v), 0, 32) : '';
    }

    private static function bucket(string $ip): string
    {
        return str_contains($ip, ':') ? IpUtils::anonymize($ip) : $ip;
    }

    private static function isLoopback(string $ip): bool
    {
        return $ip === '' || IpUtils::checkIp($ip, ['127.0.0.0/8', '::1/128']);
    }

    private static function net(string $ip): string
    {
        return IpUtils::anonymize($ip);
    }

    private static function unavailable(Throwable $e): null
    {
        Log::warning('jdy2.login_guard.unavailable', ['error' => $e->getMessage()]);

        return null;
    }
}

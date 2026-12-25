<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 网关调 partner-service 内部接口（overlay 新增文件，合作伙伴 I 包；契约 product/13 §2、§6.2、§6.3）。
 *
 *   GET  /api/v1/internal/partner/menu-context?company_id&user_id   菜单上下文（InjectPartnerMenus 用）
 *   POST /api/v1/internal/partner/activity                          每日活跃打点（Jdy2ActivityPing 用）
 *
 * 头：X-Partner-Internal-Token、X-Service-Name: gateway。口令为空 = 没配置，两个调用都直接返回「不可用」，不发请求。
 * 两个调用都在用户请求的路径上（菜单在响应里、打点在 terminate 里），超时都压得很短；失败只记一条限频日志。
 */
final class PartnerClient
{
    /** menu-context 新鲜缓存（契约：60 秒） */
    public const MENU_TTL = 60;

    /** partner-service 不可用时还能用的旧结果（P6 B.4.2：24 小时内有缓存就按缓存下发） */
    public const MENU_STALE_TTL = 86400;

    /** 连不上之后多少秒内不再尝试（每个菜单请求都等 800ms 超时太难受） */
    public const DOWN_SECONDS = 15;

    public static function configured(): bool
    {
        return self::base() !== '' && self::token() !== '';
    }

    /**
     * 菜单上下文；null = 拿不到（没配置 / 不可用 / 返回不认识），调用方按降级处理。
     * 返回形状（契约 §6.2）：{service_provider: bool, partner_center: {visible: bool, items: string[]}, platform: string[]}
     * partner-service 可以多给 service_provider_items（企业端子菜单），不给时网关按企业角色裁。
     *
     * @return array<string, mixed>|null
     */
    /**
     * A 包要求一并传 company_role / platform_admin（不传时 partner 要走只读库判断超管）。
     * 缓存键带上这两个值：角色变了（被降级）立刻换一份，不会拿旧角色的菜单。
     */
    public static function menuContext(int $companyId, int $userId, ?string $companyRole = null, ?bool $platformAdmin = null): ?array
    {
        if ($companyId <= 0 || $userId <= 0 || ! self::configured()) {
            return null;
        }
        $key = self::menuKey($companyId, $userId, $companyRole, $platformAdmin);
        try {
            $hit = Cache::get($key);
            if (is_array($hit)) {
                return $hit;
            }
        } catch (Throwable) {
        }

        $fresh = self::isDown() ? null : self::fetchMenuContext($companyId, $userId, $companyRole, $platformAdmin);
        if (is_array($fresh)) {
            try {
                Cache::put($key, $fresh, self::MENU_TTL);
                Cache::put($key.':stale', $fresh, self::MENU_STALE_TTL);
            } catch (Throwable) {
            }

            return $fresh;
        }
        try {
            $stale = Cache::get($key.':stale');

            return is_array($stale) ? $stale : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 打点；true = partner-service 收下了（2xx）。
     * $signals：K 包关联识别信号 {ip_hash?, ua_hash?}（加盐哈希，由 Jdy2ActivityPing 算好），原样放进请求体。
     */
    public static function activity(int $companyId, int $userId, string $date, string $at, array $signals = []): bool
    {
        if (! self::configured() || self::isDown()) {
            return false;
        }
        try {
            $r = Http::withHeaders(self::headers($companyId, $userId))
                ->connectTimeout(0.5)->timeout(1.5)
                ->post(self::base().'/api/v1/internal/partner/activity', [
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'day' => $date,      // A 的 InternalController::activity 认 day（Y-m-d）
                    'date' => $date,
                    'at' => $at,
                ] + array_intersect_key($signals, ['ip_hash' => 1, 'ua_hash' => 1]));
            if ($r->successful()) {
                return true;
            }
            self::warnOnce('activity_status', ['status' => $r->status()]);
        } catch (Throwable $e) {
            self::markDown();
            self::warnOnce('activity_exception', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        return false;
    }

    /** 企业菜单版本号的保存时间：必须比旧结果（24 小时）长，版本号先过期会让旧结果重新命中 */
    public const MENU_VERSION_TTL = 172800;

    /**
     * 作废一家企业所有人的伙伴菜单（新鲜 + 旧）：换这家企业的版本号，旧键不再命中、到点自然过期。不影响别的企业。
     * 缓存是几台网关共用的（正式环境）就一次全部生效；是本机文件（开发服）只对本机生效，别的机器等 60 秒过期。
     */
    public static function forgetCompanyMenus(int $companyId): bool
    {
        if ($companyId <= 0) {
            return false;
        }
        try {
            return (bool) Cache::put(self::versionKey($companyId), bin2hex(random_bytes(6)), self::MENU_VERSION_TTL);
        } catch (Throwable) {
            return false;
        }
    }

    private static function versionKey(int $companyId): string
    {
        return 'jdy2:partner:menu-ver:'.$companyId;
    }

    private static function menuVersion(int $companyId): string
    {
        try {
            $v = Cache::get(self::versionKey($companyId));

            return is_string($v) && $v !== '' ? $v : '0';
        } catch (Throwable) {
            return '0';
        }
    }

    /** 测试和排障用：清掉某人的菜单缓存（新鲜 + 旧） */
    public static function forgetMenu(int $companyId, int $userId): void
    {
        try {
            foreach ([null, 'super_admin', 'admin', 'member'] as $role) {
                foreach ([null, true, false] as $pa) {
                    $key = self::menuKey($companyId, $userId, $role, $pa);
                    Cache::forget($key);
                    Cache::forget($key.':stale');
                }
            }
        } catch (Throwable) {
        }
    }

    public static function menuKey(int $companyId, int $userId, ?string $companyRole = null, ?bool $platformAdmin = null): string
    {
        $role = ($companyRole === null || $companyRole === '') ? '-' : preg_replace('/[^a-z_]/', '', strtolower($companyRole));

        return 'jdy2:partner:menu:'.$companyId.':'.$userId.':'.$role.':'.($platformAdmin === null ? '-' : (int) $platformAdmin).':'.self::menuVersion($companyId);
    }

    // ---------------------------------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private static function fetchMenuContext(int $companyId, int $userId, ?string $companyRole, ?bool $platformAdmin): ?array
    {
        $query = ['company_id' => $companyId, 'user_id' => $userId];
        if ($companyRole !== null && $companyRole !== '') {
            $query['company_role'] = $companyRole;
        }
        if ($platformAdmin !== null) {
            $query['platform_admin'] = $platformAdmin ? 1 : 0;
        }
        try {
            $r = Http::withHeaders(self::headers($companyId, $userId))
                ->connectTimeout(0.5)->timeout(0.8)
                ->get(self::base().'/api/v1/internal/partner/menu-context', $query);
            if (! $r->successful()) {
                self::warnOnce('menu_status', ['status' => $r->status()]);

                return null;
            }
            $body = $r->json();
            if (! is_array($body)) {
                return null;
            }
            // 统一返回体 {code, message, data}；也接受直接给对象
            $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;
            if (! array_key_exists('service_provider', $data) && ! array_key_exists('partner_center', $data) && ! array_key_exists('platform', $data)) {
                self::warnOnce('menu_shape', ['keys' => array_slice(array_keys($data), 0, 10)]);

                return null;
            }

            return $data;
        } catch (Throwable $e) {
            self::markDown();
            self::warnOnce('menu_exception', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /** @return array<string, string> */
    private static function headers(int $companyId, int $userId): array
    {
        return [
            'Accept' => 'application/json',
            'X-Partner-Internal-Token' => self::token(),
            'X-Service-Name' => 'gateway',
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
        ];
    }

    private static function base(): string
    {
        return rtrim((string) config('atomic.partner_url', ''), '/');
    }

    private static function token(): string
    {
        return (string) config('atomic.partner_internal_token', '');
    }

    private static function isDown(): bool
    {
        try {
            return Cache::has('jdy2:partner:down');
        } catch (Throwable) {
            return false;
        }
    }

    private static function markDown(): void
    {
        try {
            Cache::put('jdy2:partner:down', 1, self::DOWN_SECONDS);
        } catch (Throwable) {
        }
    }

    /** @param array<string, mixed> $ctx */
    private static function warnOnce(string $what, array $ctx): void
    {
        try {
            if (! Cache::add('jdy2:partner:warn:'.$what, 1, 60)) {
                return;
            }
        } catch (Throwable) {
        }
        Log::warning('jdy2_partner.'.$what, $ctx);
    }
}

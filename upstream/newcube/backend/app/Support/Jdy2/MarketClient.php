<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 网关调 market-service 内部接口（overlay 新增文件，市场 MG 包；契约 product/15 §2、§6.1、§7.2；M3 §5.2、§5.4）。
 *
 *   GET /api/v1/internal/market/menu-context?company_id&user_id&company_role&platform_admin   菜单（InjectMarketMenus）
 *   GET /api/v1/internal/market/runtime-snapshot?company_id                                    运行时授权快照（EnforceMarketLicense）
 * 头：X-Market-Internal-Token、X-Service-Name: gateway、X-Company-Id、X-User-Id。
 *
 * 缓存（为什么这么分）：
 *   - 新鲜缓存键带「企业版本号」：market 状态变化时 POST /internal/market/cache-bust 把版本号 +1，旧键整体作废，不用逐个删
 *     （菜单键还带用户和角色，逐个删删不全）。
 *   - 最后一次成功的结果另存一份（不带版本号，24 小时）：market 挂了时闸门按它继续拦（不让故障变成白嫖窗口），
 *     超过 24 小时才放行（授权服务故障不能停掉付费客户的生产系统，M3 §5.4 fail-open）。
 *   - 连不上之后 15 秒内不再尝试：闸门在每个写请求的路径上，不能每次都等超时。
 *   - 企业没有任何市场系统 / 工具：空快照缓存 10 分钟（绝大多数企业的请求零开销）。
 */
final class MarketClient
{
    public const MENU_TTL = 60;

    public const MENU_STALE_TTL = 86400;

    public const DOWN_SECONDS = 15;

    public static function base(): string
    {
        return rtrim((string) config('jdy2_market.url', ''), '/');
    }

    public static function token(): string
    {
        return (string) config('jdy2_market.internal_token', '');
    }

    public static function configured(): bool
    {
        return self::base() !== '' && self::token() !== '';
    }

    /**
     * 菜单上下文（契约 §6.1-2）：{enabled, features:{}, app_market:{visible, items:[routeKey]}, partner_center:[routeKey], platform:[routeKey]}
     * null = 拿不到且没有 24 小时内的旧结果（调用方不下发市场菜单）。
     *
     * @return array<string, mixed>|null
     */
    public static function menuContext(int $companyId, int $userId, string $role, bool $platformAdmin): ?array
    {
        if ($companyId <= 0 || $userId <= 0 || ! self::configured()) {
            return null;
        }
        $stableKey = 'jdy2:mkt:menu:'.$companyId.':'.$userId.':'.preg_replace('/[^a-z_]/', '', $role).':'.(int) $platformAdmin;
        $key = $stableKey.':v'.self::version($companyId);
        try {
            $hit = Cache::get($key);
            if (is_array($hit)) {
                return $hit;
            }
        } catch (Throwable) {
        }

        $fresh = null;
        if (! self::isDown()) {
            $body = self::get('/api/v1/internal/market/menu-context', $companyId, $userId, [
                'company_id' => $companyId,
                'user_id' => $userId,
                'company_role' => $role,
                'platform_admin' => $platformAdmin ? 1 : 0,
            ]);
            if (is_array($body) && array_key_exists('enabled', $body)) {
                $fresh = $body;
            }
        }
        if ($fresh !== null) {
            try {
                Cache::put($key, $fresh, self::MENU_TTL);
                Cache::put($stableKey.':stale', $fresh, self::MENU_STALE_TTL);
            } catch (Throwable) {
            }

            return $fresh;
        }
        try {
            $stale = Cache::get($stableKey.':stale');

            return is_array($stale) ? $stale : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 运行时快照（M3 §5.2）：{version, systems:{<sid>:{state, mode, license_id, product_id, expires_at, seats, ...}}, tools:{<tool_id>:{state, ...}}}
     * 返回值里 systems / tools 一定是以 int 为键的数组；null = 拿不到且没有 24 小时内的成功快照（调用方放行并告警）。
     *
     * @return array{version: mixed, systems: array<int, array<string, mixed>>, tools: array<int, array<string, mixed>>, stale?: bool}|null
     */
    public static function runtimeSnapshot(int $companyId): ?array
    {
        if ($companyId <= 0 || ! self::configured()) {
            return null;
        }
        $key = self::snapshotKey($companyId);
        $staleKey = 'jdy2:mkt:snap:stale:'.$companyId;
        try {
            $hit = Cache::get($key);
            if (is_array($hit)) {
                return $hit;
            }
        } catch (Throwable) {
        }

        $fresh = null;
        if (! self::isDown()) {
            $body = self::get('/api/v1/internal/market/runtime-snapshot', $companyId, 0, ['company_id' => $companyId]);
            if (is_array($body) && (array_key_exists('systems', $body) || array_key_exists('tools', $body))) {
                $fresh = self::normalize($body);
            }
        }
        if ($fresh !== null) {
            $empty = $fresh['systems'] === [] && $fresh['tools'] === [];
            try {
                Cache::put($key, $fresh, $empty ? (int) config('jdy2_market.snapshot_empty_ttl', 600) : (int) config('jdy2_market.snapshot_ttl', 60));
                Cache::put($staleKey, $fresh, (int) config('jdy2_market.snapshot_stale_ttl', 86400));
            } catch (Throwable) {
            }

            return $fresh;
        }
        try {
            $stale = Cache::get($staleKey);
            if (is_array($stale)) {
                $stale['stale'] = true;

                return $stale;
            }
        } catch (Throwable) {
        }
        self::warnOnce('snapshot_unavailable:'.$companyId, ['company_id' => $companyId, 'hint' => '没有 24 小时内的成功快照，市场授权闸门对该企业放行']);

        return null;
    }

    /**
     * docgen 规则 / 作业等 → 来源与目标系统（子任务 C 的解析口 GET /api/v1/internal/market/docgen/resolve，
     * 认网关已有的入站口令 X-Docgen-Gateway-Token）。结果缓存 5 分钟（规则的来源 / 目标系统不允许改）；拿不到返回 null。
     *
     * @return list<int>|null
     */
    public static function docgenSystems(int $companyId, int $userId, string $kind, string $id): ?array
    {
        $token = (string) config('jdy2_guard.docgen_gateway_token', '');
        if ($token === '') {
            $token = (string) config('atomic.docgen_internal_token', '');
        }
        $base = rtrim((string) config('atomic.docgen_url', ''), '/');
        if ($token === '' || $base === '' || $companyId <= 0 || $id === '' || strlen($id) > 128) {
            return null;
        }
        $key = 'jdy2:mkt:docgen:'.$companyId.':'.$kind.':'.sha1($id);
        try {
            $hit = Cache::get($key);
            if (is_array($hit)) {
                return $hit;
            }
        } catch (Throwable) {
        }
        try {
            $r = Http::withHeaders([
                'Accept' => 'application/json',
                'X-Docgen-Gateway-Token' => $token,
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
                'X-Service-Name' => 'gateway',
            ])->connectTimeout(1)->timeout(3)->get($base.'/api/v1/internal/market/docgen/resolve', ['kind' => $kind, 'id' => $id]);
            $body = $r->json();
            if (! $r->successful() || ! is_array($body)) {
                return null;
            }
            $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;
            $ids = array_values(array_unique(array_filter([
                (int) ($data['source_system_id'] ?? 0),
                (int) ($data['target_system_id'] ?? 0),
            ], static fn (int $v): bool => $v > 0)));
            try {
                Cache::put($key, $ids, 300);
            } catch (Throwable) {
            }

            return $ids;
        } catch (Throwable) {
            return null;
        }
    }

    /** market 主动作废某企业的快照与菜单（cache-bust）：版本号 +1，旧的新鲜缓存全部失效；24 小时兜底副本保留 */
    public static function bust(int $companyId): int
    {
        $v = self::version($companyId) + 1;
        try {
            Cache::forever('jdy2:mkt:ver:'.$companyId, $v);
        } catch (Throwable) {
        }

        return $v;
    }

    public static function snapshotKey(int $companyId): string
    {
        return 'jdy2:mkt:snap:'.$companyId.':v'.self::version($companyId);
    }

    public static function version(int $companyId): int
    {
        try {
            return (int) (Cache::get('jdy2:mkt:ver:'.$companyId) ?? 0);
        } catch (Throwable) {
            return 0;
        }
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $body
     * @return array{version: mixed, systems: array<int, array<string, mixed>>, tools: array<int, array<string, mixed>>}
     */
    private static function normalize(array $body): array
    {
        $out = ['version' => $body['version'] ?? null, 'systems' => [], 'tools' => []];
        foreach (['systems', 'tools'] as $k) {
            $list = $body[$k] ?? [];
            if (! is_array($list)) {
                continue;
            }
            foreach ($list as $id => $entry) {
                // 也认列表形状 [{system_id|tool_id|id, ...}]
                if (is_array($entry) && array_is_list($list)) {
                    $id = $entry['system_id'] ?? $entry['tool_id'] ?? $entry['id'] ?? 0;
                }
                $id = (int) $id;
                if ($id > 0 && is_array($entry)) {
                    $entry['state'] = strtoupper((string) ($entry['state'] ?? ''));
                    $entry['mode'] = strtoupper((string) ($entry['mode'] ?? ''));
                    $out[$k][$id] = $entry;
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|null  已剥掉外层 {code, data} 的 data
     */
    private static function get(string $path, int $companyId, int $userId, array $query): ?array
    {
        try {
            $r = Http::withHeaders([
                'Accept' => 'application/json',
                'X-Market-Internal-Token' => self::token(),
                'X-Service-Name' => 'gateway',
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])->connectTimeout(0.5)->timeout(2)->get(self::base().$path, $query);
            $body = $r->json();
            if (! $r->successful() || ! is_array($body)) {
                if ($r->status() >= 500) {
                    self::markDown();
                }
                self::warnOnce('status:'.$path, ['path' => $path, 'status' => $r->status()]);

                return null;
            }
            if (isset($body['code']) && $body['code'] !== 'OK') {
                return null;
            }

            return isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;
        } catch (Throwable $e) {
            self::markDown();
            self::warnOnce('exception:'.$path, ['path' => $path, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    private static function isDown(): bool
    {
        try {
            return Cache::has('jdy2:mkt:down');
        } catch (Throwable) {
            return false;
        }
    }

    private static function markDown(): void
    {
        try {
            Cache::put('jdy2:mkt:down', 1, self::DOWN_SECONDS);
        } catch (Throwable) {
        }
    }

    /** @param array<string, mixed> $ctx */
    private static function warnOnce(string $what, array $ctx): void
    {
        try {
            if (! Cache::add('jdy2:mkt:warn:'.sha1($what), 1, 60)) {
                return;
            }
        } catch (Throwable) {
        }
        Log::warning('jdy2_market.client', ['what' => $what] + $ctx);
    }
}

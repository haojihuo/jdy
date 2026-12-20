<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * R1（2026-12-17）：「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」在网关这一侧的读取（overlay 新增文件）。
 *
 *  - aiApps()：问 ai-service 的 /api/v1/ai/acl/me 拿 data.apps（AI 生成系统、问数、小工具、AI 搭建、教程问答……）。
 *    ai-service 自己还认旧名单里的普通员工，所以 AI 这几项以它为准。
 *  - permKeys()：问 company-service 的 internal/admin-perm/effective（自定义页面、问卷管理两项，网关直接判，不依赖 ai-service）。
 *
 * 都缓存 60 秒；问不到回 null，调用方按「没有」处理（菜单宁可少给）。接口本身的权限仍由各服务自己判，这里只管菜单和入口。
 */
final class AiAppAccess
{
    private const TTL = 60;

    /** @return array<string, mixed>|null */
    public static function aiApps(int $companyId, int $userId): ?array
    {
        $base = rtrim((string) config('atomic.ai_url', ''), '/');
        if ($base === '' || $companyId <= 0 || $userId <= 0) {
            return null;
        }
        $key = 'jdy2:ai_apps:'.$companyId.':'.$userId;
        try {
            $hit = Cache::get($key);
            if (is_array($hit)) {
                return $hit;
            }
            // X-Gateway-Internal-Token 由全局出站中间件自动带
            $r = Http::timeout(3)->acceptJson()->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])->get($base.'/api/v1/ai/acl/me');
            $apps = $r->successful() ? $r->json('data.apps') : null;
            if (! is_array($apps)) {
                return null;
            }
            Cache::put($key, $apps, self::TTL);

            return $apps;
        } catch (Throwable $e) {
            Log::warning('jdy2_guard.ai_apps_failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @return array{level: string, keys: list<string>}|null
     */
    public static function permKeys(int $companyId, int $userId): ?array
    {
        $base = rtrim((string) config('atomic.company_url', ''), '/');
        if ($base === '' || $companyId <= 0 || $userId <= 0) {
            return null;
        }
        $key = 'jdy2:admin_perm_keys:'.$companyId.':'.$userId;
        try {
            $hit = Cache::get($key);
            if (is_array($hit)) {
                return $hit;
            }
            $r = Http::timeout(3)->acceptJson()->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])->get($base.'/api/v1/internal/admin-perm/effective', ['user_id' => $userId]);
            if (! $r->successful()) {
                return null;
            }
            $keys = $r->json('perm_keys');
            $out = [
                'level' => (string) ($r->json('permission_level') ?? ''),
                'keys' => is_array($keys) ? array_values(array_filter($keys, 'is_string')) : [],
            ];
            Cache::put($key, $out, self::TTL);

            return $out;
        } catch (Throwable $e) {
            Log::warning('jdy2_guard.admin_perm_keys_failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** 超管，或管理员勾了这一项 */
    public static function hasKey(int $companyId, int $userId, string $permKey): bool
    {
        $p = self::permKeys($companyId, $userId);
        if ($p === null) {
            return false;
        }

        return $p['level'] === 'super_admin' || ($p['level'] === 'admin' && in_array($permKey, $p['keys'], true));
    }
}

<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 合作伙伴 F 包（overlay 新增文件）：网关调 partner-service 内部口的客户端。
 * 头：X-Partner-Internal-Token（口令）、X-Service-Name: gateway。地址与口令见 config/jdy2_delegation.php。
 *
 * 结果约定：partner 返回 {code, message, data}；这里只关心 data。网络错误 / 5xx 一律返回 null（调用方按各自策略 fail-closed 或 fail-open）。
 */
final class Jdy2DelegationPartnerClient
{
    public const UNAVAILABLE = '__unavailable__';

    public static function baseUrl(): string
    {
        $url = (string) config('jdy2_delegation.partner_url', '');
        if ($url === '') {
            $url = (string) config('atomic.partner_url', '');
        }

        return rtrim($url, '/');
    }

    /** @return array<string, string> */
    public static function headers(): array
    {
        $token = (string) config('jdy2_delegation.partner_internal_token', '');
        if ($token === '') {
            $token = (string) config('atomic.partner_internal_token', '');
        }
        $h = ['Accept' => 'application/json', 'X-Service-Name' => 'gateway'];
        if ($token !== '') {
            $h['X-Partner-Internal-Token'] = $token;
        }

        return $h;
    }

    /**
     * 委托上下文（缓存 context_cache_seconds）。
     *
     * @return array<string, mixed>|string 成功：data 数组（含 valid）；partner 不可用：self::UNAVAILABLE
     */
    public static function context(int $delegationId, int $userId, int $companyId, int $scopeVersion): array|string
    {
        // W2 / F §5-15：键里带「代」号。partner-service 范围变更 / 暂停 / 结束时推送通知，网关换一代（forgetContext），
        // 旧缓存立刻作废；收不到通知时仍按 context_cache_seconds（默认 30 秒）自然过期。
        $key = 'jdy2:dlg:ctx:'.self::contextGeneration($delegationId).':'.$delegationId.':'.$userId.':'.$companyId.':'.$scopeVersion;
        try {
            $cached = Cache::get($key);
            if (is_array($cached) && array_key_exists('valid', $cached)) {
                return $cached;
            }
        } catch (Throwable) {
        }

        $base = self::baseUrl();
        if ($base === '') {
            return self::UNAVAILABLE;
        }
        try {
            $r = Http::timeout((int) config('jdy2_delegation.http_timeout', 5))
                ->withHeaders(self::headers())
                ->get($base.'/api/v1/internal/partner/delegate-context', [
                    'delegation_id' => $delegationId,
                    'user_id' => $userId,
                    'company_id' => $companyId,
                ]);
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.context_unreachable', ['delegation_id' => $delegationId, 'error' => $e->getMessage()]);

            return self::UNAVAILABLE;
        }
        $data = $r->json('data');
        if (! $r->successful() || ! is_array($data) || ! array_key_exists('valid', $data)) {
            // 404（委托单不存在）按「无效」处理并缓存；其余（5xx、口令错 403、格式不对）都算不可用，不缓存
            if ($r->status() === 404) {
                $data = ['valid' => false, 'reason' => 'NOT_FOUND'];
            } else {
                Log::warning('jdy2.delegation.context_bad_response', ['delegation_id' => $delegationId, 'status' => $r->status()]);

                return self::UNAVAILABLE;
            }
        }
        try {
            Cache::put($key, $data, (int) config('jdy2_delegation.context_cache_seconds', 30));
        } catch (Throwable) {
        }

        return $data;
    }

    /**
     * 某企业当前的设计锁。fresh 缓存 design_lock_cache_seconds；另存一份「最后一次成功」的副本，partner 不可用时退回它。
     *
     * @return list<array<string, mixed>>|null null = 问不到且没有可用副本
     */
    public static function designLocks(int $companyId): ?array
    {
        $fresh = 'jdy2:dlg:locks:'.$companyId;
        $last = 'jdy2:dlg:locks-last:'.$companyId;
        try {
            $cached = Cache::get($fresh);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable) {
        }

        $base = self::baseUrl();
        $locks = null;
        if ($base !== '') {
            try {
                $r = Http::timeout((int) config('jdy2_delegation.http_timeout', 5))
                    ->withHeaders(self::headers())
                    ->get($base.'/api/v1/internal/partner/design-locks', ['company_id' => $companyId]);
                $data = $r->json('data.locks');
                if ($r->successful() && is_array($data)) {
                    $locks = array_values(array_filter($data, 'is_array'));
                } else {
                    Log::warning('jdy2.delegation.locks_bad_response', ['company_id' => $companyId, 'status' => $r->status()]);
                }
            } catch (Throwable $e) {
                Log::warning('jdy2.delegation.locks_unreachable', ['company_id' => $companyId, 'error' => $e->getMessage()]);
            }
        }

        if ($locks !== null) {
            try {
                Cache::put($fresh, $locks, (int) config('jdy2_delegation.design_lock_cache_seconds', 30));
                Cache::put($last, $locks, (int) config('jdy2_delegation.design_lock_stale_seconds', 86400));
            } catch (Throwable) {
            }
            if ($locks !== []) {
                self::markActiveDelegation($companyId);
            }

            return $locks;
        }

        try {
            $stale = Cache::get($last);

            return is_array($stale) ? $stale : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 记一笔「这家企业最近 24 小时内有生效委托」（锁清单非空，或网关放行过一个指向它的委托请求）。
     * partner-service 不可用时，设计锁据此决定对这家企业 fail-closed（见 Jdy2DelegationDesignLock）。
     *
     * W2 / F §5-14：除了缓存，还落盘一份（Jdy2DelegationActiveStore 的 observed 条目），缓存被清空也还在。
     * 落盘每家企业每小时最多一次（缓存里的 memo 挡住重复写），委托请求不会因此每次都写文件。
     */
    public static function markActiveDelegation(int $companyId): void
    {
        if ($companyId <= 0) {
            return;
        }
        $ttl = (int) config('jdy2_delegation.design_lock_stale_seconds', 86400);
        try {
            Cache::put('jdy2:dlg:active-co:'.$companyId, 1, $ttl);
            if (! Cache::add('jdy2:dlg:active-co-memo:'.$companyId, 1, 3600)) {
                return;
            }
        } catch (Throwable) {
        }
        Jdy2DelegationActiveStore::observe($companyId, $ttl);
    }

    /** 缓存标记，或落盘的推送 / 观察标记，任一还在就算 */
    public static function hasActiveDelegation(int $companyId): bool
    {
        try {
            if (Cache::has('jdy2:dlg:active-co:'.$companyId)) {
                return true;
            }
        } catch (Throwable) {
        }

        return Jdy2DelegationActiveStore::has($companyId);
    }

    /** 当前代号；缓存里没有时为 '0'（缓存整个被清时旧上下文也一起没了，不影响正确性） */
    public static function contextGeneration(int $delegationId): string
    {
        try {
            $g = Cache::get('jdy2:dlg:ctx-gen:'.$delegationId);

            return is_scalar($g) && (string) $g !== '' ? (string) $g : '0';
        } catch (Throwable) {
            return '0';
        }
    }

    /** 作废某委托的全部上下文缓存（W2 / F §5-15，由 partner 推送触发） */
    public static function forgetContext(int $delegationId): void
    {
        if ($delegationId <= 0) {
            return;
        }
        try {
            // 代号只要活得比上下文缓存（几十秒）久就够：它过期回到 '0' 时，'0' 那一代的缓存早已过期
            Cache::put('jdy2:dlg:ctx-gen:'.$delegationId, str_replace('.', '', uniqid('', true)), 86400);
        } catch (Throwable) {
        }
    }

    /** 作废某企业的新鲜锁清单（「最后一次成功」的副本保留，partner 不可用时仍按它判） */
    public static function forgetLocks(int $companyId): void
    {
        if ($companyId <= 0) {
            return;
        }
        try {
            Cache::forget('jdy2:dlg:locks:'.$companyId);
        } catch (Throwable) {
        }
    }

    /**
     * 写前登记（前镜像）。返回变更账本 id；失败返回 null（调用方必须拒绝这次写，fail-closed）。
     *
     * @param  array<string, mixed>  $body
     */
    public static function recordChange(array $body): ?int
    {
        $base = self::baseUrl();
        if ($base === '') {
            return null;
        }
        try {
            $r = Http::timeout((int) config('jdy2_delegation.http_timeout', 5))
                ->withHeaders(self::headers())
                ->post($base.'/api/v1/internal/partner/data-changes', $body);
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.change_record_failed', ['error' => $e->getMessage()]);

            return null;
        }
        $id = (int) $r->json('data.id', 0);
        if (! $r->successful() || $id <= 0) {
            Log::warning('jdy2.delegation.change_record_rejected', ['status' => $r->status()]);

            return null;
        }

        return $id;
    }

    /** 写后补后镜像。失败返回 false（调用方放进 spool 重试，写本身已经成功，前镜像已在账本里）。 */
    public static function finishChange(int $id, array $body): bool
    {
        $base = self::baseUrl();
        if ($base === '' || $id <= 0) {
            return false;
        }
        try {
            $r = Http::timeout((int) config('jdy2_delegation.http_timeout', 5))
                ->withHeaders(self::headers())
                ->put($base.'/api/v1/internal/partner/data-changes/'.$id, $body);

            return $r->successful();
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.change_finish_failed', ['id' => $id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** 审计批量投递；成功（含部分重复）返回 true */
    public static function ingest(array $items): bool
    {
        $base = self::baseUrl();
        if ($base === '' || $items === []) {
            return $items === [];
        }
        try {
            $r = Http::timeout(max(10, (int) config('jdy2_delegation.http_timeout', 5)))
                ->withHeaders(self::headers())
                ->post($base.'/api/v1/internal/partner/audit/ingest', ['items' => array_values($items)]);

            return $r->successful();
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.ingest_failed', ['error' => $e->getMessage()]);

            return false;
        }
    }
}

<?php

namespace App\Billing;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * AI 额度的「预占」账（审计 Z-118）。
 *
 * 问题：门禁只看「还有没有余额」，用量要等每次模型调用结束才进账本。同一企业并发发起多个生成
 * （一条流水线几十次模型调用）时，全部都能过门禁，额度被明显突破。
 *
 * 做法：门禁放行时按场景预估点数记一笔预占；之后每记一笔真实用量就冲掉等量的预占（先进先出）；
 * 判额时用「上限 − 已用 − 预占」。预占不是按动作一一对应的，而是按企业一个池子 —— 目的只是让
 * 并发的第 N 个动作看得见前 N−1 个还没花出去的钱，不追求逐笔精确。
 *
 * 接 billing-service 以后：门禁同时向 billing 预留（/reserve），billing 回的预留号记在条目的 b 上；
 * 条目被真实用量冲完、被撤、被挤掉时顺手把 billing 那边的预留也释放掉（AiBilling::release），
 * 不让 billing 一直多占着已经花掉的那部分（过期的两边各自按 ttl 回收）。
 *
 * 自愈：每笔预占带过期时间（动作没跑、跑失败、实际花得比预估少，都靠它回收），不会把额度永久占住。
 * 存在缓存里（生产是 file 驱动，fpm 与 worker 共用），读改写用缓存锁串行化；拿不到锁时退化为不预占
 * 并记日志 —— 额度判定不能因为缓存抖动把 AI 整体停掉。
 */
final class QuotaReservations
{
    private const LOCK_SECONDS = 5;

    private const WAIT_SECONDS = 2;

    public function __construct(private readonly AiBilling $billing) {}

    /** 当前有效预占合计（点） */
    public function total(int $companyId): float
    {
        return $this->sum($this->load($companyId));
    }

    /**
     * 在企业级锁里执行 $check（入参是当前预占合计，返回要预占的点数；≤0 表示不预占，抛异常表示拒绝）。
     * 判额与记预占在同一把锁里完成，两个并发请求不会都看到「够用」。
     * $key 标识「同一个动作」（同一人对同一对象的同一操作），重复提交时沿用已有的那笔预占而不是叠加。
     * 返回这次新放进去的预占的 id（请求失败时凭它精确撤销）；没有新放（不预占 / 沿用旧的 / 没拿到锁）返回 null。
     * $userId 用来限制单个用户的在途预占笔数（复核 R2-09）：超过上限时挤掉他自己最早的那几笔，
     * 一个人无论怎么换路径，最多只能占住「上限 × 单笔起步余额」这么多点，占不满整个企业的额度。
     *
     * @param  Closure(float): (float|array{p: float, b: ?string})  $check  返回数组时 b 是 billing 的预留号
     *
     * @throws QuotaException
     */
    public function guarded(int $companyId, int $ttlSeconds, Closure $check, ?string $key = null, int $userId = 0): ?string
    {
        $lock = Cache::lock($this->lockKey($companyId), self::LOCK_SECONDS);
        $locked = false;
        try {
            $lock->block(self::WAIT_SECONDS);
            $locked = true;
        } catch (LockTimeoutException) {
            Log::warning('ai.quota.reserve_lock_timeout', ['company_id' => $companyId]);
        } catch (Throwable $e) {
            Log::warning('ai.quota.reserve_lock_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }

        try {
            $entries = $this->load($companyId);
            // 同一个动作重复提交（连点、重试）只算一笔：判额时不把它自己上一次的预占算进去
            $others = $key === null ? $entries : array_values(array_filter($entries, static fn (array $e): bool => ($e['k'] ?? null) !== $key));
            $checked = $check($this->sum($others));
            $points = is_array($checked) ? (float) $checked['p'] : (float) $checked;
            $billingId = is_array($checked) ? ($checked['b'] ?? null) : null;
            if (! $locked || $points <= 0) {
                // 没拿到锁（退化为不预占）或不预占：billing 那边刚开的预留没人记得住，当场释放，不让它白占到 ttl 过期
                $this->releaseBilling($companyId, [['b' => $billingId]]);

                return null;
            }
            if (count($others) !== count($entries)) {
                // 沿用上一次的那笔：这次在 billing 新开的预留（和旧的不是同一笔时）同样当场释放
                if ($billingId !== null && ! in_array($billingId, array_column($entries, 'b'), true)) {
                    $this->releaseBilling($companyId, [['b' => $billingId]]);
                }

                /*
                 * 这个动作已经有一笔在途的预占（上一次请求放的）：留着它，这次不再放新的，也就没有东西可撤（复核 R5-04）。
                 * 以前是「拿掉旧的、放一笔新的」，这次请求要是失败了（比如「已在运行」），出口一撤，
                 * 连上一次已受理的那笔也没了。
                 */
                return null;
            }
            $id = (string) Str::ulid();
            $kept = $this->capPerUser($entries, $userId);
            $evicted = array_udiff($entries, $kept, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
            $kept[] = ['id' => $id, 'p' => round($points, 4), 'e' => $this->now() + max(30, $ttlSeconds), 'k' => $key, 'u' => $userId, 'b' => $billingId];
            $this->save($companyId, $kept);
            $this->releaseBilling($companyId, $evicted);

            return $id;
        } finally {
            if ($locked) {
                $lock->release();
            }
        }
    }

    /**
     * 撤掉一笔预占：请求没成（404 / 422 / 403 / 500……）就不该继续占着额度（复核 R2-09）。
     * 只认 guarded() 返回的那个 id（复核 R5-04）：撤的一定是本次请求自己放的那一笔，
     * 不会连带撤掉同一个人对同一对象上一次已受理请求留下的预占。任何异常只记日志；撤不掉的靠过期回收。
     */
    public function release(int $companyId, ?string $reservationId): void
    {
        if ($companyId <= 0 || $reservationId === null || $reservationId === '') {
            return;
        }

        try {
            if ($this->load($companyId) === []) {
                return;
            }
            $lock = Cache::lock($this->lockKey($companyId), self::LOCK_SECONDS);
            $lock->block(self::WAIT_SECONDS);
            try {
                $entries = $this->load($companyId);
                $this->save($companyId, array_values(array_filter($entries, static fn (array $e): bool => $e['id'] !== $reservationId)));
            } finally {
                $lock->release();
            }
            $this->releaseBilling($companyId, array_filter($entries, static fn (array $e): bool => $e['id'] === $reservationId));
        } catch (Throwable $e) {
            Log::warning('ai.quota.reserve_release_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * 给这个用户腾位置：他已有的在途预占达到上限时，从最早的开始挤掉，直到还能再放一笔。
     *
     * @param  list<array{id: string, p: float, e: int, k: ?string, u: int}>  $entries
     * @return list<array{id: string, p: float, e: int, k: ?string, u: int}>
     */
    private function capPerUser(array $entries, int $userId): array
    {
        $max = (int) config('deepseek.quota.reserve.max_per_user', 3);
        if ($userId <= 0 || $max <= 0) {
            return $entries;
        }
        $mine = array_keys(array_filter($entries, static fn (array $e): bool => ($e['u'] ?? 0) === $userId));
        foreach (array_slice($mine, 0, max(0, count($mine) - $max + 1)) as $index) {
            unset($entries[$index]);
        }

        return array_values($entries);
    }

    /**
     * 记了一笔真实用量：冲掉等量的预占（先进先出）。任何异常只记日志，不能影响记账。
     * $prefer：这笔用量所属那一轮自己的预占编号（RT4-2）——先冲自己的，免得冲掉别的一轮还要用的那笔。
     *
     * @param  list<string>  $prefer
     */
    public function settle(int $companyId, float $points, array $prefer = []): void
    {
        $this->releaseDrained($companyId, $this->drain($companyId, $points, $prefer));
    }

    /**
     * 冲预占，但先不放 billing 那边的预留：返回这次从哪几笔里冲了多少（b = billing 预留号），
     * 调用方拿它去 billing 记账时带上预留号、从预留里扣（RT4-2 复测：不带的话 billing 会把这次用量和还占着的预留各算一遍），
     * 记完账再 releaseDrained 把冲完的放掉。
     *
     * @param  list<string>  $prefer
     * @return array{parts: list<array{b: ?string, p: float}>, emptied: list<array<string, mixed>>}
     */
    public function drain(int $companyId, float $points, array $prefer = []): array
    {
        $none = ['parts' => [], 'emptied' => []];
        if ($companyId <= 0 || $points <= 0) {
            return $none;
        }

        try {
            if ($this->load($companyId) === []) {
                return $none;
            }
            $lock = Cache::lock($this->lockKey($companyId), self::LOCK_SECONDS);
            $lock->block(self::WAIT_SECONDS);
            $parts = [];
            try {
                $entries = $this->load($companyId);
                $left = $points;
                $order = array_keys($entries);
                if ($prefer !== []) {
                    usort($order, static fn (int $a, int $b): int => [in_array($entries[$a]['id'], $prefer, true) ? 0 : 1, $a] <=> [in_array($entries[$b]['id'], $prefer, true) ? 0 : 1, $b]);
                }
                foreach ($order as $i) {
                    $entry = $entries[$i];
                    if ($left <= 0) {
                        break;
                    }
                    $take = min($left, (float) $entry['p']);
                    $entries[$i]['p'] = round((float) $entry['p'] - $take, 4);
                    $left -= $take;
                    if ($take > 0) {
                        $parts[] = ['b' => $entry['b'] ?? null, 'p' => round($take, 4)];
                    }
                }
                $this->save($companyId, array_values(array_filter($entries, static fn (array $e): bool => $e['p'] > 0)));
            } finally {
                $lock->release();
            }

            return ['parts' => $parts, 'emptied' => array_values(array_filter($entries, static fn (array $e): bool => $e['p'] <= 0))];
        } catch (Throwable $e) {
            Log::warning('ai.quota.reserve_settle_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return $none;
        }
    }

    /** @param  array{parts: list<array{b: ?string, p: float}>, emptied: list<array<string, mixed>>}  $drained 冲完了的预占：billing 那边对应的预留也放掉 */
    public function releaseDrained(int $companyId, array $drained): void
    {
        try {
            $this->releaseBilling($companyId, $drained['emptied']);
        } catch (Throwable $e) {
            Log::warning('ai.quota.reserve_settle_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }
    }

    /** @return list<array{id: string, p: float, e: int, k: ?string, u: int}> 只含未过期的 */
    private function load(int $companyId): array
    {
        $raw = Cache::get($this->key($companyId));
        if (! is_array($raw)) {
            return [];
        }
        $now = $this->now();
        $out = [];
        foreach ($raw as $entry) {
            if (is_array($entry) && isset($entry['p'], $entry['e']) && (int) $entry['e'] > $now && (float) $entry['p'] > 0) {
                // 老格式的条目没有 id（升级前留下的）：给个空串，按 id 撤销时碰不到它，靠过期回收
                $out[] = ['id' => (string) ($entry['id'] ?? ''), 'p' => (float) $entry['p'], 'e' => (int) $entry['e'], 'k' => isset($entry['k']) ? (string) $entry['k'] : null, 'u' => (int) ($entry['u'] ?? 0), 'b' => isset($entry['b']) ? (string) $entry['b'] : null];
            }
        }

        return $out;
    }

    /** @param  list<array{id: string, p: float, e: int, k: ?string, u: int}>  $entries */
    private function save(int $companyId, array $entries): void
    {
        if ($entries === []) {
            Cache::forget($this->key($companyId));

            return;
        }
        $ttl = max(array_column($entries, 'e')) - $this->now();
        Cache::put($this->key($companyId), $entries, max(30, $ttl));
    }

    /** @param  list<array{id: string, p: float, e: int, k: ?string, u: int}>  $entries */
    private function sum(array $entries): float
    {
        return (float) array_sum(array_column($entries, 'p'));
    }

    /** @param  array<int, array{b?: ?string}>  $entries */
    private function releaseBilling(int $companyId, array $entries): void
    {
        foreach ($entries as $entry) {
            if (! empty($entry['b'])) {
                $this->billing->release($companyId, (string) $entry['b']);
            }
        }
    }

    private function key(int $companyId): string
    {
        return 'ai_quota:reserved:'.$companyId;
    }

    private function lockKey(int $companyId): string
    {
        return 'ai_quota:reserve_lock:'.$companyId;
    }

    /** 用框架时钟而不是 time()：测试里可以拨动时间验证过期自愈 */
    private function now(): int
    {
        return now()->getTimestamp();
    }
}

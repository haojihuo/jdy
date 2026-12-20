<?php

namespace App\Http\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * SSE 长连接的名额登记（审计 Z-047）。
 *
 * 每条流占一个 ai 的 fpm 进程（同时还占一个网关进程），池子只有十几个。不限并发时，
 * 任意一个只读成员开十几个页签就能让全平台的 AI 502，并连带拖垮网关。规则：
 *   - 同一用户对同一对象（scope，如「回合流 + 会话 id」）只留一条：新连接顶掉旧连接。
 *     用「顶掉」而不是「拒绝新连接」，是因为刷新页面时旧连接所在的进程要过一会儿才发现浏览器走了；
 *   - 每个用户、每个企业同时在线的流有上限，超出就拒绝（控制器回 429，前端退回轮询）。
 *
 * 登记存在缓存里，按企业一份名单：token → [用户, scope, 过期时间]。流在循环里定期 touch 续期；
 * 进程被杀来不及注销的，靠过期时间自动清掉（自愈），不会把名额永久占住。
 * 缓存或锁出问题时一律放行并记日志 —— 限流坏了不能把正常功能也带坏。
 */
final class StreamSlots
{
    private const LOCK_SECONDS = 5;

    private const WAIT_SECONDS = 2;

    /**
     * 申请一个名额。成功返回 token；超出上限返回 null。
     */
    public function acquire(int $companyId, int $userId, string $scope): ?string
    {
        $token = (string) Str::ulid();
        $maxUser = (int) config('deepseek.sse.max_per_user', 3);
        $maxCompany = (int) config('deepseek.sse.max_per_company', 8);

        /*
         * 全局上限（复核 R2-20）：每人 3、每企业 8 之外，全平台合计也有上限。fpm 池只有十几个进程，
         * 几家企业各开满 8 条照样能把池子占光。先在全局名单里占位，企业名单里没批下来再退。
         */
        if (! $this->globalAcquire($token)) {
            return null;
        }

        $granted = $this->mutate($companyId, function (array $slots) use ($token, $userId, $scope, $maxUser, $maxCompany): ?array {
            // 同一用户同一对象：旧连接让位（它下次 touch 时发现自己不在名单里就会收尾）
            $slots = array_filter($slots, static fn (array $s): bool => ! ($s['u'] === $userId && $s['s'] === $scope));

            $mine = count(array_filter($slots, static fn (array $s): bool => $s['u'] === $userId));
            if (($maxUser > 0 && $mine >= $maxUser) || ($maxCompany > 0 && count($slots) >= $maxCompany)) {
                return null;
            }
            $slots[$token] = ['u' => $userId, 's' => $scope, 'e' => $this->now() + $this->ttl()];

            return $slots;
        });

        // null = 锁 / 缓存不可用，放行；false = 超出上限
        if ($granted === false) {
            $this->globalRelease($token);

            return null;
        }

        return $token;
    }

    /**
     * 续期。返回 false 表示这条流已经被顶掉（或登记丢了），调用方应当收尾。
     */
    public function touch(int $companyId, string $token): bool
    {
        $alive = $this->mutate($companyId, function (array $slots) use ($token): ?array {
            if (! isset($slots[$token])) {
                return null;
            }
            $slots[$token]['e'] = $this->now() + $this->ttl();

            return $slots;
        });

        if ($alive === false) {
            $this->globalRelease($token);

            return false;
        }
        $this->globalTouch($token);

        return true;
    }

    public function release(int $companyId, string $token): void
    {
        $this->mutate($companyId, function (array $slots) use ($token): ?array {
            unset($slots[$token]);

            return $slots;
        });        $this->globalRelease($token);
    }

    /** 全平台在线的流条数（测试 / 排查用） */
    public function total(): int
    {
        return count($this->globalLoad());
    }

    // ---------- 全局名单：token → 过期时间。与企业名单同样的续期 / 过期自愈；出问题一律放行 ----------

    private function globalAcquire(string $token): bool
    {
        $max = (int) config('deepseek.sse.max_total', 12);
        if ($max <= 0) {
            return true;
        }

        return $this->globalMutate(function (array $all) use ($token, $max): ?array {
            if (count($all) >= $max) {
                return null;
            }
            $all[$token] = $this->now() + $this->ttl();

            return $all;
        }) !== false;
    }

    private function globalTouch(string $token): void
    {
        if ((int) config('deepseek.sse.max_total', 12) <= 0) {
            return;
        }
        $this->globalMutate(function (array $all) use ($token): ?array {
            $all[$token] = $this->now() + $this->ttl();

            return $all;
        });
    }

    private function globalRelease(string $token): void
    {
        $this->globalMutate(function (array $all) use ($token): ?array {
            if (! isset($all[$token])) {
                return null;
            }
            unset($all[$token]);

            return $all;
        });
    }

    /**
     * @param  callable(array<string, int>): ?array  $fn
     * @return bool|null 语义同 mutate()
     */
    private function globalMutate(callable $fn): ?bool
    {
        try {
            $lock = Cache::lock('ai_sse:lock:global', self::LOCK_SECONDS);
            $lock->block(self::WAIT_SECONDS);
            try {
                $next = $fn($this->globalLoad());
                if ($next === null) {
                    return false;
                }
                if ($next === []) {
                    Cache::forget('ai_sse:global');
                } else {
                    Cache::put('ai_sse:global', $next, $this->ttl() * 4);
                }

                return true;
            } finally {
                $lock->release();
            }
        } catch (LockTimeoutException) {
            Log::warning('ai.sse.global_lock_timeout');
        } catch (Throwable $e) {
            Log::warning('ai.sse.global_failed', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /** @return array<string, int> 只含未过期的 */
    private function globalLoad(): array
    {
        $raw = Cache::get('ai_sse:global');
        if (! is_array($raw)) {
            return [];
        }
        $now = $this->now();

        return array_filter(array_map('intval', $raw), static fn (int $expires): bool => $expires > $now);
    }

    /** 当前企业在线的流条数（测试 / 排查用） */
    public function count(int $companyId): int
    {
        return count($this->load($companyId));
    }

    /**
     * 在企业级锁里读改写名单。$fn 返回新名单，或 null 表示「不改，结果为否」。
     *
     * @param  callable(array<string, array{u:int, s:string, e:int}>): ?array  $fn
     * @return bool|null true = 已写入；false = $fn 返回了 null；null = 锁或缓存不可用
     */
    private function mutate(int $companyId, callable $fn): ?bool
    {
        try {
            $lock = Cache::lock('ai_sse:lock:'.$companyId, self::LOCK_SECONDS);
            $lock->block(self::WAIT_SECONDS);
            try {
                $next = $fn($this->load($companyId));
                if ($next === null) {
                    return false;
                }
                if ($next === []) {
                    Cache::forget($this->key($companyId));
                } else {
                    Cache::put($this->key($companyId), $next, $this->ttl() * 4);
                }

                return true;
            } finally {
                $lock->release();
            }
        } catch (LockTimeoutException) {
            Log::warning('ai.sse.slot_lock_timeout', ['company_id' => $companyId]);
        } catch (Throwable $e) {
            Log::warning('ai.sse.slot_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }

        return null;
    }

    /** @return array<string, array{u:int, s:string, e:int}> 只含未过期的 */
    private function load(int $companyId): array
    {
        $raw = Cache::get($this->key($companyId));
        if (! is_array($raw)) {
            return [];
        }
        $now = $this->now();
        $out = [];
        foreach ($raw as $token => $slot) {
            if (is_array($slot) && isset($slot['u'], $slot['s'], $slot['e']) && (int) $slot['e'] > $now) {
                $out[(string) $token] = ['u' => (int) $slot['u'], 's' => (string) $slot['s'], 'e' => (int) $slot['e']];
            }
        }

        return $out;
    }

    private function ttl(): int
    {
        return max(15, (int) config('deepseek.sse.slot_ttl', 45));
    }

    private function key(int $companyId): string
    {
        return 'ai_sse:slots:'.$companyId;
    }

    /** 用框架时钟而不是 time()：测试里可以拨动时间验证过期自愈 */
    private function now(): int
    {
        return now()->getTimestamp();
    }
}

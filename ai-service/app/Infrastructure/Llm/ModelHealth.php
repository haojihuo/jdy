<?php

namespace App\Infrastructure\Llm;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 主备状态：每个用途的主模型失败计数 / 熔断（Cache，跨 fpm 与 worker 共享），平台管理员的手动切换（表 ai_model_pins）。
 *
 *  - 主模型（chain[0]）一次调用最终失败（客户端内部重试完）→ 记一次；window 秒内满 failures 次 → 歇 rest 秒，
 *    期间新调用从备模型开始；
 *  - 歇够了下一次调用先试主模型（这就是恢复探测），成了清零、切回；
 *  - 手动切换：pinned = 某个端点 id → 从它开始（它失败了仍按顺序往后换，不会因为钉住了就整个不可用）；auto = 交还自动。
 */
class ModelHealth
{
    private const PREFIX = 'ai:llm:';

    /** @var array<string, array{value: ?string, at: float}> */
    private static array $pinMemo = [];

    public function __construct(private readonly ModelRegistry $registry) {}

    /** @return array{failures: int, window: int, rest: int} */
    private function breaker(): array
    {
        $b = (array) ($this->registry->cfg()['breaker'] ?? []);

        return [
            'failures' => max(1, (int) ($b['failures'] ?? 3)),
            'window' => max(10, (int) ($b['window'] ?? 300)),
            'rest' => max(10, (int) ($b['rest'] ?? 300)),
        ];
    }

    /**
     * 本次调用按什么顺序试：钉住的端点优先；主模型在歇着就排到最后（全部备用都不行时还能再试它一次）。
     *
     * @param  list<Endpoint>  $chain
     * @return list<Endpoint>
     */
    public function order(string $purpose, array $chain): array
    {
        if (count($chain) < 2) {
            return $chain;
        }
        $pinned = $this->pinned($purpose);
        if ($pinned !== null) {
            foreach ($chain as $i => $e) {
                if ($e->id === $pinned) {
                    unset($chain[$i]);

                    return [$e, ...array_values($chain)];
                }
            }
        }
        if ($this->resting($purpose, $chain[0])) {
            $primary = array_shift($chain);
            $chain[] = $primary;
        }

        return array_values($chain);
    }

    public function resting(string $purpose, Endpoint $e): bool
    {
        return (int) Cache::get($this->key($purpose, $e, 'rest_until'), 0) > time();
    }

    public function restUntil(string $purpose, Endpoint $e): ?int
    {
        $t = (int) Cache::get($this->key($purpose, $e, 'rest_until'), 0);

        return $t > time() ? $t : null;
    }

    public function succeeded(string $purpose, Endpoint $e): void
    {
        try {
            Cache::put($this->key($purpose, $e, 'last_ok'), time(), 86400 * 7);
            if (Cache::has($this->key($purpose, $e, 'fails')) || Cache::has($this->key($purpose, $e, 'rest_until'))) {
                Cache::forget($this->key($purpose, $e, 'fails'));
                if (Cache::pull($this->key($purpose, $e, 'rest_until')) !== null) {
                    Log::info('ai.llm.recovered', ['purpose' => $purpose, 'endpoint' => $e->id]);
                }
            }
        } catch (Throwable) {
            // 状态记不上不影响调用
        }
    }

    /**
     * @param  string|null  $reason  失败原因码（FailoverPolicy::classify 的 code）；熔断日志与状态页里写清是哪一类失败
     */
    public function failed(string $purpose, Endpoint $e, string $error, bool $isPrimary, ?string $reason = null): void
    {
        try {
            $reasonText = $reason !== null ? (FailoverPolicy::REASONS[$reason] ?? $reason) : null;
            Cache::put($this->key($purpose, $e, 'last_fail'), ['at' => time(), 'error' => self::scrub($error), 'reason' => $reason, 'reason_text' => $reasonText], 86400 * 7);
            if (! $isPrimary) {
                return;
            }
            $b = $this->breaker();
            $now = time();
            $times = array_values(array_filter((array) Cache::get($this->key($purpose, $e, 'fails'), []), static fn ($t): bool => is_int($t) && $t > $now - $b['window']));
            $times[] = $now;
            if (count($times) >= $b['failures']) {
                Cache::put($this->key($purpose, $e, 'rest_until'), $now + $b['rest'], $b['rest']);
                Cache::forget($this->key($purpose, $e, 'fails'));
                // 写清是哪一类失败把主模型歇掉的（XA · RA P1-2）：参数类 400 / 限流 / 超时……排查时不用翻上下文
                Log::warning('ai.llm.primary_resting', [
                    'purpose' => $purpose,
                    'endpoint' => $e->id,
                    'rest_seconds' => $b['rest'],
                    'failures' => count($times),
                    'reason' => $reason ?? 'unknown',
                    'reason_text' => $reasonText ?? '未分类',
                    'last_error' => self::scrub($error),
                ]);
            } else {
                Cache::put($this->key($purpose, $e, 'fails'), $times, $b['window']);
            }
        } catch (Throwable) {
        }
    }

    /** 记下这次调用实际用的端点（状态页与排查用；计费按 ChatResult 里的实际型号走） */
    public function used(string $purpose, Endpoint $e, ?string $model = null): void
    {
        try {
            Cache::put(self::PREFIX.$purpose.':last_route', ['endpoint' => $e->id, 'model' => $model ?: $e->model, 'at' => time()], 86400 * 7);
        } catch (Throwable) {
        }
    }

    /** @return array{endpoint: string, model: string, at: int}|null */
    public function lastRoute(string $purpose): ?array
    {
        $v = Cache::get(self::PREFIX.$purpose.':last_route');

        return is_array($v) ? $v : null;
    }

    /** @return array{at: int, error: string, reason?: ?string, reason_text?: ?string}|null */
    public function lastFailure(string $purpose, Endpoint $e): ?array
    {
        $v = Cache::get($this->key($purpose, $e, 'last_fail'));

        return is_array($v) ? $v : null;
    }

    public function lastSuccessAt(string $purpose, Endpoint $e): ?int
    {
        $v = Cache::get($this->key($purpose, $e, 'last_ok'));

        return is_int($v) ? $v : null;
    }

    public function recentFailures(string $purpose, Endpoint $e): int
    {
        return count((array) Cache::get($this->key($purpose, $e, 'fails'), []));
    }

    /** 手动清掉熔断（管理员点「切回主模型」时用） */
    public function reset(string $purpose, Endpoint $e): void
    {
        Cache::forget($this->key($purpose, $e, 'fails'));
        Cache::forget($this->key($purpose, $e, 'rest_until'));
    }

    // ---------- 手动切换 ----------

    public function pinned(string $purpose): ?string
    {
        $ttl = (int) ($this->registry->cfg()['pin_cache_seconds'] ?? 15);
        $memo = self::$pinMemo[$purpose] ?? null;
        if ($memo !== null && microtime(true) - $memo['at'] < $ttl) {
            return $memo['value'];
        }
        $value = null;
        try {
            if (Schema::hasTable('ai_model_pins')) {
                $row = DB::table('ai_model_pins')->where('purpose', $purpose)->first();
                $value = $row !== null && is_string($row->endpoint) && $row->endpoint !== '' ? $row->endpoint : null;
            }
        } catch (Throwable) {
            $value = null;
        }
        self::$pinMemo[$purpose] = ['value' => $value, 'at' => microtime(true)];

        return $value;
    }

    public function pin(string $purpose, ?string $endpointId, ?int $userId): void
    {
        DB::table('ai_model_pins')->updateOrInsert(
            ['purpose' => $purpose],
            ['endpoint' => $endpointId, 'updated_by' => $userId, 'updated_at' => now()],
        );
        unset(self::$pinMemo[$purpose]);
        Log::warning('ai.llm.pinned', ['purpose' => $purpose, 'endpoint' => $endpointId ?? 'auto', 'by' => $userId]);
    }

    public static function forgetMemo(): void
    {
        self::$pinMemo = [];
    }

    private function key(string $purpose, Endpoint $e, string $what): string
    {
        return self::PREFIX.$purpose.':'.$e->id.':'.$what;
    }

    /** 报错文案进缓存和状态页前抹掉可能带出来的密钥片段 */
    public static function scrub(string $message): string
    {
        $message = preg_replace(['/\b(sk-|Bearer\s+)[A-Za-z0-9._\-]{6,}/i', '/\b[A-Fa-f0-9]{32}\.[A-Za-z0-9]{8,}\b/'], ['$1***', '***'], $message) ?? $message;

        return mb_substr($message, 0, 300);
    }
}

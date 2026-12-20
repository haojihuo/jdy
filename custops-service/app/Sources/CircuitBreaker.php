<?php

namespace App\Sources;

use App\Support\Times;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 按数据源熔断（状态存 cs_source_health，fpm 各进程、夜间任务共用一份）：
 *   连续失败 fail_threshold 次 → open，opened_until 之前直接跳过（区块 status = circuit_open）；
 *   到期后 half_open：放请求过去，成功即清零关闭，失败再开一轮。
 * 熔断表本身出错（库不通）时一律放行，不因为熔断器把页签全挡掉。
 */
final class CircuitBreaker
{
    public const CLOSED = 'closed';
    public const OPEN = 'open';
    public const HALF_OPEN = 'half_open';

    /** @var array<string, array<string, mixed>|null> 本进程内缓存（一次请求 / 一批里多次查同一源） */
    private array $cache = [];

    public function state(string $service): string
    {
        $row = $this->row($service);
        if ($row === null || $row['opened_until'] === null) {
            return self::CLOSED;
        }
        $until = Times::parse((string) $row['opened_until']);

        return $until !== null && $until->isFuture() ? self::OPEN : self::HALF_OPEN;
    }

    public function allows(string $service): bool
    {
        return $this->state($service) !== self::OPEN;
    }

    public function success(string $service): void
    {
        $now = Times::db(Times::now());
        $this->write($service, ['fail_count' => 0, 'opened_until' => null, 'last_ok_at' => $now]);
    }

    public function failure(string $service, string $reason): void
    {
        $row = $this->row($service);
        $fails = (int) ($row['fail_count'] ?? 0) + 1;
        $now = Times::now();
        $vals = ['fail_count' => $fails, 'last_error_at' => Times::db($now), 'last_error' => mb_substr($reason, 0, 64)];
        $threshold = (int) config('custops.circuit.fail_threshold', 5);
        $halfOpen = $row !== null && $row['opened_until'] !== null;   // 试探失败：直接再开一轮
        if ($fails >= $threshold || $halfOpen) {
            $vals['opened_until'] = Times::db($now->addSeconds((int) config('custops.circuit.open_seconds', 60)));
        }
        $this->write($service, $vals);
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        try {
            return DB::table('cs_source_health')->get()->map(fn ($r) => (array) $r)->all();
        } catch (Throwable) {
            return [];
        }
    }

    public function forget(): void
    {
        $this->cache = [];
    }

    /** @return array<string, mixed>|null */
    private function row(string $service): ?array
    {
        if (! array_key_exists($service, $this->cache)) {
            try {
                $r = DB::table('cs_source_health')->where('service', $service)->first();
                $this->cache[$service] = $r ? (array) $r : null;
            } catch (Throwable) {
                $this->cache[$service] = null;
            }
        }

        return $this->cache[$service];
    }

    /** @param array<string, mixed> $vals */
    private function write(string $service, array $vals): void
    {
        try {
            $now = Times::db(Times::now());
            $exists = DB::table('cs_source_health')->where('service', $service)->exists();
            if ($exists) {
                DB::table('cs_source_health')->where('service', $service)->update($vals + ['updated_at' => $now]);
            } else {
                DB::table('cs_source_health')->insert($vals + ['service' => $service, 'created_at' => $now, 'updated_at' => $now]);
            }
            $r = DB::table('cs_source_health')->where('service', $service)->first();
            $this->cache[$service] = $r ? (array) $r : null;
        } catch (Throwable) {
            unset($this->cache[$service]);
        }
    }
}

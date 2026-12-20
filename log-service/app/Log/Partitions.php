<?php

namespace App\Log;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 按月分区（A3 §2.3：login_logs / audit_logs / event_index）。只在 MySQL 上做；sqlite（测试）什么都不做。
 *
 * 形状：p_old（当月之前的一切）+ pYYYYMM（当月起若干个月）+ pmax（兜底）。
 *   - 首次（表还没分区）：ALTER TABLE … PARTITION BY RANGE (TO_DAYS(at))；
 *   - 之后：把 pmax 拆成「缺的月份 + 新 pmax」（REORGANIZE PARTITION，只动空的 pmax，代价很小）。
 * 只加不删：归档后 DROP PARTITION 是 LG8（第三波），要另一个有 DROP 权限的账号做；运行账号没有 DROP / DELETE / UPDATE。
 */
final class Partitions
{
    public const TABLES = ['login_logs', 'audit_logs', 'event_index'];

    public static function supported(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }

    /** @return array<string, mixed>|null  /health 用：每张表是否分区、最远覆盖到哪个月 */
    public static function status(): ?array
    {
        if (! self::supported()) {
            return null;
        }
        $out = [];
        foreach (self::TABLES as $t) {
            $names = self::existing($t);
            $months = array_values(array_filter($names, static fn (string $n): bool => (bool) preg_match('/^p\d{6}$/', $n)));
            sort($months);
            $out[$t] = ['partitioned' => $names !== [], 'last_month' => $months === [] ? null : substr((string) end($months), 1)];
        }

        return $out;
    }

    /**
     * 保证每张表都分好区、覆盖到「当月 + $ahead 个月」。幂等。
     *
     * @return array<string, string> 每张表做了什么
     */
    public static function ensure(int $ahead = 3, ?CarbonImmutable $now = null): array
    {
        if (! self::supported()) {
            return array_fill_keys(self::TABLES, 'skipped (not mysql)');
        }
        $now ??= CarbonImmutable::now('UTC');
        $first = $now->startOfMonth();
        $wanted = [];
        for ($i = 0; $i <= max(1, $ahead); $i++) {
            $wanted[] = $first->addMonths($i);
        }
        $out = [];
        foreach (self::TABLES as $t) {
            $names = self::existing($t);
            if ($names === []) {
                $parts = ['PARTITION p_old VALUES LESS THAN ('.self::days($first).')'];
                foreach ($wanted as $m) {
                    $parts[] = 'PARTITION '.self::name($m).' VALUES LESS THAN ('.self::days($m->addMonth()).')';
                }
                $parts[] = 'PARTITION pmax VALUES LESS THAN MAXVALUE';
                DB::statement("ALTER TABLE `{$t}` PARTITION BY RANGE (TO_DAYS(`at`)) (".implode(', ', $parts).')');
                $out[$t] = 'partitioned ('.count($parts).' partitions)';

                continue;
            }
            $missing = [];
            $lastMonth = null;
            foreach ($names as $n) {
                if (preg_match('/^p(\d{6})$/', $n, $mm) && ($lastMonth === null || $mm[1] > $lastMonth)) {
                    $lastMonth = $mm[1];
                }
            }
            foreach ($wanted as $m) {
                if ($lastMonth === null || $m->format('Ym') > $lastMonth) {
                    $missing[] = $m;
                }
            }
            if ($missing === [] || ! in_array('pmax', $names, true)) {
                $out[$t] = $missing === [] ? 'ok' : 'no pmax partition, not touched';

                continue;
            }
            $parts = [];
            foreach ($missing as $m) {
                $parts[] = 'PARTITION '.self::name($m).' VALUES LESS THAN ('.self::days($m->addMonth()).')';
            }
            $parts[] = 'PARTITION pmax VALUES LESS THAN MAXVALUE';
            DB::statement("ALTER TABLE `{$t}` REORGANIZE PARTITION pmax INTO (".implode(', ', $parts).')');
            $out[$t] = 'added '.implode(',', array_map(static fn ($m) => self::name($m), $missing));
        }

        return $out;
    }

    /** @return list<string> */
    private static function existing(string $table): array
    {
        $rows = DB::select(
            'SELECT PARTITION_NAME AS n FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND PARTITION_NAME IS NOT NULL ORDER BY PARTITION_ORDINAL_POSITION',
            [$table]
        );

        return array_map(static fn ($r): string => (string) $r->n, $rows);
    }

    private static function name(CarbonImmutable $m): string
    {
        return 'p'.$m->format('Ym');
    }

    /** 分区边界用 TO_DAYS('YYYY-MM-01')：只拼日期字面量（来自 Carbon，格式固定），不拼任何外部输入 */
    private static function days(CarbonImmutable $m): string
    {
        return "TO_DAYS('".$m->format('Y-m-01')."')";
    }
}

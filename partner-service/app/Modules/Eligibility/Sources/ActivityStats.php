<?php

namespace App\Modules\Eligibility\Sources;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 活跃度（A 的活跃打点表 pt_activity_days：每人每企业每天一行，北京日期）。
 * 列名按 A 的实际表探测（company_id、user_id + 日期列 day/date/active_date），表不存在时返回 null（「暂不可用」）。
 */
class ActivityStats
{
    private ?string $dateCol = null;

    protected function table(): ?string
    {
        if (! Schema::hasTable('pt_activity_days')) {
            return null;
        }
        if ($this->dateCol === null) {
            foreach (['day', 'date', 'active_date', 'activity_date', 'ymd'] as $c) {
                if (Schema::hasColumn('pt_activity_days', $c)) {
                    $this->dateCol = $c;
                    break;
                }
            }
        }

        return $this->dateCol === null ? null : 'pt_activity_days';
    }

    /**
     * 企业活跃日（升序，Y-m-d）。$userIds 非空时只算这些人。
     *
     * @param  list<int>|null  $userIds
     * @return list<string>|null
     */
    public function days(int $companyId, ?int $windowDays = null, ?array $userIds = null): ?array
    {
        $t = $this->table();
        if ($t === null) {
            return null;
        }
        $q = DB::table($t)->where('company_id', $companyId);
        if ($windowDays !== null && $windowDays > 0) {
            $q->where($this->dateCol, '>=', now()->subDays($windowDays - 1)->toDateString());
        }
        if ($userIds !== null) {
            $q->whereIn('user_id', $userIds === [] ? [0] : $userIds);
        }

        return $q->distinct()->orderBy($this->dateCol)->pluck($this->dateCol)
            ->map(static fn ($d) => substr((string) $d, 0, 10))->unique()->values()->all();
    }

    public function activeMembers(int $companyId, int $windowDays): ?int
    {
        $t = $this->table();
        if ($t === null) {
            return null;
        }

        return (int) DB::table($t)->where('company_id', $companyId)
            ->where($this->dateCol, '>=', now()->subDays(max(1, $windowDays) - 1)->toDateString())
            ->distinct()->count('user_id');
    }

    /** 近 N 天有活跃的企业（每日预计算扫描范围） @return list<int> */
    public function activeCompanies(int $windowDays): array
    {
        $t = $this->table();
        if ($t === null) {
            return [];
        }

        return DB::table($t)->where($this->dateCol, '>=', now()->subDays($windowDays)->toDateString())
            ->distinct()->pluck('company_id')->map(static fn ($v) => (int) $v)->all();
    }

    /**
     * 连续活跃天数。
     *
     * @param  list<string>  $days  升序 Y-m-d
     * @param  string  $mode  current（截至今天/昨天的当前连续段）| max（历史最长）
     * @param  int  $allowGap  允许断档的天数
     * @param  bool  $skipWeekend  周末不算断档
     */
    public static function streak(array $days, string $mode, int $allowGap = 0, bool $skipWeekend = false, ?string $today = null): int
    {
        if ($days === []) {
            return 0;
        }
        $today ??= now()->toDateString();
        $gapBetween = static function (string $a, string $b) use ($skipWeekend): int {
            // a < b，返回中间缺了几天（周末可不计）
            $missing = 0;
            $d = new \DateTimeImmutable($a);
            $end = new \DateTimeImmutable($b);
            for ($d = $d->modify('+1 day'); $d < $end; $d = $d->modify('+1 day')) {
                if ($skipWeekend && (int) $d->format('N') >= 6) {
                    continue;
                }
                $missing++;
            }

            return $missing;
        };
        $best = 1;
        $cur = 1;
        for ($i = 1; $i < count($days); $i++) {
            if ($gapBetween($days[$i - 1], $days[$i]) <= $allowGap) {
                $cur++;
            } else {
                $cur = 1;
            }
            $best = max($best, $cur);
        }
        if ($mode === 'max') {
            return $best;
        }
        // current：最后一个活跃日到今天的断档也要在允许范围内（今天还没登录不算断）
        $last = end($days);
        if ($last < $today && $gapBetween($last, $today) > $allowGap) {
            return 0;
        }

        return $cur;
    }
}

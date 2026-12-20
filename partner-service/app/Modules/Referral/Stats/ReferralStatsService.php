<?php

namespace App\Modules\Referral\Stats;

use App\Modules\Referral\Contracts\ReferralStats;
use App\Modules\Referral\Support\Ref;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 推广漏斗。点击：保留期内（90 天）数明细，更早的读按天汇总（汇总在清理明细之前做，两段不重叠）。
 * 其余各段都按各自发生的时间落在 [from, to] 里统计。
 */
class ReferralStatsService implements ReferralStats
{
    public function funnel(int $subjectId, string $from, string $to, ?string $s = null): array
    {
        [$start, $end] = self::range($from, $to);
        $s = $s === null || $s === '' ? null : (Ref::normS($s) ?? '~invalid~');
        $cutoff = now()->startOfDay()->subDays((int) config('referral.click_retention_days', 90) - 1);

        $detailFrom = $start->greaterThan($cutoff) ? $start : $cutoff;
        $clicks = 0;
        if ($end->greaterThanOrEqualTo($detailFrom)) {
            $clicks += DB::table('pr_clicks')->where('subject_id', $subjectId)->whereBetween('created_at', [$detailFrom, $end])
                ->when($s !== null, fn ($q) => $q->where('s', $s))->count();
        }
        if ($start->lessThan($cutoff)) {
            $dailyEnd = $end->lessThan($cutoff) ? $end : $cutoff->copy()->subDay();
            $clicks += (int) DB::table('pr_click_daily')->where('subject_id', $subjectId)->whereBetween('day', [$start->toDateString(), $dailyEnd->toDateString()])
                ->when($s !== null, fn ($q) => $q->where('s', $s))->sum('clicks');
        }
        $t = fn () => DB::table('pr_tickets')->where('subject_id', $subjectId)->when($s !== null, fn ($q) => $q->where('s', $s));
        $b = fn () => DB::table('pr_bindings')->where('subject_id', $subjectId)->when($s !== null, fn ($q) => $q->where('s', $s));

        return [
            'clicks' => $clicks,
            'tickets' => $t()->whereBetween('issued_at', [$start, $end])->count(),
            'registered' => $t()->whereNotNull('user_id')->whereBetween('attached_at', [$start, $end])->count(),
            'companies' => $t()->whereNotNull('company_id')->whereBetween('consumed_at', [$start, $end])->count(),
            'bound' => $b()->whereBetween('bound_at', [$start, $end])->count(),
            'effective' => $b()->whereBetween('bound_at', [$start, $end])->whereNotNull('effective_at')->whereIn('status', ['ACTIVE', 'ORPHAN'])->count(),
        ];
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public static function range(string $from, string $to): array
    {
        $tz = 'Asia/Shanghai';
        $f = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? Carbon::parse($from, $tz)->startOfDay() : now()->subDays(29)->startOfDay();
        $t = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? Carbon::parse($to, $tz)->endOfDay() : now()->endOfDay();
        if ($t->lessThan($f)) {
            [$f, $t] = [$t->copy()->startOfDay(), $f->copy()->endOfDay()];
        }

        return [$f, $t];
    }
}

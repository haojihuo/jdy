<?php

namespace App\Modules\Score\Services;

use Illuminate\Support\Facades\DB;

/** 平台伙伴报表 kind=score（A：PartnerAdminController::report）：档位分布 + 区间内评价 / 投诉 / 违约账单 / 申诉 */
final class ScoreReports
{
    public static function score(array $range): array
    {
        $in = fn (string $t, string $col = 'created_at') => DB::table($t)->whereBetween($col, [$range['from'], $range['to']]);
        $rows = [];
        $total = 0;
        foreach (DB::table('ps_score_current')->select('band', DB::raw('count(*) as n'), DB::raw('avg(total) as avg'), DB::raw('sum(case when protected then 1 else 0 end) as p'))
            ->groupBy('band')->orderBy('band')->get() as $r) {
            $total += (int) $r->n;
            $rows[] = ['band' => $r->band, 'members' => (int) $r->n, 'avg_score' => round((float) $r->avg, 1), 'in_protection' => (int) $r->p];
        }
        $complaints = $in('ps_complaints')->count();
        $upheld = $in('ps_complaints', 'ruled_at')->whereIn('ruling', ['UPHELD', 'PARTIAL'])->count();

        return [
            'kpis' => [
                ['key' => 'scored', 'name' => '有评分的伙伴身份', 'value' => $total],
                ['key' => 'reviews', 'name' => '新增评价', 'value' => $in('ps_reviews')->count()],
                ['key' => 'complaints', 'name' => '新增投诉', 'value' => $complaints],
                ['key' => 'upheld', 'name' => '投诉成立（含部分）', 'value' => $upheld],
                ['key' => 'bills', 'name' => '违约账单', 'value' => $in('ps_penalty_bills')->count()],
                ['key' => 'bill_yuan', 'name' => '违约金（元，已执行）', 'value' => round((int) $in('ps_penalty_bills')->where('status', 'EXECUTED')->sum('amount_cents') / 100, 2)],
                ['key' => 'appeals', 'name' => '申诉', 'value' => $in('ps_appeals')->count()],
                ['key' => 'appeal_upheld', 'name' => '申诉成立', 'value' => $in('ps_appeals', 'decided_at')->where('status', 'UPHELD')->count()],
            ],
            'columns' => [['key' => 'band', 'name' => '档位'], ['key' => 'members', 'name' => '身份数'], ['key' => 'avg_score', 'name' => '平均分'], ['key' => 'in_protection', 'name' => '保护期中']],
            'rows' => $rows,
        ];
    }
}

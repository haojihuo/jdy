<?php

namespace App\Modules\Coop\Services;

use Illuminate\Support\Facades\DB;

/**
 * 平台伙伴报表里 D 的两类（A 的 PartnerAdminController::report() 挂接，GET /admin/reports/{coop|directory}）。
 * 输出 {kpis, columns, rows}；range = ['from' => 'Y-m-d 00:00:00', 'to' => 'Y-m-d 23:59:59']。
 */
final class CoopReports
{
    /** 合作撮合：申请量、答复率、按时答复率、成立率，按来源分行 */
    public static function coop(array $range): array
    {
        $base = fn () => DB::table('pd_cooperations')->whereBetween('created_at', [$range['from'], $range['to']]);
        $total = $base()->count();
        $responded = $base()->whereNotNull('responded_at')->count();
        $overdue = $base()->whereNotNull('overdue_at')->count();
        $accepted = $base()->whereNotNull('accepted_at')->count();
        $rate = fn (int $a, int $b) => $b > 0 ? round($a / $b * 100, 1) : 0;
        $rows = [];
        foreach ($base()->select('origin', DB::raw('count(*) as n'), DB::raw('sum(case when accepted_at is not null then 1 else 0 end) as ok'))->groupBy('origin')->get() as $r) {
            $rows[] = ['origin' => $r->origin, 'requests' => (int) $r->n, 'accepted' => (int) $r->ok, 'accept_rate' => $rate((int) $r->ok, (int) $r->n)];
        }

        return [
            'kpis' => [
                ['key' => 'requests', 'name' => '合作申请', 'value' => $total],
                ['key' => 'response_rate', 'name' => '答复率 %', 'value' => $rate($responded, $total)],
                ['key' => 'on_time_rate', 'name' => '按时答复率 %', 'value' => $rate($total - $overdue, $total)],
                ['key' => 'accepted', 'name' => '合作成立', 'value' => $accepted],
                ['key' => 'outreaches', 'name' => '主动邀约', 'value' => DB::table('pd_outreaches')->whereBetween('created_at', [$range['from'], $range['to']])->count()],
                ['key' => 'reports', 'name' => '举报', 'value' => DB::table('pd_reports')->whereBetween('created_at', [$range['from'], $range['to']])->count()],
            ],
            'columns' => [['key' => 'origin', 'name' => '来源'], ['key' => 'requests', 'name' => '申请'], ['key' => 'accepted', 'name' => '成立'], ['key' => 'accept_rate', 'name' => '成立率 %']],
            'rows' => $rows,
        ];
    }

    /** 名录：在名录数、未上原因分布、推广数、待审主页 */
    public static function directory(array $range): array
    {
        $reasons = [];
        foreach (DB::table('pd_listings')->where('listed', false)->pluck('reasons_json') as $j) {
            foreach ((array) json_decode((string) $j, true) as $r) {
                $k = (string) ($r['key'] ?? '?');
                $reasons[$k] = ($reasons[$k] ?? 0) + 1;
            }
        }
        $names = ['L1' => '套餐不含名录权益', 'L2' => '身份状态异常', 'L3' => '主页未通过或不完整', 'L4' => '评分不达标', 'L5' => '资质过期或下架处罚'];

        return [
            'kpis' => [
                ['key' => 'listed', 'name' => '在名录', 'value' => DB::table('pd_listings')->where('listed', true)->count()],
                ['key' => 'unlisted', 'name' => '未上名录', 'value' => DB::table('pd_listings')->where('listed', false)->count()],
                ['key' => 'promotions', 'name' => '生效推广', 'value' => DB::table('pd_promotions')->where('starts_at', '<=', now())->where('ends_at', '>', now())->count()],
                ['key' => 'pending_reviews', 'name' => '待审主页', 'value' => DB::table('pd_profile_versions')->where('status', 'pending')->count()],
                ['key' => 'approved', 'name' => '期间审核通过', 'value' => DB::table('pd_profile_versions')->where('status', 'approved')->whereBetween('reviewed_at', [$range['from'], $range['to']])->count()],
            ],
            'columns' => [['key' => 'reason', 'name' => '未上名录原因'], ['key' => 'count', 'name' => '伙伴数']],
            'rows' => array_map(fn ($k) => ['reason' => $names[$k] ?? $k, 'count' => $reasons[$k]], array_keys($reasons)),
        ];
    }
}

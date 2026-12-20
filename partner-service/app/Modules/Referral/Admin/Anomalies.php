<?php

namespace App\Modules\Referral\Admin;

use App\Modules\Referral\Codes\SubjectGate;
use Illuminate\Support\Facades\DB;

/**
 * 异常看板（只标记，不自动解绑）：
 *   same_ip         同一服务商、同一天、同一来源 IP（哈希）注册 / 绑定 ≥ N
 *   same_device     同一服务商、同一天、同一设备指纹（UA 哈希）≥ N
 *   mobile_prefix   同一服务商名下创建人手机号段（前 7 位）集中 ≥ N
 *   inactive_ratio  绑定满 30 天的客户里没成为「有效客户」的比例 ≥ 阈值（样本 ≥ M）
 * 哈希只露前 8 位，用来在页面上区分是不是同一个，不能反推原文。
 */
class Anomalies
{
    /** @return list<array<string, mixed>> */
    public function list(int $days = 7): array
    {
        $days = max(1, min(90, $days));
        $since = now()->subDays($days);
        $cfg = (array) config('referral.anomaly', []);
        $out = [];

        // 注册（票据挂上用户）：同 IP / 同设备集中。注册时没带来源的，用扫码时的
        foreach ([['same_ip', 'COALESCE(reg_ip_hash, ip_hash)', (int) ($cfg['same_ip_per_day'] ?? 3), '同一 IP 一天内集中注册'],
            ['same_device', 'COALESCE(reg_ua_hash, ua_hash)', (int) ($cfg['same_device_per_day'] ?? 3), '同一设备指纹一天内集中注册']] as [$kind, $expr, $min, $label]) {
            $rows = DB::table('pr_tickets')->whereNotNull('user_id')->where('attached_at', '>=', $since)
                ->selectRaw("subject_id, $expr AS h, DATE(attached_at) AS d, COUNT(*) AS n")
                ->groupBy('subject_id', DB::raw($expr), DB::raw('DATE(attached_at)'))->havingRaw('COUNT(*) >= ?', [$min])->orderByDesc('n')->limit(200)->get();
            foreach ($rows as $r) {
                if ($r->h === null) {
                    continue;
                }
                $companies = DB::table('pr_tickets')->where('subject_id', $r->subject_id)->whereRaw("$expr = ?", [$r->h])
                    ->whereRaw('DATE(attached_at) = ?', [$r->d])->whereNotNull('company_id')->limit(20)->pluck('company_id')->map(fn ($v) => (int) $v)->all();
                $out[] = ['kind' => $kind, 'label' => $label, 'subject_id' => (int) $r->subject_id, 'subject_name' => SubjectGate::displayName((int) $r->subject_id),
                    'day' => (string) $r->d, 'count' => (int) $r->n, 'key' => substr((string) $r->h, 0, 8), 'company_ids' => $companies];
            }
        }

        // 手机号段集中（绑定）
        $min = (int) ($cfg['same_mobile_prefix'] ?? 5);
        $rows = DB::table('pr_bindings')->whereNotNull('mobile_prefix')->where('bound_at', '>=', $since)
            ->selectRaw('subject_id, mobile_prefix, COUNT(*) AS n')->groupBy('subject_id', 'mobile_prefix')->havingRaw('COUNT(*) >= ?', [$min])->orderByDesc('n')->limit(200)->get();
        foreach ($rows as $r) {
            $out[] = ['kind' => 'mobile_prefix', 'label' => '创建人手机号段集中', 'subject_id' => (int) $r->subject_id, 'subject_name' => SubjectGate::displayName((int) $r->subject_id),
                'day' => null, 'count' => (int) $r->n, 'key' => substr((string) $r->mobile_prefix, 0, 3).'****', 'company_ids' => DB::table('pr_bindings')
                    ->where('subject_id', $r->subject_id)->where('mobile_prefix', $r->mobile_prefix)->where('bound_at', '>=', $since)->limit(20)->pluck('company_id')->map(fn ($v) => (int) $v)->all()];
        }

        // 注册后不活跃比例（绑定满 30 天、近 180 天内绑定的）
        $ratio = (float) ($cfg['inactive_ratio'] ?? 0.8);
        $samples = (int) ($cfg['inactive_min_samples'] ?? 5);
        $window = (int) config('referral.effective_window_days', 30);
        $rows = DB::table('pr_bindings')->where('bound_at', '<=', now()->subDays($window))->where('bound_at', '>=', now()->subDays(180))
            ->selectRaw('subject_id, COUNT(*) AS n, SUM(CASE WHEN effective_at IS NULL THEN 1 ELSE 0 END) AS idle')
            ->groupBy('subject_id')->havingRaw('COUNT(*) >= ?', [$samples])->get();
        foreach ($rows as $r) {
            $rate = (int) $r->n > 0 ? round((int) $r->idle / (int) $r->n, 4) : 0.0;
            if ($rate >= $ratio) {
                $out[] = ['kind' => 'inactive_ratio', 'label' => '注册后不活跃比例高', 'subject_id' => (int) $r->subject_id, 'subject_name' => SubjectGate::displayName((int) $r->subject_id),
                    'day' => null, 'count' => (int) $r->n, 'idle' => (int) $r->idle, 'ratio' => $rate, 'key' => null, 'company_ids' => []];
            }
        }

        return $out;
    }
}

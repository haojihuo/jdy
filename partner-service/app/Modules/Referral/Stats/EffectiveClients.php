<?php

namespace App\Modules\Referral\Stats;

use App\Modules\Flow\Ports\BillingClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 「推广有效客户」（D5：只计数，不发钱）：
 *   绑定后 30 天内企业活跃天数（pt_activity_days，任意成员）≥ REFERRAL_EFFECTIVE_ACTIVE_DAYS；
 *   或者企业付过费（billing 企业消费汇总 total_paid_cents > 0，REFERRAL_EFFECTIVE_PAID=true 时才查）。
 *   billing 查不到时只按活跃算（不报错）。达标后在 pr_bindings.effective_at 记一次，之后不回退。
 * 每天跑一次（partner:referral-maintain），只看窗口期内（绑定后 ≤ 31 天）还没达标的 ACTIVE 归属。
 */
class EffectiveClients
{
    /** 资格指标「推广有效客户数」：ACTIVE / ORPHAN 都算（孤儿是服务商退出后的历史，资格只在服务商有效时才会被评估） */
    public static function count(int $subjectId, ?int $windowDays = null): int
    {
        return DB::table('pr_bindings')->where('subject_id', $subjectId)->whereNotNull('effective_at')->where('status', 'ACTIVE')
            ->when($windowDays !== null && $windowDays > 0, fn ($q) => $q->where('bound_at', '>=', now()->subDays((int) $windowDays)))->count();
    }

    /** @return array{checked:int, effective:int, by_paid:int} */
    public function evaluate(int $limit = 2000): array
    {
        $window = (int) config('referral.effective_window_days', 30);
        $need = (int) config('referral.effective_active_days', 3);
        $out = ['checked' => 0, 'effective' => 0, 'by_paid' => 0];
        $rows = DB::table('pr_bindings')->where('status', 'ACTIVE')->whereNull('effective_at')->where('bound_at', '>=', now()->subDays($window + 1))
            ->orderBy('id')->limit($limit)->get(['id', 'company_id', 'bound_at']);
        foreach ($rows as $b) {
            $out['checked']++;
            $from = Carbon::parse((string) $b->bound_at);
            $days = DB::table('pt_activity_days')->where('company_id', $b->company_id)
                ->whereBetween('day', [$from->toDateString(), $from->copy()->addDays($window)->toDateString()])->distinct()->count('day');
            $basis = $days >= $need ? 'active' : ($this->paid((int) $b->company_id) ? 'paid' : null);
            if ($basis === null) {
                continue;
            }
            DB::table('pr_bindings')->where('id', $b->id)->whereNull('effective_at')->update(['effective_at' => now(), 'effective_basis' => $basis, 'updated_at' => now()]);
            $out['effective']++;
            if ($basis === 'paid') {
                $out['by_paid']++;
            }
        }

        return $out;
    }

    private function paid(int $companyId): bool
    {
        if (! (bool) config('referral.effective_paid', true) || ! class_exists(BillingClient::class)) {
            return false;
        }
        try {
            $s = app(BillingClient::class)->summary($companyId);

            return (int) ($s['total_paid_cents'] ?? 0) > 0;
        } catch (Throwable $e) {
            Log::info('referral.paid_check_unavailable', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return false;
        }
    }
}

<?php

namespace App\Modules\License\Listeners;

use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Core\Services\Notifier;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴状态联动（MB P5 投 partner-events → MarketEvents `partner.membership.*`）：
 *   paused / exited / cleared → 伙伴商品 LOCKED（不可买、不可续费新单）；
 *   exited / cleared 另按 K7 给托管授权排期「转永久副本」：min(授权到期, 售后义务期末) − 30 天（已过就是现在）
 *   restored → 解锁（回到 OFF_SHELF，主人重新上架），撤销还没执行的转副本排期
 */
final class PartnerLifecycle
{
    public function __construct(private readonly ProductStateMachine $sm, private readonly Notifier $notifier) {}

    public function handle(string $type, array $p): void
    {
        $sid = (int) ($p['subject_id'] ?? $p['partner_id'] ?? 0);
        if ($sid <= 0) {
            return;
        }
        $action = substr($type, strrpos($type, '.') + 1);
        $products = DB::table('mkt_products')->where('owner_partner_id', $sid)->get(['id', 'status']);
        if (in_array($action, ['paused', 'exited', 'cleared'], true)) {
            foreach ($products as $pr) {
                if (! in_array($pr->status, ['LOCKED', 'ARCHIVED'], true)) {
                    $this->sm->transition((int) $pr->id, 'LOCKED', '伙伴'.$action);
                }
            }
            if ($action !== 'paused') {
                $this->scheduleConvert($products->pluck('id')->all(), $p['obligation_end_at'] ?? null);
            }
        } elseif ($action === 'restored') {
            foreach ($products as $pr) {
                if ($pr->status === 'LOCKED') {
                    $this->sm->unlock((int) $pr->id, '伙伴恢复');
                }
            }
            DB::table('lic_licenses')->whereIn('product_id', $products->pluck('id')->all())->whereNull('converted_at')->update(['copy_convert_at' => null, 'updated_at' => now()]);
        }
    }

    private function scheduleConvert(array $productIds, ?string $obligationEnd): void
    {
        $days = (int) config('market.license.copy_convert_before_days', 30);
        $now = Clock::now();
        foreach (DB::table('lic_licenses')->whereIn('product_id', $productIds)->where('mode', 'MANAGED')->whereIn('state', ['ACTIVE', 'GRACE', 'READONLY', 'SUSPENDED'])
            ->whereNull('converted_at')->where('type', '<>', 'TRIAL')->get() as $l) {
            $ends = array_filter([$l->expires_at, $obligationEnd]);
            $end = $ends === [] ? $now : Clock::parse(min($ends));
            $at = $end->subDays($days);
            $at = $at < $now ? $now : $at;
            DB::table('lic_licenses')->where('id', $l->id)->update(['copy_convert_at' => $at->format('Y-m-d H:i:s'), 'updated_at' => now()]);
            $this->notifier->notify('market.license.copy_convert', [['company_id' => (int) $l->company_id, 'role' => 'SUPER_ADMIN']],
                ['title' => '服务商已退出：应用将免费转为永久副本', 'content' => '计划在 '.$at->format('Y-m-d').' 转为您企业的永久副本，之后不再自动升级，数据不受影响', 'link' => '/app-market/my-apps', 'ref' => 'cc:'.$l->id]);
        }
    }
}

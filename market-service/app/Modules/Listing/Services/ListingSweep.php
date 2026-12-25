<?php

namespace App\Modules\Listing\Services;

use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Core\Services\Notifier;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 上架侧定时任务（M2 §2.5，每 5 分钟）：
 *   定时上架：on_sale_from 到点 → ON_SALE（价格须过当前规则，不过就不上并通知）；切换前 24 小时提醒一次
 *   定时下架：on_sale_to 到点 → OFF_SHELF
 *   配额：下架满 30 天还 p_market_listings / p_market_bundles（M2 §1.1「配额只计在售 + 审核中 + 已下架未满 30 天」）
 *   归档：下架满 180 天 → ARCHIVED（只读，释放名称）
 */
final class ListingSweep
{
    public function __construct(private readonly ProductStateMachine $sm, private readonly Listings $listings, private readonly Quota $quota, private readonly Notifier $notifier) {}

    public function run(): array
    {
        $now = Clock::now();
        $ts = Clock::ts($now);
        $out = ['on' => 0, 'off' => 0, 'released' => 0, 'archived' => 0, 'failed' => 0];
        foreach (DB::table('mkt_products')->whereIn('status', ['APPROVED', 'OFF_SHELF'])->whereNull('deleted_at')->whereNotNull('on_sale_from')->where('on_sale_from', '<=', $ts)->get() as $p) {
            try {
                $this->listings->goLive((array) $p, null, '定时上架');
                DB::table('mkt_products')->where('id', $p->id)->update(['on_sale_from' => null, 'updated_at' => now()]);
                $out['on']++;
            } catch (MarketException $e) {
                DB::table('mkt_products')->where('id', $p->id)->update(['on_sale_from' => null, 'updated_at' => now()]);
                $this->tell($p, '「'.$p->title.'」定时上架没有执行', $e->getMessage(), 'sched-on-fail:'.$p->id);
                $out['failed']++;
            }
        }
        foreach (DB::table('mkt_products')->whereIn('status', ['ON_SALE', 'PAUSED'])->whereNull('deleted_at')->whereNotNull('on_sale_to')->where('on_sale_to', '<=', $ts)->get() as $p) {
            try { // 查出来以后刚被别人改了状态：跳过这一个，别中断整批
                $this->sm->transition((int) $p->id, 'OFF_SHELF', '定时下架', null, ['by' => 'schedule']);
            } catch (MarketException $e) {
                Log::info('listing.schedule_off_skip', ['product_id' => $p->id, 'error' => $e->getMessage()]);

                continue;
            }
            DB::table('mkt_products')->where('id', $p->id)->update(['on_sale_to' => null, 'updated_at' => now()]);
            $out['off']++;
        }
        $soon = Clock::ts($now->addDay());
        foreach (DB::table('mkt_products')->where('owner_partner_id', '>', 0)->whereNull('deleted_at')->where(fn ($q) => $q->whereBetween('on_sale_from', [$ts, $soon])->orWhereBetween('on_sale_to', [$ts, $soon]))->get() as $p) {
            $this->tell($p, '「'.$p->title.'」将在 24 小时内定时'.($p->on_sale_from && $p->on_sale_from <= $soon ? '上架' : '下架'), '如需调整请到「商品管理」修改', 'sched-remind:'.$p->id.':'.substr((string) ($p->on_sale_from ?? $p->on_sale_to), 0, 10));
        }
        $d30 = Clock::ts($now->subDays(30));
        foreach (DB::table('mkt_products as p')->join('mkl_quota_holds as h', 'h.product_id', '=', 'p.id')->where('h.status', 'HELD')->where('p.status', 'OFF_SHELF')
            ->where('p.off_shelf_at', '<=', $d30)->pluck('p.id') as $id) {
            $out['released'] += $this->quota->release((int) $id, 'off_shelf_30d') ? 1 : 0;
        }
        foreach (DB::table('mkt_products')->where('owner_partner_id', '>', 0)->whereNull('deleted_at')->where('status', 'OFF_SHELF')->where('off_shelf_at', '<=', Clock::ts($now->subDays(180)))->pluck('id') as $id) {
            try {
                $this->sm->transition((int) $id, 'ARCHIVED', '下架满 180 天自动归档');
                $out['archived']++;
            } catch (MarketException $e) {
                Log::info('listing.archive_skip', ['product_id' => $id, 'error' => $e->getMessage()]);
            }
        }

        return $out;
    }

    private function tell(object $p, string $title, string $content, string $ref): void
    {
        if ((int) $p->owner_company_id > 0) {
            $this->notifier->notify('market.listing.schedule', [['company_id' => (int) $p->owner_company_id, 'role' => 'SUPER_ADMIN']], ['title' => $title, 'content' => $content, 'link' => '/partner-center/products', 'ref' => $ref]);
        }
    }
}

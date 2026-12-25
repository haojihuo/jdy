<?php

namespace App\Modules\SiteItems\Fulfillers;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Core\Services\Notifier;
use App\Modules\License\Services\Licenses;
use App\Modules\Trade\Contracts\LineFulfiller;
use App\Modules\Trade\Services\OrderLines;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * SITE_ITEM 行（官网主题 / 区块，契约 29 J4）：付款（或免费领取）后只发市场授权（买断 / 订阅 / 免费，复用 lic_licenses），
 * 行 ENTITLED → DELIVERED；不进 installer。site-service 渲染 / 发布时按企业查 GET /api/v1/internal/market/site-licenses。
 * 续费走现有 ENTITLE（RENEW）；退款：整行退 → 授权 REFUNDED（site-service 下次发布前拦，已发布静态页保留到下次发布）。
 * 幂等：Licenses::grant 按 source_ref（ol:<订单>:<行>）只发一次；OrderLines::mark 同状态重复调用是空操作。
 */
final class SiteItemFulfiller implements LineFulfiller
{
    public function __construct(private readonly Licenses $licenses, private readonly Catalog $catalog, private readonly OrderLines $lines, private readonly Notifier $notifier) {}

    public function start(object $line, object $order): void
    {
        $sku = $this->catalog->sku((int) $line->sku_id) ?? throw MarketException::productNotFound();
        app(\App\Modules\Catalog\Services\InstallGate::class)->assertLine($line); // 付款后、开通前被召回：不发授权，走「开通失败」退款
        $months = $sku['period_months'] !== null ? (int) $sku['period_months'] : null;
        $isSub = in_array($sku['pricing_mode'], ['SUBSCRIPTION', 'PER_SEAT'], true) || $sku['license_type'] === 'SUBSCRIPTION';
        $periods = $sku['pricing_mode'] === 'SUBSCRIPTION' ? max(1, (int) $line->qty) : 1;
        $expires = $isSub && $months ? Clock::now()->addMonths($months * $periods)->format('Y-m-d H:i:s') : null;
        $type = $isSub ? 'SUBSCRIPTION' : ($sku['pricing_mode'] === 'FREE' ? 'FREE' : 'PERPETUAL');
        $id = $this->licenses->grant([
            'company_id' => (int) $order->company_id, 'product_id' => (int) $line->product_id, 'sku_id' => (int) $sku['id'], 'type' => $type,
            'mode' => $isSub ? 'MANAGED' : 'COPY', 'source' => $line->bundle_group !== null ? 'BUNDLE' : 'ORDER', 'source_ref' => 'ol:'.$order->order_no.':'.$line->line_no,
            'source_order_no' => $order->order_no, 'order_line_id' => (int) $line->id, 'expires_at' => $expires, 'period_months' => $months, 'edition' => $sku['edition'] ?? null,
            'update_until' => $type === 'PERPETUAL' ? Clock::now()->addMonths((int) ($sku['update_months'] ?? config('market.license.update_months', 12)))->format('Y-m-d H:i:s') : null,
            'meta' => ['site_item' => true],
        ]);
        $this->lines->mark((int) $line->id, 'ENTITLED', ['license_id' => $id, 'reason' => '已发官网素材授权']);
        $this->lines->mark((int) $line->id, 'DELIVERED', ['reason' => '官网素材授权已生效']);
        $this->notifier->notify('market.license.ready', [['company_id' => (int) $order->company_id, 'user_id' => (int) $order->user_id]], [
            'title' => '「'.$line->title.'」已开通', 'content' => '可以在「企业官网 → 主题与区块」里使用', 'link' => '/website/theme-market?tab=owned', 'ref' => 'site-ready:'.$id,
        ]);
    }

    public function onRefund(object $line, int $refundCents, string $reason): void
    {
        // 授权发了、行上还没来得及记就失败的，按来源找回来一起收
        $lid = (int) ($line->license_id ?: DB::table('lic_licenses')->where('order_line_id', $line->id)->where('company_id', $line->company_id)->value('id'));
        if ($line->status === 'REFUNDED' && $lid > 0) {
            $this->licenses->revoke($lid, 'REFUNDED', $reason);
        }
    }
}

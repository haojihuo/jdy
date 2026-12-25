<?php

namespace App\Modules\License\Fulfillers;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Core\Services\Notifier;
use App\Modules\License\Services\Licenses;
use App\Modules\Trade\Contracts\LineFulfiller;
use App\Modules\Trade\Services\OrderLines;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * INSTALL 行（系统、模板、AI 小工具）：发授权 → 行进「待安装」，买家进安装向导（M1 §1.4）。
 * 组合子行：先建组合父授权（同一组只建一个），子授权 type = BUNDLED、parent_license_id 指向它（C1）。
 * 试用转正：企业已有该商品的试用授权 → 原授权转正（保留同一实例，M1 §3.1），已装好的行直接「已交付」。
 * 幂等：授权 source_ref = ol:<订单号>:<行号>。
 */
final class InstallFulfiller implements LineFulfiller
{
    public function __construct(private readonly Licenses $licenses, private readonly Catalog $catalog, private readonly OrderLines $lines, private readonly Notifier $notifier) {}

    public function start(object $line, object $order): void
    {
        $sku = $this->catalog->sku((int) $line->sku_id) ?? throw MarketException::productNotFound();
        $months = $sku['period_months'] !== null ? (int) $sku['period_months'] : null;
        $isSub = in_array($sku['pricing_mode'], ['SUBSCRIPTION', 'PER_SEAT'], true) || $sku['license_type'] === 'SUBSCRIPTION';
        $periods = $sku['pricing_mode'] === 'SUBSCRIPTION' ? max(1, (int) $line->qty) : 1;
        $expires = $isSub && $months ? Clock::now()->addMonths($months * $periods)->format('Y-m-d H:i:s') : null;
        $seats = $sku['pricing_mode'] === 'PER_SEAT' ? max(1, (int) $line->qty) : ($sku['seats'] !== null ? (int) $sku['seats'] : null);

        // 试用转正
        $trial = DB::table('lic_licenses')->where('company_id', $order->company_id)->where('product_id', $line->product_id)->where('type', 'TRIAL')
            ->whereIn('state', ['ACTIVE', 'TRIAL_FROZEN'])->orderByDesc('id')->first();
        // 上次已经转正、只是没走完（重试）：接着往下走，不能再发一份新授权
        $converted = DB::table('lic_licenses')->where('order_line_id', $line->id)->where('company_id', $order->company_id)->where('source_ref', '<>', 'ol:'.$order->order_no.':'.$line->line_no)->first();
        // 付款后、开通前版本被召回又没有替代的：不发授权，走「开通失败」（可申请退款，48 小时自动退）。试用已经装好在用的照常转正
        $own = $line->bundle_group === null ? ($converted ?? $trial) : null;
        if ($own === null || ! DB::table('lic_installations')->where('license_id', $own->id)->where('state', 'ACTIVE')->exists()) {
            app(\App\Modules\Catalog\Services\InstallGate::class)->assertLine($line);
        }
        if (($converted !== null || $trial !== null) && $line->bundle_group === null) {
            $converted === null && DB::transaction(function () use ($trial, $isSub, $sku, $order, $line, $seats, $months, $expires) {
                DB::table('lic_licenses')->where('id', $trial->id)->update(['type' => $isSub ? 'SUBSCRIPTION' : $sku['license_type'], 'sku_id' => $sku['id'], 'source' => 'ORDER',
                    'source_order_no' => $order->order_no, 'order_line_id' => $line->id, 'seats' => $seats, 'period_months' => $months, 'frozen_ends_at' => null, 'updated_at' => now()]);
                $this->licenses->extend((int) $trial->id, $expires ?? '2099-12-31 00:00:00', 'ol:'.$order->order_no.':'.$line->line_no);
                if ($expires === null) {
                    DB::table('lic_licenses')->where('id', $trial->id)->update(['expires_at' => null]);
                }
                $this->licenses->event((int) $trial->id, 'TRIAL_CONVERTED', 'TRIAL', 'ACTIVE', $order->order_no);
            });
            $trial = $converted ?? $trial;
            $installed = DB::table('lic_installations')->where('license_id', $trial->id)->where('state', 'ACTIVE')->exists();
            $this->lines->mark((int) $line->id, $installed ? 'DELIVERED' : 'TO_INSTALL', ['license_id' => (int) $trial->id, 'reason' => '试用转正'] + ($installed ? ['installed_at' => Clock::ts()] : []));

            return;
        }

        $parentId = null;
        if ($line->bundle_group !== null && $line->bundle_product_id !== null) {
            $bundleSku = DB::table('mkt_order_snapshots')->where('order_no', $order->order_no)->value('lines_json');
            $bsku = null;
            foreach (Clock::decode($bundleSku) as $sl) {
                if (($sl['bundle_group'] ?? null) === $line->bundle_group && isset($sl['bundle']['sku_id'])) {
                    $bsku = $this->catalog->sku((int) $sl['bundle']['sku_id']);
                    break;
                }
            }
            $bMonths = $bsku['period_months'] ?? null;
            $bSub = $bsku !== null && in_array($bsku['pricing_mode'], ['SUBSCRIPTION', 'PER_SEAT'], true);
            $parentId = $this->licenses->grant([
                'company_id' => (int) $order->company_id, 'product_id' => (int) $line->bundle_product_id, 'sku_id' => $bsku['id'] ?? null,
                'type' => $bSub ? 'SUBSCRIPTION' : 'PERPETUAL', 'mode' => $bsku['install_mode'] ?? 'COPY', 'source' => 'ORDER',
                'source_ref' => 'olb:'.$order->order_no.':'.$line->bundle_group, 'source_order_no' => $order->order_no,
                'expires_at' => $bSub && $bMonths ? Clock::now()->addMonths((int) $bMonths)->format('Y-m-d H:i:s') : null,
            ]);
            if ($bSub && $bMonths) {
                $expires = Clock::now()->addMonths((int) $bMonths)->format('Y-m-d H:i:s');
            }
        }
        $type = $parentId !== null ? 'BUNDLED' : ($isSub ? 'SUBSCRIPTION' : ($sku['pricing_mode'] === 'FREE' ? 'FREE' : 'PERPETUAL'));
        $id = $this->licenses->grant([
            'company_id' => (int) $order->company_id, 'product_id' => (int) $line->product_id, 'sku_id' => (int) $sku['id'], 'type' => $type,
            'mode' => (string) $sku['install_mode'], 'source' => $parentId !== null ? 'BUNDLE' : 'ORDER', 'source_ref' => 'ol:'.$order->order_no.':'.$line->line_no,
            'source_order_no' => $order->order_no, 'order_line_id' => (int) $line->id, 'parent_license_id' => $parentId, 'expires_at' => $expires,
            'seats' => $seats, 'max_instances' => (int) $sku['max_instances'], 'period_months' => $months, 'edition' => $sku['edition'] ?? null,
            'version_policy' => $sku['version_policy'] ?: null,
            'update_until' => $type === 'PERPETUAL' || $type === 'BUNDLED' ? Clock::now()->addMonths((int) ($sku['update_months'] ?? config('market.license.update_months', 12)))->format('Y-m-d H:i:s') : null,
        ]);
        $this->lines->mark((int) $line->id, 'TO_INSTALL', ['license_id' => $id, 'reason' => '已发授权']);
        $this->notifier->notify('market.license.ready', [['company_id' => (int) $order->company_id, 'user_id' => (int) $order->user_id]], [
            'title' => '「'.$line->title.'」已开通，去安装', 'content' => '订单 '.$order->order_no.' 已付款，授权已发放', 'link' => '/app-market/install?license='.$id, 'ref' => 'ready:'.$id,
        ]);
        $this->notifier->todo('MARKET_INSTALL', (int) $order->company_id, (int) $order->user_id, '安装「'.$line->title.'」', '/app-market/install?license='.$id, 'install:'.$id);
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

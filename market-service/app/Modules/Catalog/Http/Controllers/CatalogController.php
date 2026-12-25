<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\InstallGate;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Core\Services\InstallerClient;
use App\Modules\Core\Services\PartnerClient;
use App\Modules\License\Services\Licenses;
use App\Modules\Promo\Services\PromoEngine;
use App\Modules\Reports\Services\Reports;
use App\Modules\Trade\Services\Checkout;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 企业端商品详情、预检、字段匹配；客户对作品复用的同意（代理 MB 的 partner 内部口，C10） */
final class CatalogController extends Controller
{
    public function __construct(private readonly Catalog $catalog, private readonly Checkout $checkout, private readonly PromoEngine $promo, private readonly Licenses $licenses) {}

    public function show(Request $r, string $code): JsonResponse
    {
        $cid = Ctx::companyId($r);
        $p = $this->catalog->product($code);
        if ($p === null || ! in_array($p['status'], ProductStateMachine::VISIBLE, true)) {
            throw MarketException::productNotFound();
        }
        $out = $this->catalog->publicShape($p);
        $out['buyable'] = in_array($p['status'], ProductStateMachine::BUYABLE, true);
        $out['skus'] = array_map(function ($s) {
            $flash = $this->promo->flashPrice((int) $s['id']);

            return array_intersect_key($s, array_flip(['id', 'name', 'spec', 'pricing_mode', 'license_type', 'install_mode', 'period_months', 'seats', 'trial_days', 'list_price_cents',
                'min_qty', 'max_qty', 'edition', 'milestones', 'update_months'])) + ['original_price_cents' => $this->catalog->originalPrice((int) $s['id']), 'flash' => $flash];
        }, $this->catalog->skus((int) $p['id'], $cid));
        if ($p['product_type'] === 'BUNDLE') {
            $out['bundle_items'] = array_map(fn ($it) => ['child' => $this->catalog->publicShape($this->catalog->product((int) $it['child_product_id']) ?? []),
                'sku_id' => (int) $it['child_sku_id'], 'qty' => (int) $it['qty'], 'required' => (bool) $it['required'], 'is_core' => (bool) $it['is_core'],
                'owned' => $this->licenses->ownedFor($cid, (int) $it['child_product_id'], true) !== null], $this->catalog->bundleItems((int) $p['id']));
        }
        $v = app(InstallGate::class)->current((int) $p['id']);
        $out['version'] = $v ? ['id' => (int) $v['id'], 'version' => $v['version'], 'released_at' => $v['released_at'], 'changelog' => $v['changelog'], 'inventory' => $v['inventory']] : null;
        $out['versions'] = DB::table('mkt_product_versions')->where('product_id', $p['id'])->whereIn('review_status', ['RELEASED', 'SUPERSEDED'])->orderByDesc('id')->limit(20)
            ->get(['id', 'version', 'released_at', 'changelog', 'is_major'])->all();
        $owned = $this->licenses->ownedFor($cid, (int) $p['id']);
        $out['owned'] = $owned ? array_intersect_key($owned, array_flip(['id', 'license_no', 'type', 'mode', 'state', 'expires_at'])) : null;
        $out['categories'] = DB::table('mkt_product_categories as pc')->join('mkt_categories as c', 'c.id', '=', 'pc.category_id')->where('pc.product_id', $p['id'])->get(['c.id', 'c.name'])->all();
        $out['tags'] = DB::table('mkt_product_tags as pt')->join('mkt_tags as t', 't.id', '=', 'pt.tag_id')->where('pt.product_id', $p['id'])->get(['t.id', 't.kind', 't.name'])->all();
        // MKI（MF1 §4）：出品方、评分、在用企业数取发现索引的卡片（门槛规则同搜索：评价不足 / 在用太少时为 null）；不在索引里（未上架）就不给
        $card = app(\App\Modules\Discovery\Services\Storefront::class)->cards([(int) $p['id']])[0] ?? null;
        $out['partner'] = (int) $p['owner_partner_id'] > 0 ? ['subject_id' => (int) $p['owner_partner_id'], 'name' => $card['partner_name'] ?? null] : null;
        $out['partner_name'] = $card['partner_name'] ?? null;
        $out['rating'] = $card['rating'] ?? null;
        $out['rating_count'] = (int) ($card['rating_count'] ?? 0);
        $out['install_count'] = $card['install_companies'] ?? null;
        app(Reports::class)->track('DETAIL', $cid, (int) $p['id'], $cid.':'.$p['id'].':'.date('Ymd'));

        return Api::ok($out);
    }

    public function precheck(Request $r, string $code): JsonResponse
    {
        $b = $r->validate(['sku_id' => 'required|integer|min:1', 'qty' => 'nullable|integer|min:1', 'target' => 'nullable|array']);
        $p = $this->catalog->product($code) ?? throw MarketException::productNotFound();
        $sku = $this->catalog->sku((int) $b['sku_id']);
        if ($sku === null || (int) $sku['product_id'] !== (int) $p['id']) {
            throw MarketException::validation(['sku_id' => ['SKU 不属于这个商品']]);
        }
        $lines = $this->checkout->expand(Ctx::companyId($r), [['sku_id' => (int) $b['sku_id'], 'qty' => (int) ($b['qty'] ?? 1)]]);

        return Api::ok($this->checkout->precheck(Ctx::companyId($r), $lines, (array) ($b['target'] ?? [])));
    }

    public function fieldMatch(Request $r, string $code, InstallerClient $installer): JsonResponse
    {
        Ctx::requireAdmin($r);
        $b = $r->validate(['sku_id' => 'nullable|integer', 'target' => 'required|array', 'field_map' => 'nullable|array', 'field_map.*' => 'nullable']);
        $p = $this->catalog->product($code) ?? throw MarketException::productNotFound();
        $v = app(InstallGate::class)->current((int) $p['id']) ?? throw MarketException::stateConflict('NO_VERSION', [], '商品还没有可安装的版本');

        return Api::ok($installer->precheck(['company_id' => Ctx::companyId($r), 'user_id' => Ctx::userId($r), 'mode' => 'field_match',
            'version_id' => (int) $v['id'], 'package_sha256' => $v['package_sha256'], 'target' => $b['target']] + (! empty($b['field_map']) ? ['field_map' => $b['field_map']] : [])));
    }

    public function workConsent(Request $r, int $workId, PartnerClient $partner): JsonResponse
    {
        Ctx::requireSuper($r);

        return Api::ok($partner->get('/market/works/'.$workId.'?company_id='.Ctx::companyId($r).'&view=consent', Ctx::companyId($r)));
    }

    public function decideWorkConsent(Request $r, int $workId, PartnerClient $partner): JsonResponse
    {
        Ctx::requireSuper($r);
        $b = $r->validate(['decision' => 'required|in:AGREE,REJECT', 'note' => 'nullable|string|max:500', 'package_sha256' => 'nullable|string|max:64']);

        // partner 内部口的字段名是 package_hash（MKI 对齐：此前传 package_sha256 被 partner 忽略，同意记录不绑包哈希）
        $body = ['decision' => $b['decision'], 'note' => $b['note'] ?? null, 'package_hash' => $b['package_sha256'] ?? null, 'company_id' => Ctx::companyId($r), 'user_id' => Ctx::userId($r)];

        return Api::ok($partner->post('/market/works/'.$workId.'/consents', array_filter($body, static fn ($v) => $v !== null), Ctx::companyId($r)));
    }
}

<?php

namespace App\Modules\Trade\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\InstallGate;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Catalog\Support\Types;
use App\Modules\Core\Contracts\ListPricePricingResolver;
use App\Modules\Core\Contracts\PricingResolver;
use App\Modules\Core\Services\BillingClient;
use App\Modules\Core\Services\Features;
use App\Modules\Core\Services\InstallerClient;
use App\Modules\License\Services\Licenses;
use App\Modules\Promo\Services\DealLocks;
use App\Modules\Promo\Services\PromoEngine;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 确认订单（M1 §3.3，契约 §7.1-1）：服务端全量重算 + 预检，前端只展示。**前端传的任何价格字段一律忽略**。
 *
 * quote($companyId, $userId, $input) → {lines, totals, promos, precheck:{ok, items}, can_submit, quote_hash, input}
 *   $input = {items:[{sku_id, qty?, bundle_options?:{optional_item_ids:[]}, addon_campaign_id?}], target?, coupon_nos?, kind?, license_id?, cart_id?, purchase_request_id?}
 * issueToken(...) 把 quote 落库并下发一次性 submit_token（30 分钟）；Orders::submit 消费时再算一遍，结果不同 → PRICE_CHANGED。
 *
 * 续费 / 升档 / 加席位（kind = RENEW / ADDON）由 License 的 Renewals 组好行后走同一个 quoteLines。
 */
final class Checkout
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly PricingResolver $pricing,
        private readonly PromoEngine $promo,
        private readonly Features $features,
        private readonly Licenses $licenses,
        private readonly BillingClient $billing,
        private readonly InstallerClient $installer,
        private readonly DealLocks $deals,
    ) {}

    public function quote(int $companyId, int $userId, array $input): array
    {
        $items = array_values((array) ($input['items'] ?? []));
        if ($items === []) {
            throw MarketException::validation(['items' => ['至少选一件商品']]);
        }
        if (count($items) > (int) config('market.trade.cart_max_lines', 20)) {
            throw MarketException::validation(['items' => ['一次最多 '.config('market.trade.cart_max_lines', 20).' 件']]);
        }
        $lines = $this->expand($companyId, $items);

        return $this->quoteLines($companyId, $userId, $lines, $input);
    }

    /** 定价 + 营销 + 预检（续费 / 加购也走这里） */
    public function quoteLines(int $companyId, int $userId, array $lines, array $input): array
    {
        // 所有下单都经过这里（提交时还会重算一遍）：续费、加购、拿着旧确认单提交的也拦得住
        foreach (array_unique(array_merge(array_column($lines, 'product_id'), array_filter(array_column($lines, 'bundle_product_id')))) as $pid) {
            $p = $this->catalog->product((int) $pid);
            $p !== null && $this->assertNotOwn($companyId, $p);
        }
        $priced = $this->pricing->quote($lines, ['company_id' => $companyId, 'user_id' => $userId]);
        $out = [];
        $byNo = [];
        foreach ($lines as $l) {
            $byNo[$l['line_no']] = $l;
        }
        foreach ($priced['lines'] as $p) {
            $src = $byNo[$p['line_no']] ?? [];
            // 结构字段以展开结果为准，价格字段以定价结果为准（解析器不能改商品、数量、依赖）
            $out[] = array_merge($p, array_intersect_key($src, array_flip(['product_id', 'sku_id', 'qty', 'version_id', 'fulfill_type', 'bundle_group', 'bundle_product_id',
                'depends_on_line_no', 'is_core', 'title', 'product_type', 'owned_license_id', 'addon_campaign_id', 'period_months', 'seats', 'meta'])))
                + ['coupon_cents' => 0, 'platform_borne_cents' => 0];
            // 升档 / 加席位补差：金额由 License\Services\Renewals 在服务端算好（fixed_amount_cents），覆盖标价
            if (isset($src['fixed_amount_cents'])) {
                $i = count($out) - 1;
                $fixed = max(0, (int) $src['fixed_amount_cents']);
                $out[$i]['fixed_amount_cents'] = $fixed;
                $out[$i]['alloc_cents'] = $fixed;
                $out[$i]['pay_cents'] = $fixed;
                $out[$i]['discount_cents'] = 0;
                $out[$i]['platform_borne_cents'] = 0;
                $out[$i]['campaign_id'] = null;
            }
        }
        $out = $this->applyAddOnPurchase($out);
        $promo = $this->promo->applyOrderPromos($out, $companyId, array_values(array_filter((array) ($input['coupon_nos'] ?? []))));
        $out = $promo['lines'];
        foreach ($out as &$row) {
            $row['partner_net_cents'] = (int) $row['owner_partner_id'] > 0
                ? intdiv(((int) $row['pay_cents'] + (int) $row['platform_borne_cents']) * (10000 - (int) $row['commission_bp']), 10000) : 0;
        }
        unset($row);
        $totals = ListPricePricingResolver::totals($out);
        $precheck = $this->precheck($companyId, $out, (array) ($input['target'] ?? []), empty($input['target']), ! empty($input['license_id']));
        $canSubmit = $precheck['ok'];
        $hash = hash('sha256', json_encode([array_map(fn ($l) => [$l['line_no'], $l['sku_id'], $l['qty'], $l['pay_cents'], $l['owned_deduct_cents'], $l['version_id'] ?? null], $out), $totals, $canSubmit], JSON_UNESCAPED_UNICODE));

        return [
            'lines' => $out, 'totals' => $totals, 'promos' => $promo['applied'], 'precheck' => $precheck, 'can_submit' => $canSubmit,
            'quote_hash' => $hash, 'warnings' => $priced['warnings'] ?? [],
            'notices' => $this->notices($out),
            'input' => array_intersect_key($input, array_flip(['items', 'target', 'coupon_nos', 'kind', 'license_id', 'cart_id', 'purchase_request_id', 'change'])),
        ];
    }

    /** 下发一次性提交令牌（只存哈希） */
    public function issueToken(int $companyId, int $userId, array $quote): string
    {
        $token = bin2hex(random_bytes(24));
        DB::table('mkt_checkout_tokens')->insert([
            'token_hash' => hash('sha256', $token), 'company_id' => $companyId, 'user_id' => $userId,
            'quote' => json_encode($quote, JSON_UNESCAPED_UNICODE), 'quote_hash' => $quote['quote_hash'],
            'expires_at' => Clock::now()->addMinutes((int) config('market.trade.submit_token_minutes', 30))->format('Y-m-d H:i:s'), 'created_at' => now(),
        ]);

        return $token;
    }

    /**
     * 展开：商品 / 组合 → 订单行（不含价格）。校验可售、开关、K14、已拥有。
     *
     * @return list<array<string, mixed>>
     */
    public function expand(int $companyId, array $items): array
    {
        $lines = [];
        $no = 0;
        $g = 0;
        $seenProducts = [];
        foreach ($items as $it) {
            $sku = $this->buyableSku($companyId, (int) ($it['sku_id'] ?? 0));
            $product = $this->catalog->product((int) $sku['product_id']);
            $qty = max(1, (int) ($it['qty'] ?? 1));
            if ($qty < (int) $sku['min_qty'] || $qty > max((int) $sku['min_qty'], (int) $sku['max_qty'])) {
                throw MarketException::validation(['qty' => ['数量要在 '.$sku['min_qty'].'～'.$sku['max_qty'].' 之间']]);
            }
            if (isset($seenProducts[$product['id']])) {
                throw MarketException::validation(['items' => ['同一商品在一单里只能出现一次']]);
            }
            $seenProducts[$product['id']] = true;
            $this->assertNotOwn($companyId, $product);
            $this->assertSellable($product, $sku, false);
            $this->deals->assertFree($sku);
            if ($product['product_type'] !== 'BUNDLE') {
                InstallGate::assertUsable($product['current_version_id'], (string) $product['title']);
                $owned = $this->licenses->ownedFor($companyId, (int) $product['id']);
                if ($owned !== null && $owned['type'] !== 'TRIAL') {
                    throw MarketException::alreadyOwned((int) $owned['id']);
                }
                $lines[] = $this->line(++$no, $product, $sku, $qty) + ['addon_campaign_id' => isset($it['addon_campaign_id']) ? (int) $it['addon_campaign_id'] : null];

                continue;
            }
            // 组合：展开成子行（只允许一层），父商品不履约
            $group = 'B'.(++$g);
            $children = $this->catalog->bundleItems((int) $product['id']);
            $optional = array_map('intval', (array) ($it['bundle_options']['optional_item_ids'] ?? []));
            $meta = ['product_id' => (int) $product['id'], 'sku_id' => (int) $sku['id'], 'kind' => $product['bundle_kind'], 'price_cents' => (int) $sku['list_price_cents']];
            $map = [];
            $groupLines = [];
            $ownedAll = true;
            foreach ($children as $c) {
                if (! $c['required'] && ! in_array((int) $c['id'], $optional, true)) {
                    continue;
                }
                if ($c['partner_confirm_status'] !== 'CONFIRMED') {
                    throw MarketException::stateConflict('UNCONFIRMED', ['CONFIRMED'], '组合里有子项主人还没确认，暂不能购买');
                }
                $cs = $this->catalog->sku((int) $c['child_sku_id']) ?? throw MarketException::productNotFound();
                $cp = $this->catalog->product((int) $c['child_product_id']) ?? throw MarketException::productNotFound();
                $this->assertNotOwn($companyId, $cp, (string) $product['title']);
                $this->assertSellable($cp, $cs, true);
                if (isset($seenProducts[$cp['id']])) {
                    throw MarketException::validation(['items' => ['「'.$cp['title'].'」同时单买和在组合里，请去掉一个']]);
                }
                $owned = $cp['product_type'] === 'SERVICE' ? null : $this->licenses->ownedFor($companyId, (int) $cp['id'], true);
                $line = array_merge($this->line(++$no, $cp, $cs, max(1, (int) $c['qty'])), [
                    'bundle_group' => $group, 'bundle_product_id' => (int) $product['id'], 'bundle' => $meta, 'is_core' => (bool) $c['is_core'],
                    'item' => ['required' => (bool) $c['required'], 'alloc_mode' => $c['alloc_mode'], 'alloc_fixed_cents' => $c['alloc_fixed_cents'],
                        'alloc_floor_cents' => $c['alloc_floor_cents'], 'addon_price_cents' => $c['addon_price_cents'], 'install_after' => $c['install_after']],
                    'owned_license_id' => $owned['id'] ?? null,
                ]);
                if ($c['version_policy'] === 'PINNED' && $c['pinned_version_id']) {
                    $line['version_id'] = (int) $c['pinned_version_id'];
                }
                InstallGate::assertUsable($line['version_id'], (string) $cp['title']);
                $ownedAll = $ownedAll && $owned !== null;
                $map[(int) $cp['id']] = $line['line_no'];
                $groupLines[] = $line;
            }
            if ($groupLines === []) {
                throw MarketException::validation(['items' => ['组合没有可购买的子项']]);
            }
            if ($ownedAll) {
                throw MarketException::alreadyOwned((int) ($groupLines[0]['owned_license_id'] ?? 0));
            }
            // 依赖：主人补充的 install_after（子商品 id → 行号）；软服一体的服务行在全部软件行之后开始
            $lastSoftware = null;
            foreach ($groupLines as $gl) {
                if ($gl['fulfill_type'] === 'INSTALL') {
                    $lastSoftware = $gl['line_no'];
                }
            }
            foreach ($groupLines as &$gl) {
                foreach ((array) ($gl['item']['install_after'] ?? []) as $pid) {
                    if (isset($map[(int) $pid]) && $map[(int) $pid] !== $gl['line_no']) {
                        $gl['depends_on_line_no'] = $map[(int) $pid];
                    }
                }
                if ($gl['fulfill_type'] === 'SERVICE' && $lastSoftware !== null && empty($gl['depends_on_line_no'])) {
                    $gl['depends_on_line_no'] = $lastSoftware;
                }
                $lines[] = $gl;
            }
            unset($gl);
        }

        return $lines;
    }

    /**
     * 单独看一件能不能买（采购清单逐件提示用），不抛异常。
     *
     * @return array{ok: bool, reason: ?string, code: ?string, product_ids: list<int>, pay_cents: ?int, list_cents: ?int}
     */
    public function inspect(int $companyId, int $userId, array $item): array
    {
        try {
            $lines = $this->expand($companyId, [$item]);
            $priced = $this->pricing->quote($lines, ['company_id' => $companyId, 'user_id' => $userId])['lines'];
        } catch (MarketException $e) {
            $errors = (array) ($e->data['errors'] ?? []);
            $first = reset($errors);

            return ['ok' => false, 'reason' => is_array($first) ? (string) reset($first) : $e->getMessage(), 'code' => $e->errorCode, 'product_ids' => [], 'pay_cents' => null, 'list_cents' => null];
        }
        $ids = [];
        foreach ($lines as $l) {
            $ids[] = (int) $l['product_id'];
            if (! empty($l['bundle_product_id'])) {
                $ids[] = (int) $l['bundle_product_id'];
            }
        }

        return ['ok' => true, 'reason' => null, 'code' => null, 'product_ids' => array_values(array_unique($ids)),
            'pay_cents' => array_sum(array_map(fn ($l) => (int) $l['pay_cents'], $priced)),
            'list_cents' => array_sum(array_map(fn ($l) => (int) $l['list_price_cents'] * (int) $l['qty'], $priced))];
    }

    /** 这张确认单上每张券能不能用、能减多少（给页面展示） */
    public function couponOptions(int $companyId, array $quote): array
    {
        return $this->promo->options($companyId, $quote['lines']);
    }

    /** 一行的结构字段 */
    public function line(int $no, array $product, array $sku, int $qty): array
    {
        return [
            'line_no' => $no, 'product_id' => (int) $product['id'], 'sku_id' => (int) $sku['id'], 'qty' => $qty, 'title' => (string) $product['title'],
            'product_type' => (string) $product['product_type'], 'fulfill_type' => Types::fulfillType((string) $product['product_type'], $product['template_subtype'] ?? null),
            'version_id' => $product['current_version_id'] !== null ? (int) $product['current_version_id'] : null,
            'bundle_group' => null, 'bundle_product_id' => null, 'bundle' => null, 'is_core' => false, 'depends_on_line_no' => null, 'owned_license_id' => null,
            'period_months' => $sku['period_months'] !== null ? (int) $sku['period_months'] : null, 'seats' => $sku['seats'] !== null ? (int) $sku['seats'] : null,
        ];
    }

    /** 能不能放进采购清单：规格可买 + 商品在售 + 开关允许 */
    public function assertListed(int $companyId, int $skuId): array
    {
        $sku = $this->buyableSku($companyId, $skuId);
        $product = $this->catalog->product((int) $sku['product_id']) ?? throw MarketException::productNotFound();
        $this->assertNotOwn($companyId, $product);
        $this->assertSellable($product, $sku, false);

        return $sku;
    }

    public function buyableSku(int $companyId, int $skuId): array
    {
        $sku = $this->catalog->sku($skuId);
        if ($sku === null || $sku['status'] !== 'ACTIVE' || ($sku['expires_at'] && $sku['expires_at'] <= Clock::ts())
            || ($sku['private_company_id'] !== null && (int) $sku['private_company_id'] !== $companyId)) {
            throw MarketException::productNotFound();
        }

        return $sku;
    }

    /**
     * 服务商企业不能买自己上架的商品（会用平台承担的优惠给自己刷结算）。商品主人以服务端记录的 owner_company_id 为准。
     * 平台自营（owner_partner_id = 0）不拦；试装、平台补发授权不走下单，不受影响。
     */
    private function assertNotOwn(int $companyId, array $product, ?string $bundle = null): void
    {
        if ((int) ($product['owner_partner_id'] ?? 0) > 0 && $companyId > 0 && (int) ($product['owner_company_id'] ?? 0) === $companyId) {
            throw MarketException::stateConflict('OWN_PRODUCT', [], $bundle !== null
                ? '组合「'.$bundle.'」里的「'.$product['title'].'」是本企业自己上架的商品，不能购买'
                : '「'.$product['title'].'」是本企业自己上架的商品，不能购买');
        }
    }

    /** 可售校验：商品在售、开关、K14 */
    private function assertSellable(array $product, array $sku, bool $inBundle): void
    {
        if (! in_array($product['status'], ProductStateMachine::BUYABLE, true)) {
            if (in_array($product['status'], ProductStateMachine::VISIBLE, true)) {
                throw MarketException::stateConflict((string) $product['status'], ['ON_SALE'], '「'.$product['title'].'」暂停销售');
            }
            throw MarketException::productNotFound();
        }
        // 「询价」规格的标价不是成交价（常常是 0）：只能走 询价 → 报价 → 接受，拿专属规格下单
        if (! $inBundle && $sku['pricing_mode'] === 'QUOTE' && $sku['private_company_id'] === null) {
            throw MarketException::stateConflict('QUOTE_REQUIRED', [], '「'.$product['title'].'」按需求报价，请先发起询价');
        }
        $f = Types::saleFeature((string) $product['product_type'], (string) $sku['pricing_mode'], $product['bundle_kind'] ?? null);
        if ($f !== null) {
            $this->features->assert($f);
        }
        if ($product['product_type'] === 'SERVICE' && ! $inBundle && ! $this->features->on('service_standalone')) {
            throw MarketException::serviceStandaloneDisabled();
        }
    }

    /** 加价购：订单（不含换购行）合计达门槛的行按活动价 */
    private function applyAddOnPurchase(array $lines): array
    {
        $base = array_sum(array_map(fn ($l) => empty($l['addon_campaign_id']) ? (int) $l['pay_cents'] : 0, $lines));
        foreach ($lines as &$l) {
            if (empty($l['addon_campaign_id'])) {
                continue;
            }
            $p = $this->promo->addOnPurchasePrice((int) $l['addon_campaign_id'], (int) $l['sku_id'], $base);
            if ($p === null) {
                throw MarketException::validation(['items' => ['「'.$l['title'].'」未达到加价购门槛']]);
            }
            $newAlloc = min((int) $l['alloc_cents'], $p['price_cents'] * (int) $l['qty']);
            $cut = (int) $l['alloc_cents'] - $newAlloc;
            $l['alloc_cents'] = $newAlloc;
            $l['discount_cents'] = (int) $l['discount_cents'] + $cut;
            $l['pay_cents'] = max(0, $newAlloc - (int) $l['owned_deduct_cents']);
            $l['campaign_id'] = $p['campaign_id'];
            $l['discount_bearer'] = $p['bearer'];
            if ($p['bearer'] === 'PLATFORM') {
                $l['platform_borne_cents'] = (int) $l['platform_borne_cents'] + $cut;
            }
        }
        unset($l);

        return $lines;
    }

    /**
     * 预检（M3 §4.2）：① market 自查（依赖商品、功能开关声明）② installer 包侧③ billing check-batch（配额合计）。
     * 预检拿不到结果（installer / billing 不可用）记 warn，不挡下单（安装时还会 fail-closed 再检一遍）。
     *
     * ② 里带「用量自检」：每个要装的应用需要多少、还剩多少（installer 的 UsageCheck）；几个应用一起买时合起来再算一遍。
     * 没给 target：商品详情页照样按默认安装位置查；下单页是「先买下来，以后再装」，$buyOnly = true，放不下只提醒、不挡下单。
     * $renewal：续费、升档、买更新服务，应用已经装着，不查安装。
     *
     * @return array{ok: bool, items: list<array{key:string, level:string, msg:string, fix_url:?string}>, usage: ?array<string, mixed>}
     */
    public function precheck(int $companyId, array $lines, array $target, bool $buyOnly = false, bool $renewal = false): array
    {
        $items = [];
        $usages = [];
        $needs = [];
        $productIds = array_map(fn ($l) => (int) $l['product_id'], $lines);
        foreach ($lines as $l) {
            if (($l['fulfill_type'] ?? '') !== 'INSTALL' || ! empty($l['owned_license_id'])) {
                continue;
            }
            $p = $this->catalog->product((int) $l['product_id']);
            foreach ((array) ($p['depends']['products'] ?? []) as $dep) {
                $depId = is_numeric($dep) ? (int) $dep : (int) ($this->catalog->product((string) $dep)['id'] ?? 0);
                if ($depId > 0 && ! in_array($depId, $productIds, true) && $this->licenses->ownedFor($companyId, $depId, true) === null) {
                    $dp = $this->catalog->product($depId);
                    $items[] = ['key' => 'dependency:'.$depId, 'level' => 'error', 'msg' => '需要先拥有「'.($dp['title'] ?? $depId).'」，可一起购买或换成组合', 'fix_url' => $dp ? '/app-market/detail?code='.$dp['code'] : null];
                }
            }
            $v = ! empty($l['version_id']) ? $this->catalog->version((int) $l['version_id']) : null;
            foreach ((array) ($v['manifest']['quota_needs'] ?? []) as $k => $n) {
                $needs[$k] = ($needs[$k] ?? 0) + (int) $n;
            }
            if (! $renewal && $v !== null && ! empty($v['package_sha256'])) {
                try {
                    $r = $this->installer->precheck(['company_id' => $companyId, 'version_id' => (int) $v['id'], 'package_sha256' => $v['package_sha256'], 'target' => $target]);
                    foreach ((array) ($r['items'] ?? []) as $it) {
                        $items[] = ['key' => (string) ($it['key'] ?? 'installer'), 'level' => (string) ($it['level'] ?? 'error'), 'msg' => (string) ($it['msg'] ?? ''), 'fix_url' => $it['fix_url'] ?? null]
                            + (isset($it['data']) ? ['data' => $it['data']] : []);
                    }
                    if (is_array($r['usage'] ?? null)) {
                        $usages[] = $r['usage'];
                    }
                } catch (MarketException $e) {
                    $items[] = ['key' => 'installer', 'level' => 'warn', 'msg' => '暂时无法检查安装目标（'.$e->errorCode.'），安装时会再检查', 'fix_url' => null];
                }
            }
        }
        $usage = UsageSum::of($usages);
        if (count($usages) > 1) {
            array_push($items, ...UsageSum::extraItems($usages, $usage));
        }
        $needs = array_diff_key($needs, array_column($usage['rows'] ?? [], null, 'key')); // 用量自检已经按现数查过的，不再按计费的旧数重复报
        if ($needs !== []) {
            try {
                $r = $this->billing->checkBatch($companyId, array_map(fn ($k, $n) => ['key' => $k, 'amount' => $n], array_keys($needs), $needs));
                foreach ((array) ($r['items'] ?? []) as $it) {
                    if (! ($it['ok'] ?? true)) {
                        $items[] = ['key' => 'quota:'.($it['key'] ?? ''), 'level' => 'error', 'msg' => '套餐额度不足：'.($it['key'] ?? ''), 'fix_url' => '/plan-center', 'data' => $it];
                    }
                }
            } catch (MarketException $e) {
                if ($e->errorCode === 'QUOTA_EXCEEDED') {
                    $items[] = ['key' => 'quota', 'level' => 'error', 'msg' => $e->getMessage(), 'fix_url' => '/plan-center', 'data' => $e->data];
                } else {
                    $items[] = ['key' => 'billing', 'level' => 'warn', 'msg' => '暂时无法检查套餐额度，安装时会再检查', 'fix_url' => null];
                }
            }
        }

        if ($buyOnly) {
            foreach ($items as &$it) {
                if ($it['level'] === 'error' && ! str_starts_with($it['key'], 'dependency:')) {
                    $it['level'] = 'warn';
                }
            }
            unset($it);
        }

        return ['ok' => array_filter($items, fn ($i) => $i['level'] === 'error') === [], 'items' => $items, 'usage' => $usage];
    }

    /** K4：副本商品醒目提示「安装后不支持无理由退款」 */
    private function notices(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            if (($l['fulfill_type'] ?? '') === 'INSTALL' && empty($l['owned_license_id'])) {
                $sku = $this->catalog->sku((int) $l['sku_id']);
                if (($sku['install_mode'] ?? 'COPY') === 'COPY') {
                    $out[] = ['line_no' => $l['line_no'], 'level' => 'warn', 'code' => 'COPY_NO_REASON_REFUND', 'msg' => '「'.$l['title'].'」安装成功后不支持退款，出了故障可以随时报修'];
                }
            }
        }

        return $out;
    }
}

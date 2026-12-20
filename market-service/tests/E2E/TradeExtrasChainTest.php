<?php

namespace Tests\E2E;

use Tests\E2E\Concerns\ReleaseHelpers;

/**
 * 链路④（ME，交易补充）：全部经真实 market / billing / partner / installer / company / forms。
 *   K3  组合部分退：平台自营同主组合（A 300 + B 200，组合价 400）→ 买 → 只退 B（未安装）→ 退额 = 组合实付 − 保留子项现价 = 100 → billing 待审 → 平台审批 → 回调 → A 授权保留、B 收回。
 *   软服一体：伙伴 301 的应用 + 自己的 SERVICE（两个里程碑）组成 SOLUTION 组合 → 买 → 软件行安装交付后服务工单开工 → 伙伴接单 / 开工 / 提交 → 买家验收
 *        → 每个里程碑推一条结算明细，最后一个带 line_final → billing 行终结、settlement_partners 企业号 = 301。
 *   K8  套餐赠品：平台在 billing 给 BASIC 配自营赠品 → 企业买 BASIC → billing 外发箱 → market edition-gifts（billing 专用口令）发 GIFT 授权
 *        → 装上赠品 → 套餐退款时 billing 问 market 已装赠品目录价，从可退额里扣。
 *   MS2 推广：伙伴买推广位 → billing MARKET_PROMO 单 → 伙伴付款 → 回调 → 待审 → 平台驳回（双人）→ billing 退款带 approver 直接 REFUNDED（按行）→ 回调 market 收到。
 */
final class TradeExtrasChainTest extends E2ETestCase
{
    use ReleaseHelpers;

    private const PARTNER = 301;

    private const POP = 30107;

    public function test_k3_bundle_partial_refund(): void
    {
        $sku = ['name' => '标准版', 'pricing_mode' => 'ONE_TIME', 'license_type' => 'PERPETUAL'];
        [$a, $sa] = $this->selfProduct('com.e2e.me.k3a', 'K3 子商品 A', $sku + ['list_price_cents' => 30000]);
        [$b, $sb] = $this->selfProduct('com.e2e.me.k3b', 'K3 子商品 B', $sku + ['list_price_cents' => 20000]);
        $p = $this->ok($this->adm('POST', 'products', ['product_type' => 'BUNDLE', 'bundle_kind' => 'SAME_OWNER', 'code' => 'com.e2e.me.k3', 'title' => 'K3 组合', 'subtitle' => '端到端',
            'description' => '<p>ME 端到端</p>', 'media' => ['a.png', 'b.png', 'c.png'], 'back_category_id' => $this->category('e2e-me-self', '自营（ME）')]), '建组合');
        $bid = (int) $p['id'];
        $this->ok($this->adm('POST', "products/{$bid}/skus", ['name' => '组合', 'pricing_mode' => 'ONE_TIME', 'license_type' => 'PERPETUAL', 'list_price_cents' => 40000, 'install_mode' => 'COPY']), '组合 SKU');
        $this->ok($this->http('PUT', self::env('E2E_MARKET_URL').'/api/v1/market/admin/products/'.$bid.'/bundle-items',
            ['items' => [['child_product_id' => $a, 'child_sku_id' => $sa], ['child_product_id' => $b, 'child_sku_id' => $sb]]], $this->gwHeaders(1, 900, 'super_admin', true)), '组合子项');
        foreach (['IN_REVIEW', 'APPROVED', 'ON_SALE'] as $to) {
            $this->ok($this->adm('POST', "products/{$bid}/status", ['to' => $to, 'reason' => 'e2e']), '组合 → '.$to);
        }
        $bsku = (int) $this->val('market', 'SELECT id FROM mkt_skus WHERE product_id = ?', [$bid]);

        [$mno, $bno] = $this->buyAndPay(22, [['sku_id' => $bsku, 'qty' => 1]]);
        $lines = $this->db('market')->query("SELECT line_no, product_id, pay_cents, bundle_group, license_id FROM mkt_order_lines WHERE order_no = '{$mno}' ORDER BY line_no")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $lines, '组合拆成两行子项');
        $this->assertSame(40000, array_sum(array_map(fn ($l) => (int) $l['pay_cents'], $lines)));
        $this->assertNotEmpty($lines[0]['bundle_group']);
        $lineB = current(array_filter($lines, fn ($l) => (int) $l['product_id'] === $b));
        $lineA = current(array_filter($lines, fn ($l) => (int) $l['product_id'] === $a));

        $as = $this->ok($this->mkt('POST', 'after-sales', ['order_no' => $mno, 'kind' => 'BUNDLE_PARTIAL', 'line_nos' => [(int) $lineB['line_no']], 'reason' => '端到端：不要 B'], 22), '组合部分退');
        $this->assertSame(10000, (int) $as['request_cents'], 'K3：400 − 保留 A 现价 300 = 100');
        $this->artisan('market', 'market:outbox');
        $rb = $this->one('billing', 'SELECT refund_no, status, amount_cents FROM market_refunds WHERE order_no = ? ORDER BY id DESC LIMIT 1', [$bno]);
        $this->assertSame(['PENDING', 10000], [$rb['status'] ?? null, (int) ($rb['amount_cents'] ?? 0)], '组合部分退在 billing 待审：'.json_encode($rb));
        $this->ok($this->billingAdmin('POST', 'market-refunds/'.$rb['refund_no'].'/approve', ['note' => 'e2e'], 900), '平台审批退款');
        $this->artisan('billing', 'billing:market-outbox');
        $this->artisan('market', 'market:outbox');
        $this->assertSame('DONE', $this->val('market', 'SELECT status FROM mka_after_sales WHERE id = ?', [$as['id']]), '回调后售后单完成');
        $this->assertSame(10000, (int) $this->val('market', 'SELECT refunded_cents FROM mkt_orders WHERE order_no = ?', [$mno]));
        $this->assertSame(10000, (int) $this->val('market', 'SELECT refunded_cents FROM mkt_order_lines WHERE order_no = ? AND line_no = ?', [$mno, $lineB['line_no']]));
        $this->assertSame('ACTIVE', $this->val('market', 'SELECT state FROM lic_licenses WHERE id = ?', [$lineA['license_id']]), '保留子项授权不动');
        $this->assertNotSame('ACTIVE', $this->val('market', 'SELECT state FROM lic_licenses WHERE id = ?', [$lineB['license_id']]), '退掉的子项授权收回');
        $this->assertSame(10000, (int) $this->val('billing', "SELECT COALESCE(SUM(amount_cents), 0) FROM market_refunds WHERE order_no = ? AND status = 'REFUNDED'", [$bno]));
    }

    public function test_solution_bundle_with_partner_service_milestones(): void
    {
        [$sid, $cat] = $this->partnerOnboard(self::PARTNER, 'e2e-me-partner');
        [$app, $appSku] = $this->partnerProduct(self::PARTNER, self::POP, $cat, '软服一体应用（ME）',
            ['name' => '标准版', 'pricing_mode' => 'ONE_TIME', 'license_type' => 'PERPETUAL', 'list_price_cents' => 50000]);
        // 平台在伙伴后台给「软件服务商」开「上架服务商品」能力（CAP_LIST_SERVICE 种子里默认关、也没配给 SW_SP，P6 MARKET2 由平台开）
        $this->tinker('partner', '$t = Illuminate\Support\Facades\DB::table("pt_role_types")->where("code", "SW_SP")->first();
            Illuminate\Support\Facades\DB::table("pt_role_type_capabilities")->insertOrIgnore(["role_type_id" => $t->id, "version" => $t->published_version, "capability_code" => "CAP_LIST_SERVICE"]);
            Illuminate\Support\Facades\DB::table("pt_capabilities")->where("code", "CAP_LIST_SERVICE")->update(["enabled" => true]);
            Illuminate\Support\Facades\Cache::flush();');
        $this->tinker('market', 'Illuminate\Support\Facades\Cache::flush();'); // market 缓存伙伴卖家上下文 60 秒（能力 / 保证金），改完立刻生效
        $svc = $this->ok($this->mkt('POST', 'partner/products', ['product_type' => 'SERVICE', 'title' => '实施服务（ME）', 'subtitle' => '上门实施', 'description' => '<p>ME 端到端服务</p>',
            'back_category_id' => $cat, 'media' => ['a.png', 'b.png', 'c.png']], self::PARTNER, self::POP), '伙伴建服务商品');
        $svcId = (int) $svc['id'];
        $this->ok($this->mkt('POST', "partner/products/{$svcId}/skus", ['name' => '标准实施', 'pricing_mode' => 'MILESTONE', 'list_price_cents' => 100000,
            'milestones' => [['name' => '需求确认', 'pct' => 40], ['name' => '上线交付', 'pct' => 60]]], self::PARTNER, self::POP), '服务 SKU（两个里程碑）');
        // 服务商品要求保证金 ≥ 1 万（定价规则 listing_deposit_min_cents）：伙伴企业在 billing 的保证金钱包到账（= 伙伴缴纳保证金）
        $this->tinker('billing', 'Illuminate\Support\Facades\DB::transaction(function () { app(App\Billing\WalletService::class)->post('.self::PARTNER.', "RECHARGE", "T", "e2e-deposit-'.self::PARTNER.'-".uniqid(),
            [["CHANNEL_IN_TRANSIT", "D", 1000000], ["TYPED_AVAILABLE", "C", 1000000, "DEPOSIT"]]); });');
        $this->tinker('market', 'Illuminate\Support\Facades\Cache::flush();'); // market 缓存伙伴卖家上下文 60 秒（能力 / 保证金），改完立刻生效
        $this->releasePackageless($svcId, '服务商品');

        $bundle = $this->ok($this->mkt('POST', 'partner/bundles', ['title' => '软服一体方案（ME）', 'bundle_kind' => 'SOLUTION', 'price_cents' => 120000, 'subtitle' => '应用 + 实施',
            'description' => '<p>ME 端到端软服一体</p>', 'back_category_id' => $cat, 'media' => ['a.png', 'b.png', 'c.png'],
            'items' => [['child_product_id' => $app, 'child_sku_id' => $appSku], ['child_product_id' => $svcId]]], self::PARTNER, self::POP), '伙伴建软服一体组合');
        $bid = (int) $bundle['id']; // 一步建组合返回组合商品详情
        $this->releasePackageless($bid, '软服一体组合');
        $bsku = (int) $this->val('market', 'SELECT id FROM mkt_skus WHERE product_id = ?', [$bid]);

        [$mno, $bno] = $this->buyAndPay(22, [['sku_id' => $bsku, 'qty' => 1]]);
        $svcLine = $this->one('market', "SELECT line_no, pay_cents, status FROM mkt_order_lines WHERE order_no = ? AND fulfill_type = 'SERVICE'", [$mno]);
        $this->assertNotNull($svcLine, '组合拆出服务行');
        $this->assertNull($this->val('market', 'SELECT id FROM mkv_work_orders WHERE order_no = ?', [$mno]) ?: null, '软服一体：软件没交付前服务不开工');
        $this->installNew(22, 2207, $bid); // 组合子项从组合整体安装（bundle_install）
        $this->artisan('market', 'market:outbox');
        $wo = $this->one('market', 'SELECT wo_no, status, solution, basis_cents FROM mkv_work_orders WHERE order_no = ?', [$mno]);
        $this->assertSame('PENDING_ACCEPT', $wo['status'] ?? null, '软件行交付后服务工单建立：'.json_encode($wo));
        $this->assertSame(1, (int) $wo['solution']);

        $base = 'partner/service-orders/'.$wo['wo_no'];
        $this->assertSame('TO_START', $this->ok($this->mkt('POST', "$base/accept", [], self::PARTNER, self::POP), '伙伴接单')['status']);
        $this->assertSame(404, $this->mkt('POST', 'services/'.$wo['wo_no'].'/accept', ['milestone_no' => 1], 23)[0], '别的企业碰不到工单');
        $this->ok($this->mkt('POST', "$base/start", [], self::PARTNER, self::POP), '伙伴开工');
        foreach ([1, 2] as $m) {
            $this->ok($this->mkt('POST', "$base/submit", ['milestone_no' => $m, 'deliverable' => ['note' => '里程碑 '.$m]], self::PARTNER, self::POP), '伙伴提交里程碑 '.$m);
            $this->ok($this->mkt('POST', 'services/'.$wo['wo_no'].'/accept', ['milestone_no' => $m], 22), '买家验收里程碑 '.$m);
        }
        $this->assertSame('COMPLETED', $this->val('market', 'SELECT status FROM mkv_work_orders WHERE wo_no = ?', [$wo['wo_no']]));
        $this->artisan('market', 'market:outbox');

        $items = $this->db('billing')->query("SELECT milestone_no, basis_cents, partner_subject_id FROM partner_settlement_items WHERE order_no = '{$bno}' AND line_no = ".(int) $svcLine['line_no'].' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $items, '每个里程碑一条结算明细：'.json_encode($items));
        $this->assertSame([1, 2], array_map(fn ($i) => (int) $i['milestone_no'], $items));
        $this->assertSame((int) $wo['basis_cents'], array_sum(array_map(fn ($i) => (int) $i['basis_cents'], $items)), '里程碑明细合计 = 服务行结算基数');
        $this->assertSame($sid, (int) $items[0]['partner_subject_id']);
        $this->assertNotNull($this->val('billing', 'SELECT settle_final_at FROM market_order_lines WHERE order_no = ? AND line_no = ?', [$bno, $svcLine['line_no']]), '最后一个里程碑带 line_final');
        $this->assertSame(self::PARTNER, (int) $this->val('billing', 'SELECT partner_company_id FROM settlement_partners WHERE partner_subject_id = ?', [$sid]));
    }

    public function test_k8_edition_gift_grant_and_refund_deduction(): void
    {
        [$gift] = $this->selfProduct('com.e2e.me.gift', '套餐赠品（ME）', ['name' => '标准版', 'pricing_mode' => 'ONE_TIME', 'license_type' => 'PERPETUAL', 'list_price_cents' => 20000]);
        $this->ok($this->billingAdmin('PUT', 'editions', ['items' => [['code' => 'BASIC', 'market_gift_items' => [['product_code' => 'com.e2e.me.gift', 'qty' => 1]]]]]), '平台给 BASIC 配赠品');
        try {
            $this->fund(23, 100000);
            $q = $this->ok($this->billingGw('POST', 'quote', ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'], 23), '套餐报价');
            $no = (string) $this->ok($this->billingGw('POST', 'orders', ['quote_id' => $q['quote_id']], 23), '套餐下单')['order_no'];
            $this->assertSame('PAID', $this->ok($this->billingGw('POST', "orders/{$no}/pay", ['use_gift' => false], 23), '套餐付款')['status']);
            $this->artisan('billing', 'billing:market-outbox');
            $this->assertSame('DONE', $this->val('billing', 'SELECT status FROM market_outbox WHERE event_key = ?', ['edition-gift:'.$no]), 'billing → market edition-gifts 投递成功');
            $lic = $this->one('market', "SELECT id, type, state, source_ref FROM lic_licenses WHERE company_id = 23 AND source = 'EDITION_GIFT' AND source_order_no = ?", [$no]);
            $this->assertSame(['GIFT', 'ACTIVE'], [$lic['type'] ?? null, $lic['state'] ?? null], 'market 发了 GIFT 授权：'.json_encode($lic));
            // 公共口令发不了赠品（MD 安全复核 P1）
            $forged = $this->http('POST', self::env('E2E_MARKET_URL').'/api/v1/internal/market/edition-gifts', ['company_id' => 23, 'order_no' => 'X1', 'items' => [['product_code' => 'com.e2e.me.gift']]],
                ['X-Market-Internal-Token' => self::env('E2E_MARKET_INTERNAL_TOKEN')]);
            $this->assertSame(403, $forged[0]);
            // 重放投递不重复发
            $this->exec('billing', "UPDATE market_outbox SET status = 'PENDING', next_at = NOW() WHERE event_key = ?", ['edition-gift:'.$no]);
            $this->artisan('billing', 'billing:market-outbox');
            $this->assertSame(1, (int) $this->val('market', "SELECT COUNT(*) FROM lic_licenses WHERE company_id = 23 AND source = 'EDITION_GIFT' AND source_order_no = ?", [$no]));

            // 没装之前不扣；装上后按目录价扣
            $this->installNew(23, 2307, $gift);
            $over = $this->billingAdmin('POST', 'refunds', ['company_id' => 23, 'amount_cents' => 39900 - 20000 + 1, 'reason' => '退订', 'order_no' => $no], 900);
            $this->assertSame([409, 'REFUND_EXCEEDS_PAID', 20000], [$over[0], $over[1]['code'] ?? null, (int) ($over[1]['data']['gift_deduct_cents'] ?? -1)], json_encode($over[1], JSON_UNESCAPED_UNICODE));
            $okr = $this->ok($this->billingAdmin('POST', 'refunds', ['company_id' => 23, 'amount_cents' => 39900 - 20000, 'reason' => '退订', 'order_no' => $no], 900), '扣掉已装赠品后退款');
            $this->assertSame(20000, (int) $okr['gift_deduct_cents']);
        } finally {
            $this->billingAdmin('PUT', 'editions', ['items' => [['code' => 'BASIC', 'market_gift_items' => null]]]);
        }
    }

    public function test_ms2_promotion_reject_refunds_by_line(): void
    {
        $this->artisan('market', "db:seed --class='Database\\Seeders\\PromotionSeeder' --force");
        [, $cat] = $this->partnerOnboard(self::PARTNER, 'e2e-me-partner');
        [$pid] = $this->partnerProduct(self::PARTNER, self::POP, $cat, '推广商品（ME）',
            ['name' => '标准版', 'pricing_mode' => 'ONE_TIME', 'license_type' => 'PERPETUAL', 'list_price_cents' => 30000]);
        $slot = (int) $this->val('market', "SELECT id FROM mkm_slots WHERE code = 'search_top'");
        $res = $this->ok($this->mkt('POST', 'partner/promotions', ['product_id' => $pid, 'slot_id' => $slot, 'start_date' => (new \DateTimeImmutable('+2 days', new \DateTimeZone('Asia/Shanghai')))->format('Y-m-d'), 'days' => 2, 'amount_cents' => 1],
            self::PARTNER, self::POP), '伙伴买推广位');
        $no = (string) $res['campaign']['campaign_no'];
        $bno = (string) $res['billing_order_no'];
        $this->assertSame(10000, (int) $res['campaign']['amount_cents'], '服务端算价（5000 × 2 天），前端金额不算数');
        $this->assertSame('MARKET_PROMO', $this->val('billing', 'SELECT type FROM orders WHERE order_no = ?', [$bno]));
        $this->fund(self::PARTNER, 100000);
        $this->payInBilling(self::PARTNER, $bno);
        $this->artisan('billing', 'billing:market-outbox');
        $this->assertSame('IN_REVIEW', $this->val('market', 'SELECT status FROM mkm_campaigns WHERE campaign_no = ?', [$no]), '付款回调 → 待审');

        $rid = (int) $this->ok($this->adm('POST', "promotions/{$no}/reject", ['reason' => '端到端：素材违规'], 900), '发起驳回')['dual_review_id'];
        $this->assertSame(409, $this->adm('POST', "dual-reviews/{$rid}/approve", [], 900)[0], '发起人不能自己批');
        $this->ok($this->adm('POST', "dual-reviews/{$rid}/approve", [], 901), '第二人批准驳回退款');
        $c = $this->one('market', 'SELECT status, refund_cents, reviewed_by FROM mkm_campaigns WHERE campaign_no = ?', [$no]);
        $this->assertSame(['REJECTED', 10000, 901], [$c['status'], (int) $c['refund_cents'], (int) $c['reviewed_by']]);
        $ref = $this->one('billing', 'SELECT * FROM market_refunds WHERE order_no = ? ORDER BY id DESC LIMIT 1', [$bno]);
        $this->assertSame(['REFUNDED', 10000, 901], [$ref['status'] ?? null, (int) ($ref['amount_cents'] ?? 0), (int) ($ref['reviewed_by'] ?? 0)], '带 approver 的推广退款直接执行：'.json_encode($ref));
        $this->assertSame('promo:'.$no.':reject', $ref['idempotency_key'] ?? null);
        $this->assertSame([['line_no' => 1, 'amount_cents' => 10000]], array_map(fn ($l) => ['line_no' => (int) $l['line_no'], 'amount_cents' => (int) $l['amount_cents']],
            (array) json_decode((string) ($ref['lines'] ?? '[]'), true)), '按行退款（MS2 推广单只有第 1 行）');
        $this->artisan('billing', 'billing:market-outbox');
        $this->assertSame(0, (int) $this->val('billing', "SELECT COUNT(*) FROM market_outbox WHERE ref_no = ? AND status <> 'DONE'", [$bno]), 'billing → market 回调全部投递成功');
        $this->assertSame('REJECTED', $this->val('market', 'SELECT status FROM mkm_campaigns WHERE campaign_no = ?', [$no]), '退款回调只确认，不改活动');
    }

    /** 组合 / 服务商品（没有安装包）：提审 → 人审 → 伙伴上架 */
    private function releasePackageless(int $pid, string $what): void
    {
        $this->ok($this->mkt('POST', "partner/products/{$pid}/submit", [], self::PARTNER, self::POP), $what.'提审');
        $this->pump();
        $rv = $this->one('market', 'SELECT id, status FROM mkl_reviews WHERE product_id = ? ORDER BY id DESC LIMIT 1', [$pid]);
        $this->assertNotNull($rv, $what.'有审核单');
        if ($rv['status'] !== 'APPROVED') {
            $ap = $this->adm('POST', 'reviews/'.$rv['id'].'/approve', ['note' => 'e2e'], 900);
            if ($ap[0] === 409) {
                $ap = $this->adm('POST', 'reviews/'.$rv['id'].'/approve', ['note' => 'e2e'], 901);
            }
            $this->assertSame(200, $ap[0], $what.'审核：'.json_encode($ap[1], JSON_UNESCAPED_UNICODE));
            $this->pump();
        }
        if ($this->val('market', 'SELECT status FROM mkt_products WHERE id = ?', [$pid]) !== 'ON_SALE') {
            $this->ok($this->mkt('POST', "partner/products/{$pid}/publish", [], self::PARTNER, self::POP), $what.'上架');
        }
        $this->assertSame('ON_SALE', $this->val('market', 'SELECT status FROM mkt_products WHERE id = ?', [$pid]));
    }
}

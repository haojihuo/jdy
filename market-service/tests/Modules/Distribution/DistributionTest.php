<?php

namespace Tests\Modules\Distribution;

use App\Modules\Distribution\Services\Distribution;
use App\Modules\Distribution\Services\Signer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Trade\BillingFake;
use Tests\TestCase;

/**
 * 官网 Q4 · 商品分销（product/29 J6；Q4-分销接口.md）：卖家比例设置（范围 / 越界 / 只对之后订单生效）、选品与链接（幂等、不能分销自己的、
 * 非正常伙伴不能分销）、落地与 30 天最后点击归因（篡改分销码 / 签名令牌、过期、停用、自买自返）、下单快照写进订单行并带给 billing、
 * 续费不归因、开关、统计与平台报表、跨伙伴不可见。
 */
class DistributionTest extends TestCase
{
    use BillingFake;

    /** @var array<int, array<string, mixed>> company_id → seller-context */
    private array $ctx = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = [
            50 => $this->partner(501, 'partner_admin'),
            60 => $this->partner(601, 'sales', '分销服务商甲'),
            70 => $this->partner(602, 'sales', '分销服务商乙'),
            80 => $this->partner(603, 'sales', '被冻结的服务商', ['PLATFORM_FROZEN']),
        ];
        Http::fake(function ($r) {
            if (str_contains($r->url(), 'partner.test') && str_contains($r->url(), 'seller-context')) {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                $c = $this->ctx[(int) ($q['company_id'] ?? 0)] ?? null;

                return $c === null ? Http::response(['code' => 'PARTNER_NOT_FOUND', 'message' => 'x'], 404) : Http::response(['code' => 'OK', 'data' => $c]);
            }

            return null;
        });
        $this->fakeServices();
    }

    private function partner(int $sid, string $role, string $name = '卖家', array $flags = []): array
    {
        return ['subject_id' => $sid, 'name' => $name, 'team_roles' => [$role], 'memberships' => [['id' => $sid * 10, 'role_code' => 'ISV', 'status' => 'ACTIVE', 'flags' => $flags]]];
    }

    /** 伙伴 501 的官网区块，标价 10000 */
    private function section(int $price = 10000, array $p = []): array
    {
        return $this->makeProduct($p + ['product_type' => 'TEMPLATE', 'template_subtype' => 'site_section', 'title' => '轮播区块', 'owner_partner_id' => 501, 'owner_company_id' => 50],
            ['list_price_cents' => $price]);
    }

    private function open(int $pid, int $pct = 25): void
    {
        $this->putJson("/api/v1/market/partner/distribution/settings/{$pid}", ['rate_pct' => $pct, 'enabled' => true], $this->gw(50))->assertOk();
    }

    private function linkFor(int $company, int $pid): array
    {
        return $this->postJson('/api/v1/market/partner/distribution/links', ['product_id' => $pid], $this->gw($company))->assertOk()->json('data');
    }

    private function land(int $company, string $code, int $uid = 10)
    {
        return $this->getJson('/api/v1/market/distribution/land?dist='.$code, $this->gw($company, $uid));
    }

    private function lineOf(string $no): object
    {
        return DB::table('mkt_order_lines')->where('order_no', $no)->orderBy('line_no')->first();
    }

    // ---------------- 卖家设置 ----------------

    public function test_seller_settings_scope_bounds_and_ownership(): void
    {
        [$pid] = $this->section();
        [$app] = $this->makeProduct(['owner_partner_id' => 501, 'owner_company_id' => 50]); // 普通应用：不在官网分销范围
        [$other] = $this->section(10000, ['owner_partner_id' => 777, 'owner_company_id' => 77, 'code' => 'com.x.other']);
        $this->getJson('/api/v1/market/partner/distribution/settings', $this->gw(50))->assertOk()->assertJsonPath('data.items.0.product_id', $pid)
            ->assertJsonCount(1, 'data.items');
        $this->putJson("/api/v1/market/partner/distribution/settings/{$pid}", ['rate_pct' => 31, 'enabled' => true], $this->gw(50))->assertStatus(422);
        $this->putJson("/api/v1/market/partner/distribution/settings/{$pid}", ['rate_pct' => 12.5, 'enabled' => true], $this->gw(50))->assertStatus(422);
        $this->putJson("/api/v1/market/partner/distribution/settings/{$app}", ['rate_pct' => 10, 'enabled' => true], $this->gw(50))->assertStatus(409)->assertJsonPath('code', 'DIST_NOT_ELIGIBLE');
        $this->putJson("/api/v1/market/partner/distribution/settings/{$other}", ['rate_pct' => 10, 'enabled' => true], $this->gw(50))->assertStatus(404);
        $this->putJson("/api/v1/market/partner/distribution/settings/{$pid}", ['rate_pct' => 30, 'enabled' => true], $this->gw(50))->assertOk()->assertJsonPath('data.rate_pct', 30);
        // 分销人（sales 角色）不能改别人的设置；不是伙伴的企业 404
        $this->putJson("/api/v1/market/partner/distribution/settings/{$pid}", ['rate_pct' => 1, 'enabled' => true], $this->gw(60, 10, 'member'))->assertStatus(403);
        $this->putJson("/api/v1/market/partner/distribution/settings/{$pid}", ['rate_pct' => 1, 'enabled' => true], $this->gw(60))->assertStatus(404);
        $this->getJson('/api/v1/market/partner/distribution/settings', $this->gw(5))->assertStatus(404);
        $this->assertSame(1, DB::table('mkt_dist_setting_logs')->where('product_id', $pid)->count());
        $this->assertSame(1, DB::table('mkt_audit_logs')->where('action', 'distribution.setting')->count());
        // 「官网建设」服务（按类目名认，类目 code 由 Q1 迁移建）可分销；普通实施服务不行
        $cat = (int) DB::table('mkt_categories')->insertGetId(['kind' => 'BACK', 'code' => 'q4.test.build', 'name' => '官网建设', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        [$svc] = $this->makeProduct(['product_type' => 'SERVICE', 'owner_partner_id' => 501, 'owner_company_id' => 50, 'back_category_id' => $cat]);
        [$impl] = $this->makeProduct(['product_type' => 'SERVICE', 'owner_partner_id' => 501, 'owner_company_id' => 50]);
        $this->assertTrue(Distribution::eligible(DB::table('mkt_products')->find($svc)));
        $this->assertFalse(Distribution::eligible(DB::table('mkt_products')->find($impl)));
        DB::table('mkt_products')->where('id', $impl)->update(['service_kind' => 'site_build']);
        $this->assertTrue(Distribution::eligible(DB::table('mkt_products')->find($impl)));
        // 平台官方商品永远不开
        [$official] = $this->makeProduct(['product_type' => 'TEMPLATE', 'template_subtype' => 'site_theme']);
        $this->assertFalse(Distribution::eligible(DB::table('mkt_products')->find($official)));
    }

    // ---------------- 选品、链接 ----------------

    public function test_catalog_links_idempotent_self_and_inactive_partner(): void
    {
        [$pid] = $this->section();
        [$closed] = $this->section(5000, ['code' => 'com.p.closed']);
        $this->open($pid);
        $this->getJson('/api/v1/market/partner/distribution/catalog', $this->gw(60))->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.rate_pct', 25)->assertJsonPath('data.items.0.my_link', null);
        // FD7：catalog / link 带 product_code（Q5 打开详情页用；product_id 照旧）
        $code = (string) \Illuminate\Support\Facades\DB::table('mkt_products')->where('id', $pid)->value('code');
        $this->assertNotSame('', $code);
        $this->getJson('/api/v1/market/partner/distribution/catalog', $this->gw(60))->assertJsonPath('data.items.0.product_code', $code)
            ->assertJsonPath('data.items.0.product_id', $pid);
        $l1 = $this->linkFor(60, $pid);
        $this->assertSame($code, $l1['product_code']);
        $this->assertSame($pid, $l1['product_id']);
        $this->assertTrue(Signer::validCode($l1['code']));
        $this->assertStringEndsWith('/app-market/product/'.$pid.'?dist='.$l1['code'], $l1['url']);
        $this->assertSame('分销服务商甲', $l1['poster']['distributor_name']);
        $this->assertSame($l1['id'], $this->linkFor(60, $pid)['id']); // 幂等
        $this->getJson('/api/v1/market/partner/distribution/catalog', $this->gw(60))->assertJsonPath('data.items.0.my_link.id', $l1['id']);
        // 卖家自己不能分销；没开分销的商品不能生成；被冻结的伙伴不能分销
        $this->postJson('/api/v1/market/partner/distribution/links', ['product_id' => $pid], $this->gw(50))->assertStatus(409)->assertJsonPath('code', 'DIST_SELF');
        $this->getJson('/api/v1/market/partner/distribution/catalog', $this->gw(50))->assertJsonPath('data.total', 0);
        $this->postJson('/api/v1/market/partner/distribution/links', ['product_id' => $closed], $this->gw(60))->assertStatus(409)->assertJsonPath('code', 'DIST_NOT_OPEN');
        $this->postJson('/api/v1/market/partner/distribution/links', ['product_id' => $pid], $this->gw(80))->assertStatus(403)->assertJsonPath('code', 'PARTNER_NOT_ACTIVE');
        $this->postJson('/api/v1/market/partner/distribution/links', ['product_id' => $pid], $this->gw(5))->assertStatus(404);
        // 跨伙伴：乙看不到甲的链接
        $this->getJson('/api/v1/market/partner/distribution/links', $this->gw(70))->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/v1/market/partner/distribution/links', $this->gw(60))->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.product_code', $code);
    }

    // ---------------- 归因与下单快照 ----------------

    public function test_attribution_last_click_and_order_snapshot_sent_to_billing(): void
    {
        [$pid, $sku] = $this->section();
        $this->open($pid, 25);
        $a = $this->linkFor(60, $pid);
        $b = $this->linkFor(70, $pid);
        // 篡改分销码（改一位）→ 不归因、不报细节
        $bad = substr($a['code'], 0, 15).($a['code'][15] === 'a' ? 'b' : 'a');
        $this->land(5, $bad)->assertOk()->assertJsonPath('data.attributed', false);
        $this->assertSame(0, DB::table('mkt_dist_attributions')->count());
        // 先点甲、再点乙 → 最后点击 = 乙
        $this->land(5, $a['code'])->assertOk()->assertJsonPath('data.attributed', true)->assertCookie('jdy2_dist', null, false);
        $this->travel(1)->minutes();
        $this->land(5, $b['code'])->assertOk()->assertJsonPath('data.attributed', true);
        $this->land(5, $b['code']); // 10 分钟内重复点击只算一次
        $this->assertSame(1, (int) DB::table('mkt_dist_links')->where('id', $b['id'])->value('clicks'));
        $no = $this->buy(5, [['sku_id' => $sku]]);
        $l = $this->lineOf($no);
        $this->assertSame([602, 2500, $b['id']], [(int) $l->distributor_partner_id, (int) $l->dist_rate_bp, (int) $l->dist_link_id]);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/billing/market/orders') && ($r['lines'][0]['distributor_partner_id'] ?? null) === 602
            && $r['lines'][0]['dist_rate_bp'] === 2500 && $r['lines'][0]['product_kind'] === 'TEMPLATE:site_section' && $r['lines'][0]['owner_type'] === 'PARTNER');
        // 卖家改比例：只影响之后的订单
        $this->open($pid, 10);
        $this->assertSame(2500, (int) $this->lineOf($no)->dist_rate_bp);
        $this->land(6, $a['code']);
        $no2 = $this->buy(6, [['sku_id' => $sku]]);
        $this->assertSame([601, 1000], [(int) $this->lineOf($no2)->distributor_partner_id, (int) $this->lineOf($no2)->dist_rate_bp]);
        // 统计（已付才算）
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'ref_id' => $no, 'status' => 'PAID'])->assertOk();
        $this->getJson('/api/v1/market/partner/distribution/stats', $this->gw(70))->assertOk()->assertJsonPath('data.orders', 1)
            ->assertJsonPath('data.clicks', 1)->assertJsonPath('data.paid_cents', (int) $l->pay_cents);
        $this->getJson('/api/v1/market/partner/distribution/orders', $this->gw(70))->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.order_no', $no)->assertJsonMissingPath('data.items.0.company_id');
        $this->getJson('/api/v1/market/partner/distribution/orders', $this->gw(60))->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/v1/market/admin/distribution/report', $this->admin())->assertOk()->assertJsonPath('data.totals.orders', 1)
            ->assertJsonPath('data.by_distributor.0.id', 602);
        $this->getJson('/api/v1/market/admin/distribution/lines', $this->admin())->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/v1/market/admin/distribution/report', $this->gw(5))->assertStatus(403);
    }

    public function test_signed_token_public_land_touch_and_tamper(): void
    {
        [$pid, $sku] = $this->section();
        $this->open($pid);
        $a = $this->linkFor(60, $pid);
        // 未登录：只认网关口令，发令牌，不记归因
        $this->getJson('/api/v1/market/public/distribution/land?dist='.$a['code'], ['X-Market-Gateway-Token' => 'nope'])->assertStatus(403);
        $tok = $this->getJson('/api/v1/market/public/distribution/land?dist='.$a['code'], ['X-Market-Gateway-Token' => 'test-gateway-token'])
            ->assertOk()->assertJsonPath('data.attributed', false)->json('data.token');
        $this->assertSame(0, DB::table('mkt_dist_attributions')->count());
        // 篡改令牌：改商品号 / 改时间 / 改签名 都不认
        [$v, $code, $p, $ts, $sig] = explode('.', $tok);
        foreach (["$v.$code.".($p + 1).".$ts.$sig", "$v.$code.$p.".($ts + 1).".$sig", "$v.$code.$p.$ts.".str_repeat('0', 32)] as $forged) {
            $this->postJson('/api/v1/market/distribution/touch', ['token' => $forged], $this->gw(5))->assertOk()->assertJsonPath('data.attributed', false);
        }
        // 过期令牌（31 天前签的）不认
        $old = Signer::token($a['code'], $pid, now()->subDays(31)->getTimestamp());
        $this->postJson('/api/v1/market/distribution/touch', ['token' => $old], $this->gw(5))->assertOk()->assertJsonPath('data.attributed', false);
        // 登录后换成归因；分销人自己的企业不算
        $this->postJson('/api/v1/market/distribution/touch', ['token' => $tok], $this->gw(5))->assertOk()->assertJsonPath('data.attributed', true);
        $this->postJson('/api/v1/market/distribution/touch', ['token' => $tok], $this->gw(60))->assertOk()->assertJsonPath('data.attributed', false);
        $no = $this->buy(5, [['sku_id' => $sku]]);
        $this->assertSame(601, (int) $this->lineOf($no)->distributor_partner_id);
        // 下单请求体带 dist_token 也行
        $q = $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sku]]], $this->gw(7))->assertOk()->json('data');
        $no7 = $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token'], 'dist_token' => $tok], $this->gw(7))->assertOk()->json('data.order_no');
        $this->assertSame(601, (int) $this->lineOf($no7)->distributor_partner_id);
    }

    public function test_self_purchase_expired_disabled_and_switch(): void
    {
        [$pid, $sku] = $this->section();
        $this->open($pid);
        $a = $this->linkFor(60, $pid);
        // 分销人企业自己点自己的链接：不归因
        $this->land(60, $a['code'])->assertOk()->assertJsonPath('data.attributed', false);
        // 过期（30 天后）不归因
        $this->land(5, $a['code'])->assertJsonPath('data.attributed', true);
        $this->travel(31)->days();
        $no = $this->buy(5, [['sku_id' => $sku]]);
        $this->assertNull($this->lineOf($no)->distributor_partner_id);
        // 平台停用链接：之后不归因
        $this->land(6, $a['code'])->assertJsonPath('data.attributed', true);
        $this->postJson("/api/v1/market/admin/distribution/links/{$a['id']}/disable", [], $this->admin())->assertStatus(422);
        $this->postJson("/api/v1/market/admin/distribution/links/{$a['id']}/disable", ['reason' => '刷单'], $this->admin())->assertOk();
        $no6 = $this->buy(6, [['sku_id' => $sku]]);
        $this->assertNull($this->lineOf($no6)->distributor_partner_id);
        $this->land(8, $a['code'])->assertJsonPath('data.attributed', false);
        // 卖家关掉分销：已归因的也不写
        DB::table('mkt_dist_links')->where('id', $a['id'])->update(['status' => 'ACTIVE']);
        $this->land(9, $a['code'])->assertJsonPath('data.attributed', true);
        $this->putJson("/api/v1/market/partner/distribution/settings/{$pid}", ['rate_pct' => 25, 'enabled' => false], $this->gw(50))->assertOk();
        $this->assertNull($this->lineOf($this->buy(9, [['sku_id' => $sku]]))->distributor_partner_id);
        // 总开关
        $this->open($pid);
        config(['market_distribution.enabled' => false]);
        $this->land(11, $a['code'])->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
        DB::table('mkt_dist_attributions')->insert(['company_id' => 12, 'product_id' => $pid, 'link_id' => $a['id'], 'distributor_partner_id' => 601, 'user_id' => 10, 'via' => 'LOGIN',
            'clicked_at' => now(), 'expires_at' => now()->addDays(30), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull($this->lineOf($this->buy(12, [['sku_id' => $sku]]))->distributor_partner_id);
    }

    /** F3（E07 P2-13）：卖家企业经第三方分销链接买自己的商品，不归因、不写分销快照 */
    public function test_seller_buying_own_product_via_others_link_is_not_attributed(): void
    {
        [$pid, $sku] = $this->section();
        $this->open($pid);
        $a = $this->linkFor(60, $pid);
        $this->land(50, $a['code'])->assertOk()->assertJsonPath('data.attributed', false);
        $this->assertSame(['attributed' => false, 'reason' => 'own_product'], app(Distribution::class)->attribute(DB::table('mkt_dist_links')->where('id', $a['id'])->first(), 50, 10, time(), 'LOGIN'));
        $this->assertSame(0, DB::table('mkt_dist_attributions')->where('company_id', 50)->count());
        // 即便库里已有归因（比如旧数据），下单也不写分销人
        DB::table('mkt_dist_attributions')->insert(['company_id' => 50, 'product_id' => $pid, 'link_id' => $a['id'], 'distributor_partner_id' => 601, 'user_id' => 10, 'via' => 'LOGIN',
            'clicked_at' => now(), 'expires_at' => now()->addDays(30), 'created_at' => now(), 'updated_at' => now()]);
        // 卖家企业现在不能买自己的商品（M1 §9），正常下单走不到这里
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sku]]], $this->gw(50))->assertStatus(409)->assertJsonPath('data.state', 'OWN_PRODUCT');
        // 分销自己的防线仍在：拿别家的订单当作企业 50 的来盖章，也不写分销人
        $l = $this->lineOf($this->buy(13, [['sku_id' => $sku]]));
        app(Distribution::class)->stampOrder((int) $l->order_id, 50, 10, 'NEW');
        $this->assertNull(DB::table('mkt_order_lines')->where('id', $l->id)->value('distributor_partner_id'));
    }

    public function test_estimate_matches_billing_order_and_rounding(): void
    {
        // 结算基数 10013、平台抽成 20% → P = 2003（2002.6 四舍五入）、N = 8010；25% → 2002.5 → 2003
        $this->assertSame(2003, Distribution::estimate(10013, 2000, 2500));
        $this->assertSame(0, Distribution::estimate(0, 2000, 2500));
        $this->assertSame(3000, Distribution::estimate(10000, 0, 3000));
    }
}

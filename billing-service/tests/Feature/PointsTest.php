<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 统一点数（product/44；交接单 product/billing-handoff/PT-统一点数.md）：
 * 月送 + 加购批次、按动作冻结 / 结算 / 退回、重试只扣一次、价格锁定、调价规矩、老计量项折点、自动续点、越权、服务商代买、迁移。
 */
class PointsTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $attr = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['points.enabled' => true, 'billing.partner.service_url' => 'http://partner.test', 'billing.partner.internal_token' => 'pt']);
        Http::fake([
            'partner.test/api/v1/internal/partner/commission/attribution*' => function ($req) {
                parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);

                return Http::response(['code' => 'OK', 'data' => $this->attr[(int) ($q['company_id'] ?? 0)] ?? ['attributed' => false, 'reason' => 'no_binding']]);
            },
            '*' => Http::response(['code' => 'OK']),
        ]);
    }

    private function hold(int $cid, string $action, float $units, string $key, array $extra = [], int $user = 0): TestResponse
    {
        $h = $this->internal($cid);
        $h['X-User-Id'] = (string) $user;

        return $this->postJson('/api/v1/internal/billing/points/hold', ['action' => $action, 'units' => $units, 'idempotency_key' => $key] + $extra, $h);
    }

    private function settle(int $cid, int $holdId, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/internal/billing/points/settle', ['hold_id' => $holdId] + $extra, $this->internal($cid));
    }

    private function available(int $cid): int
    {
        return (int) $this->getJson('/api/v1/internal/billing/entitlements/'.$cid, $this->internal($cid))->json('data.meters.points.available');
    }

    private function pointsPack(int $cid, int $total, string $expires): int
    {
        return DB::table('pack_instances')->insertGetId([
            'company_id' => $cid, 'pack_code' => 'PACK_PTS_500', 'meter_key' => 'points', 'total' => $total, 'used' => 0, 'source' => 'GRANT',
            'starts_at' => now()->subDay(), 'expires_at' => now()->modify($expires), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_monthly_gift_follows_the_edition_and_resets_each_month(): void
    {
        $this->putOn(5, 'FREE', null);
        $this->putOn(6, 'BASIC');
        $this->putOn(7, 'PRO');
        $this->putOn(8, 'FLAGSHIP', '+300 days', 'YEAR');
        $this->assertSame([100, 1000, 3000, 10000], [$this->available(5), $this->available(6), $this->available(7), $this->available(8)]);

        $h = $this->hold(5, 'ai_report', 1, 'r1')->assertOk()->assertJsonPath('data.points', 5);
        $this->settle(5, $h->json('data.hold_id'))->assertOk()->assertJsonPath('data.charged', 5);
        $this->assertSame(95, $this->available(5));

        // 下个月：月送重新给满（上个月没用完的不结转）
        $this->travel(32)->days();
        $this->assertSame(100, $this->available(5));
    }

    public function test_hold_settle_cancel_and_retries_charge_once(): void
    {
        $this->putOn(5, 'BASIC');
        $h = $this->hold(5, 'ai_build', 38, 'build-1', ['description' => 'AI 搭建《进销存》系统，38 张表单'])->assertOk()
            ->assertJsonPath('data.points', 76)->assertJsonPath('data.duplicate', false);
        $id = $h->json('data.hold_id');
        // 重发同一个冻结：同一笔
        $this->hold(5, 'ai_build', 38, 'build-1')->assertOk()->assertJsonPath('data.hold_id', $id)->assertJsonPath('data.duplicate', true);
        $this->assertSame(1000 - 76, $this->available(5));

        $this->settle(5, $id)->assertOk()->assertJsonPath('data.charged', 76)->assertJsonPath('data.duplicate', false);
        // 结算重试：只扣一次
        $this->settle(5, $id)->assertOk()->assertJsonPath('data.duplicate', true);
        $this->assertSame(924, $this->available(5));
        $this->assertSame(1, DB::table('point_events')->where('company_id', 5)->where('kind', 'CHARGE')->count());
        $ev = DB::table('point_events')->where('company_id', 5)->where('kind', 'CHARGE')->first();
        $this->assertSame('AI 搭建《进销存》系统，38 张表单', $ev->description);
        $this->assertSame('ai_build', $ev->action);
        $this->assertEquals(924, (float) $ev->balance_after);

        // 起步 20 点：5 张表单也收 20
        $this->hold(5, 'ai_build', 5, 'build-2')->assertOk()->assertJsonPath('data.points', 20);

        // 失败：全退，退回后不能再结算
        $f = $this->hold(5, 'ai_report', 1, 'rep-1')->assertOk();
        $this->postJson('/api/v1/internal/billing/points/cancel', ['hold_id' => $f->json('data.hold_id')], $this->internal(5))->assertOk()->assertJsonPath('data.released', true);
        $this->settle(5, $f->json('data.hold_id'))->assertStatus(409)->assertJsonPath('code', 'HOLD_NOT_ACTIVE');
        $this->assertSame(1, DB::table('point_events')->where('company_id', 5)->where('kind', 'RELEASE')->count());
        // 冻结已经结算过的不能再用同一个键冻结（防止跳过余额检查）
        $this->hold(5, 'ai_build', 38, 'build-1')->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
    }

    public function test_ask_long_text_adds_points_and_free_actions_hold_nothing(): void
    {
        $this->putOn(5, 'BASIC');
        $h = $this->hold(5, 'ai_ask', 1, 'ask-1', ['hold_points' => 5])->assertOk()->assertJsonPath('data.points', 5);
        // 读写了 3.5 万字：超过 1 万的部分每 1 万字加 1 点 → 1 + 3
        $this->settle(5, $h->json('data.hold_id'), ['chars' => 35000])->assertOk()->assertJsonPath('data.charged', 4);
        $this->assertSame(996, $this->available(5));
        // 复测 M2：超长加点超过冻结量 → 按冻结量封顶（冻结 2 点，算出来 4 点，只扣 2）
        $h = $this->hold(5, 'ai_ask', 1, 'ask-2', ['hold_points' => 2])->assertOk();
        $this->settle(5, $h->json('data.hold_id'), ['chars' => 35000])->assertOk()->assertJsonPath('data.charged', 2);
        $this->assertSame(994, $this->available(5));

        $this->hold(5, 'free_docgen', 1, 'free-1')->assertOk()->assertJsonPath('data.free', true)->assertJsonPath('data.hold_id', null);
        $this->hold(5, 'no_such_action', 1, 'x')->assertStatus(422)->assertJsonPath('code', 'UNKNOWN_ACTION');
    }

    public function test_order_is_monthly_first_then_packs_soonest_expiry_and_packs_outlive_the_plan(): void
    {
        $this->putOn(5, 'BASIC');
        $late = $this->pointsPack(5, 500, '+300 days');
        $soon = $this->pointsPack(5, 300, '+10 days');
        $this->assertSame(1800, $this->available(5));

        $h = $this->hold(5, 'ai_build', 600, 'big')->assertOk()->assertJsonPath('data.points', 1200);
        $this->settle(5, $h->json('data.hold_id'))->assertOk();
        $this->assertSame(200, (int) DB::table('pack_instances')->where('id', $soon)->value('used'));
        $this->assertSame(0, (int) DB::table('pack_instances')->where('id', $late)->value('used'));

        // 套餐到期降到免费版：加购的点照样能用（本月套餐部分已经用超了免费版的 100，只剩两个包里的 100 + 500）
        $this->putOn(5, 'FREE', null);
        $this->assertSame(100 + 500, $this->available(5));
    }

    public function test_price_is_locked_at_hold_time_and_raises_need_30_days_notice(): void
    {
        $this->putOn(5, 'BASIC');
        $h = $this->hold(5, 'page_assist', 1, 'pa-1')->assertOk()->assertJsonPath('data.points', 50);

        // 涨价立刻生效：拒
        $this->postJson('/api/v1/billing/admin/points/prices', ['action' => 'page_assist', 'points' => 80], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'RAISE_NEEDS_NOTICE');
        // 31 天后生效：可以，现在仍是旧价
        $p = $this->postJson('/api/v1/billing/admin/points/prices', ['action' => 'page_assist', 'points' => 80, 'effective_at' => now()->addDays(31)->toIso8601String()], $this->admin())->assertOk();
        $this->hold(5, 'page_assist', 1, 'pa-2')->assertOk()->assertJsonPath('data.points', 50);
        // 同一个动作只能有一条待生效的调价；撤销后可以降价并立刻生效
        $this->postJson('/api/v1/billing/admin/points/prices', ['action' => 'page_assist', 'points' => 20], $this->admin())->assertStatus(409);
        $this->postJson('/api/v1/billing/admin/points/prices/'.$p->json('data.id').'/cancel', [], $this->admin())->assertOk();
        $this->postJson('/api/v1/billing/admin/points/prices', ['action' => 'page_assist', 'points' => 20], $this->admin())->assertOk();
        $this->hold(5, 'page_assist', 1, 'pa-3')->assertOk()->assertJsonPath('data.points', 20);

        // 价格锁定：降价前冻结的那一单按冻结时的 50 结算
        $this->settle(5, $h->json('data.hold_id'))->assertOk()->assertJsonPath('data.charged', 50);
        // 新动作可以立刻上架
        $this->postJson('/api/v1/billing/admin/points/prices', ['action' => 'new_thing', 'name' => '新功能', 'points' => 3], $this->admin())->assertOk();
        $this->getJson('/api/v1/billing/points/prices', $this->gw(5))->assertOk()->assertJsonFragment(['action' => 'new_thing']);
    }

    public function test_legacy_meters_are_charged_in_points(): void
    {
        $this->putOn(5, 'BASIC');
        // 文字识别：各服务原样报 ocr_calls，billing 折成 5 点
        $r = $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ocr_calls', 'qty' => 1, 'idempotency_key' => 'ocr-1'], $this->internal(5))->assertOk()
            ->assertJsonPath('data.granted', 5);
        $this->assertSame('points', DB::table('reservations')->where('id', $r->json('data.reservation_id'))->value('meter_key'));
        $this->commit(5, 'ocr_calls', 1, 'ocr-1c', ['reservation_id' => $r->json('data.reservation_id')])->assertOk();
        $this->assertSame(995, $this->available(5));
        // 语音按分钟：半分钟 + 半分钟 = 1 点
        $this->postJson('/api/v1/internal/billing/commit', ['meter' => 'asr_minutes', 'qty' => '0.5', 'idempotency_key' => 'asr-1'], $this->internal(5))->assertOk();
        $this->postJson('/api/v1/internal/billing/commit', ['meter' => 'asr_minutes', 'qty' => '0.5', 'idempotency_key' => 'asr-2'], $this->internal(5))->assertOk();
        $this->assertSame(994, $this->available(5));
        // 权益快照里的老计量项按点数折算
        $e = $this->getJson('/api/v1/internal/billing/entitlements/5', $this->internal(5))->assertOk();
        $this->assertSame(intdiv(994, 50), $e->json('data.meters.page_assist_runs.available'));
        $this->assertSame(994, $e->json('data.meters.asr_minutes.available'));
        $this->assertSame(-1, $e->json('data.meters.ai_points.limit'));
        // 不扣点的动作：上限换成防滥用上限
        $this->assertSame(20000, $e->json('data.meters.docgen_docs.limit'));

        // 算力点只记账不限：免费版一次记 5000 也不拒、不动点数
        $this->putOn(6, 'FREE', null);
        $this->commit(6, 'ai_points', 5000, 'ai-1', ['strict' => true])->assertOk();
        $this->assertSame(100, $this->available(6));
        // 事后从算力点账另扣的映射（第二轮起默认关：官网、隐患识别都自己先冻结）。机制还在，打开后：
        config(['points.ai_points_actions' => ['ref_type' => ['site_ai_draft' => 'site_draft', 'site_ai_rewrite' => 'site_rewrite'], 'model' => ['hazard-api' => 'hazard']]]);
        // 官网 AI 起稿（ai-service 记成 ai_points + ref_type site_ai_draft）：另扣 10 点，重试只扣一次
        $this->commit(6, 'ai_points', 30, 'site-1', ['ref_type' => 'site_ai_draft'])->assertOk();
        $this->commit(6, 'ai_points', 30, 'site-1', ['ref_type' => 'site_ai_draft'])->assertOk()->assertJsonPath('data.duplicate', true);
        $this->assertSame(90, $this->available(6));
        // 隐患识别（模型 hazard-api）：5 点
        $this->commit(6, 'ai_points', 5, 'hz-1', ['ref_type' => 'tool_run', 'detail' => ['model' => 'hazard-api']])->assertOk();
        $this->assertSame(85, $this->available(6));

        // 点数不够：老计量项的检查 / 预留也按点数拒
        $this->postJson('/api/v1/internal/billing/check', ['meter' => 'page_assist_runs', 'qty' => 2], $this->internal(6))->assertStatus(402)->assertJsonPath('data.meter', 'points');
        $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'page_assist_runs', 'qty' => 2, 'idempotency_key' => 'pa'], $this->internal(6))->assertStatus(402);
    }

    public function test_mode_off_keeps_the_old_meters(): void
    {
        config(['points.enabled' => false]);
        $this->putOn(5, 'BASIC');
        $r = $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ocr_calls', 'qty' => 1, 'idempotency_key' => 'o'], $this->internal(5))->assertOk()->assertJsonPath('data.granted', 1);
        $this->assertSame('ocr_calls', DB::table('reservations')->where('id', $r->json('data.reservation_id'))->value('meter_key'));
        $e = $this->getJson('/api/v1/internal/billing/entitlements/5', $this->internal(5));
        $this->assertSame(2000, $e->json('data.meters.ai_points.limit'));
        $this->assertSame(500, $e->json('data.meters.docgen_docs.limit'));
    }

    public function test_not_enough_points_stops_only_the_action_and_auto_topup_buys_a_pack(): void
    {
        $this->putOn(5, 'FREE', null);
        $this->hold(5, 'page_assist', 3, 'big')->assertStatus(402)->assertJsonPath('code', 'QUOTA_EXCEEDED')->assertJsonPath('data.meter', 'points');
        $this->assertSame(0, DB::table('point_events')->where('company_id', 5)->where('kind', 'HOLD')->count());

        // 打开自动续点，但余额不够：仍 402，并提醒管理员
        $this->putJson('/api/v1/billing/points/settings', ['auto_topup' => true], $this->gw(5))->assertOk();
        $this->hold(5, 'page_assist', 3, 'big2')->assertStatus(402);
        $this->assertTrue(DB::table('alerts')->where('company_id', 5)->where('type', 'POINTS_TOPUP_FAILED')->exists());

        // 充值后：自动买 500 点包（50 元），再冻结（失败后退避 10 分钟）
        $this->fund(5, 10000);
        $this->travel(11)->minutes();
        $this->hold(5, 'page_assist', 3, 'big3')->assertOk()->assertJsonPath('data.points', 150);
        $this->assertSame(1, DB::table('point_events')->where('company_id', 5)->where('kind', 'TOPUP')->count());
        $this->assertSame(500, (int) DB::table('pack_instances')->where('company_id', 5)->where('meter_key', 'points')->value('total'));
        $this->assertSame(5000, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $this->assertSame(100 + 500 - 150, $this->available(5));
        // 余额提醒：剩下不到 20% 时记一条（月送 100 + 包 500 的 20% = 120；这时剩 450 − 350 = 100）
        $h = $this->hold(5, 'page_assist', 7, 'big4');
        $h->assertOk();
        $this->settle(5, $h->json('data.hold_id'))->assertOk();
        $this->assertTrue(DB::table('alerts')->where('company_id', 5)->where('type', 'POINTS_LOW')->exists());
    }

    public function test_free_edition_can_buy_points_packs_and_they_last_12_months(): void
    {
        $this->putOn(5, 'FREE', null);
        $this->fund(5, 20000);
        $q = $this->postJson('/api/v1/billing/quote', ['type' => 'PACK', 'sku_code' => 'PACK_PTS_2000'], $this->gw(5))->assertOk();
        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q->json('data.quote_id')], $this->gw(5))->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => true], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'PAID');
        $p = DB::table('pack_instances')->where('company_id', 5)->where('meter_key', 'points')->first();
        $this->assertSame(2000, (int) $p->total);
        $this->assertTrue(\Illuminate\Support\Carbon::parse($p->expires_at)->gt(now()->addMonths(11)));
        $o = $this->getJson('/api/v1/billing/points/overview', $this->gw(5))->assertOk();
        $o->assertJsonPath('data.available', 2100)->assertJsonPath('data.monthly.limit', 100)->assertJsonPath('data.packs.0.remaining', 2000);
        $this->getJson('/api/v1/billing/points/events', $this->gw(5))->assertOk()->assertJsonPath('data.items.0.kind', 'PURCHASE');
    }

    public function test_companies_only_see_and_spend_their_own_points(): void
    {
        $this->putOn(5, 'BASIC');
        $this->putOn(6, 'BASIC');
        $h = $this->hold(5, 'ai_report', 1, 'a', [], 11)->assertOk();
        // 别的企业拿着冻结号结算 / 退回：找不到
        $this->settle(6, $h->json('data.hold_id'))->assertStatus(404);
        $this->postJson('/api/v1/internal/billing/points/cancel', ['hold_id' => $h->json('data.hold_id')], $this->internal(6))->assertStatus(404);
        $this->settle(5, $h->json('data.hold_id'))->assertOk();
        $h2 = $this->hold(5, 'ai_report', 1, 'b', [], 12)->assertOk();
        $this->settle(5, $h2->json('data.hold_id'))->assertOk();

        // 企业端明细只看自己企业；请求里带别的企业号没用（企业号只认网关上下文）
        $this->getJson('/api/v1/billing/points/events?company_id=5', $this->gw(6))->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/v1/billing/points/events', $this->gw(5))->assertOk()->assertJsonPath('data.total', 2);
        // 没有财务权限的成员只看自己的
        $this->getJson('/api/v1/billing/points/events', $this->gw(5, 11, 'member'))->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.user_id', 11);
        // 自动续点只有超管能开；平台后台要平台管理员
        $this->putJson('/api/v1/billing/points/settings', ['auto_topup' => true], $this->gw(5, 11, 'admin'))->assertStatus(403);
        $this->getJson('/api/v1/billing/admin/points/prices', $this->gw(5))->assertStatus(403);
        $this->putJson('/api/v1/billing/admin/points/monthly', ['items' => [['edition_code' => 'FREE', 'points' => 999]]], $this->gw(5))->assertStatus(403);
        // 内部接口要口令
        $this->assertContains($this->postJson('/api/v1/internal/billing/points/hold', ['action' => 'ai_ask', 'idempotency_key' => 'z'], ['X-Company-Id' => '5'])->status(), [401, 403]);
    }

    public function test_platform_edits_monthly_points_and_packs(): void
    {
        $this->putOn(5, 'BASIC');
        $this->putJson('/api/v1/billing/admin/points/monthly', ['items' => [['edition_code' => 'BASIC', 'points' => 1500]]], $this->admin())->assertOk();
        $this->assertSame(1500, $this->available(5));
        $this->putJson('/api/v1/billing/admin/points/packs', ['items' => [['code' => 'PACK_PTS_500', 'name' => '点数包 500 点', 'points' => 500, 'price_cents' => 4500, 'status' => 1]]], $this->admin())->assertOk();
        $this->assertSame(4500, (int) DB::table('packs')->where('code', 'PACK_PTS_500')->value('price_cents'));
        // 不能把别的资源包改成点数包
        $this->putJson('/api/v1/billing/admin/points/packs', ['items' => [['code' => 'PACK_STORAGE_50G', 'name' => 'x', 'points' => 1, 'price_cents' => 1, 'status' => 1]]], $this->admin())->assertStatus(409);
        $this->getJson('/api/v1/billing/admin/points/report', $this->admin())->assertOk();
    }

    public function test_partner_can_buy_points_only_for_its_own_customers(): void
    {
        $this->putOn(20, 'BASIC'); // 服务商企业
        $this->putOn(30, 'FREE', null); // 客户
        $this->putOn(31, 'FREE', null); // 别人的客户
        $this->fund(20, 100000);
        $this->attr[30] = ['attributed' => true, 'subject_id' => 501, 'partner_company_id' => 20, 'binding_id' => 1,
            'tier' => ['code' => 'BASIC', 'first_rate_bp' => 1, 'renew_rate_bp' => 1, 'app_rate_bp' => 1, 'source' => 'n1']];
        $this->attr[31] = ['attributed' => true, 'subject_id' => 502, 'partner_company_id' => 99, 'binding_id' => 2, 'tier' => ['code' => 'BASIC']];

        $this->postJson('/api/v1/billing/points/proxy-orders', ['customer_company_id' => 31, 'pack_code' => 'PACK_PTS_500', 'idempotency_key' => 'k1'], $this->gw(20))
            ->assertStatus(403)->assertJsonPath('code', 'NOT_YOUR_CUSTOMER');
        $this->postJson('/api/v1/billing/points/proxy-orders', ['customer_company_id' => 30, 'pack_code' => 'PACK_PTS_500', 'idempotency_key' => 'k1'], $this->gw(20, 11, 'member'))
            ->assertStatus(403);
        $r = $this->postJson('/api/v1/billing/points/proxy-orders', ['customer_company_id' => 30, 'pack_code' => 'PACK_PTS_500', 'qty' => 2, 'idempotency_key' => 'k1'], $this->gw(20))
            ->assertOk()->assertJsonPath('data.points', 1000)->assertJsonPath('data.amount_cents', 10000);
        // 重复提交：同一张单
        $this->postJson('/api/v1/billing/points/proxy-orders', ['customer_company_id' => 30, 'pack_code' => 'PACK_PTS_500', 'qty' => 2, 'idempotency_key' => 'k1'], $this->gw(20))
            ->assertOk()->assertJsonPath('data.order_no', $r->json('data.order_no'))->assertJsonPath('data.duplicate', true);
        $this->assertSame(90000, (int) DB::table('wallets')->where('company_id', 20)->value('cash_cents'));
        $this->assertSame(1100, $this->available(30));
        $this->assertSame(1000, $this->available(20));
        // 订单在付款的服务商名下（对账按付款方平），佣金来源按客户、按实付全额记 RESOURCE_PACK
        $o = DB::table('orders')->where('order_no', $r->json('data.order_no'))->first();
        $this->assertSame(20, (int) $o->company_id);
        $src = DB::table('commission_sources')->where('order_no', $o->order_no)->first();
        $this->assertSame([30, 'RESOURCE_PACK', 10000], [(int) $src->company_id, $src->revenue_type, (int) $src->base_cents]);
        $this->assertSame('服务商代买', DB::table('pack_instances')->where('order_no', $o->order_no)->value('remark'), '复测 L8：不露企业编号');
        $this->assertSame([], app(\App\Billing\Reconciler::class)->checkCompany(20));
        // 客户明细里看得到「服务商代买」
        $this->getJson('/api/v1/billing/points/events', $this->gw(30))->assertOk()->assertJsonPath('data.items.0.kind', 'PURCHASE');
    }

    public function test_platform_company_is_exempt_but_recorded(): void
    {
        $h = $this->hold(1, 'page_assist', 100, 'p')->assertOk()->assertJsonPath('data.points', 5000);
        $this->settle(1, $h->json('data.hold_id'))->assertOk();
        $this->assertTrue((bool) DB::table('point_events')->where('company_id', 1)->where('kind', 'CHARGE')->value('exempt'));
        $this->assertSame(-1, $this->available(1));
    }

    public function test_cost_feed_for_the_cost_calculator(): void
    {
        $this->putOn(5, 'BASIC');
        $h = $this->hold(5, 'ai_ask', 1, 'ask', ['request_id' => 'req-77'])->assertOk();
        $this->settle(5, $h->json('data.hold_id'))->assertOk();
        config(['points.cost_token' => 'test-cost-token']);
        $cost = ['X-Billing-Cost-Token' => 'test-cost-token'];
        // 公共内部口令进不来，口令不对也不行
        $this->getJson('/api/v1/internal/billing/points/feed?after_id=0', $this->internal(0))->assertStatus(403);
        $this->getJson('/api/v1/internal/billing/points/feed?after_id=0', ['X-Billing-Cost-Token' => 'nope'])->assertStatus(403);
        $this->postJson('/api/v1/internal/billing/points/costs', ['request_id' => 'req-77', 'cost_micros' => 1], $this->internal(0))->assertStatus(403);
        $feed = $this->getJson('/api/v1/internal/billing/points/feed?after_id=0', $cost)->assertOk();
        $feed->assertJsonPath('data.items.0.request_id', 'req-77')->assertJsonPath('data.items.0.action', 'ai_ask')->assertJsonPath('data.items.0.service', 'ai-service');
        $this->postJson('/api/v1/internal/billing/points/costs', ['request_id' => 'req-77', 'cost_micros' => 12000, 'detail' => ['model' => 'deepseek']], $cost)
            ->assertOk()->assertJsonPath('data.updated', 1);
        $this->getJson('/api/v1/billing/admin/points/report', $this->admin())->assertOk()->assertJsonPath('data.items.0.cost_micros', 12000);
    }

    public function test_cost_endpoints_refuse_everyone_when_no_cost_token_is_configured(): void
    {
        config(['points.cost_token' => '']);
        $this->getJson('/api/v1/internal/billing/points/feed', ['X-Billing-Cost-Token' => ''])->assertStatus(403);
        $this->getJson('/api/v1/internal/billing/points/feed', $this->internal(0))->assertStatus(403);
    }

    public function test_default_config_no_longer_charges_site_and_hazard_after_the_fact(): void
    {
        $this->putOn(6, 'BASIC');
        $this->commit(6, 'ai_points', 30, 'site-x', ['ref_type' => 'site_ai_draft'])->assertOk();
        $this->commit(6, 'ai_points', 5, 'hz-x', ['ref_type' => 'tool_run', 'detail' => ['model' => 'hazard-api']])->assertOk();
        $this->assertSame(1000, $this->available(6));
        // 官网 SEO 单列一个动作，ai_ask 说明写明含小工具
        $this->getJson('/api/v1/billing/points/prices', $this->gw(6))->assertOk()->assertJsonFragment(['action' => 'site_seo', 'points' => 1]);
        $this->assertStringContainsString('小工具每运行一次', (string) DB::table('point_prices')->where('action', 'ai_ask')->value('note'));
    }

    public function test_grant_command_gives_points_once_with_a_ledger_line(): void
    {
        $this->putOn(24, 'FREE', null);
        Artisan::call('billing:points-grant', ['company' => 24, 'points' => 20000, '--reason' => '测试发放', '--key' => 'test-24']);
        Artisan::call('billing:points-grant', ['company' => 24, 'points' => 20000, '--reason' => '测试发放', '--key' => 'test-24']);
        $this->assertSame(100 + 20000, $this->available(24));
        $ev = $this->getJson('/api/v1/billing/points/events', $this->gw(24))->assertOk()->json('data.items');
        $this->assertCount(1, $ev);
        $this->assertSame(['GRANT', '测试发放 +20000 点'], [$ev[0]['kind'], $ev[0]['description']]);
    }

    // ---------------- 复测修复（统一点数复测-20261217.md）----------------

    public function test_retest_m1_verification_sms_is_not_charged_but_normal_sms_is(): void
    {
        $this->putOn(5, 'FREE', null);
        $this->commit(5, 'sms', 1, 'v1', ['ref_type' => 'sms_verification'])->assertOk();
        $this->assertSame(100, $this->available(5));
        $this->assertSame(0, DB::table('point_events')->where('company_id', 5)->where('kind', 'CHARGE')->count());
        $this->assertSame(1, (int) DB::table('usage_ledger')->where('company_id', 5)->where('meter_key', 'sms')->sum('qty'), '条数照老计量项记（成本账）');
        $this->commit(5, 'sms', 1, 'n1', ['ref_type' => 'notice'])->assertOk();
        $this->assertSame(98, $this->available(5));
    }

    public function test_retest_m2_settle_never_exceeds_the_hold_and_l3_402_says_points(): void
    {
        $this->putOn(5, 'FREE', null);
        $h = $this->hold(5, 'ocr', 0.3, 'm2')->assertOk()->assertJsonPath('data.points', 2);
        $this->settle(5, $h->json('data.hold_id'), ['units' => 100])->assertOk()->assertJsonPath('data.charged', 2)->assertJsonPath('data.overflow', 0);
        $this->assertSame(98, $this->available(5));
        $this->assertSame(0, (int) DB::table('usage_ledger')->where('company_id', 5)->sum('overflow_qty'));
        // L3：402 里另给这次要多少点
        $this->hold(5, 'page_assist', 3, 'l3')->assertStatus(402)->assertJsonPath('data.points', 150);
    }

    public function test_retest_m5_failed_auto_topup_backs_off_and_does_not_pile_up_orders(): void
    {
        $this->putOn(5, 'FREE', null);
        $this->putJson('/api/v1/billing/points/settings', ['auto_topup' => true], $this->gw(5))->assertOk();
        for ($i = 0; $i < 4; $i++) {
            $this->hold(5, 'page_assist', 3, 'm5-'.$i)->assertStatus(402);
        }
        $this->assertSame(0, DB::table('orders')->where('company_id', 5)->count(), '余额不够不下单');
        $alert = DB::table('alerts')->where('company_id', 5)->where('type', 'POINTS_TOPUP_FAILED')->first();
        $this->assertStringContainsString('500 点', (string) ($alert->message ?? $alert->body ?? json_encode($alert, JSON_UNESCAPED_UNICODE)));
        $this->assertStringNotContainsString('PACK_PTS_500', json_encode($alert, JSON_UNESCAPED_UNICODE));
        // 退避期内（10 分钟）充了值也不再试；过了退避再试成功，并按缺口买够（缺 1050 点 → 3 个 500 点包）
        $this->fund(5, 100000);
        $this->hold(5, 'page_assist', 23, 'm5-a')->assertStatus(402);
        $this->travel(11)->minutes();
        $this->hold(5, 'page_assist', 23, 'm5-b')->assertOk()->assertJsonPath('data.points', 1150);
        $this->assertSame(1500, (int) DB::table('pack_instances')->where('company_id', 5)->where('meter_key', 'points')->sum('total'));
        // 每天最多失败 3 次：之后当天不再试
        $this->putOn(6, 'FREE', null);
        $this->putJson('/api/v1/billing/points/settings', ['auto_topup' => true], $this->gw(6))->assertOk();
        foreach ([0, 11, 22] as $m) {
            $this->travel($m === 0 ? 0 : 11)->minutes();
            $this->hold(6, 'page_assist', 3, 'f'.$m)->assertStatus(402);
        }
        $this->assertFalse(app(\App\Billing\Points\PointsTopup::class)->possible(6, 150));
    }

    public function test_retest_m5_pending_auto_topup_order_is_reused(): void
    {
        $this->putOn(5, 'FREE', null);
        $this->putJson('/api/v1/billing/points/settings', ['auto_topup' => true], $this->gw(5))->assertOk();
        $q = app(\App\Billing\OrderService::class)->quote(5, ['type' => 'PACK', 'sku_code' => 'PACK_PTS_500', 'qty' => 1], 0);
        $no = (string) app(\App\Billing\OrderService::class)->createOrder(5, (string) $q['quote_id'], 0)['order_no'];
        $this->fund(5, 10000);
        $this->hold(5, 'page_assist', 3, 'reuse')->assertOk();
        $this->assertSame(1, DB::table('orders')->where('company_id', 5)->count());
        $this->assertSame('PAID', DB::table('orders')->where('order_no', $no)->value('status'));
    }

    public function test_retest_m6_changing_the_unit_counts_as_a_raise(): void
    {
        $this->postJson('/api/v1/billing/admin/points/prices', ['action' => 'asr_minute', 'points' => 1, 'unit' => '秒'], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'RAISE_NEEDS_NOTICE');
        $this->postJson('/api/v1/billing/admin/points/prices', ['action' => 'asr_minute', 'points' => 1, 'unit' => '秒', 'effective_at' => now()->addDays(31)->toIso8601String()], $this->admin())->assertOk();
    }

    public function test_retest_m4_proxy_commission_counts_cash_only_and_l9_checks_binding_first(): void
    {
        $this->putOn(20, 'BASIC');
        $this->putOn(30, 'FREE', null);
        $this->fund(20, 0, 100000); // 服务商只有赠送金
        $this->attr[30] = ['attributed' => true, 'subject_id' => 501, 'partner_company_id' => 20, 'binding_id' => 1,
            'tier' => ['code' => 'BASIC', 'first_rate_bp' => 1, 'renew_rate_bp' => 1, 'app_rate_bp' => 1, 'source' => 'n1']];
        $r = $this->postJson('/api/v1/billing/points/proxy-orders', ['customer_company_id' => 30, 'pack_code' => 'PACK_PTS_500', 'idempotency_key' => 'g1'], $this->gw(20))->assertOk();
        $this->assertFalse(DB::table('commission_sources')->where('order_no', $r->json('data.order_no'))->exists(), '赠送金付的不算佣金');
        // L9：对平台企业（不是自己的客户）先报「不是你的客户」，不暴露企业类型
        $this->postJson('/api/v1/billing/points/proxy-orders', ['customer_company_id' => 1, 'pack_code' => 'PACK_PTS_500', 'idempotency_key' => 'p1'], $this->gw(20))
            ->assertStatus(403)->assertJsonPath('code', 'NOT_YOUR_CUSTOMER');
    }

    public function test_retest_l1_points_internal_routes_refuse_partner_and_market_tokens(): void
    {
        $this->putOn(5, 'FREE', null);
        foreach (['partner-service', 'market-service'] as $svc) {
            $this->postJson('/api/v1/internal/billing/points/hold', ['action' => 'ai_ask', 'units' => 1, 'idempotency_key' => 'l1'.$svc], $this->internal(5, $svc))->assertStatus(403);
        }
        $this->hold(5, 'ai_ask', 1, 'l1ok')->assertOk();
    }

    public function test_retest_l2_low_flag_matches_the_alert_and_l4_hides_abuse_caps(): void
    {
        $this->putOn(5, 'FREE', null);
        $this->pointsPack(5, 300, '+30 days');
        DB::table('pack_instances')->where('company_id', 5)->update(['used' => 300]); // 用完的包
        $this->pointsPack(5, 500, '+60 days');
        // 可用 100 + 500 = 600；总量口径 100 + 300 + 500 = 900，20% = 180 → 用掉 430 后剩 170，算「快用完」
        $h = $this->hold(5, 'page_assist', 8, 'l2')->assertOk();
        $this->settle(5, $h->json('data.hold_id'))->assertOk();
        $h = $this->hold(5, 'ai_report', 6, 'l2b')->assertOk();
        $this->settle(5, $h->json('data.hold_id'))->assertOk();
        $o = $this->getJson('/api/v1/billing/points/overview', $this->gw(5))->assertOk();
        $this->assertTrue((bool) $o->json('data.low'));
        $this->assertTrue(DB::table('alerts')->where('company_id', 5)->where('type', 'POINTS_LOW')->exists());
        // L4：企业端总览不再下发 docgen_docs / df_runs 这类防滥用上限
        $meters = $this->getJson('/api/v1/billing/overview', $this->gw(5))->assertOk()->json('data.meters');
        $this->assertArrayNotHasKey('docgen_docs', $meters);
        $this->assertArrayNotHasKey('df_runs', $meters);
        $this->assertArrayHasKey('points', $meters);
    }

    public function test_retest_l5_holds_from_last_month_still_count_and_l6_late_settle_charges(): void
    {
        $this->putOn(5, 'FREE', null);
        $this->pointsPack(5, 100, '+90 days');
        // 月底冻结 150 点（搭系统一天）
        $this->travelTo(now()->endOfMonth()->subHours(2));
        $h = $this->hold(5, 'page_assist', 3, 'l5', ['ttl_seconds' => 86400])->assertOk();
        $this->travelTo(now()->addHours(3)); // 进了下个月
        // 新月送 100 + 包 100 − 上月挂着的 150 = 50
        $this->assertSame(50, $this->available(5));
        $this->hold(5, 'page_assist', 2, 'l5b')->assertStatus(402);
        // L6：冻结超时退回后才做完 → 照样按冻结量补扣
        $this->travelTo(now()->addDay());
        Artisan::call('billing:settle');
        $this->assertSame('EXPIRED', DB::table('reservations')->where('id', $h->json('data.hold_id'))->value('status'));
        $this->settle(5, $h->json('data.hold_id'))->assertOk()->assertJsonPath('data.charged', 150);
        $this->assertSame(50, $this->available(5));
    }

    public function test_migration_converts_old_packs_by_paid_money(): void
    {
        $this->putOn(5, 'BASIC');
        $this->fund(5, 100000);
        config(['points.enabled' => false]);
        $q = $this->postJson('/api/v1/billing/quote', ['type' => 'PACK', 'sku_code' => 'PACK_AI_5K'], $this->gw(5))->assertOk();
        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q->json('data.quote_id')], $this->gw(5))->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk();
        DB::table('company_settings')->updateOrInsert(['company_id' => 5], ['overage_mode' => 'BALANCE', 'updated_at' => now(), 'created_at' => now()]);
        config(['points.enabled' => true]);

        Artisan::call('billing:points-migrate');
        $this->assertSame(0, DB::table('pack_instances')->where('meter_key', 'points')->count());
        Artisan::call('billing:points-migrate', ['--apply' => true]);
        Artisan::call('billing:points-migrate', ['--apply' => true]); // 重复跑不重复折
        // 199 元 ÷ 0.07 = 2842 点
        $this->assertSame([2842], DB::table('pack_instances')->where('meter_key', 'points')->pluck('total')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(5000, (int) DB::table('pack_instances')->where('meter_key', 'ai_points')->value('used'));
        $this->assertTrue((bool) DB::table('point_settings')->where('company_id', 5)->value('auto_topup'));
        $this->assertSame(0, (int) DB::table('packs')->where('code', 'PACK_AI_5K')->value('status'));
        $this->assertSame(1, (int) DB::table('packs')->where('code', 'PACK_PTS_500')->value('status'));
    }
}

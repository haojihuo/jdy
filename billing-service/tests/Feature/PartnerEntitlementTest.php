<?php

namespace Tests\Feature;

use App\Billing\Partner\GrantService;
use App\Billing\Reconciler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 合作伙伴体系（product/13 H5–H9）：权益加成合并、委托计费归属、沙箱、礼包 / 套餐券、钱包类型管理、邀约配额计量项。
 */
class PartnerEntitlementTest extends TestCase
{
    private function ih(): array
    {
        return $this->internal(0, 'partner-service') + ['X-User-Id' => '501'];
    }

    private function grant(int $cid, string $source, string $ref, array $items, ?string $until = null)
    {
        return $this->putJson('/api/v1/internal/billing/grants', ['company_id' => $cid, 'source' => $source, 'source_ref' => $ref, 'items' => $items, 'valid_until' => $until], $this->ih());
    }

    private function snap(int $cid)
    {
        return $this->getJson('/api/v1/internal/billing/entitlements/'.$cid, $this->internal($cid))->assertOk();
    }

    public function test_merge_algorithm_four_modes_and_multi_source(): void
    {
        // ADD：多来源之间取大，不相加
        $this->assertSame(200 + 500, GrantService::merge(200, [['mode' => 'ADD', 'value' => 300], ['mode' => 'ADD', 'value' => 500]]));
        $this->assertSame(-1, GrantService::merge(200, [['mode' => 'ADD', 'value' => -1]]));
        // MAX：取大
        $this->assertSame(200, GrantService::merge(200, [['mode' => 'MAX', 'value' => 100]]));
        $this->assertSame(800, GrantService::merge(200, [['mode' => 'MAX', 'value' => 100], ['mode' => 'MAX', 'value' => 800]]));
        // MIN（反向项，越小越宽松）：-1 忽略
        $this->assertSame(10, GrantService::merge(60, [['mode' => 'MIN', 'value' => 30], ['mode' => 'MIN', 'value' => 10], ['mode' => 'MIN', 'value' => -1]], true));
        // OR：功能开关
        $this->assertSame(1, GrantService::merge(0, [['mode' => 'OR', 'value' => 1]]));
        $this->assertSame(0, GrantService::merge(0, [['mode' => 'OR', 'value' => 0]]));
        // OVERRIDE 优先，多个取最宽松
        $this->assertSame(50, GrantService::merge(200, [['mode' => 'OVERRIDE', 'value' => 50], ['mode' => 'ADD', 'value' => 1000]]));
        $this->assertSame(90, GrantService::merge(200, [['mode' => 'OVERRIDE', 'value' => 50], ['mode' => 'OVERRIDE', 'value' => 90]]));
        // 不同方式各算候选，和版本值一起取最宽松
        $this->assertSame(700, GrantService::merge(200, [['mode' => 'ADD', 'value' => 500], ['mode' => 'MAX', 'value' => 600]]));
        $this->assertSame(-1, GrantService::merge(-1, [['mode' => 'MAX', 'value' => 5]]));
        $this->assertSame(7, GrantService::merge(7, []));
    }

    public function test_grants_apply_to_snapshot_and_check_but_not_exempt(): void
    {
        $this->snap(5)->assertJsonPath('data.meters.ai_points.limit', 200)->assertJsonPath('data.features.f_weboffice', 0)
            ->assertJsonPath('data.meters.partner_outreach_weekly.limit', 3);
        $this->grant(5, 'PARTNER', 'membership:1', ['ai_points' => ['value' => 300], 'f_weboffice' => ['value' => true], 'df_min_schedule_minutes' => ['value' => 10, 'mode' => 'MIN']])
            ->assertOk()->assertJsonCount(3, 'data.items');
        $this->grant(5, 'PARTNER', 'membership:2', ['ai_points' => ['value' => 500, 'mode' => 'ADD']])->assertOk();
        $this->grant(5, 'PARTNER', 'x', ['ai_points' => ['value' => 1, 'mode' => 'BOGUS']])->assertStatus(422)->assertJsonPath('code', 'INVALID_GRANT_MODE');

        $s = $this->snap(5)->assertJsonPath('data.meters.ai_points.limit', 700)->assertJsonPath('data.features.f_weboffice', 1)
            ->assertJsonPath('data.meters.df_min_schedule_minutes.limit', 10);
        $bd = $s->json('data.meters.ai_points.limit_breakdown');
        $this->assertSame(200, $bd['edition']);
        $this->assertCount(2, $bd['partner']);
        $this->postJson('/api/v1/internal/billing/check', ['meter' => 'f_weboffice'], $this->internal(5))->assertOk()->assertJsonPath('data.allowed', true);

        // 整组覆盖：items 里没有的项删掉
        $this->grant(5, 'PARTNER', 'membership:1', ['ai_points' => ['value' => 100]])->assertOk()->assertJsonCount(1, 'data.items');
        $this->snap(5)->assertJsonPath('data.features.f_weboffice', 0)->assertJsonPath('data.meters.ai_points.limit', 700);
        // 过期的不算
        $this->grant(5, 'PARTNER', 'membership:2', ['ai_points' => ['value' => 500]], now()->subDay()->toIso8601String())->assertOk();
        $this->snap(5)->assertJsonPath('data.meters.ai_points.limit', 300);
        $this->getJson('/api/v1/internal/billing/grants?company_id=5', $this->ih())->assertOk()->assertJsonCount(2, 'data.items');
        $this->deleteJson('/api/v1/internal/billing/grants', ['company_id' => 5, 'source' => 'PARTNER', 'source_ref' => 'membership:1'], $this->ih())->assertOk()->assertJsonPath('data.deleted', 1);
        $this->snap(5)->assertJsonPath('data.meters.ai_points.limit', 200);

        // 豁免企业（平台 / INTERNAL）：加成不改变任何值
        $this->putOn(8, 'INTERNAL', null);
        $before = $this->snap(8)->json('data');
        $this->grant(8, 'PARTNER', 'm', ['ai_points' => ['value' => 5, 'mode' => 'OVERRIDE'], 'f_weboffice' => ['value' => 0, 'mode' => 'OVERRIDE']])->assertOk();
        $this->grant(1, 'PARTNER', 'm', ['ai_points' => ['value' => 5, 'mode' => 'OVERRIDE']])->assertOk();
        $after = $this->snap(8)->json('data');
        $this->assertSame($before['meters']['ai_points']['limit'], $after['meters']['ai_points']['limit']);
        $this->assertSame(-1, $after['meters']['ai_points']['limit']);
        $this->assertSame(1, $after['features']['f_weboffice']);
        $this->snap(1)->assertJsonPath('data.meters.ai_points.limit', -1)->assertJsonPath('data.exempt', true);
        $this->postJson('/api/v1/internal/billing/check', ['meter' => 'f_weboffice'], $this->internal(8))->assertOk();
    }

    public function test_payer_company_id_ignored_without_delegate_header(): void
    {
        $this->commit(5, 'ai_points', 10, 'c1', ['payer_company_id' => 6])->assertOk()->assertJsonMissingPath('data.billed_company_id');
        $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ai_points', 'qty' => 5, 'idempotency_key' => 'r1', 'payer_company_id' => 6], $this->internal(5))->assertOk();
        $this->assertSame(0, DB::table('usage_ledger')->where('company_id', 6)->count());
        $this->assertSame(0, DB::table('reservations')->where('company_id', 6)->count());
        $this->assertSame(1, DB::table('usage_ledger')->where('company_id', 5)->count());
    }

    public function test_delegate_header_bills_payer_and_enforces_customer_cap(): void
    {
        config(['billing.partner.service_url' => 'http://partner.test']);
        Http::fake(['partner.test/api/v1/internal/partner/delegate-context*' => function ($req) {
            $isC = str_contains($req->url(), 'delegation_id=dlg-c');

            return Http::response(['code' => 'OK', 'data' => [
                'valid' => true, 'payer_company_id' => $isC ? 5 : 9, 'ai_payer' => $isC ? 'CUSTOMER' : 'PARTNER',
                'ai_cap_points' => 100, 'used_points' => 0,
            ]]);
        }]);
        // 服务商员工在客户企业 5 里干活，委托约定服务商（9）出 AI 点数
        $h = $this->internal(5) + ['X-Delegate-Id' => 'dlg-p'];
        $this->postJson('/api/v1/internal/billing/commit', ['meter' => 'ai_points', 'qty' => 30, 'idempotency_key' => 'd1', 'payer_company_id' => 777], $h)->assertOk()
            ->assertJsonPath('data.billed_company_id', 9)->assertJsonPath('data.attribution', 'DELEGATE');
        $this->assertDatabaseHas('usage_ledger', ['company_id' => 9, 'origin_company_id' => 5, 'delegation_id' => 'dlg-p']);
        $this->assertSame(0, DB::table('usage_ledger')->where('company_id', 5)->count());
        Http::assertSent(fn ($r) => str_contains($r->url(), 'delegation_id=dlg-p') && str_contains($r->url(), 'company_id=5'));

        // 客户自己出且上限 100：预留超了 402
        $hc = $this->internal(5) + ['X-Delegate-Id' => 'dlg-c'];
        $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ai_points', 'qty' => 80, 'idempotency_key' => 'rc1'], $hc)->assertOk();
        $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ai_points', 'qty' => 30, 'idempotency_key' => 'rc2'], $hc)->assertStatus(402)
            ->assertJsonPath('code', 'QUOTA_EXCEEDED')->assertJsonPath('data.reason', 'DELEGATION_AI_CAP');
        // 别的计量项不受上限影响
        $this->postJson('/api/v1/internal/billing/commit', ['meter' => 'messages', 'qty' => 1, 'idempotency_key' => 'm1'], $hc)->assertOk();
    }

    public function test_delegate_context_unavailable_falls_back_to_current_company_with_alert(): void
    {
        config(['billing.partner.service_url' => 'http://partner.test']);
        Http::fake(['partner.test/*' => Http::response('down', 500)]);
        $this->postJson('/api/v1/internal/billing/commit', ['meter' => 'ai_points', 'qty' => 3, 'idempotency_key' => 'f1', 'payer_company_id' => 9], $this->internal(5) + ['X-Delegate-Id' => 'dlg-x'])
            ->assertOk()->assertJsonPath('data.billed_company_id', 5)->assertJsonPath('data.attribution', 'DELEGATE_FALLBACK');
        $this->assertDatabaseHas('usage_ledger', ['company_id' => 5, 'delegation_id' => 'dlg-x']);
        $this->assertDatabaseHas('alerts', ['type' => 'DELEGATE_CONTEXT_UNAVAILABLE']);
        $this->assertSame(0, DB::table('usage_ledger')->where('company_id', 9)->count());
    }

    public function test_sandbox_company(): void
    {
        $this->putJson('/api/v1/internal/billing/sandbox-companies', ['sandbox_company_id' => 300, 'origin_company_id' => 5, 'payer_company_id' => 9, 'delegation_id' => 'dlg-s'], $this->ih())->assertOk();
        $this->snap(300)->assertJsonPath('data.edition', 'SANDBOX')->assertJsonPath('data.exempt', false)
            ->assertJsonPath('data.meters.max_cube_systems.limit', 20)->assertJsonPath('data.meters.partner_outreach_weekly.limit', 0);
        $this->assertSame('SKIPPED', DB::table('subscriptions')->where('company_id', 300)->value('upstream_sync_status'));
        // 沙箱企业的流量类用量改记到付款企业
        $this->commit(300, 'ai_points', 7, 's1')->assertOk()->assertJsonPath('data.billed_company_id', 9)->assertJsonPath('data.attribution', 'SANDBOX');
        $this->assertDatabaseHas('usage_ledger', ['company_id' => 9, 'origin_company_id' => 300]);
        // 平台企业列表默认不显示沙箱；沙箱企业不能下单买版本
        $ids = array_column($this->getJson('/api/v1/billing/admin/companies', $this->admin())->assertOk()->json('data.items'), 'company_id');
        $this->assertNotContains(300, $ids);
        $this->postJson('/api/v1/billing/quote', ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'], $this->gw(300))->assertStatus(409)->assertJsonPath('code', 'EDITION_NOT_CHANGEABLE');
        // 撤销后按自己记
        $this->deleteJson('/api/v1/internal/billing/sandbox-companies/300', [], $this->ih())->assertOk();
        $this->commit(300, 'ai_points', 1, 's2')->assertOk()->assertJsonMissingPath('data.billed_company_id');
    }

    public function test_gifts_coupons_and_revoke(): void
    {
        $g = fn (string $key, array $items, int $cid = 5) => $this->postJson('/api/v1/internal/billing/gifts', ['company_id' => $cid, 'idempotency_key' => $key, 'source_ref' => 'm:1', 'items' => $items], $this->ih());
        $r = $g('gift-1', [
            ['type' => 'METER_PACK', 'meter_key' => 'ai_points', 'amount' => 1000],
            ['type' => 'GIFT_CASH', 'amount_cents' => 5000],
            ['type' => 'TYPED_WALLET_GIFT', 'wallet_code' => 'PREPAID', 'amount_cents' => 3000],
            ['type' => 'EDITION_MONTHS', 'edition_code' => 'BASIC', 'months' => 2],
        ])->assertOk()->assertJsonPath('data.duplicate', false)->assertJsonPath('data.items.3.result', 'ASSIGNED');
        $g('gift-1', [['type' => 'GIFT_CASH', 'amount_cents' => 5000]])->assertOk()->assertJsonPath('data.duplicate', true)->assertJsonPath('data.gift_id', $r->json('data.gift_id'));
        $g('gift-1', [['type' => 'GIFT_CASH', 'amount_cents' => 1]], 6)->assertStatus(409);
        $g('gift-bad', [['type' => 'TYPED_WALLET_GIFT', 'wallet_code' => 'DEPOSIT', 'amount_cents' => 1]])->assertStatus(422)->assertJsonPath('code', 'INVALID_GIFT_ITEM');
        $this->assertSame('BASIC', DB::table('subscriptions')->where('company_id', 5)->value('edition_code'));
        $this->assertSame(5000, (int) DB::table('wallets')->where('company_id', 5)->value('gift_cents'));
        $this->assertSame(3000, (int) DB::table('typed_wallets')->where('company_id', 5)->where('wallet_code', 'PREPAID')->value('gift_cents'));
        $this->assertDatabaseHas('pack_instances', ['company_id' => 5, 'source' => 'PARTNER_GIFT', 'total' => 1000]);

        // 同版本 → 顺延；不同版本 → 发券
        $g('gift-2', [['type' => 'EDITION_MONTHS', 'edition_code' => 'BASIC', 'months' => 1]])->assertOk()->assertJsonPath('data.items.0.result', 'EXTENDED');
        $c = $g('gift-3', [['type' => 'EDITION_MONTHS', 'edition_code' => 'PRO', 'months' => 1]])->assertOk()->assertJsonPath('data.items.0.result', 'COUPON');
        $couponId = $c->json('data.items.0.coupon.id');
        $this->getJson('/api/v1/billing/coupons', $this->gw(5))->assertOk()->assertJsonPath('data.items.0.id', $couponId);

        // 用券升级到 PRO：付款后再顺延 1 个月，券变 USED，之后不能收回
        $this->fund(5, 1000000);
        $q = $this->postJson('/api/v1/billing/quote', ['type' => 'UPGRADE', 'sku_code' => 'PRO_MONTH', 'coupon_id' => $couponId], $this->gw(5))->assertOk();
        $this->assertSame(1, $q->json('data.breakdown.coupon.months'));
        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q->json('data.quote_id')], $this->gw(5))->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'PAID');
        $this->assertSame('USED', DB::table('edition_coupons')->where('id', $couponId)->value('status'));
        $this->deleteJson('/api/v1/internal/billing/coupons/'.$couponId, [], $this->ih())->assertStatus(409);
        $this->postJson('/api/v1/billing/quote', ['type' => 'RENEW', 'sku_code' => 'PRO_MONTH', 'coupon_id' => $couponId], $this->gw(5))->assertStatus(409)->assertJsonPath('code', 'COUPON_UNAVAILABLE');

        // 单独发券 + 收回
        $cid2 = $this->postJson('/api/v1/internal/billing/coupons', ['company_id' => 5, 'edition_code' => 'FLAGSHIP', 'months' => 1, 'idempotency_key' => 'cp1'], $this->ih())->assertOk()->json('data.id');
        $this->deleteJson('/api/v1/internal/billing/coupons/'.$cid2, [], $this->ih())->assertOk()->assertJsonPath('data.status', 'REVOKED');

        // A 包的形状：items[].ref / kind / item_code；按项收回
        $a = $g('gift:77', [['item_code' => 'G1', 'type' => 'GIFT_CASH', 'amount_cents' => 700], ['item_code' => 'G2', 'type' => 'METER_PACK', 'meter' => 'ai_points', 'amount' => 50],
            ['item_code' => 'G3', 'type' => 'EDITION_MONTHS', 'edition_code' => 'BASIC', 'months' => 1, 'voucher_validity_days' => 30]])->assertOk()
            ->assertJsonPath('data.items.0.kind', 'GIFT_CASH')->assertJsonPath('data.items.0.ref', 'gift:77@0')->assertJsonPath('data.items.0.item_code', 'G1')
            ->assertJsonPath('data.items.1.kind', 'PACK')->assertJsonPath('data.items.2.kind', 'COUPON');
        $this->assertSame((string) $a->json('data.items.2.coupon.id'), $a->json('data.items.2.ref'));
        $giftBefore = (int) DB::table('wallets')->where('company_id', 5)->value('gift_cents');
        $this->postJson('/api/v1/internal/billing/gifts/'.rawurlencode('gift:77@0').'/revoke', ['idempotency_key' => 'x'], $this->ih())->assertOk()
            ->assertJsonPath('data.status', 'PARTIAL')->assertJsonPath('data.items.0.revoked_cents', 700);
        $this->postJson('/api/v1/internal/billing/gifts/'.rawurlencode('gift:77@0').'/revoke', [], $this->ih())->assertOk()->assertJsonPath('data.duplicate', true);
        $this->assertSame($giftBefore - 700, (int) DB::table('wallets')->where('company_id', 5)->value('gift_cents'));
        $this->postJson('/api/v1/internal/billing/gifts/'.rawurlencode('gift:77@9').'/revoke', [], $this->ih())->assertStatus(404);
        $this->deleteJson('/api/v1/internal/billing/coupons/'.$a->json('data.items.2.ref'), [], $this->ih())->assertOk();

        // 收回礼包：赠送金、钱包赠送收回（礼包 gift-1）
        $this->postJson('/api/v1/internal/billing/gifts/gift-1/revoke', [], $this->ih())->assertOk();
        $this->assertSame(0, (int) DB::table('typed_wallets')->where('company_id', 5)->where('wallet_code', 'PREPAID')->value('gift_cents'));
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));
        $this->artisan('billing:reconcile')->assertExitCode(0);
    }

    public function test_wallet_types_admin_rules(): void
    {
        $this->postJson('/api/v1/billing/admin/wallet-types', [
            'code' => 'BAD1', 'name' => '坏', 'nature' => 'DEPOSIT', 'rules' => ['consumable' => true],
        ], $this->admin())->assertStatus(422)->assertJsonPath('code', 'WALLET_RULE_VIOLATION');
        $this->postJson('/api/v1/billing/admin/wallet-types', [
            'code' => 'MKT', 'name' => '市场基金', 'nature' => 'PREPAID', 'rules' => ['consumable' => true, 'withdraw_mode' => 'NONE', 'exit_mode' => 'TO_MAIN_CASH'],
        ], $this->admin())->assertOk()->assertJsonPath('data.code', 'MKT');
        $this->putJson('/api/v1/billing/admin/wallet-types/MKT', ['name' => '市场基金 2', 'enabled' => false], $this->admin())->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.status', 'DISABLED');
        // 平台配置页（J 包）用平铺字段 + 别名：penalizable / withdraw_targets / min_recharge_cents，双人项用业务名
        $j = $this->postJson('/api/v1/billing/admin/wallet-types', [
            'code' => 'BOND', 'name' => '质保金', 'nature' => 'DEPOSIT', 'status' => 'ACTIVE', 'consumable' => false, 'penalizable' => true,
            'withdraw_mode' => 'EXCESS_ONLY', 'withdraw_targets' => ['MAIN_CASH'], 'min_recharge_cents' => 5000, 'exit_mode' => 'MANUAL', 'dual_review' => ['WITHDRAW', 'PENALTY'],
        ], $this->admin())->assertOk()->assertJsonPath('data.penalizable', true)->assertJsonPath('data.rules.penaltyable', true)
            ->assertJsonPath('data.min_recharge_cents', 5000)->assertJsonPath('data.status', 'ACTIVE')->assertJsonPath('data.in_use', false);
        $this->putJson('/api/v1/billing/admin/wallet-types/'.$j->json('data.id'), ['shortfall_action' => 'WARN', 'status' => 'DISABLED'], $this->admin())->assertOk()
            ->assertJsonPath('data.shortfall_action', 'WARN')->assertJsonPath('data.penalizable', true)->assertJsonPath('data.status', 'DISABLED');
        $this->assertSame(['refund-to-cash', 'transfer-to-cash', 'deduct'], \App\Billing\Partner\TypedWalletService::dualReviewOps(['WITHDRAW', 'PENALTY']));
        $this->postJson('/api/v1/internal/billing/orders', ['company_id' => 5, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'MKT', 'amount_cents' => 100000, 'idempotency_key' => 'mk'], $this->ih())
            ->assertStatus(409);
    }
}

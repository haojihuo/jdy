<?php

namespace Tests\Modules\Pricing;

use App\Modules\Core\Contracts\PricingResolver;
use App\Modules\Pricing\Services\PolicyResolver;
use Database\Seeders\PricingSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Listing\MbFakes;
use Tests\TestCase;

/**
 * MB · Pricing：规则分层合成（L4 等级阶梯、L2 锁）、规则发布双人、同层平局 409、非草稿不能改、伙伴 validate 只认服务端价格与伙伴身份、
 * 平台端权限 403、开关关时伙伴写 403。
 */
final class PricingTest extends TestCase
{
    use MbFakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PricingSeeder::class);
        PolicyResolver::flush();
        $this->fakeUpstreams();
        $this->partner(301, 31);
    }

    public function test_layered_policy_and_commission_ladder(): void
    {
        $engine = app(PricingResolver::class);
        $r = app(PolicyResolver::class)->resolve(['product_type' => 'APP_SYSTEM', 'partner_level' => 'CERTIFIED', 'partner_id' => 31]);
        $this->assertSame(20000000, (int) $r['policy']['price_max_cents']);
        $c = app(PolicyResolver::class)->commission($r['policy'], ['product_type' => 'APP_SYSTEM', 'partner_level' => 'CERTIFIED', 'score' => 70]);
        $this->assertSame(-500, $c['ladder_bp']); // 阶梯以差值表示：认证档 25% = 基础 30% − 5%
        $this->assertSame(1500, $c['final_bp']); // 再叠 LC-INVITE-LAUNCH 首发 6 个月 −10%：30 − 5 − 10 = 15%
        $this->assertGreaterThanOrEqual(1000, $c['final_bp']); // L0 锁的下限
        $this->assertNotNull($engine);
    }

    public function test_rule_lifecycle_dual_review_conflict_and_state(): void
    {
        $body = ['code' => 'L3-TEST-CAT', 'name' => '测试类目上限', 'layer' => 'L3', 'scope' => ['category_ids' => [9]], 'constraints' => ['price_max_cents' => 500000], 'priority' => 5];
        $id = (int) $this->postJson('/api/v1/market/admin/price-rules', $body, $this->admin(900))->assertOk()->json('data.id');
        // 非平台管理员 403
        $this->postJson('/api/v1/market/admin/price-rules', $body, $this->gw(301))->assertStatus(403);
        // 未发布的草稿只能有一份
        $this->postJson('/api/v1/market/admin/price-rules', $body, $this->admin(900))->assertStatus(409);
        // 不合法的值 422
        $this->postJson('/api/v1/market/admin/price-rules', ['code' => 'L3-BAD', 'layer' => 'L3', 'constraints' => ['price_min_cents' => 9, 'price_max_cents' => 1]], $this->admin())->assertStatus(422);

        $rid = $this->postJson('/api/v1/market/admin/price-rules/'.$id.'/submit', ['reason' => '上线'], $this->admin(900))->assertOk()->json('data.dual_review_id');
        $this->assertSame('PENDING_APPROVAL', DB::table('mkp_price_rules')->where('id', $id)->value('status'));
        // 待审的不能改
        $this->putJson('/api/v1/market/admin/price-rules/'.$id, ['priority' => 6], $this->admin(900))->assertStatus(409);
        // 发起人不能自己批
        $this->postJson('/api/v1/market/admin/dual-reviews/'.$rid.'/approve', [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson('/api/v1/market/admin/dual-reviews/'.$rid.'/approve', [], $this->admin(901))->assertOk();
        $this->assertSame('ACTIVE', DB::table('mkp_price_rules')->where('id', $id)->value('status'));

        // 同层、同优先级、同特异度、范围重叠、字段相同 → 409 RULE_CONFLICT
        $this->postJson('/api/v1/market/admin/price-rules', ['code' => 'L3-TEST-CAT2', 'layer' => 'L3', 'scope' => ['category_ids' => [9]], 'constraints' => ['price_max_cents' => 600000], 'priority' => 5],
            $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'RULE_CONFLICT');
        // 锁只能在 L0–L2
        $this->postJson('/api/v1/market/admin/price-rules', ['code' => 'L5-LOCK', 'layer' => 'L5', 'constraints' => ['price_max_cents' => ['value' => 1, 'lock' => true]]], $this->admin())->assertStatus(422);
    }

    public function test_partner_validate_uses_trusted_identity_and_server_price(): void
    {
        [$pid] = $this->makeProduct(['owner_partner_id' => 31, 'owner_company_id' => 301, 'status' => 'DRAFT']);
        // 伙伴传别人的 subject_id 无效：服务端按可信头覆盖
        $res = $this->postJson('/api/v1/market/partner/pricing/validate', ['product_id' => $pid, 'subject_id' => 999, 'sku' => ['pricing_mode' => 'ONE_TIME', 'price_cents' => 100000]], $this->gw(301))
            ->assertOk();
        $this->assertTrue($res->json('data.ok'));
        $this->assertSame(1500, $res->json('data.fee.final_bp'));
        $this->postJson('/api/v1/market/partner/pricing/validate', ['product_id' => $pid, 'sku' => ['pricing_mode' => 'ONE_TIME', 'price_cents' => 99999999]], $this->gw(301))
            ->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.errors.0.code', 'PRICE_OUT_OF_RANGE');
        // 别人的商品 404
        $this->partner(305, 35);
        $this->postJson('/api/v1/market/partner/pricing/validate', ['product_id' => $pid, 'sku' => ['price_cents' => 1]], $this->gw(305))->assertStatus(404);
        // 开关关：伙伴写接口 403
        \App\Modules\Core\Services\Features::override(['partner_listing' => false]);
        $this->postJson('/api/v1/market/partner/pricing/validate', ['product_id' => $pid, 'sku' => ['price_cents' => 1]], $this->gw(301))->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
    }

    public function test_quote_commission_follows_policy_and_platform_products_unchanged(): void
    {
        [$self, $selfSku] = $this->makeProduct();
        [$pp, $ppSku] = $this->makeProduct(['owner_partner_id' => 31, 'owner_company_id' => 301, 'listing_role_id' => 310]);
        $q = app(PricingResolver::class)->quote([['line_no' => 1, 'sku_id' => $selfSku, 'qty' => 1], ['line_no' => 2, 'sku_id' => $ppSku, 'qty' => 1]], ['company_id' => 5]);
        $lines = $q['lines'] ?? $q;
        $byProduct = [];
        foreach ($lines as $l) {
            $byProduct[(int) $l['product_id']] = $l;
        }
        $this->assertSame(1500, (int) $byProduct[$pp]['commission_bp']);
        $this->assertSame(10000, (int) $byProduct[$self]['commission_bp']); // 自营不按伙伴规则
        $this->assertSame(intdiv((int) $byProduct[$pp]['pay_cents'] * 8500, 10000), (int) $byProduct[$pp]['partner_net_cents']); // 到手按策略佣金重算
    }
}

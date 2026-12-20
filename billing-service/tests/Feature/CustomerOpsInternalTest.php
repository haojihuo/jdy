<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Y2 客户运维动作：custops → billing 的最小内部接口（routes/customer_ops.php） */
class CustomerOpsInternalTest extends TestCase
{
    private const P = '/api/v1/internal/billing/customer-ops';

    protected function setUp(): void
    {
        parent::setUp();
        config(['customer_ops.token' => 'ops-token-test']);
    }

    private function h(string $key = 'cs-ops-1'): array
    {
        return ['X-Custops-Ops-Token' => 'ops-token-test', 'Idempotency-Key' => $key, 'X-Service-Name' => 'custops-service'];
    }

    private function op(int $cid, string $op, array $body, string $key): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::P."/$cid/$op", $body + ['reason' => '客户书面申请', 'operator_user_id' => 901, 'ops_request_id' => 3], $this->h($key));
    }

    public function test_token_and_idempotency_key_required(): void
    {
        $this->getJson(self::P.'/catalog')->assertStatus(403)->assertJsonPath('code', 'CUSTOPS_OPS_FORBIDDEN');
        $this->getJson(self::P.'/catalog', ['X-Custops-Ops-Token' => 'wrong'])->assertStatus(403);
        // 本服务原有的内部口令 / 网关口令都不放行
        $this->getJson(self::P.'/catalog', ['X-Billing-Internal-Token' => (string) config('billing.internal_token')])->assertStatus(403);
        $this->getJson(self::P.'/catalog', ['X-Billing-Gateway-Token' => 'test-gateway-token', 'X-Platform-Admin' => '1'])->assertStatus(403);
        $this->getJson(self::P.'/catalog', $this->h())->assertOk();
        $this->postJson(self::P.'/5/freeze', ['frozen' => true, 'reason' => 'x'], ['X-Custops-Ops-Token' => 'ops-token-test'])
            ->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REQUIRED');
        $this->postJson(self::P.'/5/drop', ['reason' => 'x'], $this->h())->assertStatus(404);
        config(['customer_ops.token' => '']);
        $this->getJson(self::P.'/catalog', $this->h())->assertStatus(403);
    }

    public function test_catalog_and_state(): void
    {
        $c = $this->getJson(self::P.'/catalog', $this->h())->assertOk()->json('data');
        $codes = array_column($c['editions'], 'code');
        $this->assertContains('PRO', $codes);
        $this->assertNotContains('INTERNAL', $codes);
        $this->assertNotContains('SANDBOX', $codes);
        $this->assertContains('PACK_AI_5K', array_column($c['packs'], 'code'));
        $this->assertContains('ai_points', array_column($c['meters'], 'key'));
        $this->assertNotContains('ai_run_max_points', array_column($c['meters'], 'key'), 'CAP 不能赠送');

        $this->putOn(5, 'PRO');
        $s = $this->getJson(self::P.'/5/state', $this->h())->assertOk()->json('data');
        $this->assertSame(['PRO', 'ACTIVE', false, false, false], [$s['edition_code'], $s['status'], $s['auto_deduct_frozen'], $s['overage_suspended'], $s['exempt']]);
    }

    public function test_freeze_scopes_replay_and_audit(): void
    {
        $this->putOn(5, 'PRO');
        $r = $this->op(5, 'freeze', ['frozen' => true, 'scope' => 'auto_deduct'], 'cs-ops-11')->assertOk()->json('data');
        $this->assertSame([true, false, false], [$r['auto_deduct_frozen'], $r['overage_suspended'], $r['replayed']]);
        $this->assertStringContainsString('平台运维单 #3', (string) DB::table('company_settings')->where('company_id', 5)->value('frozen_reason'));
        // 同一个幂等键重放：不重复执行，返回第一次的结果
        DB::table('company_settings')->where('company_id', 5)->update(['auto_deduct_frozen' => false]);
        $again = $this->op(5, 'freeze', ['frozen' => true, 'scope' => 'auto_deduct'], 'cs-ops-11')->assertOk()->json('data');
        $this->assertTrue($again['replayed']);
        $this->assertFalse((bool) DB::table('company_settings')->where('company_id', 5)->value('auto_deduct_frozen'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'admin.customer_ops.freeze')->count());
        // 同键换动作 / 换企业 → 409
        $this->op(5, 'extend', ['days' => 3], 'cs-ops-11')->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        $this->op(6, 'freeze', ['frozen' => true], 'cs-ops-11')->assertStatus(409);

        $all = $this->op(5, 'freeze', ['frozen' => true], 'cs-ops-12')->assertOk()->json('data');
        $this->assertSame([true, true], [$all['auto_deduct_frozen'], $all['overage_suspended']]);
        $un = $this->op(5, 'freeze', ['frozen' => false, 'scope' => 'overage'], 'cs-ops-13')->assertOk()->json('data');
        $this->assertSame([true, false], [$un['auto_deduct_frozen'], $un['overage_suspended']]);
        $this->op(5, 'freeze', ['frozen' => false, 'scope' => 'all'], 'cs-ops-14')->assertOk();
        $this->assertNull(DB::table('company_settings')->where('company_id', 5)->value('frozen_reason'));
        $a = DB::table('audit_logs')->where('action', 'admin.customer_ops.freeze')->orderByDesc('id')->first();
        $this->assertSame([901, '5'], [(int) $a->actor_user_id, (string) $a->target_id]);
    }

    public function test_extend_and_gift_days(): void
    {
        $this->putOn(5, 'PRO', '+30 days');
        $old = Carbon::parse(DB::table('subscriptions')->where('company_id', 5)->value('expires_at'));
        $r = $this->op(5, 'extend', ['days' => 10, 'kind' => 'EXTEND'], 'cs-ops-21')->assertOk()->json('data');
        $sub = DB::table('subscriptions')->where('company_id', 5)->first();
        $this->assertSame($old->copy()->addDays(10)->toDateString(), Carbon::parse($sub->expires_at)->toDateString());
        $this->assertSame(['PRO', 'ACTIVE', 'ADMIN_ASSIGN'], [$sub->edition_code, $sub->status, $sub->source], '版本、来源不变');
        $this->assertSame($sub->upstream_sync_status, $r['upstream_sync_status'], '执行后立即回写上游（测试里同步关着 = SKIPPED）');
        $this->assertSame(Carbon::parse($sub->expires_at)->toIso8601String(), $r['expires_at']);
        $this->assertSame(1, DB::table('subscription_logs')->where('company_id', 5)->where('action', 'OPS_EXTEND')->count());
        $this->op(5, 'extend', ['days' => 10], 'cs-ops-21')->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertSame(1, DB::table('subscription_logs')->where('company_id', 5)->where('action', 'OPS_EXTEND')->count(), '重放不重复延期');

        // 宽限期内（已过期）：从现在起算
        DB::table('subscriptions')->where('company_id', 5)->update(['expires_at' => now()->subDays(2), 'grace_ends_at' => now()->addDays(5), 'status' => 'GRACE']);
        $this->op(5, 'extend', ['days' => 7, 'kind' => 'GIFT_DAYS'], 'cs-ops-22')->assertOk();
        $sub = DB::table('subscriptions')->where('company_id', 5)->first();
        $this->assertSame(now()->addDays(7)->toDateString(), Carbon::parse($sub->expires_at)->toDateString());
        $this->assertSame('ACTIVE', $sub->status);
        $this->assertSame(1, DB::table('subscription_logs')->where('company_id', 5)->where('action', 'OPS_GIFT_DAYS')->count());

        // 待生效的已付款降级保留
        DB::table('subscriptions')->where('company_id', 5)->update(['pending_edition_code' => 'BASIC', 'pending_order_no' => 'O1', 'pending_months' => 1, 'pending_cycle' => 'MONTH']);
        $this->op(5, 'extend', ['days' => 1], 'cs-ops-23')->assertOk();
        $this->assertSame(['BASIC', 'O1'], [DB::table('subscriptions')->where('company_id', 5)->value('pending_edition_code'), DB::table('subscriptions')->where('company_id', 5)->value('pending_order_no')]);

        // 免费版（永不过期）不能延期；参数越界
        $this->putOn(6, 'FREE', null);
        $this->op(6, 'extend', ['days' => 5], 'cs-ops-24')->assertStatus(422)->assertJsonPath('code', 'OPS_NOT_EXTENDABLE');
        $this->assertSame(0, DB::table('customer_ops_receipts')->where('idempotency_key', 'cs-ops-24')->count(), '失败不留回执');
        $this->op(5, 'extend', ['days' => 0], 'cs-ops-25')->assertStatus(422);
        $this->op(5, 'extend', ['days' => 367], 'cs-ops-26')->assertStatus(422);
    }

    public function test_grant_points_and_pack(): void
    {
        $this->putOn(5, 'PRO', '+60 days');
        $r = $this->op(5, 'grant', ['meter' => 'ai_points', 'qty' => 5000, 'valid_days' => 90], 'cs-ops-31')->assertOk()->json('data');
        $p = DB::table('pack_instances')->where('id', $r['pack_instance_ids'][0])->first();
        $this->assertSame(['ai_points', 5000, 'GRANT', 901, null], [$p->meter_key, (int) $p->total, $p->source, (int) $p->created_by, $p->pack_code]);
        $this->assertSame(now()->addDays(90)->toDateString(), Carbon::parse($p->expires_at)->toDateString());

        $r2 = $this->op(5, 'grant', ['pack_code' => 'pack_ai_5k'], 'cs-ops-32')->assertOk()->json('data');
        $p2 = DB::table('pack_instances')->where('id', $r2['pack_instance_ids'][0])->first();
        $this->assertSame(['PACK_AI_5K', 'ai_points', 5000, 'GRANT'], [$p2->pack_code, $p2->meter_key, (int) $p2->total, $p2->source]);
        $this->assertSame(now()->addMonthsNoOverflow(12)->toDateString(), Carbon::parse($p2->expires_at)->toDateString(), '12M 包按 12 个月');
        $r3 = $this->op(5, 'grant', ['pack_code' => 'PACK_STORAGE_50G'], 'cs-ops-33')->assertOk()->json('data');
        $this->assertSame(Carbon::parse(DB::table('subscriptions')->where('company_id', 5)->value('expires_at'))->toDateString(),
            Carbon::parse($r3['expires_at'])->toDateString(), '跟随套餐的包到套餐到期');

        $this->op(5, 'grant', ['pack_code' => 'NOPE'], 'cs-ops-34')->assertStatus(422)->assertJsonPath('code', 'OPS_PACK_NOT_FOUND');
        $this->op(5, 'grant', ['meter' => 'ai_run_max_points', 'qty' => 5], 'cs-ops-35')->assertStatus(422)->assertJsonPath('code', 'GRANT_METER_INVALID');
        $this->op(5, 'grant', ['meter' => 'ai_points'], 'cs-ops-36')->assertStatus(422);
        $this->op(5, 'grant', [], 'cs-ops-37')->assertStatus(422);
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'admin.customer_ops.grant')->count());
    }

    public function test_change_edition_via_billing_only(): void
    {
        $this->putOn(5, 'BASIC');
        $exp = now()->addYear()->format('Y-m-d');
        $r = $this->op(5, 'edition', ['edition_code' => 'pro', 'expires_at' => $exp, 'cycle' => 'YEAR'], 'cs-ops-41')->assertOk()->json('data');
        $this->assertSame(['BASIC', 'PRO'], [$r['from_edition_code'], $r['edition_code']]);
        $sub = DB::table('subscriptions')->where('company_id', 5)->first();
        $this->assertSame(['PRO', 'YEAR', $exp], [$sub->edition_code, $sub->cycle, Carbon::parse($sub->expires_at)->toDateString()]);
        $this->assertArrayHasKey('upstream_sync_status', $r);

        $this->op(5, 'edition', ['edition_code' => 'INTERNAL'], 'cs-ops-42')->assertStatus(422)->assertJsonPath('code', 'OPS_EDITION_BLOCKED');
        $this->op(5, 'edition', ['edition_code' => 'sandbox'], 'cs-ops-43')->assertStatus(422)->assertJsonPath('code', 'OPS_EDITION_BLOCKED');
        $this->op(5, 'edition', ['edition_code' => 'NOPE'], 'cs-ops-44')->assertStatus(422)->assertJsonPath('code', 'UNKNOWN_EDITION');
        $this->op(5, 'edition', ['edition_code' => 'PRO', 'expires_at' => '2027/01/01'], 'cs-ops-45')->assertStatus(422);
    }

    public function test_platform_and_bridge_companies_are_refused(): void
    {
        foreach ([1, 77] as $cid) {
            $this->op($cid, 'freeze', ['frozen' => true], 'cs-ops-5'.$cid)->assertStatus(422)->assertJsonPath('code', 'OPS_EXEMPT_COMPANY');
            $this->op($cid, 'edition', ['edition_code' => 'PRO'], 'cs-ops-6'.$cid)->assertStatus(422)->assertJsonPath('code', 'OPS_EXEMPT_COMPANY');
        }
        $this->assertSame(0, DB::table('customer_ops_receipts')->count());
    }
}

<?php

namespace Tests\Feature;

use App\Billing\AlertService;
use App\Billing\Cost\CostCollector;
use App\Billing\Cost\RateBook;
use App\Billing\EntitlementService;
use App\Billing\SubscriptionService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** 试用间登记（product/88 §10.1）。企业服务的回答用假的，照它登记表的格式。 */
class TryRunSandboxTest extends TestCase
{
    private const D = 8800000001;

    /** @var array<int, array<string, mixed>|int> 企业号 → 登记；数字 = 回这个状态码 */
    private array $up = [];

    /** 第几次问开始变成拆除中；0 = 不变 */
    private int $destroyingFrom = 0;

    private int $asked = 0;

    /** @var list<int> 往哪些企业发过站内信 */
    private array $notified = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing_tryrun.enabled' => true, 'billing_tryrun.caller_token' => 'test-tryrun-token', 'billing.internal_service_token' => 't']);
        $this->up = [300 => $this->box(300)];
        Http::fake(function (ClientRequest $r) {
            if (preg_match('#/internal/jdy2/sandbox-companies/(\d+)$#', $r->url(), $m) === 1) {
                $this->asked++;
                $x = $this->up[(int) $m[1]] ?? null;
                if (is_int($x)) {
                    return Http::response(['code' => 'X'], $x);
                }
                if ($x === null) {
                    return Http::response(['code' => 'SANDBOX_NOT_FOUND', 'message' => '', 'data' => null], 404);
                }
                if ($this->destroyingFrom > 0 && $this->asked >= $this->destroyingFrom) {
                    $x['status'] = 'destroying';
                }

                return Http::response(['code' => 'OK', 'data' => $x]);
            }
            $this->notified[] = (int) ($r['company_id'] ?? 0);

            return Http::response(['ok' => true]);
        });
    }

    private function box(int $cid, int $d = self::D, string $status = 'ready', ?string $gone = null): array
    {
        return ['company_id' => $cid, 'origin_company_id' => 5, 'delegation_id' => $d, 'status' => $status, 'destroyed_at' => $gone];
    }

    private function put_(int $cid = 300, array $body = ['delegation_id' => self::D], string $token = 'test-tryrun-token'): TestResponse
    {
        return $this->putJson('/api/v1/internal/billing/tryrun-sandboxes/'.$cid, $body, ['X-Billing-Internal-Token' => 'test-internal-token', 'X-TryRun-Token' => $token]);
    }

    private function void_(int $cid = 300, int $d = self::D): TestResponse
    {
        return $this->deleteJson('/api/v1/internal/billing/tryrun-sandboxes/'.$cid, ['delegation_id' => $d], ['X-Billing-Internal-Token' => 'test-internal-token', 'X-TryRun-Token' => 'test-tryrun-token']);
    }

    private function nothing(int $cid = 300): void
    {
        $this->assertDatabaseMissing('sandbox_companies', ['sandbox_company_id' => $cid, 'status' => 'ACTIVE']);
        $this->assertDatabaseMissing('subscriptions', ['company_id' => $cid, 'status' => 'ACTIVE']);
    }

    public function test_registers_as_sandbox_paid_by_itself_and_is_idempotent(): void
    {
        $this->put_()->assertOk()->assertJsonPath('data.edition', 'SANDBOX')->assertJsonPath('data.payer_company_id', 300)->assertJsonPath('data.origin_company_id', 5)->assertJsonPath('data.status', 'ACTIVE');
        $rows = fn () => [DB::table('sandbox_companies')->get()->toArray(), DB::table('subscriptions')->get()->toArray(), DB::table('subscription_logs')->count(), DB::table('audit_logs')->count()];
        $before = $rows();
        $this->travel(2)->minutes();
        $this->put_()->assertOk()->assertJsonPath('data.status', 'ACTIVE');
        $this->assertEquals($before, $rows());
    }

    public function test_refuses_wrong_callers_and_switch(): void
    {
        foreach (['', 'x', 'test-internal-token', 'test-partner-token', 'test-market-token'] as $t) {
            $this->put_(token: $t)->assertStatus(403)->assertJsonPath('code', 'BILLING_FORBIDDEN');
        }
        config(['billing_tryrun.caller_token' => 'test-internal-token']);
        $this->put_(token: 'test-internal-token')->assertStatus(403);
        config(['billing_tryrun.caller_token' => '']);
        $this->put_(token: '')->assertStatus(403);
        config(['billing_tryrun.caller_token' => 'test-tryrun-token', 'billing_tryrun.enabled' => false]);
        $this->put_()->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
        $this->nothing();
        // 试用的口令进不了别的内部接口
        $this->getJson('/api/v1/internal/billing/entitlements/5', ['X-Billing-Internal-Token' => 'test-tryrun-token'])->assertStatus(403);
        $this->putJson('/api/v1/internal/billing/sandbox-companies', ['sandbox_company_id' => 300, 'origin_company_id' => 5, 'payer_company_id' => 9], ['X-Billing-Internal-Token' => 'test-tryrun-token'])->assertStatus(403);
        // 默认是关的
        $this->assertFalse((require base_path('config/billing_tryrun.php'))['enabled']);
    }

    public function test_refuses_anything_that_is_not_this_trial_room(): void
    {
        foreach ([8800000000, 8800499001, 2000000007, 1980000020] as $d) {
            $this->up[300] = $this->box(300, $d);
            $this->put_(body: ['delegation_id' => $d])->assertStatus(422)->assertJsonPath('code', 'TRYRUN_DELEGATION_OUT_OF_RANGE');
        }
        $this->up = [300 => $this->box(300, self::D + 1), 301 => 500, 302 => $this->box(302, self::D, 'destroying'), 303 => $this->box(303, self::D, 'destroyed', '2026-12-25'),
            304 => $this->box(304, self::D, 'creating'), 305 => $this->box(305, self::D, 'ready', '2026-12-25')];
        $this->put_(300)->assertStatus(409)->assertJsonPath('code', 'TRYRUN_NOT_THIS_SANDBOX');
        $this->put_(5)->assertStatus(409)->assertJsonPath('code', 'TRYRUN_NOT_THIS_SANDBOX');
        $this->put_(301)->assertStatus(503)->assertJsonPath('code', 'TRYRUN_SANDBOX_UNKNOWN');
        foreach ([302, 303, 304, 305] as $c) {
            $this->put_($c)->assertStatus(409)->assertJsonPath('code', 'TRYRUN_SANDBOX_NOT_READY');
        }
        $this->assertDatabaseCount('sandbox_companies', 0);
    }

    public function test_plan_or_payer_from_the_caller_is_an_error_not_ignored(): void
    {
        foreach (['payer_company_id' => 5, 'edition' => 'PRO', 'edition_code' => 'SANDBOX', 'origin_company_id' => 9] as $k => $v) {
            $this->put_(body: ['delegation_id' => self::D, $k => $v])->assertStatus(422)->assertJsonPath('code', 'TRYRUN_FIELD_NOT_ALLOWED');
        }
        $this->putJson('/api/v1/internal/billing/tryrun-sandboxes/300?payer_company_id=5', ['delegation_id' => self::D], ['X-Billing-Internal-Token' => 'test-internal-token', 'X-TryRun-Token' => 'test-tryrun-token'])->assertStatus(422);
        $this->nothing();
    }

    public function test_paying_company_is_never_turned_into_a_sandbox(): void
    {
        app(SubscriptionService::class)->assign(300, 'PRO', now()->addYear(), 'YEAR', 1, 't');
        $this->put_()->assertStatus(409)->assertJsonPath('code', 'SANDBOX_TARGET_INVALID');
        $this->void_()->assertStatus(409);
        $this->assertDatabaseHas('subscriptions', ['company_id' => 300, 'edition_code' => 'PRO', 'status' => 'ACTIVE']);
    }

    public function test_teardown_starting_while_registering_leaves_nothing_active(): void
    {
        $this->destroyingFrom = 2;
        $this->put_()->assertStatus(409)->assertJsonPath('code', 'TRYRUN_SANDBOX_NOT_READY');
        $this->nothing();
        $this->assertDatabaseHas('sandbox_companies', ['sandbox_company_id' => 300, 'status' => 'DELETED']);
    }

    public function test_void_keeps_the_row_and_never_reopens_a_free_plan(): void
    {
        $this->put_()->assertOk();
        DB::table('stock_report_values')->insert(array_map(fn ($c) => ['company_id' => $c, 'meter_key' => 'storage_mb', 'service' => 'oss-service', 'value' => 100, 'reported_at' => now(), 'created_at' => now(), 'updated_at' => now()], [300, 5]));
        app(CostCollector::class)->ingestStorage(app(RateBook::class), now());
        $history = DB::table('cost_entries')->where('company_id', 300)->get()->toArray();
        $this->assertCount(1, $history);

        config(['billing_tryrun.enabled' => false]); // 关了开关也要能收回
        $this->up[300] = $this->box(300, self::D, 'destroyed', '2026-12-25');
        $this->void_()->assertOk()->assertJsonPath('data.status', 'DELETED')->assertJsonPath('data.edition', 'SANDBOX')->assertJsonPath('data.subscription_status', 'VOID');
        $this->void_()->assertOk()->assertJsonPath('data.subscription_status', 'VOID');

        // 再有人查：还是原来那一行，不会又开一份免费版
        $this->getJson('/api/v1/internal/billing/entitlements/300', $this->internal(300))->assertOk()->assertJsonPath('data.edition', 'SANDBOX');
        app(EntitlementService::class)->context(300);
        app(SubscriptionService::class)->current(300);
        $this->artisan('billing:lifecycle');
        $this->assertSame([['SANDBOX', 'VOID']], DB::table('subscriptions')->where('company_id', 300)->get()->map(fn ($r) => [$r->edition_code, $r->status])->all());

        // 只清这一间；晚到的上报不收；第二天不再记存储成本，历史不变
        $this->assertDatabaseMissing('stock_report_values', ['company_id' => 300]);
        $this->assertDatabaseHas('stock_report_values', ['company_id' => 5, 'value' => 100]);
        $this->postJson('/api/v1/internal/billing/stock-report', ['meter' => 'storage_mb', 'value' => 9], $this->internal(300, 'oss-service'))->assertOk()->assertJsonPath('data.ignored', true);
        $this->postJson('/api/v1/internal/billing/stock-report', ['meter' => 'storage_mb', 'value' => 9], $this->internal(5, 'oss-service'))->assertOk()->assertJsonMissingPath('data.ignored');
        $this->assertDatabaseMissing('stock_report_values', ['company_id' => 300]);
        $this->travel(1)->days();
        app(CostCollector::class)->ingestStorage(app(RateBook::class), now());
        $this->assertEquals($history, DB::table('cost_entries')->where('company_id', 300)->get()->toArray());
        $this->assertSame(2, DB::table('cost_entries')->where('company_id', 5)->count());

        // 收回了就不能再登回来
        config(['billing_tryrun.enabled' => true]);
        $this->up[300] = $this->box(300);
        $this->put_()->assertStatus(409)->assertJsonPath('code', 'TRYRUN_SANDBOX_VOID');
    }

    public function test_rebuilt_room_registers_after_the_old_one_is_void(): void
    {
        $this->up[310] = $this->box(310);
        $this->put_(300)->assertOk();
        $this->put_(310)->assertStatus(409)->assertJsonPath('code', 'TRYRUN_SANDBOX_CONFLICT');
        $this->void_(300)->assertOk();
        $this->put_(310)->assertOk()->assertJsonPath('data.sandbox_company_id', 310);
        $this->assertDatabaseHas('sandbox_companies', ['sandbox_company_id' => 300, 'status' => 'DELETED']);
    }

    public function test_void_without_registration_closes_an_auto_opened_free_plan(): void
    {
        app(SubscriptionService::class)->current(300);
        $this->assertDatabaseHas('subscriptions', ['company_id' => 300, 'edition_code' => 'FREE', 'status' => 'ACTIVE']);
        $this->void_()->assertOk()->assertJsonPath('data.subscription_status', 'VOID');
        $this->nothing();
        // 不是试用间的，收回也拒
        $this->void_(5)->assertStatus(409);
        $this->void_(300, self::D + 1)->assertStatus(409);
        $this->up[301] = 500;
        $this->void_(301)->assertStatus(503);
        $this->assertDatabaseMissing('sandbox_companies', ['sandbox_company_id' => 5]);
    }

    public function test_alerts_skip_sandboxes_but_never_lose_a_real_customer(): void
    {
        $this->put_()->assertOk();
        $a = app(AlertService::class);
        $a->raise(300, 'WARN', 'T', '沙箱', null, [], 'k1');
        $a->raise(5, 'WARN', 'T', '真客户', null, [], 'k2');
        $this->assertDatabaseCount('alerts', 2);
        $this->assertNotContains(300, $this->notified);
        $this->assertContains(5, $this->notified);
        // 查不到是不是沙箱：照原来发
        $this->notified = [];
        Schema::drop('sandbox_companies');
        $a->raise(5, 'WARN', 'T', '真客户', null, [], 'k3');
        $this->assertContains(5, $this->notified);
    }

    public function test_not_counted_among_customers_or_releases(): void
    {
        $this->put_()->assertOk();
        $ids = array_column($this->getJson('/api/v1/billing/admin/companies', $this->gw(1, 1, 'super_admin', true))->assertOk()->json('data.items'), 'company_id');
        $this->assertNotContains(300, $ids);
        $this->postJson('/api/v1/billing/quote', ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'], $this->gw(300))->assertStatus(409);
        $this->assertNull(DB::table('subscriptions')->where('company_id', 300)->value('expires_at'));
        foreach (['orders', 'wallet_entries', 'payments', 'recharges', 'invoice_applications'] as $t) {
            $this->assertSame(0, DB::table($t)->where('company_id', 300)->count(), $t);
        }
    }
}

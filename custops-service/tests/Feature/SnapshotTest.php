<?php

namespace Tests\Feature;

use App\Snapshot\Collector;
use App\Sources\CircuitBreaker;
use App\Sources\Fanout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeSources;
use Tests\TestCase;

/** C1 夜间快照：名单分页、批量扇出、合并口径、评分、沿用上次值、熔断、名单不可用兜底 */
class SnapshotTest extends TestCase
{
    public function test_snapshot_builds_rows_with_c0_semantics(): void
    {
        $f = FakeSources::standard()->install();
        $this->artisan('custops:snapshot')->assertSuccessful();

        $this->assertSame(4, DB::table('cs_customer_snapshot')->count());
        $r = (array) DB::table('cs_customer_snapshot')->where('company_id', 12)->first();
        $this->assertSame('杭州甲公司', $r['name']);
        $this->assertSame('PRO', $r['edition_code']);
        $this->assertSame('active', $r['sub_status']);
        $this->assertSame(155000, (int) $r['wallet_balance_cents']);      // cash + gift
        $this->assertSame(24, (int) $r['members_total']);                  // users.members_active 优先
        $this->assertSame(15, (int) $r['forms_total']);                    // form + flow_form
        $this->assertSame(5200, (int) $r['records_total']);
        $this->assertEqualsWithDelta(317.25, (float) $r['storage_mb'], 0.001);   // oss + mongo + tenant db
        $this->assertSame('partner', $r['source']);
        $this->assertSame(77, (int) $r['subject_id']);
        $this->assertNull($r['hidden_kind']);
        $this->assertSame([], json_decode($r['data_gaps'], true));
        $this->assertSame('active', $r['activity']);
        $this->assertNotNull($r['health_score']);
        // 付费、20 天到期但活跃 → 有到期提示但不是高风险
        $this->assertSame('medium', $r['risk']);
        $this->assertContains('expire_30d', json_decode($r['risk_reasons'], true));

        $p = (array) DB::table('cs_customer_snapshot')->where('company_id', 1)->first();
        $this->assertSame('platform', $p['hidden_kind']);
        $b = (array) DB::table('cs_customer_snapshot')->where('company_id', 14)->first();
        $this->assertSame('bridge', $b['hidden_kind']);
        $this->assertSame('bridge', $b['source']);
        $this->assertSame('suspended', $b['company_status']);
        $this->assertSame('unknown', $b['activity']);       // partner / users 都没有它的活跃数据
        $this->assertNull($b['health_score']);
        $this->assertSame('gray', $b['health_color']);

        $n = (array) DB::table('cs_customer_snapshot')->where('company_id', 13)->first();
        $this->assertSame('trial', $n['sub_status']);
        $this->assertSame('medium', $n['risk']);                  // 有未结投诉
        $this->assertContains('complaint_open', json_decode($n['risk_reasons'], true));

        $this->assertSame(7, DB::table('cs_metric_daily')->where('company_id', 12)->count());
        $run = DB::table('cs_snapshot_runs')->first();
        $this->assertSame('done', $run->status);
        $this->assertSame(4, (int) $run->companies);

        // 每个源一批只调一次，company_ids 带全了；weboffice 未接入不调
        $billingCalls = array_values(array_filter($f->hits, fn ($h) => $h === 'billing /api/v1/internal/billing/customer-stats'));
        $this->assertCount(1, $billingCalls);
        $this->assertEmpty(array_filter($f->hits, fn ($h) => str_starts_with($h, 'weboffice')));
        Http::assertSent(fn ($req) => str_contains($req->url(), 'billing.test') && str_contains(urldecode($req->url()), 'company_ids=1,12,13,14')
            && $req->header('X-Service-Name') === ['custops']);
    }

    public function test_failed_source_keeps_previous_values_and_records_gap(): void
    {
        $f = FakeSources::standard()->install();
        $this->artisan('custops:snapshot')->assertSuccessful();
        $f->down['billing'] = 500;
        $f->stats['forms'][12]['records_total'] = 6000;
        $this->artisan('custops:snapshot')->assertSuccessful();

        $r = (array) DB::table('cs_customer_snapshot')->where('company_id', 12)->first();
        $this->assertSame('PRO', $r['edition_code']);                 // 沿用上次 billing 条目
        $this->assertSame(6000, (int) $r['records_total']);            // 其他源照常更新
        $this->assertSame(['billing'], json_decode($r['data_gaps'], true));
        $run = DB::table('cs_snapshot_runs')->orderByDesc('id')->first();
        $this->assertSame(['billing' => 1], json_decode($run->failed_sources, true));
    }

    public function test_batches_follow_company_cursor(): void
    {
        config(['custops.snapshot.batch' => 2]);
        $f = FakeSources::standard()->install();
        $this->artisan('custops:snapshot')->assertSuccessful();
        $this->assertSame(4, DB::table('cs_customer_snapshot')->count());
        $this->assertCount(2, array_filter($f->hits, fn ($h) => $h === 'billing /api/v1/internal/billing/customer-stats'));
    }

    public function test_company_list_unavailable_falls_back_to_existing_snapshot(): void
    {
        $f = FakeSources::standard()->install();
        $this->artisan('custops:snapshot')->assertSuccessful();
        $f->down['company'] = 'refused';
        $f->stats['forms'][12]['records_total'] = 7777;
        $this->artisan('custops:snapshot')->assertSuccessful();
        $run = DB::table('cs_snapshot_runs')->orderByDesc('id')->first();
        $this->assertSame('company_list_unavailable', $run->note);
        $r = DB::table('cs_customer_snapshot')->where('company_id', 12)->first();
        $this->assertSame('杭州甲公司', $r->name);
        $this->assertSame(7777, (int) $r->records_total);
    }

    public function test_circuit_opens_after_consecutive_failures_and_skips_calls(): void
    {
        config(['custops.circuit.fail_threshold' => 3, 'custops.circuit.open_seconds' => 60]);
        $f = FakeSources::standard()->install();
        $f->down['ai'] = 'timeout';
        $fan = app(Fanout::class);
        for ($i = 0; $i < 3; $i++) {
            $r = $fan->fetch(['x' => ['service' => 'ai', 'rel' => '/12/inventory']]);
            $this->assertSame(Fanout::TIMEOUT, $r['x']['status']);
        }
        $hits = count($f->hits);
        $r = app(Fanout::class)->fetch(['x' => ['service' => 'ai', 'rel' => '/12/inventory']]);
        $this->assertSame(Fanout::CIRCUIT_OPEN, $r['x']['status']);
        $this->assertSame($hits, count($f->hits), '熔断打开后不应再发请求');
        $this->assertSame(CircuitBreaker::OPEN, app(CircuitBreaker::class)->state('ai'));

        // 到期 → half_open，放一次试探；成功即关闭
        DB::table('cs_source_health')->where('service', 'ai')->update(['opened_until' => now()->subSecond()->format('Y-m-d H:i:s')]);
        unset($f->down['ai']);
        $r = app(Fanout::class)->fetch(['x' => ['service' => 'ai', 'rel' => '/12/inventory']]);
        $this->assertSame(Fanout::OK, $r['x']['status']);
        $this->assertSame(CircuitBreaker::CLOSED, app(CircuitBreaker::class)->state('ai'));
    }

    public function test_one_failure_does_not_break_others_in_pool(): void
    {
        $f = FakeSources::standard()->install();
        $f->down['forms'] = 'timeout';
        $f->down['print'] = 'bad_json';
        $r = app(Fanout::class)->fetch([
            'a' => ['service' => 'forms', 'rel' => '/12/inventory'],
            'b' => ['service' => 'print', 'rel' => '/12/inventory'],
            'c' => ['service' => 'company', 'rel' => '/12/inventory'],
            'd' => ['service' => 'weboffice', 'rel' => ''],
        ]);
        $this->assertSame(Fanout::TIMEOUT, $r['a']['status']);
        $this->assertSame(Fanout::ERROR, $r['b']['status']);
        $this->assertSame(Fanout::OK, $r['c']['status']);
        $this->assertSame(Fanout::NOT_CONFIGURED, $r['d']['status']);
    }

    public function test_refresh_one_unknown_company_returns_null(): void
    {
        FakeSources::standard()->install();
        $this->assertNull(app(Collector::class)->refreshOne(999));
        $this->assertNotNull(app(Collector::class)->refreshOne(13));
        $this->assertSame(1, DB::table('cs_customer_snapshot')->count());
    }
}

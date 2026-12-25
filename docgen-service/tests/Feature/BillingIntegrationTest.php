<?php

namespace Tests\Feature;

use App\Docgen\Generate\JobRunner;
use App\Models\DgJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\BillingFake;
use Tests\FakePlatform;
use Tests\TestCase;

/**
 * docgen 接 billing-service（契约 §3 / §5 / D11）：f_docgen、按张预留 + 建成一张提交一份（幂等键 = 防重复键）、
 * 402 / 403 原样透传、批量在 billing 不可用时 503、单张放行记待补账、不受限企业本地放行。
 */
class BillingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const SNAP = 'aaaaaaaaaaaaaaaaaaaa0001';

    private FakePlatform $platform;

    private BillingFake $billing;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // 先挂 billing（按网址匹配），再挂假平台（兜底全部其它请求）
        $this->billing = BillingFake::install();
        $this->platform = new FakePlatform;
        $this->platform->install();
        $this->billing->company(1, [], ['f_docgen' => 1, 'f_docgen_custom' => 1]);
    }

    /** 只丢权益快照缓存（预览票据也在缓存里，不能整个清） */
    private function freshSnapshot(): void
    {
        Cache::forget(\App\Support\Billing\BillingClient::cacheKey(1));
        Cache::forget('billing:down');
    }

    private function api(string $method, string $uri, array $data = [], int $company = 1, int $user = 1): TestResponse
    {
        return $this->json($method, '/api/v1/docgen'.$uri, $data, [
            'X-Docgen-Gateway-Token' => FakePlatform::TOKEN,
            'X-Company-Id' => (string) $company,
            'X-User-Id' => (string) $user,
        ]);
    }

    /** @return array{0: string, 1: list<string>} 预览出的 run_token 和可以生成的 key */
    private function preview(int $rows = 2): array
    {
        $this->billing->company(1, [], ['f_docgen' => 1, 'f_docgen_custom' => 1]);
        $ruleId = $this->api('POST', '/rules', FakePlatform::ruleInput())->assertCreated()->json('rule.id');
        $this->api('POST', "/rules/{$ruleId}/enable")->assertOk();
        $all = [
            ['h_description' => '配电箱门未关', 'h_category' => '电气安全', 'h_risk_level' => '较大'],
            ['h_description' => '灭火器过期', 'h_category' => '消防安全', 'h_risk_level' => '一般'],
        ];
        $this->platform->addSnap(1, self::SNAP, 1, array_slice($all, 0, $rows));
        $preview = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk();

        return [$preview->json('run_token'), array_column($preview->json('items'), 'key')];
    }

    private function work(): void
    {
        $runner = app(JobRunner::class);
        while (($job = $runner->claim()) !== null) {
            $runner->run($job);
        }
    }

    public function test_job_reserves_docs_and_commits_one_per_created_doc(): void
    {
        [$token, $keys] = $this->preview();
        $this->api('POST', '/run', ['run_token' => $token, 'keys' => $keys])->assertCreated();

        $reserve = $this->billing->calls('/reserve');
        $this->assertCount(1, $reserve);
        $this->assertSame('docgen_docs', $reserve[0]['body']['meter']);
        $this->assertEquals(2, $reserve[0]['body']['qty']);
        $this->assertSame('docgen-service:job:'.$token, $reserve[0]['body']['idempotency_key']);
        $this->assertSame('r1', DgJob::acrossCompanies()->value('billing_reservation_id'));

        $this->work();

        $this->assertCount(2, $this->billing->commits);
        foreach ($this->billing->commits as $key => $commit) {
            $this->assertStringStartsWith('docgen-service:doc:dg:', $key);
            $this->assertEquals(1, $commit['qty']);
            // 逐份提交从任务的预留里扣（不重复占额度）
            $this->assertSame('r1', $commit['reservation_id']);
            $this->assertTrue($commit['keep_reservation']);
        }
        // 任务结束：剩下的预留释放
        $this->assertSame(['r1'], $this->billing->released);
        $this->assertNull(DgJob::acrossCompanies()->value('billing_reservation_id'));
    }

    public function test_quota_402_is_passed_through_and_no_job_is_created(): void
    {
        [$token, $keys] = $this->preview();
        $this->billing->company(1, ['docgen_docs' => ['type' => 'FLOW', 'limit' => 1, 'used' => 0]]);

        $r = $this->api('POST', '/run', ['run_token' => $token, 'keys' => $keys]);

        $r->assertStatus(402);
        $this->assertEquals($this->billing->quotaBody('docgen_docs', 1, 0, 2), $r->json());
        $this->assertSame(0, DgJob::acrossCompanies()->count());
    }

    public function test_feature_off_is_403_unchanged(): void
    {
        [$token, $keys] = $this->preview();
        $this->freshSnapshot();
        $this->billing->company(1, [], ['f_docgen' => 0]);

        $r = $this->api('POST', '/run', ['run_token' => $token, 'keys' => $keys]);
        $r->assertStatus(403);
        $this->assertSame(['code' => 'FEATURE_NOT_IN_PLAN', 'message' => '功能没开', 'data' => ['feature' => 'f_docgen', 'name' => 'f_docgen', 'upgrade_to' => 'PRO']], $r->json());
    }

    public function test_billing_down_rejects_batches_but_lets_a_single_doc_through(): void
    {
        [$token, $keys] = $this->preview();
        $this->billing->down = true;
        $this->freshSnapshot();

        $this->api('POST', '/run', ['run_token' => $token, 'keys' => $keys])
            ->assertStatus(503)->assertJsonPath('code', 'BILLING_UNAVAILABLE');

        // 只生成一张：放行，建成后用量进待补账
        $this->api('POST', '/run', ['run_token' => $token, 'keys' => [$keys[0]]])->assertCreated();
        $this->work();
        $this->assertSame(1, DB::table('billing_pending_commits')->count());
        $key = DB::table('billing_pending_commits')->value('idempotency_key');

        $this->billing->down = false;
        $this->artisan('billing:flush-pending')->assertSuccessful();
        $this->assertSame(0, DB::table('billing_pending_commits')->count());
        $this->assertArrayHasKey($key, $this->billing->commits);
    }

    public function test_exempt_company_short_circuits(): void
    {
        [$token, $keys] = $this->preview();
        $this->freshSnapshot();
        $this->billing->requests = [];
        $this->billing->company(1, ['docgen_docs' => ['type' => 'FLOW', 'limit' => 0, 'used' => 0]], ['f_docgen' => 0], ['exempt' => true]);

        $this->api('POST', '/run', ['run_token' => $token, 'keys' => $keys])->assertCreated();

        $this->assertSame(['/entitlements'], array_values(array_unique(array_column($this->billing->requests, 'path'))));
        $this->assertNull(DgJob::acrossCompanies()->value('billing_reservation_id'));
    }
}

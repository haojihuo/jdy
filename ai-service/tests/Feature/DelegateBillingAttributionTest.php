<?php

namespace Tests\Feature;

use App\Support\Billing\BillingClient;
use App\Support\Billing\DelegateAttribution;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\BillingFake;
use Tests\TestCase;

/**
 * 委托第二批 W3（F §5 第 19 条）：异步任务、待补账补交时，委托计费归属（X-Delegate-Id + payer_company_id）不再丢。
 * 用 database 队列走真实的「入队 → worker 取出执行」，而不是 sync。
 */
class DelegateBillingAttributionTest extends TestCase
{
    use RefreshDatabase;

    private BillingFake $billing;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->billing = BillingFake::install();
        config(['queue.default' => 'database', 'queue.connections.database.table' => 'jobs', 'queue.connections.database.retry_after' => 90]);
    }

    protected function tearDown(): void
    {
        DelegateAttribution::set(null);
        parent::tearDown();
    }

    /** 让 app 认为当前在处理一个 HTTP 请求（phpunit 默认算控制台） */
    private function asHttp(array $headers): void
    {
        $this->setConsole(false);
        $server = [];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $this->app->instance('request', Request::create('/api/v1/ai/x', 'POST', [], [], [], $server));
    }

    private function asWorker(): void
    {
        $this->setConsole(true);
        $this->app->instance('request', Request::create('/', 'GET'));
    }

    private function setConsole(bool $console): void
    {
        $p = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $p->setValue($this->app, $console);
    }

    private function lastJobPayload(): array
    {
        return json_decode((string) DB::table('jobs')->orderByDesc('id')->value('payload'), true);
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);
    }

    public function test_delegate_attribution_survives_queue_and_reaches_commit(): void
    {
        $this->asHttp(['X-Delegate-Id' => '77', 'X-Delegate-Payer-Company-Id' => '200']);
        AttributionProbeJob::dispatch(100, 'k-dlg');
        $this->assertSame(['delegate_id' => 77, 'payer_company_id' => 200], $this->lastJobPayload()[DelegateAttribution::PAYLOAD_KEY]);

        $this->asWorker();
        $this->work();

        $commits = $this->billing->calls('/commit');
        $this->assertCount(1, $commits);
        $this->assertSame('77', $commits[0]['headers']['X-Delegate-Id'][0] ?? $commits[0]['headers']['x-delegate-id'][0] ?? null);
        $this->assertSame(200, $commits[0]['body']['payer_company_id']);
        // 任务跑完归属清空：worker 里后面的记账不再带
        $this->assertNull(DelegateAttribution::current());
    }

    public function test_child_job_dispatched_inside_worker_inherits_attribution(): void
    {
        $this->asHttp(['X-Delegate-Id' => '78', 'X-Delegate-Payer-Company-Id' => '201']);
        AttributionProbeJob::dispatch(100, 'k-parent', true);
        $this->asWorker();
        $this->work();   // 父任务：派出子任务
        $this->assertSame(['delegate_id' => 78, 'payer_company_id' => 201], $this->lastJobPayload()[DelegateAttribution::PAYLOAD_KEY]);
        $this->work();   // 子任务
        $bodies = array_column($this->billing->calls('/commit'), 'body');
        $this->assertSame([201, 201], array_column($bodies, 'payer_company_id'));
    }

    public function test_ordinary_requests_and_jobs_carry_nothing(): void
    {
        $this->asHttp([]);
        AttributionProbeJob::dispatch(100, 'k-plain');
        $this->assertArrayNotHasKey(DelegateAttribution::PAYLOAD_KEY, $this->lastJobPayload());
        $this->asWorker();
        $this->work();
        $c = $this->billing->calls('/commit')[0];
        $this->assertArrayNotHasKey('payer_company_id', $c['body']);
        $this->assertEmpty($c['headers']['X-Delegate-Id'] ?? $c['headers']['x-delegate-id'] ?? []);
        // 伪造的非数字头不当回事
        $this->asHttp(['X-Delegate-Id' => 'abc']);
        $this->assertNull(DelegateAttribution::current());
    }

    public function test_pending_commit_keeps_attribution_for_later_flush(): void
    {
        $this->billing->down = true;
        DelegateAttribution::with(['delegate_id' => 79, 'payer_company_id' => 202], function (): void {
            app(BillingClient::class)->commit(100, 'ai_points', 3, 'k-pending');
        });
        $row = DB::table('billing_pending_commits')->first();
        $this->assertNotNull($row);
        $this->assertSame(['delegate_id' => 79, 'payer_company_id' => 202], json_decode((string) $row->payload, true)[DelegateAttribution::PAYLOAD_KEY]);

        // 定时补交（控制台、没有入站请求、没有任务上下文）
        $this->billing->down = false;
        $this->billing->requests = [];
        $this->asWorker();
        $this->assertSame(1, app(BillingClient::class)->flushPending()['sent']);
        $c = $this->billing->calls('/commit')[0];
        $this->assertSame(202, $c['body']['payer_company_id']);
        $this->assertArrayNotHasKey(DelegateAttribution::PAYLOAD_KEY, $c['body']);
        $this->assertSame('79', $c['headers']['X-Delegate-Id'][0] ?? $c['headers']['x-delegate-id'][0] ?? null);
        $this->assertNull(DelegateAttribution::current());
    }
}

/** 测试用任务：在 worker 里记一笔用量（可选再派一个子任务） */
class AttributionProbeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public int $companyId, public string $key, public bool $spawnChild = false) {}

    public function handle(BillingClient $billing): void
    {
        $billing->commit($this->companyId, 'ai_points', 1, $this->key);
        if ($this->spawnChild) {
            self::dispatch($this->companyId, $this->key.':child');
        }
    }
}

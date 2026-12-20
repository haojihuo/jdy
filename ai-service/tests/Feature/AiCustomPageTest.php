<?php

namespace Tests\Feature;

use App\Domain\CapabilityFit\CapabilityFitRecord;
use App\Domain\CustomPage\CustomPage;
use App\Domain\CustomPage\CustomPagePublisher;
use App\Domain\Generation\SessionService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenSession;
use App\Publish\TenantWriter;
use App\Support\Billing\DelegateAttribution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 契约 17 · A9：发布时建「自定义页面」栏目并交给 page-service 的页面 AI；失败不阻断、可重试；没开通只出需求书。
 * page-service、company-service 全部 Http::fake，模型不调。
 */
class AiCustomPageTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<Request> */
    private array $sent = [];

    private bool $pageAiEnabled = true;

    private int $startStatus = 202;

    /** @var array<string, mixed> */
    private array $runStatus = ['run_status' => 'running', 'published' => false];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(DeepSeekClient::class, new FakeDeepSeekClient);
        config(['atomic.company_url' => 'http://company.test', 'atomic.page_url' => 'http://page.test', 'atomic.internal_token' => 'test-internal-token', 'ai_models.page_service.internal_token' => 'test-page-ai-token']);
        Http::fake(function (Request $request) {
            $this->sent[] = $request;
            $url = $request->url();

            return match (true) {
                str_contains($url, 'company.test') && $request->method() === 'POST' && str_ends_with($url, '/columns') => Http::response(['id' => 301], 201),
                str_contains($url, 'company.test') && $request->method() === 'PUT' => Http::response(['ok' => true]),
                str_contains($url, 'page.test/api/v1/page-internal/spec-capability') => Http::response(['enabled' => $this->pageAiEnabled, 'reason' => $this->pageAiEnabled ? null : '这家企业还没有开通页面助手。请联系平台开通。']),
                str_contains($url, 'page.test/api/v1/page-internal/spec-runs/') => Http::response(['page_id' => 11] + $this->runStatus),
                str_contains($url, 'page.test/api/v1/page-internal/spec-runs') => $this->startStatus === 202
                    ? Http::response(['page_id' => 11, 'run_id' => 5, 'status' => 'queued'], 202)
                    : Http::response(['code' => 'ASSISTANT_BUSY', 'message' => '助手正在干活'], $this->startStatus),
                default => Http::response([], 404),
            };
        });
    }

    protected function tearDown(): void
    {
        DelegateAttribution::set(null);
        parent::tearDown();
    }

    private function headers(int $companyId = 7): array
    {
        return ['Accept' => 'application/json', 'X-Company-Id' => (string) $companyId, 'X-User-Id' => '42'];
    }

    private function sessionWithPage(string $status = CustomPage::SPEC_READY): array
    {
        $session = app(SessionService::class)->create(7, 42, '销售管理');
        CapabilityFitRecord::query()->create(['company_id' => 7, 'session_id' => $session->id, 'status' => 'done', 'items' => [
            ['point_key' => 'board', 'point' => '作战地图', 'solution' => 'custom_page', 'targets' => [], 'reason' => '交互复杂', 'confidence' => 0.8, 'page' => ['name' => '作战地图', 'parent_key' => 'grp_sales']],
        ]]);
        $page = CustomPage::query()->create([
            'company_id' => 7, 'session_id' => $session->id, 'point_key' => 'board', 'name' => '作战地图', 'parent_key' => 'grp_sales',
            'status' => $status, 'spec_text' => $status === CustomPage::SPEC_READY ? '【按需求书自动生成页面】作战地图' : null, 'attempts' => 0,
        ]);

        return [$session, $page];
    }

    private function sentTo(string $needle): array
    {
        return array_values(array_filter($this->sent, static fn (Request $r): bool => str_contains($r->url(), $needle)));
    }

    public function test_publish_creates_column_and_hands_spec_to_page_service(): void
    {
        [$session, $page] = $this->sessionWithPage();
        DelegateAttribution::set(['delegate_id' => 9, 'payer_company_id' => 3]);

        $summary = app(CustomPagePublisher::class)->publishForImport(new TenantWriter(7, 42), 88, $session->id, 7, ['grp_sales' => 200]);

        $this->assertSame(['total' => 1, 'started' => 1, 'failed' => 0, 'not_enabled' => 0], $summary);
        $page->refresh();
        $this->assertSame(CustomPage::GENERATING, $page->status);
        $this->assertSame(301, $page->column_id);
        $this->assertSame(11, $page->page_id);
        $this->assertSame(1, $page->attempts);

        $column = $this->sentTo('/system-apps/88/columns')[0];
        $this->assertSame('custom_page', $column['node_type']);
        $this->assertSame(200, $column['parent_id']);
        $this->assertSame('cpg_'.$session->id.'_board', $column['client_node_id']);
        $this->assertSame('PUT', $this->sentTo('/columns/301/publish')[0]->method());

        $start = $this->sentTo('spec-runs')[0];
        // 专用口令（XA · RA P2-11），不是 AI_INTERNAL_TOKEN
        $this->assertSame('test-page-ai-token', $start->header('X-Ai-Internal-Token')[0]);
        $this->assertSame('7', $start->header('X-Company-Id')[0]);
        $this->assertSame('9', $start->header('X-Delegate-Id')[0]);
        $this->assertSame('3', $start->header('X-Delegate-Payer-Company-Id')[0]);
        $this->assertSame(['system_id' => 88, 'column_id' => 301], ['system_id' => $start['system_id'], 'column_id' => $start['column_id']]);
        $this->assertTrue($start['auto_publish']);
        $this->assertStringStartsWith('【按需求书自动生成页面】', $start['spec_text']);
    }

    public function test_not_enabled_company_keeps_spec_and_creates_nothing(): void
    {
        $this->pageAiEnabled = false;
        [$session, $page] = $this->sessionWithPage();

        $summary = app(CustomPagePublisher::class)->publishForImport(new TenantWriter(7, 42), 88, $session->id, 7, []);

        $this->assertSame(1, $summary['not_enabled']);
        $page->refresh();
        $this->assertSame(CustomPage::NOT_ENABLED, $page->status);
        $this->assertStringContainsString('联系平台', (string) $page->error);
        $this->assertSame([], $this->sentTo('company.test'));
        $this->assertSame([], array_filter($this->sentTo('spec-runs')));
    }

    public function test_page_service_failure_does_not_throw_and_marks_pending_retry(): void
    {
        $this->startStatus = 409;
        [$session, $page] = $this->sessionWithPage(CustomPage::SPEC_PENDING);

        $summary = app(CustomPagePublisher::class)->publishForImport(new TenantWriter(7, 42), 88, $session->id, 7, []);

        $this->assertSame(1, $summary['failed']);
        $page->refresh();
        $this->assertSame(CustomPage::FAILED, $page->status);
        $this->assertSame(301, $page->column_id);
        $this->assertStringContainsString('助手正在干活', (string) $page->error);
        // 没写需求书的也能交：用匹配表里的需求点兜底
        $this->assertStringContainsString('作战地图', $this->sentTo('spec-runs')[0]['spec_text']);
    }

    public function test_listing_refreshes_generation_status(): void
    {
        [$session, $page] = $this->sessionWithPage();
        $page->update(['status' => CustomPage::GENERATING, 'page_id' => 11, 'column_id' => 301, 'system_app_id' => 88]);

        $r = $this->withHeaders($this->headers())->getJson("/api/v1/ai/sessions/{$session->id}/custom-pages")->assertOk();
        $this->assertSame('generating', $r->json('data.items.0.status'));
        $this->assertTrue($r->json('data.page_ai.enabled'));

        $this->runStatus = ['run_status' => 'done', 'published' => true];
        $this->withHeaders($this->headers())->getJson("/api/v1/ai/sessions/{$session->id}/custom-pages")->assertOk()->assertJsonPath('data.items.0.status', 'ready');

        CustomPage::query()->whereKey($page->id)->update(['status' => CustomPage::GENERATING]);
        $this->runStatus = ['run_status' => 'failed', 'published' => false, 'error' => '编译没通过'];
        $this->withHeaders($this->headers())->getJson("/api/v1/ai/sessions/{$session->id}/custom-pages")->assertOk()
            ->assertJsonPath('data.items.0.status', 'failed')->assertJsonPath('data.items.0.error', '编译没通过');

        $this->withHeaders($this->headers(8))->getJson("/api/v1/ai/sessions/{$session->id}/custom-pages")->assertStatus(404);
    }

    public function test_spec_edit_and_retry_after_publish(): void
    {
        [$session, $page] = $this->sessionWithPage(CustomPage::SPEC_PENDING);
        $url = "/api/v1/ai/sessions/{$session->id}/custom-pages/{$page->id}";

        $this->withHeaders($this->headers())->putJson($url, ['spec_text' => '   '])->assertStatus(422);
        $this->withHeaders($this->headers())->putJson($url, ['spec_text' => '页面按地区显示客户。', 'name' => '客户地图'])->assertOk()
            ->assertJsonPath('data.status', 'spec_ready')->assertJsonPath('data.name', '客户地图');

        // 系统还没发布：不让单独生成
        $this->withHeaders($this->headers())->postJson($url.'/publish')->assertStatus(422);

        $this->markPublished($session, 88);
        $this->withHeaders($this->headers())->postJson($url.'/publish')->assertOk()->assertJsonPath('data.status', 'generating');
        $this->assertSame(200, $this->sentTo('/system-apps/88/columns')[0]['parent_id']);

        // 在做的时候不让改需求书
        $this->withHeaders($this->headers())->putJson($url, ['spec_text' => '再改'])->assertStatus(422);
        $this->withHeaders($this->headers(8))->putJson($url, ['spec_text' => 'x'])->assertStatus(404);
    }

    public function test_retry_for_not_enabled_company_reports_contact_platform(): void
    {
        $this->pageAiEnabled = false;
        [$session, $page] = $this->sessionWithPage();
        $this->markPublished($session, 88);

        $r = $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$session->id}/custom-pages/{$page->id}/publish")->assertStatus(422);
        $this->assertStringContainsString('联系平台', $r->json('message'));
        $this->assertSame(CustomPage::NOT_ENABLED, $page->refresh()->status);
    }

    /** AIK：差异同步不碰自定义页面栏目（不在蓝图 columns 里），同步后补建新判定的页面，已在做的不重复交 */
    public function test_sync_publishes_new_pages_and_leaves_custom_page_columns_alone(): void
    {
        [$session, $page] = $this->sessionWithPage();
        $bp = ['app' => ['name' => '销售管理'], 'columns' => [['key' => 'grp_sales', 'name' => '销售', 'node_type' => 'group']]];
        $outcome = app(\App\Publish\BlueprintSyncer::class)->sync(new TenantWriter(7, 42), 88, $bp, $bp, ['columns' => ['grp_sales' => 200]]);
        $this->assertSame('succeeded', $outcome->status);
        $this->assertSame([], array_values(array_filter($this->sent, static fn (Request $r): bool => $r->method() === 'DELETE')));

        $publisher = app(CustomPagePublisher::class);
        $this->assertSame(1, $publisher->publishAfterSync(new TenantWriter(7, 42), 88, $session->id, ['grp_sales' => 200])['started']);
        $this->assertSame(CustomPage::GENERATING, $page->refresh()->status);
        $this->assertSame(200, $this->sentTo('/system-apps/88/columns')[0]['parent_id']);
        // 再同步一次：在做的不再交
        $this->assertSame(0, $publisher->publishAfterSync(new TenantWriter(7, 42), 88, $session->id, ['grp_sales' => 200])['total']);
        $this->assertCount(1, $this->sentTo('spec-runs'));
    }

    /** AIK：回滚删了应用之后，行退回待发布；重新发布到新应用时重新建栏目、重新生成 */
    public function test_rollback_resets_rows_so_republish_recreates_pages(): void
    {
        [$session, $page] = $this->sessionWithPage();
        app(CustomPagePublisher::class)->publishForImport(new TenantWriter(7, 42), 88, $session->id, 7, ['grp_sales' => 200]);
        $page->refresh()->update(['status' => CustomPage::READY]);

        $this->assertSame(0, CustomPagePublisher::resetAfterRollback(8, 88), '别的企业的同号应用不动');
        $this->assertSame(1, CustomPagePublisher::resetAfterRollback(7, 88));
        $page->refresh();
        $this->assertSame(CustomPage::SPEC_READY, $page->status);
        $this->assertNull($page->column_id);
        $this->assertNull($page->system_app_id);

        $summary = app(CustomPagePublisher::class)->publishForImport(new TenantWriter(7, 42), 99, $session->id, 7, ['grp_sales' => 210]);
        $this->assertSame(1, $summary['started']);
        $this->assertSame(99, $page->refresh()->system_app_id);
        $created = array_values(array_filter($this->sentTo('/system-apps/99/columns'), static fn (Request $r): bool => $r->method() === 'POST'));
        $this->assertCount(1, $created);
        $this->assertSame(210, $created[0]['parent_id']);
    }

    private function markPublished(AiGenSession $session, int $appId): void
    {
        $session->forceFill(['target_system_app_id' => $appId])->save();
        \App\Models\AiGenImportRun::query()->create([
            'company_id' => 7, 'session_id' => $session->id, 'blueprint_id' => 1, 'status' => 'succeeded', 'attempt' => 1,
            'id_map_json' => ['columns' => ['grp_sales' => 200]], 'target_system_app_id' => $appId,
        ]);
    }
}

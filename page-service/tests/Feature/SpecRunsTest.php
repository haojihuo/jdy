<?php

namespace Tests\Feature;

use App\Models\AssistEvent;
use App\Models\AssistRun;
use App\Models\Page;
use App\Models\PageVersion;
use App\Page\Assistant\EventLog;
use App\Page\Assistant\RunCloser;
use App\Page\Assistant\RunContext;
use App\Page\Assistant\Tools;
use App\Page\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 契约 17 · A9：ai-service 按需求书让页面 AI 做页面的内部接口 + 自动模式（不等人、做完自动发布）。
 * 名单里的企业是 1（phpunit.xml 的 PAGE_AI_COMPANIES），模型一律不真调。
 */
class SpecRunsTest extends TestCase
{
    use RefreshDatabase;

    // page-internal 的专用口令（XA · RA P2-11，phpunit.xml 的 PAGE_INTERNAL_AI_TOKEN）；AI_INTERNAL_TOKEN（test-ai-token）不再被认
    private const AI_TOKEN = 'test-page-ai-token';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function headers(int $company = 1, int $user = 42, ?string $token = self::AI_TOKEN): array
    {
        $h = ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user, 'X-Delegate-Id' => '9', 'X-Delegate-Payer-Company-Id' => '3'];
        if ($token !== null) {
            $h['X-Ai-Internal-Token'] = $token;
        }

        return $h;
    }

    private string $level = 'super_admin';

    private bool $designable = true;

    private bool $faked = false;

    /** company-service：$level 等级；系统 1 里栏目 2 是自定义页面、3 是表单（假接口只挂一次，之后改属性即可） */
    private function fakeCompany(string $level = 'super_admin', bool $designable = true): void
    {
        $this->level = $level;
        $this->designable = $designable;
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake([
            'company.test/api/v1/internal/admin-perm/effective*' => fn () => Http::response(['permission_level' => $this->level]),
            'company.test/api/v1/system-apps/1/columns/*/publish' => fn () => Http::response(['id' => 1], $this->designable ? 200 : 403),
            'company.test/api/v1/system-apps/1/columns' => Http::response([
                ['id' => 2, 'name' => '排班看板', 'node_type' => 'custom_page', 'system_app_id' => 1],
                ['id' => 3, 'name' => '请假单', 'node_type' => 'form', 'system_app_id' => 1],
            ]),
            'company.test/api/v1/form-designer/maintain-access' => Http::response(['access' => 'edit']),
            'company.test/*' => Http::response([], 404),
            'ai.test/*' => Http::response(['data' => ['enforced' => false]]),
        ]);
    }

    private function body(array $over = []): array
    {
        return $over + ['system_id' => 1, 'column_id' => 2, 'name' => '排班看板', 'spec_text' => '【按需求书自动生成页面】排班看板：按周显示每人班次。', 'auto_publish' => true, 'ref' => 'ai-session:5:p1'];
    }

    public function test_internal_routes_require_ai_internal_token(): void
    {
        $this->fakeCompany();
        $this->getJson('/api/v1/page-internal/spec-capability', $this->headers(1, 42, null))->assertStatus(403);
        $this->getJson('/api/v1/page-internal/spec-capability', $this->headers(1, 42, 'wrong'))->assertStatus(403);
        // 网关口令不能代替内部口令
        $this->getJson('/api/v1/page-internal/spec-capability', $this->headers(1, 42, null) + ['X-Page-Gateway-Token' => 'test-internal-token'])->assertStatus(403);
        // 网关 / 写死系统也有的 AI_INTERNAL_TOKEN 不能进 page-internal
        $this->getJson('/api/v1/page-internal/spec-capability', $this->headers(1, 42, 'test-ai-token'))->assertStatus(403);
        config(['assistant.page_internal_ai_token' => '']);
        $this->getJson('/api/v1/page-internal/spec-capability', $this->headers())->assertStatus(403);
    }

    public function test_capability_follows_company_allow_list(): void
    {
        $this->fakeCompany();
        $this->getJson('/api/v1/page-internal/spec-capability', $this->headers(1))->assertOk()->assertJson(['enabled' => true, 'reason' => null]);
        $r = $this->getJson('/api/v1/page-internal/spec-capability', $this->headers(7))->assertOk();
        $this->assertFalse($r->json('enabled'));
        $this->assertStringContainsString('联系平台', $r->json('reason'));
    }

    public function test_start_creates_page_and_queues_auto_run_with_delegate(): void
    {
        $this->fakeCompany();
        $r = $this->postJson('/api/v1/page-internal/spec-runs', $this->body(), $this->headers())->assertStatus(202);

        app(CompanyContext::class)->set(1);
        $page = Page::query()->findOrFail($r->json('page_id'));
        $this->assertSame(2, (int) $page->column_id);
        $this->assertSame('排班看板', $page->name);
        $run = AssistRun::query()->findOrFail($r->json('run_id'));
        $this->assertSame(AssistRun::QUEUED, $run->status);
        $this->assertTrue($run->state['auto']);
        $this->assertTrue($run->state['auto_publish']);
        $this->assertSame('ai-session:5:p1', $run->state['origin_ref']);
        $this->assertSame(['delegate_id' => 9, 'payer_company_id' => 3], $run->state['delegate']);
        $this->assertFalse($run->state['plan_accepted']);

        // 同一栏目再交一次：页面复用，正在做 → 409
        $again = $this->postJson('/api/v1/page-internal/spec-runs', $this->body(), $this->headers())->assertStatus(409);
        $this->assertSame($page->id, $again->json('page_id'));
        app(CompanyContext::class)->set(1);
        $this->assertSame(1, Page::query()->count());

        $s = $this->getJson('/api/v1/page-internal/spec-runs/'.$page->id, $this->headers())->assertOk();
        $this->assertSame('running', $s->json('run_status'));
        $this->assertFalse($s->json('published'));
    }

    public function test_start_keeps_existing_permission_checks(): void
    {
        $this->fakeCompany('employee');
        $this->postJson('/api/v1/page-internal/spec-runs', $this->body(), $this->headers())->assertStatus(403)->assertJson(['code' => 'PAGE_FORBIDDEN']);

        Cache::flush();
        $this->fakeCompany('admin', false);
        $this->postJson('/api/v1/page-internal/spec-runs', $this->body(), $this->headers())->assertStatus(403);

        Cache::flush();
        $this->fakeCompany();
        $this->postJson('/api/v1/page-internal/spec-runs', $this->body(['column_id' => 3]), $this->headers())->assertStatus(422)->assertJson(['code' => 'PAGE_COLUMN_INVALID']);
        // 不在名单里的企业
        $this->postJson('/api/v1/page-internal/spec-runs', $this->body(), $this->headers(7))->assertStatus(403)->assertJson(['code' => 'ASSISTANT_DISABLED']);

        app(CompanyContext::class)->set(1);
        $this->assertSame(0, Page::query()->count());
    }

    public function test_status_of_other_company_page_is_404(): void
    {
        $this->fakeCompany();
        $id = $this->postJson('/api/v1/page-internal/spec-runs', $this->body(), $this->headers())->assertStatus(202)->json('page_id');
        $this->getJson('/api/v1/page-internal/spec-runs/'.$id, $this->headers(7))->assertStatus(404);
    }

    public function test_auto_mode_does_not_wait_for_people(): void
    {
        $this->fakeCompany();
        app(CompanyContext::class)->set(1);
        $page = Page::query()->create(['system_id' => 1, 'column_id' => 2, 'name' => 'p', 'status' => Page::DRAFT, 'created_by' => 42, 'updated_by' => 42]);
        $run = AssistRun::query()->create([
            'page_id' => $page->id, 'system_id' => 1, 'column_id' => 2, 'user_id' => 42, 'status' => AssistRun::RUNNING,
            'active_page_id' => $page->id, 'state' => ['auto' => true, 'plan_accepted' => false, 'base_from' => []],
        ]);
        $c = new RunContext($run, $page, app(EventLog::class));
        $tools = app(Tools::class);

        $ask = $tools->run($c, 'ask_user', ['question' => '要不要显示加班？', 'options' => ['要', '不要']]);
        $this->assertNull($ask['wait']);
        $this->assertStringContainsString('自动模式', (string) $ask['result']);
        $this->assertSame(0, AssistEvent::query()->where('type', 'question')->count());

        $plan = $tools->run($c, 'propose_plan', ['title' => '排班看板', 'summary' => '按周显示班次', 'blocks' => [['title' => '周视图']]]);
        $this->assertNull($plan['wait']);
        $this->assertTrue($c->get('plan_accepted'));
        $event = AssistEvent::query()->where('type', 'plan')->firstOrFail();
        $this->assertSame('accepted', $event->payload['status']);
    }

    public function test_manual_mode_still_waits(): void
    {
        $this->fakeCompany();
        app(CompanyContext::class)->set(1);
        $page = Page::query()->create(['system_id' => 1, 'column_id' => 2, 'name' => 'p', 'status' => Page::DRAFT, 'created_by' => 42, 'updated_by' => 42]);
        $run = AssistRun::query()->create([
            'page_id' => $page->id, 'system_id' => 1, 'column_id' => 2, 'user_id' => 42, 'status' => AssistRun::RUNNING,
            'active_page_id' => $page->id, 'state' => ['plan_accepted' => false],
        ]);
        $c = new RunContext($run, $page, app(EventLog::class));
        $ask = app(Tools::class)->run($c, 'ask_user', ['question' => '要不要显示加班？']);
        $this->assertSame('ask', $ask['wait']);
        $plan = app(Tools::class)->run($c, 'propose_plan', ['title' => 't', 'summary' => 's', 'blocks' => [['title' => 'b']]]);
        $this->assertSame('plan', $plan['wait']);
        $this->assertFalse($c->get('plan_accepted'));
    }

    public function test_done_without_built_version_reports_unpublished(): void
    {
        $this->fakeCompany();
        app(CompanyContext::class)->set(1);
        $page = Page::query()->create(['system_id' => 1, 'column_id' => 2, 'name' => 'p', 'status' => Page::DRAFT, 'created_by' => 42, 'updated_by' => 42]);
        $run = AssistRun::query()->create([
            'page_id' => $page->id, 'system_id' => 1, 'column_id' => 2, 'user_id' => 42, 'status' => AssistRun::RUNNING,
            'active_page_id' => $page->id, 'state' => ['auto' => true, 'auto_publish' => true, 'built_version_id' => 0],
        ]);
        app(RunCloser::class)->close($run, AssistRun::DONE);

        $run->refresh();
        $this->assertFalse($run->state['auto_published']);
        $this->assertNotEmpty($run->state['auto_publish_error']);
        $this->assertSame(Page::DRAFT, $page->refresh()->status);

        $s = $this->getJson('/api/v1/page-internal/spec-runs/'.$page->id, $this->headers())->assertOk();
        $this->assertSame('done', $s->json('run_status'));
        $this->assertFalse($s->json('published'));
        $this->assertNotEmpty($s->json('error'));
    }

    public function test_auto_publish_rechecks_design_permission_of_the_publisher(): void
    {
        // 交需求书时是管理员；这一轮做完时已经被降成普通员工 → 不发布，原因写进 auto_publish_error
        $this->fakeCompany('employee');
        app(CompanyContext::class)->set(1);
        $page = Page::query()->create(['system_id' => 1, 'column_id' => 2, 'name' => 'p', 'status' => Page::DRAFT, 'created_by' => 42, 'updated_by' => 42]);
        $version = PageVersion::query()->create([
            'page_id' => $page->id, 'version_no' => 1, 'manifest' => [], 'resolved' => [], 'source' => 'x', 'source_digest' => str_repeat('0', 64),
            'build_status' => PageVersion::OK, 'bundle_key' => 'k'.bin2hex(random_bytes(8)), 'created_by' => 42,
        ]);
        $run = AssistRun::query()->create([
            'page_id' => $page->id, 'system_id' => 1, 'column_id' => 2, 'user_id' => 42, 'status' => AssistRun::RUNNING,
            'active_page_id' => $page->id, 'state' => ['auto' => true, 'auto_publish' => true, 'built_version_id' => $version->id],
        ]);
        app(RunCloser::class)->close($run, AssistRun::DONE);

        $run->refresh();
        $this->assertFalse($run->state['auto_published']);
        $this->assertStringContainsString('设计权限', (string) $run->state['auto_publish_error']);
        $page->refresh();
        $this->assertSame(Page::DRAFT, $page->status);
        $this->assertNull($page->published_version_id);

        // 还是管理员但这个系统的设计权限被收回 → 同样不发布
        Cache::flush();
        $this->fakeCompany('admin', false);
        $run2 = AssistRun::query()->create([
            'page_id' => $page->id, 'system_id' => 1, 'column_id' => 2, 'user_id' => 42, 'status' => AssistRun::RUNNING,
            'active_page_id' => $page->id, 'state' => ['auto' => true, 'auto_publish' => true, 'built_version_id' => $version->id],
        ]);
        app(RunCloser::class)->close($run2, AssistRun::DONE);
        $this->assertStringContainsString('设计权限', (string) $run2->refresh()->state['auto_publish_error']);
        $this->assertSame(Page::DRAFT, $page->refresh()->status);
    }
}

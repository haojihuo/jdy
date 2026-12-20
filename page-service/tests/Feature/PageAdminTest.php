<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\PageSetting;
use App\Models\PageTemplate;
use App\Models\PageVersion;
use App\Page\Admin\AssistAccess;
use App\Page\Build\Compiler;
use App\Page\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\BillingFake;
use Tests\TestCase;

/**
 * 平台后台 X5（契约 product/23 X5）：/pages/admin/*（只读概览、页面助手开放范围、平台示例页模板、组件库）
 * 和企业端「从平台模板创建」。平台企业是 1（page.platform_company_ids 缺省），普通企业 7。
 */
class PageAdminTest extends TestCase
{
    use RefreshDatabase;

    private string $level = 'super_admin';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['page.settings_cache_seconds' => 0, 'page.bundle_dir' => sys_get_temp_dir().'/jdy2-x5-bundles-'.getmypid()]);
        Http::fake([
            'company.test/api/v1/internal/admin-perm/effective*' => fn () => Http::response(['permission_level' => $this->level]),
            'company.test/api/v1/system-apps/*/columns/*/publish' => Http::response(['id' => 1], 200),
            'company.test/api/v1/system-apps/*/columns' => Http::response([
                ['id' => 2, 'name' => '看板', 'node_type' => 'custom_page', 'system_app_id' => 1],
            ]),
            'company.test/api/v1/form-designer/maintain-access' => Http::response(['access' => 'edit']),
            'company.test/*' => Http::response([], 404),
            'ai.test/*' => Http::response(['data' => ['enforced' => false]]),
        ]);
        // 不真起 node：编译一律通过
        $this->app->instance(Compiler::class, new class extends Compiler
        {
            public function compile(string $source, array $sourceKeys): array
            {
                return ['ok' => true, 'errors' => [], 'js' => 'export default {}', 'css' => '', 'used_sources' => []];
            }

            public function runtimeVersion(): ?string
            {
                return '1.0.0';
            }
        });
    }

    private function h(int $company = 1, int $user = 42, bool $token = true): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user] + ($token ? ['X-Page-Gateway-Token' => 'test-internal-token'] : []);
    }

    private function outboxActions(): array
    {
        if (! Schema::hasTable('jdy_log_outbox')) {
            return [];
        }

        return DB::table('jdy_log_outbox')->get()->map(function ($r) {
            $p = json_decode((string) ($r->payload ?? '{}'), true);

            return is_array($p) ? ($p['action'] ?? null) : null;
        })->filter()->values()->all();
    }

    // ------------------------------------------------------------------

    public function test_admin_routes_only_for_platform_admins(): void
    {
        $this->getJson('/api/v1/pages/admin/overview', $this->h(1, 42, false))->assertStatus(403);
        $this->getJson('/api/v1/pages/admin/overview', $this->h(7))->assertStatus(403)->assertJson(['code' => 'PAGE_PLATFORM_ONLY']);
        $this->level = 'employee';
        Cache::flush();
        $this->getJson('/api/v1/pages/admin/assist-access', $this->h(1))->assertStatus(403);
        $this->putJson('/api/v1/pages/admin/assist-access', ['mode' => 'all', 'company_ids' => [], 'version' => 0, 'confirm' => true, 'reason' => '测试'], $this->h(1))->assertStatus(403);
        $this->level = 'admin';
        Cache::flush();
        $this->getJson('/api/v1/pages/admin/assist-access', $this->h(1))->assertOk();
        // 平台企业号可配
        config(['page.platform_company_ids' => [9]]);
        Cache::flush();
        $this->getJson('/api/v1/pages/admin/assist-access', $this->h(1))->assertStatus(403);
        $this->getJson('/api/v1/pages/admin/assist-access', $this->h(9))->assertOk();
    }

    public function test_overview_is_read_only_and_never_shows_keys(): void
    {
        $r = $this->getJson('/api/v1/pages/admin/overview', $this->h())->assertOk();
        $chain = $r->json('models.chain');
        $this->assertSame(['kimi-k3.1-pro', 'qwen4-max', 'glm-5.4'], array_column($chain, 'id'));
        $this->assertTrue($chain[0]['key_configured']);
        $this->assertSame('Kimi', $chain[0]['provider_label']);
        $this->assertSame(500, $r->json('page_limits.max_pages_per_company'));
        $this->assertSame(30, $r->json('assistant_limits.max_rounds'));
        $body = $r->getContent();
        foreach (['test-kimi', 'test-qwen', 'test-zhipu', 'test-ai-token', 'test-internal-token', 'test-page-ai-token'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        // 只有 GET
        $this->postJson('/api/v1/pages/admin/overview', [], $this->h())->assertStatus(405);
    }

    public function test_assist_access_defaults_to_env_and_requires_l2_confirm(): void
    {
        $r = $this->getJson('/api/v1/pages/admin/assist-access', $this->h())->assertOk();
        $r->assertJson(['mode' => 'list', 'company_ids' => [1], 'source' => 'env', 'version' => 0, 'env_default' => ['mode' => 'list', 'company_ids' => [1]]]);

        // 没二次确认 / 没原因
        $this->putJson('/api/v1/pages/admin/assist-access', ['mode' => 'all', 'company_ids' => [], 'version' => 0], $this->h())->assertStatus(422)->assertJson(['code' => 'CONFIRM_REQUIRED']);
        $this->putJson('/api/v1/pages/admin/assist-access', ['mode' => 'all', 'company_ids' => [], 'version' => 0, 'confirm' => true, 'reason' => ' '], $this->h())->assertStatus(422);
        $this->putJson('/api/v1/pages/admin/assist-access', ['mode' => 'all', 'company_ids' => [], 'version' => 0, 'confirm' => 'yes', 'reason' => '对外开放'], $this->h())->assertStatus(422);
        // 不认识的方式
        $this->putJson('/api/v1/pages/admin/assist-access', ['mode' => 'everyone', 'company_ids' => [], 'version' => 0, 'confirm' => true, 'reason' => '对外开放'], $this->h())->assertStatus(422)->assertJson(['code' => 'VALIDATION_FAILED']);
        $this->assertSame(0, PageSetting::query()->count());

        $ok = $this->putJson('/api/v1/pages/admin/assist-access', ['mode' => 'plan', 'company_ids' => [9, '3', 3], 'version' => 0, 'confirm' => true, 'reason' => '按套餐开放'], $this->h())->assertOk();
        $ok->assertJson(['mode' => 'plan', 'company_ids' => [3, 9], 'source' => 'db', 'version' => 1, 'reason' => '按套餐开放', 'updated_by' => 42]);
        $this->assertContains('custom_page.assist_access.update', $this->outboxActions());

        // 版本对不上（别人先改了）
        $this->putJson('/api/v1/pages/admin/assist-access', ['mode' => 'all', 'company_ids' => [], 'version' => 0, 'confirm' => true, 'reason' => '再改'], $this->h())->assertStatus(409)->assertJson(['code' => 'PAGE_SETTING_CONFLICT']);
        $this->putJson('/api/v1/pages/admin/assist-access', ['mode' => 'all', 'company_ids' => [], 'version' => 1, 'confirm' => true, 'reason' => '全开'], $this->h())->assertOk()->assertJson(['mode' => 'all', 'version' => 2]);

        // 恢复默认：也要 L2
        $this->postJson('/api/v1/pages/admin/assist-access/reset', ['version' => 2], $this->h())->assertStatus(422);
        $this->postJson('/api/v1/pages/admin/assist-access/reset', ['version' => 1, 'confirm' => true, 'reason' => '回退'], $this->h())->assertStatus(409);
        $this->postJson('/api/v1/pages/admin/assist-access/reset', ['version' => 2, 'confirm' => true, 'reason' => '回退'], $this->h())->assertOk()->assertJson(['mode' => 'list', 'company_ids' => [1], 'source' => 'env']);
        $this->assertContains('custom_page.assist_access.reset', $this->outboxActions());
    }

    public function test_assist_access_modes_gate_the_assistant(): void
    {
        $access = app(AssistAccess::class);
        // .env 名单 [1]
        $this->assertTrue($access->allows(1));
        $this->assertFalse($access->allows(7));
        $this->getJson('/api/v1/pages/admin/assist-access', $this->h())->assertOk();

        $this->putJson('/api/v1/pages/admin/assist-access', ['mode' => 'list', 'company_ids' => [7], 'version' => 0, 'confirm' => true, 'reason' => '试点'], $this->h())->assertOk();
        $this->assertTrue($access->allows(7));
        $this->assertFalse($access->allows(1));

        $this->putJson('/api/v1/pages/admin/assist-access', ['mode' => 'all', 'company_ids' => [], 'version' => 1, 'confirm' => true, 'reason' => '全开'], $this->h())->assertOk();
        $this->assertTrue($access->allows(123));
        $this->assertFalse($access->allows(0));

        // 按套餐：billing 说企业 7 没有 f_page_assist、企业 8 有；名单里的 5 不看套餐
        $billing = BillingFake::install();
        $billing->company(7, [], ['f_page_assist' => 0]);
        $billing->company(8, [], ['f_page_assist' => 1]);
        $this->putJson('/api/v1/pages/admin/assist-access', ['mode' => 'plan', 'company_ids' => [5], 'version' => 2, 'confirm' => true, 'reason' => '按套餐'], $this->h())->assertOk();
        $this->assertFalse($access->allows(7));
        $this->assertStringContainsString('套餐', (string) $access->reasonFor(7));
        $this->assertTrue($access->allows(8));
        $this->assertTrue($access->allows(5));

        // 助手的入口跟着走：企业 7 的 spec-capability 是关的
        $r = $this->getJson('/api/v1/page-internal/spec-capability', ['X-Company-Id' => '7', 'X-User-Id' => '42', 'X-Ai-Internal-Token' => 'test-page-ai-token'])->assertOk();
        $this->assertFalse($r->json('enabled'));
    }

    public function test_assist_access_falls_back_to_env_when_table_missing_or_value_bad(): void
    {
        PageSetting::query()->create(['key' => AssistAccess::KEY, 'value' => ['mode' => 'nonsense'], 'version' => 3, 'updated_by' => 1]);
        $r = $this->getJson('/api/v1/pages/admin/assist-access', $this->h())->assertOk();
        $r->assertJson(['mode' => 'list', 'company_ids' => [1], 'source' => 'env', 'invalid_stored_value' => true]);

        Schema::drop('pg_settings');
        $access = app(AssistAccess::class);
        $this->assertTrue($access->allows(1));
        $this->assertFalse($access->allows(7));
        $this->assertSame('env', $access->current()['source']);
    }

    // ------------------------------------------------------------------

    /** 平台企业里做好一个页面（一版编译通过） */
    private function platformPage(array $manifest = ['sources' => []]): array
    {
        app(CompanyContext::class)->set(1);
        $page = Page::query()->create(['system_id' => 1, 'column_id' => 2, 'name' => '示例看板', 'status' => 'draft', 'created_by' => 42, 'updated_by' => 42]);
        $v = PageVersion::query()->create([
            'page_id' => $page->id, 'version_no' => 1, 'manifest' => $manifest, 'resolved' => ['sources' => [], 'actions' => []],
            'source' => '<template><PgPage title="示例" /></template>', 'source_digest' => str_repeat('a', 64),
            'build_status' => PageVersion::OK, 'runtime_version' => '1.0.0', 'created_by' => 42,
        ]);
        $page->current_version_id = $v->id;
        $page->save();
        app(CompanyContext::class)->clear();

        return [$page->id, $v->id];
    }

    public function test_template_lifecycle_and_tenant_visibility(): void
    {
        [$pageId, $vid] = $this->platformPage(['sources' => [['key' => 'hazards', 'from' => ['form' => [1, 3]], 'fields' => ['a']]]]);
        $src = $this->getJson('/api/v1/pages/admin/template-sources', $this->h())->assertOk();
        $this->assertSame($pageId, $src->json('items.0.id'));
        $this->assertSame($vid, $src->json('items.0.versions.0.id'));

        $this->postJson('/api/v1/pages/admin/templates', ['page_id' => 999, 'name' => 'x'], $this->h())->assertStatus(404);
        $t = $this->postJson('/api/v1/pages/admin/templates', ['page_id' => $pageId, 'name' => '安全看板示例', 'category' => '安全', 'description' => '隐患统计'], $this->h())->assertStatus(201);
        $tid = $t->json('id');
        $t->assertJson(['status' => 'draft', 'source_version_id' => $vid, 'sources' => [['name' => 'hazards', 'kind' => 'form']]]);
        $this->assertStringContainsString('PgPage', $t->json('source'));

        // 企业看不到草稿
        $this->getJson('/api/v1/pages/templates', $this->h(7))->assertOk()->assertJson(['items' => []]);
        $this->getJson('/api/v1/pages/templates/'.$tid, $this->h(7))->assertStatus(404);

        // 发布要 L2
        $this->postJson("/api/v1/pages/admin/templates/{$tid}/publish", [], $this->h())->assertStatus(422)->assertJson(['code' => 'CONFIRM_REQUIRED']);
        $this->postJson("/api/v1/pages/admin/templates/{$tid}/publish", ['confirm' => true, 'reason' => '上线示例'], $this->h())->assertOk()->assertJson(['status' => 'published']);
        $list = $this->getJson('/api/v1/pages/templates', $this->h(7))->assertOk();
        $this->assertSame([$tid], array_column($list->json('items'), 'id'));
        $this->assertArrayNotHasKey('source_page_id', $list->json('items.0'));
        $this->assertArrayNotHasKey('source', $list->json('items.0'));
        $this->getJson('/api/v1/pages/templates/'.$tid, $this->h(7))->assertOk()->assertJsonPath('name', '安全看板示例');
        // 普通成员看不到
        $this->level = 'employee';
        Cache::flush();
        $this->getJson('/api/v1/pages/templates', $this->h(7))->assertStatus(403);
        $this->level = 'super_admin';
        Cache::flush();

        // 改名（L1），发布中不能删
        $this->patchJson("/api/v1/pages/admin/templates/{$tid}", ['name' => '安全看板', 'sort' => 5], $this->h())->assertOk()->assertJson(['name' => '安全看板', 'sort' => 5]);
        $this->deleteJson("/api/v1/pages/admin/templates/{$tid}", [], $this->h())->assertStatus(409);
        $this->postJson("/api/v1/pages/admin/templates/{$tid}/unpublish", ['confirm' => true, 'reason' => '内容要改'], $this->h())->assertOk()->assertJson(['status' => 'offline']);
        $this->getJson('/api/v1/pages/templates', $this->h(7))->assertOk()->assertJson(['items' => []]);
        $this->postJson("/api/v1/pages/admin/templates/{$tid}/unpublish", ['confirm' => true, 'reason' => '再下架'], $this->h())->assertStatus(409);
        $this->deleteJson("/api/v1/pages/admin/templates/{$tid}", [], $this->h())->assertOk();
        $this->assertSame(0, PageTemplate::query()->count());

        foreach (['custom_page.template.create', 'custom_page.template.publish', 'custom_page.template.update', 'custom_page.template.unpublish', 'custom_page.template.delete'] as $a) {
            $this->assertContains($a, $this->outboxActions());
        }

        // 普通企业碰不了平台接口
        $this->postJson('/api/v1/pages/admin/templates', ['page_id' => $pageId, 'name' => 'x'], $this->h(7))->assertStatus(403);
    }

    public function test_template_must_come_from_platform_company_built_version(): void
    {
        // 企业 7 的页面：平台接口在平台企业的上下文里查不到
        app(CompanyContext::class)->set(7);
        $page = Page::query()->create(['system_id' => 1, 'column_id' => 2, 'name' => '别人的', 'status' => 'draft', 'created_by' => 1, 'updated_by' => 1]);
        app(CompanyContext::class)->clear();
        $this->postJson('/api/v1/pages/admin/templates', ['page_id' => $page->id, 'name' => 'x'], $this->h())->assertStatus(404);

        [$pageId, $vid] = $this->platformPage();
        DB::table('pg_versions')->where('id', $vid)->update(['build_status' => PageVersion::FAILED]);
        $this->postJson('/api/v1/pages/admin/templates', ['page_id' => $pageId, 'name' => 'x'], $this->h())->assertStatus(409)->assertJson(['code' => 'PAGE_NOT_BUILT']);
    }

    public function test_tenant_copies_template_into_own_page(): void
    {
        [$pageId] = $this->platformPage();
        $tid = $this->postJson('/api/v1/pages/admin/templates', ['page_id' => $pageId, 'name' => '空白示例'], $this->h())->assertStatus(201)->json('id');
        $this->postJson("/api/v1/pages/admin/templates/{$tid}/publish", ['confirm' => true, 'reason' => '上线'], $this->h())->assertOk();

        app(CompanyContext::class)->set(7);
        $mine = Page::query()->create(['system_id' => 1, 'column_id' => 2, 'name' => '我的看板', 'status' => 'draft', 'created_by' => 42, 'updated_by' => 42]);
        app(CompanyContext::class)->clear();

        // 别的企业的页面号：查不到
        $this->postJson("/api/v1/pages/{$pageId}/from-template", ['template_id' => $tid], $this->h(7))->assertStatus(404);
        $r = $this->postJson("/api/v1/pages/{$mine->id}/from-template", ['template_id' => $tid], $this->h(7))->assertStatus(201);
        $r->assertJson(['build_status' => 'ok', 'is_current' => true, 'note' => '来自平台模板「空白示例」']);
        $this->assertStringContainsString('PgPage', $r->json('source'));
        app(CompanyContext::class)->set(7);
        $this->assertSame(1, PageVersion::query()->where('page_id', $mine->id)->count());
        app(CompanyContext::class)->clear();
        $this->assertSame(1, PageTemplate::query()->find($tid)->use_count);

        // 没发布的模板不能用
        $this->postJson("/api/v1/pages/admin/templates/{$tid}/unpublish", ['confirm' => true, 'reason' => '下架'], $this->h())->assertOk();
        $this->postJson("/api/v1/pages/{$mine->id}/from-template", ['template_id' => $tid], $this->h(7))->assertStatus(404);
    }

    public function test_tenant_copy_with_foreign_sources_returns_template_for_editor(): void
    {
        [$pageId] = $this->platformPage(['sources' => [['key' => 'hazards', 'from' => ['form' => [1, 3]], 'fields' => ['a']]]]);
        $tid = $this->postJson('/api/v1/pages/admin/templates', ['page_id' => $pageId, 'name' => '带数据源'], $this->h())->json('id');
        $this->postJson("/api/v1/pages/admin/templates/{$tid}/publish", ['confirm' => true, 'reason' => '上线'], $this->h())->assertOk();
        app(CompanyContext::class)->set(7);
        $mine = Page::query()->create(['system_id' => 1, 'column_id' => 2, 'name' => '我的', 'status' => 'draft', 'created_by' => 42, 'updated_by' => 42]);
        app(CompanyContext::class)->clear();

        $r = $this->postJson("/api/v1/pages/{$mine->id}/from-template", ['template_id' => $tid], $this->h(7))->assertStatus(422);
        $r->assertJson(['code' => 'PAGE_TEMPLATE_NEEDS_SOURCES']);
        $this->assertNotEmpty($r->json('errors'));
        $this->assertSame('hazards', $r->json('template.manifest.sources.0.key'));
        app(CompanyContext::class)->set(7);
        $this->assertSame(0, PageVersion::query()->where('page_id', $mine->id)->count());
    }

    public function test_sdk_catalog_lists_kit_components_and_methods(): void
    {
        $r = $this->getJson('/api/v1/pages/admin/sdk', $this->h())->assertOk();
        $this->assertSame('1.0.0', $r->json('sdk_version'));
        $names = array_column($r->json('components'), 'name');
        foreach (['PgPage', 'PgTable', 'PgChart', 'PgStat'] as $n) {
            $this->assertContains($n, $names);
        }
        $table = collect($r->json('components'))->firstWhere('name', 'PgTable');
        $this->assertTrue($table['documented']);
        $this->assertStringContainsString('columns', $table['props']);
        $sigs = array_column($r->json('methods'), 'signature');
        $this->assertContains('sdk.query(name, params?)', $sigs);
        $this->assertContains('useQuery(name, params?, options?)', $sigs);
    }
}

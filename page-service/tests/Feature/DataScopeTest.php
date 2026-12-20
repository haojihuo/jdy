<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\PageVersion;
use App\Page\Access\DataScope;
use App\Page\Access\TotalGuard;
use App\Page\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * XJ（S08 的规则用到自定义页面）：能打开页面，不等于能看表单里的全部数据。
 * 记录和字段永远按查看人；总条数按清单的 data_scope：viewer 按查看人，all（和没有设置的老页面）按全部数据。
 * 假数据：表单栏目 3 一共 30 条（销售 20、客服 6、法务 1、其他 3），员工 42 自己建的 4 条。k_cost 在设计器里隐藏。
 */
class DataScopeTest extends TestCase
{
    use RefreshDatabase;

    private const COUNTS = ['' => 30, '销售' => 20, '客服' => 6, '法务' => 1, '销售2' => 26];

    private string $level = 'employee';

    /** @var array<string, mixed> */
    private array $access = ['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_own', 'created_by_user_ids' => [42]];

    private int $accessStatus = 200;

    /** @var array<string, mixed> */
    private array $flow = ['source_forms' => [['system_id' => 1, 'column_id' => 3]], 'all_grouped' => false];

    private string $maintain = 'edit';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        app(CompanyContext::class)->set(7);
        $field = fn (string $id, string $label, string $type = 'input_text', array $x = []): array => $x + ['id' => $id, 'code' => $id, 'type' => $type, 'label' => $label];
        Http::fake([
            'company.test/api/v1/internal/admin-perm/effective*' => fn () => Http::response(['permission_level' => $this->level, 'perm_keys' => ['customPage']]), // G3：开发服 R1 还要「AI 应用权限 → 自定义页面」
            'company.test/api/v1/form-designer/maintain-access' => fn () => Http::response(['access' => $this->maintain]),
            'company.test/api/v1/system-apps/1/columns/2/publish/effective-access' => Http::response(['can_read' => true]),
            'company.test/api/v1/system-apps/1/columns/3/publish/effective-access' => fn () => Http::response($this->access, $this->accessStatus),
            'company.test/api/v1/system-apps/1/columns/*/publish' => fn () => Http::response(['id' => 1, 'definition_id' => 5], $this->level === 'employee' ? 403 : 200),
            'company.test/api/v1/system-apps/1/columns' => Http::response([
                ['id' => 2, 'name' => '页面', 'node_type' => 'custom_page', 'system_app_id' => 1],
                ['id' => 3, 'name' => '工资', 'node_type' => 'form', 'system_app_id' => 1],
            ]),
            'company.test/*' => Http::response([], 404),
            'forms.test/api/v1/forms/designer/definitions*' => Http::response(['definition' => ['id' => 5, 'system_id' => 1, 'column_id' => 3], 'schema' => ['fieldSchema' => [
                $field('k_name', '姓名'), $field('k_dept', '部门'), $field('k_pay', '工资', 'number'), $field('k_cost', '底价', 'number', ['visible' => false]), $field('k_note', '内部备注', 'input_text', ['visible' => false]),
            ]]]),
            'forms.test/api/v1/forms/instances/query' => function (Request $r) {
                $mine = $r->hasHeader('X-Form-Access-Enforce', '1');
                $dept = collect($r['filters'])->firstWhere('fieldId', 'k_dept')['value'][0] ?? '';
                $row = ['mongo_instance_id' => 'm1', 'root_values' => ['k_name' => $mine ? '我的' : '别人的', 'k_dept' => '销售', 'k_pay' => 10, 'k_cost' => 777, 'k_note' => '机密']];

                return Http::response(['items' => [$row], 'pagination' => ['total' => $mine ? 4 : (self::COUNTS[$dept] ?? 0)]]);
            },
            'datafactory.test/api/v1/internal/data-factory/dashboard-query/flows/9/fields*' => fn () => Http::response(['flow_name' => '汇总', 'fields' => [['field_code' => 'dept', 'field_name' => '部门', 'field_type' => 'text'], ['field_code' => 'top', 'field_name' => '最高的人', 'field_type' => 'text']]] + $this->flow),
            'datafactory.test/api/v1/internal/data-factory/dashboard-query/rows' => Http::response(['items' => [['dept' => '销售', 'top' => '张三']], 'total' => 12]),
        ]);
    }

    private function manifest(?string $scope): array
    {
        return ($scope === null ? [] : ['data_scope' => $scope]) + ['sources' => [
            ['key' => 'pay', 'from' => ['form' => [1, 3]], 'fields' => ['k_name', 'k_dept', 'k_pay', 'k_cost'],
                'params' => ['dept' => ['eq' => 'k_dept'], 'cost' => ['eq' => 'k_cost'], 'min' => ['eq' => 'k_pay'], 'name' => ['like' => 'k_name'], 'kw' => ['like' => ['k_name', 'k_note']], 'sort' => ['k_pay', 'k_cost']]],
            ['key' => 'flow', 'from' => ['flow' => 9], 'fields' => ['dept'], 'params' => ['dept' => ['eq' => 'dept'], 'top' => ['eq' => 'top']]],
        ]];
    }

    private function page(?string $scope): Page
    {
        app(CompanyContext::class)->set(7);   // 上一个请求结束时清掉了
        Page::query()->delete();
        $this->level = 'super_admin';
        $checked = app(\App\Page\Manifest\ManifestValidator::class)->validate($this->manifest($scope), 1, 42);
        $this->assertSame([], $checked['errors']);
        $this->level = 'employee';
        Cache::flush();
        $page = Page::query()->create(['system_id' => 1, 'column_id' => 2, 'name' => '页面', 'status' => Page::PUBLISHED, 'created_by' => 1, 'updated_by' => 1]);
        $version = PageVersion::query()->create(['page_id' => $page->id, 'version_no' => 1, 'manifest' => $this->manifest($scope), 'resolved' => $checked['resolved'], 'source' => 'x', 'source_digest' => 'x', 'build_status' => PageVersion::OK, 'created_by' => 1]);
        $page->update(['current_version_id' => $version->id, 'published_version_id' => $version->id]);

        return $page;
    }

    private function ask(Page $page, array $params = [], string $source = 'pay', array $more = [])
    {
        return $this->postJson("/api/v1/pages/{$page->id}/query", ['source' => $source, 'params' => $params] + $more, ['X-Page-Gateway-Token' => 'test-internal-token', 'X-Company-Id' => '7', 'X-User-Id' => '42']);
    }

    public function test_rows_follow_the_viewer_and_only_the_total_follows_the_setting(): void
    {
        foreach ([[null, 30], ['all', 30], ['viewer', 4]] as [$scope, $total]) {
            $page = $this->page($scope);
            $r = $this->ask($page)->assertOk();
            $this->assertSame('我的', $r->json('items.0.k_name'));
            $this->assertNull($r->json('items.0.k_cost'));
            $this->assertStringNotContainsString('777', $r->getContent());
            $this->assertSame($total, $r->json('total'));
            // 翻页时总条数和翻得到的对得上
            $this->assertSame(4, $this->ask($page, ['page' => 1])->json('total'));
            // 请求里自己写的范围不算
            $this->assertSame($total, $this->ask($page, [], 'pay', ['data_scope' => 'all'])->json('total'));
        }
        Http::assertSent(fn (Request $r): bool => $r->hasHeader('X-Form-Created-By-In', '42') && $r->hasHeader('X-User-Id', '42') && $r['column_id'] === 3);
    }

    public function test_people_without_limits_get_what_they_got_before(): void
    {
        $this->access = ['can_read' => true, 'is_super_admin' => true];
        $page = $this->page('viewer');
        $this->level = 'super_admin';
        $r = $this->ask($page)->assertOk()->assertJsonPath('total', 30)->assertJsonPath('items.0.k_name', '别人的')->assertJsonPath('items.0.k_cost', 777);
        $this->assertNull($r->json('notice'));
        $this->ask($page, ['cost' => 777])->assertOk();
    }

    public function test_no_read_permission_gives_no_rows(): void
    {
        $this->access = ['can_read' => false];
        $this->ask($this->page('viewer'))->assertStatus(403)->assertJsonPath('code', 'PAGE_SOURCE_DENIED');
        $page = $this->page(null);
        $this->ask($page)->assertOk()->assertJsonPath('items', [])->assertJsonPath('total', 30);
        $this->ask($page, ['page' => 1])->assertStatus(403);
        $this->accessStatus = 500;
        $this->ask($page)->assertStatus(502);
    }

    public function test_hidden_fields_cannot_be_probed(): void
    {
        $page = $this->page(null);
        $this->ask($page, ['cost' => 777])->assertStatus(422);
        $this->ask($page, ['sort' => '-k_cost'])->assertStatus(422);
        $this->ask($page, ['sort' => '-k_pay'])->assertOk();
        // 几个字段里搜：看不到的那个不参加
        $this->ask($page, ['kw' => '机密', 'page' => 1])->assertOk();
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->body(), 'k_note'));
    }

    public function test_whole_company_total_cannot_be_narrowed_to_a_few(): void
    {
        $page = $this->page('all');
        // 带了筛选就只给自己能看到的条数（RT4-3：「不筛的总数 − 销售 − …」会差出个别人）；不筛照旧给全部
        foreach ([['dept' => '销售'], ['dept' => '法务'], ['name' => '张'], ['min' => 10], ['dept' => '销售2']] as $params) {
            $this->ask($page, $params)->assertOk()->assertJsonPath('total', 4)->assertJsonPath('limited', true);
        }
        $text = fn (string $v): array => ['op' => 'eq', 'fields' => [['kind' => 'text']], 'value' => $v];
        $counts = ['' => 16, 'A' => 10, 'B' => 5, 'C' => 1];
        $count = fn (array $f): int => $counts[implode('', array_column($f, 'value'))];
        $this->assertSame(16, TotalGuard::total([], $count));
        foreach (['A', 'B', 'C'] as $v) {
            $this->assertNull(TotalGuard::total([$text($v)], $count), $v);
        }
    }

    public function test_flow_rows_need_full_access_unless_grouped(): void
    {
        $page = $this->page('all');
        $this->ask($page, ['page' => 1], 'flow')->assertStatus(403);
        $this->ask($page, [], 'flow')->assertOk()->assertJsonPath('items', [])->assertJsonPath('total', 12);
        $this->flow['all_grouped'] = true;
        Cache::flush();
        $this->ask($page, ['page' => 1], 'flow')->assertOk()->assertJsonPath('items.0.dept', '销售');
        $this->ask($page, ['top' => '张三'], 'flow')->assertStatus(422);
        $page = $this->page('viewer');
        $this->ask($page, [], 'flow')->assertStatus(403);
        $this->access = ['can_read' => true, 'data_scope' => 'manage_all', 'created_by_user_ids' => null];
        $this->ask($page, [], 'flow')->assertOk()->assertJsonPath('total', 12);
        // 数据工厂还是旧版（发布中间）：超级管理员照常看，别人说清楚是在更新；它一更新马上就能用，不用等缓存
        $this->flow = [];
        Cache::flush();
        $this->ask($page, [], 'flow')->assertStatus(503)->assertJsonPath('message', '数据流的权限信息还在更新，请过几分钟再试');
        $this->level = 'super_admin';
        Cache::flush();
        $this->ask($page, [], 'flow')->assertOk()->assertJsonPath('items.0.dept', '销售');
        $this->level = 'employee';
        Cache::forget('page:level:7:42');
        $this->flow = ['source_forms' => [['system_id' => 1, 'column_id' => 3]], 'all_grouped' => false];
        $this->ask($page, [], 'flow')->assertOk()->assertJsonPath('total', 12);
    }

    public function test_setting_on_save(): void
    {
        $m = ['sources' => []];
        $this->assertSame('viewer', DataScope::onSave($m, true, null, true)['data_scope']);
        $this->assertSame('all', DataScope::onSave($m + ['data_scope' => 'all'], true, null, true)['data_scope']);
        $this->assertSame('viewer', DataScope::onSave($m + ['data_scope' => 'all'], true, null, false)['data_scope']);
        $this->assertSame($m, DataScope::onSave($m, false, $m, true));
        $this->assertSame($m, DataScope::onSave($m + ['data_scope' => 'all'], false, $m, false));
        $this->assertSame('all', DataScope::onSave($m, false, $m + ['data_scope' => 'all'], true)['data_scope']);
        $this->level = 'super_admin';
        $this->assertNotSame([], app(\App\Page\Manifest\ManifestValidator::class)->validate($m + ['data_scope' => 'public'], 1, 42)['errors']);
    }

    public function test_designing_needs_the_maintain_permission(): void
    {
        $page = $this->page(null);
        $this->level = 'admin';
        $h = ['X-Page-Gateway-Token' => 'test-internal-token', 'X-Company-Id' => '7', 'X-User-Id' => '42'];
        $this->getJson("/api/v1/pages/{$page->id}", $h)->assertOk();
        $this->maintain = 'none';
        Cache::flush();
        $this->getJson("/api/v1/pages/{$page->id}", $h)->assertStatus(403);
        $this->postJson("/api/v1/pages/{$page->id}/versions", ['manifest' => ['data_scope' => 'all', 'sources' => []], 'source' => 'x'], $h)->assertStatus(403);
    }

    public function test_hidden_field_rule_is_the_same_as_the_gateway_one(): void
    {
        $gateway = base_path('../overlay/newcube/backend/app/Support/Jdy2/RuntimeDefinitionFields.php');
        if (! is_file($gateway)) {
            $this->markTestSkipped('只在整个仓库里比对');
        }
        $body = fn (string $file): string => substr($code = (string) file_get_contents($file), (int) strpos($code, 'final class'));
        $this->assertSame($body($gateway), $body(app_path('Page/Access/RuntimeDefinitionFields.php')));
    }
}

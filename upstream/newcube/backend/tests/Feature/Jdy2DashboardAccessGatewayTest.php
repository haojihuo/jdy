<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * XJ：看板取数。
 * S08-2 请求里的字段只认图表绑定过的，返回只含显示的列；
 * S08-1 明细和选项按查看人的数据权限，汇总按看板的「统计范围」。
 */
class Jdy2DashboardAccessGatewayTest extends TestCase
{
    /** 来源表单（栏目 14）对当前用户的权限 */
    private array $access = [];

    private array $schema = [];

    private bool $designer = false;

    private bool $maintain = false;

    private bool $formsScoped = true;

    private ?array $sourceForms = [['system_id' => 3, 'column_id' => 14]];

    /** @var list<array{0: string, 1: array}> 发给表单服务、数据工厂的取数请求 */
    private array $sent = [];

    private bool $countsTimeout = false;

    /** 只给总合计时，表单服务数出来的「他看不到的记录来自几个提交人」（RT4-10）；null = 表单服务数不出来 */
    private ?int $people = 100;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote', 'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub', 'atomic.data_factory_url' => 'http://df.stub', 'cache.default' => 'array',
        ]);
        $this->access = ['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_own', 'created_by_user_ids' => [5]];
        $this->schema = $this->dashboard('all');
        Http::fake(fn (Request $r) => $this->answer($r));
    }

    private function dashboard(?string $scope, string $source = 'form:14'): array
    {
        $src = ['sourceType' => 'form', 'sourceId' => $source];

        return [
            'pageType' => 'dashboard',
            'globalSettings' => ['theme' => 'light'] + ($scope === null ? [] : ['dataScope' => $scope]),
            'widgets' => [
                ['widgetId' => 't1', 'widgetType' => 'table', 'dataSource' => $src, 'style' => ['sortField' => 'day'], 'dataBinding' => [
                    'dimensions' => [['fieldId' => 'name']], 'metrics' => [['fieldId' => 'amount']], 'filters' => [['fieldId' => 'secret_flag', 'operator' => 'eq', 'value' => ['1']]],
                ]],
                ['widgetId' => 't2', 'widgetType' => 'table', 'dataSource' => $src, 'dataBinding' => ['dimensions' => [], 'metrics' => [], 'filters' => []]],
                ['widgetId' => 't3', 'widgetType' => 'table', 'dataSource' => $src, 'dataBinding' => ['dimensions' => [['fieldId' => 'name'], ['fieldId' => 'cost']], 'metrics' => [], 'filters' => []]],
                ['widgetId' => 'm1', 'widgetType' => 'metric', 'dataSource' => $src, 'dataBinding' => ['dimensions' => [], 'metrics' => [['fieldId' => 'amount', 'aggregation' => 'sum']], 'filters' => []]],
                ['widgetId' => 'm2', 'widgetType' => 'metric', 'dataSource' => $src, 'dataBinding' => ['dimensions' => [], 'metrics' => [['fieldId' => 'amount', 'aggregation' => 'sum']], 'filters' => [['fieldId' => 'dept', 'operator' => 'eq', 'value' => ['销售']]]]],
                ['widgetId' => 'b1', 'widgetType' => 'bar', 'dataSource' => $src, 'dataBinding' => ['dimensions' => [['fieldId' => 'dept']], 'metrics' => [['fieldId' => 'amount', 'aggregation' => 'sum']], 'filters' => []]],
                ['widgetId' => 'f1', 'widgetType' => 'filter', 'style' => ['targetWidgetIds' => ['t1', 'm1', 'b1']], 'dataBinding' => ['dimensions' => [['fieldId' => 'dept']], 'metrics' => [], 'filters' => []]],
            ],
        ];
    }

    private function answer(Request $r)
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        $host = (string) parse_url($r->url(), PHP_URL_HOST);
        if ($host === 'users.stub') {
            return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'viewer']);
        }
        if ($host === 'company.stub') {
            return match (true) {
                str_ends_with($path, '/columns/88/publish/effective-access') => Http::response(['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_all', 'created_by_user_ids' => null]),
                str_ends_with($path, '/columns/14/publish/effective-access') => Http::response($this->access),
                str_ends_with($path, '/dashboard/published'), str_ends_with($path, '/dashboard/definition') => Http::response(['id' => 501, 'schema' => $this->schema]),
                str_ends_with($path, '/system-apps/designable') => Http::response($this->designer ? [['id' => 3]] : []),
                str_ends_with($path, '/system-apps/accessible') => Http::response([['id' => 3]]),
                str_ends_with($path, '/maintain-access') => Http::response(['access' => $this->maintain ? 'edit' : 'none']),
                default => Http::response([], 404),
            };
        }
        $fields = ['name' => 'text', 'amount' => 'number', 'day' => 'date', 'dept' => 'select', 'id_card' => 'text', 'secret_flag' => 'text', 'cost' => 'number'];
        if ($host === 'forms.stub') {
            if (str_ends_with($path, '/display-fields')) {
                return Http::response(['definition_id' => 7, 'form_title' => '员工', 'items' => array_map(
                    static fn (string $c, string $t): array => ['field_id' => 'id_'.$c, 'code' => $c, 'label' => $c, 'type' => $t, 'selectable' => true], array_keys($fields), $fields)]);
            }
            if (str_ends_with($path, '/designer/definitions')) {
                return Http::response(['definition' => ['id' => 7, 'system_id' => 3, 'column_id' => 14], 'schema' => ['fieldSchema' => array_map(
                    static fn (string $c): array => ['id' => 'id_'.$c, 'code' => $c, 'label' => $c, 'type' => 'text', 'visible' => $c !== 'cost'], array_keys($fields))]]);
            }
            $body = $r->data();
            $this->sent[] = [basename($path), $body];
            $ok = $this->formsScoped ? ['scope_applied' => true] : [];
            if (str_ends_with($path, '/table')) {
                $row = ['name' => '张三', 'amount' => 9, 'day' => '2026-12-01', 'dept' => '销售', 'id_card' => '110101199001011234', 'secret_flag' => '1', 'cost' => 3];
                $keep = array_merge($body['field_ids'] ?? [], [$body['sort_field'] ?? ''], ['dept']);

                return Http::response(['items' => [array_intersect_key($row, array_flip($keep))], 'page' => 1, 'per_page' => 20, 'total' => 1, 'has_more' => false, 'summary' => []] + $ok);
            }
            if (str_ends_with($path, '/field-distinct')) {
                return Http::response(['rows' => [[$body['field_ids'][0] => '销售']], 'page' => 1, 'per_page' => 200, 'has_more' => false] + $ok);
            }

            if (isset($body['count_requests'])) {
                if ($this->countsTimeout) {
                    return Http::response(['code' => 'JDY2_COUNTS_TIMEOUT', 'message' => '统计超时'], 503);
                }
                // 格子表（RT4-1）：法务 3 条、销售 97 条，按筛选的部门给
                return Http::response(['results' => array_map(static function (array $r): array {
                    $cells = ['法务' => 3, '销售' => 97];
                    foreach ($r['filters'] as $f) {
                        $cells = array_intersect_key($cells, array_flip((array) $f['value']));
                    }
                    if (isset($r['dimensions'][0]['joint'])) {
                        return ['totals' => [array_sum($cells)], 'groups' => array_map(static fn ($d, int $n): array => ['label' => json_encode([$d], JSON_UNESCAPED_UNICODE), 'counts' => [$n]], array_keys($cells), $cells)];
                    }

                    return ['totals' => [array_sum($cells)], 'groups' => array_map(static fn ($d, int $n): array => ['label' => $d, 'counts' => [$n]], array_keys($cells), $cells)];
                }, $body['count_requests'])]);
            }
            if (isset($body['jdy2_submitters'])) {
                // 只给总合计时数提交人（RT4-10）
                return $this->people === null ? Http::response(['message' => '出错'], 500)
                    : Http::response(['submitters' => array_fill(0, count($body['jdy2_submitters']['fields']), $this->people)] + $ok);
            }

            return Http::response(['categories' => ['数据'], 'series' => [['fieldId' => 'amount', 'aggregation' => $body['metrics'][0]['aggregation'], 'values' => [100]]], 'totals' => ['amount' => $body['filters'] === [] ? 100 : 3], 'comparison' => ['mode' => 'none']] + $ok);
        }
        // 数据工厂
        if (str_ends_with($path, '/fields')) {
            return Http::response(['flow_id' => 9, 'fields' => array_map(static fn (string $c, string $t): array => ['field_code' => $c, 'field_name' => $c, 'field_type' => $t], array_keys($fields), $fields)]
                + ($this->sourceForms === null ? [] : ['source_forms' => $this->sourceForms]));
        }
        $this->sent[] = ['df-'.basename($path), $r->data()];

        return Http::response(str_ends_with($path, '/rows') ? ['items' => [['name' => '张三']], 'total' => 1]
            : (str_ends_with($path, '/field-distinct') ? ['rows' => [['dept' => '销售']]] : ['categories' => ['数据'], 'series' => [], 'totals' => ['amount' => 100]]));
    }

    private function ask(string $what, array $body = [])
    {
        return $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query'.$what, $body, ['Authorization' => 'Bearer xj-viewer']); // G3：令牌别和别的测试撞（网关 me 缓存是进程内静态的，撞了会串企业）
    }

    // ---- S08-2 ----

    public function test_sort_field_from_request_cannot_pull_an_unbound_column(): void
    {
        $r = $this->ask('/table', ['widget_id' => 't1', 'sort_field' => 'id_card']);
        $r->assertStatus(422);
        $this->assertStringNotContainsString('110101199001011234', $r->getContent());
        $this->assertSame([], $this->sent);
        // 绑定过的列、设计人配的排序字段还能用
        $this->ask('/table', ['widget_id' => 't1', 'sort_field' => 'amount'])->assertOk();
        $this->ask('/table', ['widget_id' => 't1', 'sort_field' => 'day', 'sort_order' => 'asc'])->assertOk();
    }

    public function test_table_returns_only_the_columns_it_shows(): void
    {
        $r = $this->ask('/table', ['widget_id' => 't1', 'filters' => [['fieldId' => 'dept', 'operator' => 'in', 'value' => ['销售']]]])->assertOk();
        $this->assertSame([['name' => '张三', 'amount' => 9]], $r->json('items'));
        $this->assertSame(['name', 'amount'], $this->sent[0][1]['field_ids']);
        $this->assertSame('day', $this->sent[0][1]['sort_field']);
    }

    public function test_component_filter_field_cannot_be_probed_by_request_filters(): void
    {
        $body = ['filters' => [['fieldId' => 'secret_flag', 'operator' => 'contains', 'value' => ['1']]]];
        $this->ask('/table', ['widget_id' => 't1'] + $body)->assertStatus(422);
        $this->ask('/field-distinct', ['dataset_id' => 'form:14', 'field_id' => 'secret_flag'])->assertStatus(422);
        $this->ask('/field-distinct', ['dataset_id' => 'form:14', 'field_id' => 'id_card'])->assertStatus(422);
    }

    public function test_table_without_bound_fields_returns_nothing_instead_of_everything(): void
    {
        $this->ask('/table', ['widget_id' => 't2'])->assertOk()->assertJson(['columns' => [], 'items' => []]);
        $this->assertSame([], $this->sent);
    }

    public function test_bulk_preload_has_no_values_and_only_bound_field_names(): void
    {
        $r = $this->ask('')->assertOk();
        $this->assertSame([], $r->json('datasets.form:14.rows'));
        $this->assertNotContains('id_card', array_column($r->json('datasets.form:14.fields'), 'fieldId'));
        $this->assertSame([], $this->sent);
    }

    // ---- S08-1 明细、选项 ----

    public function test_details_and_options_follow_the_viewer_even_when_summary_is_all(): void
    {
        $this->ask('/table', ['widget_id' => 't1'])->assertOk();
        $this->ask('/field-distinct', ['dataset_id' => 'form:14', 'field_id' => 'dept'])->assertOk();
        $this->assertSame([5], $this->sent[0][1]['created_by_in']);
        $this->assertSame([5], $this->sent[1][1]['created_by_in']);
    }

    public function test_viewer_without_the_source_form_gets_no_rows(): void
    {
        $this->access = ['can_read' => false, 'is_super_admin' => false, 'data_scope' => null, 'created_by_user_ids' => []];
        $this->ask('/table', ['widget_id' => 't1'])->assertStatus(403)->assertJson(['code' => 'DASHBOARD_SOURCE_DENIED']);
        $this->ask('/field-distinct', ['dataset_id' => 'form:14', 'field_id' => 'dept'])->assertOk()->assertJson(['rows' => []]);
        $this->assertSame([], $this->sent);
    }

    public function test_full_access_viewer_is_not_narrowed(): void
    {
        $this->access = ['can_read' => true, 'is_super_admin' => true];
        $this->ask('/table', ['widget_id' => 't1'])->assertOk();
        $this->assertArrayNotHasKey('created_by_in', $this->sent[0][1]);
    }

    public function test_hidden_field_column_is_dropped_for_employees_only(): void
    {
        $this->assertSame(['name'], array_column($this->ask('/table', ['widget_id' => 't3'])->assertOk()->json('columns'), 'fieldId'));
        $this->designer = $this->maintain = true;
        $this->assertSame(['name', 'cost'], array_column($this->ask('/table', ['widget_id' => 't3'])->assertOk()->json('columns'), 'fieldId'));
    }

    public function test_forms_service_that_ignores_the_scope_is_not_trusted(): void
    {
        $this->formsScoped = false;
        $this->ask('/table', ['widget_id' => 't1'])->assertStatus(502);
        $this->ask('/field-distinct', ['dataset_id' => 'form:14', 'field_id' => 'dept'])->assertStatus(502);
    }

    // ---- S08-1 汇总 ----

    public function test_summary_scope_setting(): void
    {
        // 没设置过的老看板（null）：普通员工按自己的范围，能搭建这个系统的人（含超管）按全部（RT4-1 后统筹 12-16 决定）
        foreach ([['viewer', false, [5]], ['all', false, null], [null, false, [5]], [null, true, null], ['瞎写', false, [5]]] as [$scope, $designer, $creators]) {
            $this->sent = [];
            $this->designer = $this->maintain = $designer;
            $this->schema = $this->dashboard($scope);
            $this->ask('/aggregate', ['widget_id' => 'm1'])->assertOk();
            $main = array_values(array_filter($this->sent, static fn (array $s): bool => ($s[1]['metrics'][0]['aggregation'] ?? '') === 'sum'));
            $this->assertSame($creators, $main[0][1]['created_by_in'] ?? null, (string) $scope.($designer ? ' 设计人' : ''));
        }
    }

    public function test_all_data_summary_gives_limited_viewers_only_the_total_and_no_filter(): void
    {
        // RT4-7：没有来源表单全部数据权限的人，「按全部数据」的看板上什么筛选都不能带，分组、同比环比都不给，只给总合计
        foreach ([['法务'], ['销售'], ['法务', '销售']] as $v) {
            $this->ask('/aggregate', ['widget_id' => 'b1', 'filters' => [['fieldId' => 'dept', 'operator' => 'in', 'value' => $v]]])
                ->assertStatus(422)->assertJson(['code' => 'DASHBOARD_FILTER_LOCKED']);
        }
        $this->assertSame([], $this->sent, '被拒的请求不去取数');
        $r = $this->ask('/aggregate', ['widget_id' => 'b1'])->assertOk();
        $this->assertSame(['合计'], $r->json('categories'));
        $this->assertSame([100], $r->json('series.0.values'));
        $this->assertStringContainsString('只显示总合计', (string) $r->json('notice'));
        $main = array_values(array_filter($this->sent, static fn (array $s): bool => ($s[1]['metrics'][0]['aggregation'] ?? '') === 'sum'));
        $this->assertSame([], $main[0][1]['dimensions'], '不按部门分组去取');
        $this->assertSame('none', $main[0][1]['comparison']['mode'] ?? 'none');

        // 他看不到的记录来自不到 5 个提交人：不给；一条都没有照常（合计就是 0）
        $this->people = 3;
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertStatus(422)->assertJson(['code' => 'DASHBOARD_FILTER_LIMITED']);
        $this->people = 0;
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertOk();
        $this->people = 100;
        // 带固定条件的图表（「部门=销售」和「全部」一减就是别的部门）、最大最小值（就是某一条的数）：不给
        $this->sent = [];
        $this->ask('/aggregate', ['widget_id' => 'm2'])->assertStatus(403)->assertJson(['code' => 'DASHBOARD_TOTAL_ONLY']);
        $this->schema['widgets'][3]['dataBinding']['metrics'][0]['aggregation'] = 'max';
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertStatus(403)->assertJson(['code' => 'DASHBOARD_TOTAL_ONLY']);
        $this->assertSame([], $this->sent);
        // 能搭建的人照常看
        $this->designer = $this->maintain = true;
        $this->ask('/aggregate', ['widget_id' => 'm2'])->assertOk()->assertJson(['categories' => ['数据']]);
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertOk();
    }

    public function test_full_access_viewers_designers_and_viewer_scope_boards_are_not_limited(): void
    {
        $filter = ['widget_id' => 'b1', 'filters' => [['fieldId' => 'dept', 'operator' => 'in', 'value' => ['法务']]]];
        $this->people = 3;   // 不受限的人不数提交人
        $this->access = ['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_all', 'created_by_user_ids' => null];
        $this->ask('/aggregate', $filter)->assertOk()->assertJson(['categories' => ['数据']]);
        $this->access = ['can_read' => true, 'is_super_admin' => true];
        $this->ask('/aggregate', $filter)->assertOk()->assertJson(['categories' => ['数据']]);
        $this->access = ['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_own', 'created_by_user_ids' => [5]];
        $this->designer = $this->maintain = true;
        $this->ask('/aggregate', $filter)->assertOk()->assertJson(['categories' => ['数据']]);
        $this->designer = $this->maintain = false;
        $this->schema = $this->dashboard('viewer');
        $this->ask('/aggregate', $filter)->assertOk()->assertJson(['categories' => ['数据']]);
        $this->assertSame([5], end($this->sent)[1]['created_by_in']);
    }

    public function test_filters_never_use_hidden_or_undeclared_fields(): void
    {
        // 「按全部数据」时员工本来就不能筛；按查看人统计的看板上，隐藏字段（cost）也不能拿来筛（RT4-4）
        $hidden = ['widget_id' => 'm1', 'filters' => [['fieldId' => 'cost', 'operator' => 'contains', 'value' => ['1']]]];
        $this->schema['widgets'][3]['dataBinding']['metrics'][] = ['fieldId' => 'cost', 'aggregation' => 'count'];
        $this->ask('/aggregate', $hidden)->assertStatus(422)->assertJson(['code' => 'DASHBOARD_FILTER_LOCKED']);
        $this->schema = $this->dashboard('viewer');
        $this->schema['widgets'][3]['dataBinding']['metrics'][] = ['fieldId' => 'cost', 'aggregation' => 'count'];
        $this->ask('/aggregate', $hidden)->assertStatus(403)->assertJson(['code' => 'DASHBOARD_SOURCE_DENIED']);
        $this->designer = $this->maintain = true;   // 能搭建的人看得到隐藏字段
        $this->ask('/aggregate', $hidden)->assertOk();
    }

    public function test_draft_preview_over_all_data_needs_maintain_permission(): void
    {
        $this->designer = true;
        $this->ask('/draft-aggregate', ['widget_id' => 'm1'])->assertOk();
        $this->assertSame([5], $this->sent[0][1]['created_by_in']);
        $this->maintain = true;
        $this->ask('/draft-aggregate', ['widget_id' => 'm1'])->assertOk();
        $this->assertArrayNotHasKey('created_by_in', $this->sent[1][1]);
        $this->ask('/draft-aggregate', ['widget_id' => 'm1', 'data_scope' => 'viewer'])->assertOk();
        $this->assertSame([5], $this->sent[2][1]['created_by_in']);
        $this->ask('/draft-table', ['widget_id' => 't1'])->assertOk();
        $this->assertSame([5], $this->sent[3][1]['created_by_in']);
    }

    public function test_threshold_counts_the_submitters_the_viewer_cannot_see(): void
    {
        // RT4-10：门槛按他看不到的记录来自几个提交人算，带上他能看到的创建人，让表单服务把这些人的记录排除掉
        $this->people = 2;
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertStatus(422)->assertJson(['code' => 'DASHBOARD_FILTER_LIMITED']);
        $ask = array_values(array_filter($this->sent, static fn (array $s): bool => isset($s[1]['jdy2_submitters'])));
        $this->assertCount(1, $ask);
        $this->assertSame(['fields' => ['amount'], 'seen' => [5]], $ask[0][1]['jdy2_submitters']);
        $this->assertArrayNotHasKey('created_by_in', $ask[0][1], '数提交人时不再限创建人，由 seen 排除');
        $this->assertSame([], array_filter($this->sent, static fn (array $s): bool => ($s[1]['metrics'][0]['aggregation'] ?? '') === 'sum'), '没过门槛不去取合计');
        $this->people = 5;
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertOk()->assertJson(['categories' => ['合计']]);
        // 每次现数：人数一变门槛马上跟着变
        $this->people = 4;
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertStatus(422);
        // 看不到这张表的人：他能看到的创建人是空的，按同一个人数算（RT4-10 的 revoked）
        $this->access = ['can_read' => false];
        $this->sent = [];
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertStatus(422);
        $this->assertSame([], array_values(array_filter($this->sent, static fn (array $s): bool => isset($s[1]['jdy2_submitters'])))[0][1]['jdy2_submitters']['seen']);
        // 表单服务数不出来（老版本、出错）：不给数
        $this->people = null;
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertStatus(503)->assertJson(['code' => 'DASHBOARD_ACCESS_UNAVAILABLE']);
    }

    public function test_app_designer_without_form_maintain_is_still_limited(): void
    {
        // RT4-8：应用在搭建范围里、但没勾「表单维护」的管理员，和保存、发布用同一个口径：受限
        $this->designer = true;
        $this->maintain = false;
        $this->ask('/aggregate', ['widget_id' => 'b1', 'filters' => [['fieldId' => 'dept', 'operator' => 'in', 'value' => ['法务']]]])
            ->assertStatus(422)->assertJson(['code' => 'DASHBOARD_FILTER_LOCKED']);
        $this->ask('/aggregate', ['widget_id' => 'b1'])->assertOk()->assertJson(['categories' => ['合计']]);
        $this->assertSame(['name'], array_column($this->ask('/table', ['widget_id' => 't3'])->assertOk()->json('columns'), 'fieldId'), '隐藏字段也照员工处理');
        // 有维护权但应用不在搭建范围里：也受限
        $this->designer = false;
        $this->maintain = true;
        $this->ask('/aggregate', ['widget_id' => 'b1', 'filters' => [['fieldId' => 'dept', 'operator' => 'in', 'value' => ['法务']]]])->assertStatus(422);
        // 两样都有：不受限
        $this->designer = true;
        $this->ask('/aggregate', ['widget_id' => 'b1', 'filters' => [['fieldId' => 'dept', 'operator' => 'in', 'value' => ['法务']]]])->assertOk()->assertJson(['categories' => ['数据']]);
    }

    public function test_hidden_field_metric_is_not_shown_to_limited_viewers(): void
    {
        // 身份证这类隐藏字段做成的求和、计数卡：受限的人不给
        $this->schema['widgets'][3]['dataBinding']['metrics'] = [['fieldId' => 'cost', 'aggregation' => 'sum']];
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertStatus(403)->assertJson(['code' => 'DASHBOARD_TOTAL_ONLY']);
        $this->designer = $this->maintain = true;
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertOk();
    }

    // ---- 数据流 ----

    public function test_flow_rows_and_options_need_full_access_to_every_source_form(): void
    {
        $this->schema = $this->dashboard(null, 'data_factory:9');
        $this->ask('/table', ['widget_id' => 't1'])->assertStatus(403);
        $this->ask('/field-distinct', ['dataset_id' => 'data_factory:9', 'field_id' => 'dept'])->assertOk()->assertJson(['rows' => []]);
        $this->assertSame([], $this->sent);
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertStatus(403); // 老看板：普通员工按自己的范围，数据流不分人，不给
        $this->designer = $this->maintain = true;
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertOk(); // 能搭建的人照旧
        $this->designer = $this->maintain = false;
        $this->schema = $this->dashboard('viewer', 'data_factory:9');
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertStatus(403);

        // 「按全部数据」的数据流看板：员工不能筛选，也不给合计（RT4-7）
        $this->schema = $this->dashboard('all', 'data_factory:9');
        $this->ask('/aggregate', ['widget_id' => 'b1', 'filters' => [['fieldId' => 'dept', 'operator' => 'in', 'value' => ['销售']]]])
            ->assertStatus(422)->assertJson(['code' => 'DASHBOARD_FILTER_LOCKED']);
        $this->sent = [];
        // 数据流可能只取了部分记录，和表单看板的合计一减就是那部分的数：合计也不给
        $this->ask('/aggregate', ['widget_id' => 'b1'])->assertStatus(403)->assertJson(['code' => 'DASHBOARD_TOTAL_ONLY']);
        $this->assertSame([], $this->sent);
        $this->designer = $this->maintain = true;
        $this->ask('/aggregate', ['widget_id' => 'b1', 'filters' => [['fieldId' => 'dept', 'operator' => 'in', 'value' => ['销售']]]])->assertOk();
        $this->designer = $this->maintain = false;
        $this->schema = $this->dashboard('viewer', 'data_factory:9');

        $this->access = ['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_all', 'created_by_user_ids' => null];
        $this->ask('/table', ['widget_id' => 't1'])->assertOk();
        $this->ask('/aggregate', ['widget_id' => 'm1'])->assertOk();

        // 不来自表单的数据流按看板的查看权限；数据工厂没给来源（版本旧）时不放行
        $this->access = ['can_read' => false];
        $this->sourceForms = [];
        $this->ask('/table', ['widget_id' => 't1'])->assertOk();
        $this->sourceForms = null;
        $this->ask('/table', ['widget_id' => 't1'])->assertStatus(403);
    }

    public function test_flow_table_without_columns_does_not_fall_back_to_all_fields(): void
    {
        $this->access = ['can_read' => true, 'is_super_admin' => true];
        $this->schema = $this->dashboard('all', 'data_factory:9');
        $this->ask('/table', ['widget_id' => 't2'])->assertOk()->assertJson(['items' => []]);
        $this->assertSame([], $this->sent);
    }
}

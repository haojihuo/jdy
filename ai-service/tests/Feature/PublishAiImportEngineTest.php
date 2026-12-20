<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ?? 8 ?????
 *
 * ?????????????? Http::fake ??????????????????
 * ???????????????????????? ?? ??????????
 * ????????????????? ?? ?????????????
 */
class PublishAiImportEngineTest extends TestCase
{
    /** @var array<int, array{method: string, url: string, body: array}> */
    private array $calls = [];

    /**
     * ?????? id ???
     *
     * ????????????????????????????????
     * ?201 ????????????????????? id ???????
     *
     * @var array<string, int>
     */
    private array $nextId = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->calls = [];
        $this->nextId = [
            'app' => 100,
            'columns' => 200,
            'definitions' => 300,
            'prints' => 400,
            'flows' => 500,
            'data_flows' => 600,
            'pages' => 700,
        ];

        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.self_url' => 'http://ai.stub', 'atomic.internal_token' => 'test-internal-token',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.print_url' => 'http://print.stub',
            'atomic.workflow_url' => 'http://workflow.stub',
            'atomic.data_factory_url' => 'http://datafactory.stub',
            'atomic.data_factory_app_id' => 1,
        ]);
    }

    // ---------- ???? ----------

    public function test_it_creates_app_columns_definitions_prints_and_flows_in_dependency_order(): void
    {
        $this->fakePlatform();

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())
            ->assertOk();

        $this->assertSame([
            'POST http://company.stub/api/v1/system-apps',
            'POST http://company.stub/api/v1/system-apps/100/columns',
            'POST http://company.stub/api/v1/system-apps/100/columns',
            'POST http://company.stub/api/v1/system-apps/100/columns',
            // 每张表单定义存完紧跟一次发布：没有 form_publish 记录，除超管外谁都打不开
            'POST http://forms.stub/api/v1/forms/designer/definitions',
            'GET http://company.stub/api/v1/system-apps/100/columns/201/publish',
            'PUT http://company.stub/api/v1/system-apps/100/columns/201/publish',
            'POST http://forms.stub/api/v1/forms/designer/definitions',
            'GET http://company.stub/api/v1/system-apps/100/columns/202/publish',
            'PUT http://company.stub/api/v1/system-apps/100/columns/202/publish',
            'POST http://print.stub/api/v1/print-templates',
            'POST http://workflow.stub/api/v1/approval-flows',
            'POST http://workflow.stub/api/v1/approval-flows/500/enable',
            // 数据工厂排在最后：注册数据源要先有表单定义，否则 CUBE 那边拉不到字段
            'POST http://datafactory.stub/api/v1/datasets/cube-menu',
            'POST http://datafactory.stub/api/v1/flows/save',
            'POST http://datafactory.stub/api/v1/flows/600/publish',
            'POST http://datafactory.stub/api/v1/flows/600/schedule',
        ], $this->writeSequence());
    }

    public function test_it_reports_succeeded_with_the_full_id_map(): void
    {
        $this->fakePlatform();

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();

        $this->assertSame('succeeded', $finish['status']);
        $this->assertSame(100, $finish['system_app_id']);
        $this->assertSame([], $finish['errors']);
        $this->assertSame(
            ['grp_sales' => 200, 'frm_customer' => 201, 'frm_contract' => 202],
            $finish['id_map']['columns'],
        );
        $this->assertSame(['frm_customer' => 300, 'frm_contract' => 301], $finish['id_map']['definitions']);
        $this->assertSame([self::PRINT_NAME => 400], $finish['id_map']['prints']);
        $this->assertSame(['id' => 500, 'enabled' => true], $finish['id_map']['flows']['frm_contract']);
        $this->assertSame(
            ['id' => 600, 'published' => true],
            $finish['id_map']['data_flows']['contract_amount_by_month'],
        );
    }

    // ---------- 表单发布权限 ----------

    /**
     * 运行态只认 form_publish：没有它，被加进可见成员的员工打开表单照样是「无权限」。
     * 从未发布过的表单默认「全员 · 添加并管理本人数据」，按栏目 form_key 发布、不钉 definition_id。
     */
    public function test_a_new_form_is_published_to_everyone_with_own_data_scope(): void
    {
        $this->fakePlatform();

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $publish = $this->bodiesFor('PUT', 'http://company.stub/api/v1/system-apps/100/columns/201/publish')[0];
        $this->assertSame('201', $publish['form_key']);
        $this->assertArrayNotHasKey('definition_id', $publish);
        $this->assertSame(
            [['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 0]],
            $publish['scopes'],
        );
        $this->assertSame([], $this->lastFinishPayload()['errors']);
    }

    /** 管理员已经在「表单权限」里配过的，导入 / 续传不能覆盖掉 */
    public function test_a_form_already_published_by_the_admin_is_left_alone(): void
    {
        $this->fakePlatform(overrides: function (ClientRequest $request): mixed {
            if ($request->method() === 'GET' && str_ends_with($request->url(), '/columns/201/publish')) {
                return Http::response([
                    'id' => 9,
                    'definition_id' => null,
                    'status' => 1,
                    'scopes' => [['data_scope' => 'manage_dept', 'member_scope' => 'custom', 'iam_user_ids' => [5]]],
                ], 200);
            }

            return null;
        });

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $this->assertSame([], $this->bodiesFor('PUT', 'http://company.stub/api/v1/system-apps/100/columns/201/publish'));
        // 另一张没配过的照常补默认权限
        $this->assertCount(1, $this->bodiesFor('PUT', 'http://company.stub/api/v1/system-apps/100/columns/202/publish'));
        $this->assertSame('succeeded', $this->lastFinishPayload()['status']);
    }

    /** 定义已经落库、只是权限没写上：记一条说清楚的错误，定义不重建，后面的对象照常导 */
    public function test_a_failed_form_publish_is_reported_without_rebuilding_the_definition(): void
    {
        $this->fakePlatform(overrides: function (ClientRequest $request): mixed {
            if ($request->method() === 'PUT' && str_ends_with($request->url(), '/columns/201/publish')) {
                return Http::response(['message' => '发布校验未通过'], 422);
            }

            return null;
        });

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();
        $this->assertSame(['frm_customer' => 300, 'frm_contract' => 301], $finish['id_map']['definitions']);
        $this->assertCount(1, $finish['errors']);
        // 不记在 definitions 下：那是关键步骤，会把整次发布判成 failed 并拦住后面的对象
        $this->assertSame('form_publish', $finish['errors'][0]['step']);
        $this->assertSame('partially_succeeded', $finish['status']);
        $this->assertSame('frm_customer', $finish['errors'][0]['object_key']);
        $this->assertStringContainsString('默认权限写入失败', $finish['errors'][0]['message']);
        $this->assertStringContainsString('表单权限', $finish['errors'][0]['message']);
        $this->assertContains('POST http://print.stub/api/v1/print-templates', $this->writeSequence());
    }

    /**
     * 仪表盘绑表单、聚合页绑数据流，两者的真实 id 都是导入过程中才有的。
     */
    public function test_it_saves_the_dashboard_and_aggregate_definitions_with_real_ids(): void
    {
        $this->fakePlatform($this->blueprintWithPages());

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        // 页面排在数据流后面：聚合页要引用刚建出来的 flow_id。
        // 每一版定义存完都要紧跟一次发布：运行态只认 form_publish 钉住的那一版，不发布页面就是空白的
        $sequence = $this->writeSequence();
        $this->assertSame([
            'POST http://company.stub/api/v1/system-apps/100/columns/203/dashboard/definition',
            'GET http://company.stub/api/v1/system-apps/100/columns/203/publish',
            'PUT http://company.stub/api/v1/system-apps/100/columns/203/publish',
            'POST http://company.stub/api/v1/system-apps/100/columns/204/aggregate/definition',
            'GET http://company.stub/api/v1/system-apps/100/columns/204/publish',
            'PUT http://company.stub/api/v1/system-apps/100/columns/204/publish',
        ], array_slice($sequence, -6));

        // 从未发布过的页面默认全员可见、管理全部数据，并钉住刚存的 definition_id
        $publish = $this->bodiesFor('PUT', 'http://company.stub/api/v1/system-apps/100/columns/203/publish')[0];
        $this->assertSame(700, $publish['definition_id']);
        $this->assertSame(
            [['data_scope' => 'manage_all', 'member_scope' => 'all', 'sort_order' => 0]],
            $publish['scopes'],
        );

        $dashboard = $this->bodyOf('/columns/203/dashboard/definition')['schema'];
        $this->assertSame('dashboard', $dashboard['pageType']);
        $this->assertSame(60, $dashboard['layout']['columns']);

        $widget = $dashboard['widgets'][0];
        $this->assertSame('bar', $widget['widgetType']);
        $this->assertSame('BarChartRenderer', $widget['rendererKey']);
        // frm_customer 建出来是 201
        $this->assertSame('form:201', $widget['dataSource']['sourceId']);
        $this->assertSame('name', $widget['dataBinding']['dimensions'][0]['fieldId']);
        $this->assertSame('count', $widget['dataBinding']['metrics'][0]['aggregation']);
        // 运行态组件直接读 widget.style.xxx，缺了这一项整个组件不发请求
        $this->assertArrayHasKey('style', $widget);
        $this->assertIsArray($widget['style']);

        $aggregate = $this->bodyOf('/columns/204/aggregate/definition')['schema'];
        $this->assertSame('aggregate', $aggregate['pageType']);
        $this->assertSame(600, $aggregate['source']['flowId'], '聚合页要指到真的 flow_id 上');
        $this->assertSame(['月份', '合同金额'], $aggregate['selectedFields']);
        // 列清单每次取数都会被输出表最新的列覆盖，存一份猜出来的进去只会对不上
        $this->assertSame([], $aggregate['columns']);

        $finish = $this->lastFinishPayload();
        $this->assertSame('succeeded', $finish['status']);
        $this->assertSame(['frm_cockpit' => 700, 'frm_view_contract_amount_by_month' => 701], $finish['id_map']['pages']);
    }

    /** 报表没导的时候，聚合页的栏目也不该建出来 —— 点进去是一张空页面 */
    public function test_skipping_the_data_flows_also_skips_the_report_page(): void
    {
        $this->fakePlatform($this->blueprintWithPages());

        $this->postJson(
            '/api/v1/ai/sessions/7/import',
            ['skip_data_flows' => true],
            $this->authHeader(),
        )->assertOk();

        $sequence = implode("\n", $this->writeSequence());
        $this->assertStringNotContainsString('aggregate/definition', $sequence);
        // 驾驶舱绑的是表单，和数据工厂没关系，照样要建
        $this->assertStringContainsString('dashboard/definition', $sequence);
        // 聚合页的栏目一共只该建 4 个（1 分组 + 2 表单 + 1 驾驶舱）
        $this->assertCount(4, array_filter(
            $this->writeSequence(),
            static fn (string $line): bool => str_ends_with($line, '/columns'),
        ));
    }

    public function test_progress_counts_every_object_and_ends_at_one_hundred_percent(): void
    {
        $this->fakePlatform();

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $progress = $this->lastFinishPayload()['progress'];

        // 1 ?? + 3 ?? + 2 ?? + 1 ?? + 1 ?? + 1 条数据流
        $this->assertSame(9, $progress['total']);
        $this->assertSame(9, $progress['done']);
        $this->assertSame(
            // R2：最后一步配置单据生成规则（这份蓝图没有规则，0 项）
            ['app', 'columns', 'definitions', 'prints', 'flows', 'data_flows', 'pages', 'doc_rules'],
            array_column($progress['steps'], 'key'),
        );
    }

    public function test_a_child_column_is_created_under_the_parent_id_from_the_first_pass(): void
    {
        $this->fakePlatform();

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $columns = $this->bodiesFor('POST', 'http://company.stub/api/v1/system-apps/100/columns');

        // ??????? parent_id???????????? 200 ?
        $this->assertArrayNotHasKey('parent_id', $columns[0]);
        $this->assertSame('grp_sales', $columns[0]['client_node_id']);
        $this->assertSame(200, $columns[1]['parent_id']);
        $this->assertSame(200, $columns[2]['parent_id']);
    }

    public function test_the_blueprint_order_does_not_decide_the_creation_order(): void
    {
        // ???????????????????????????????
        $blueprint = $this->blueprint();
        $blueprint['columns'] = array_reverse($blueprint['columns']);

        $this->fakePlatform(blueprint: $blueprint);

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $columns = $this->bodiesFor('POST', 'http://company.stub/api/v1/system-apps/100/columns');

        $this->assertSame('grp_sales', $columns[0]['client_node_id']);
        $this->assertSame(200, $columns[1]['parent_id']);
    }

    public function test_a_cross_form_reference_becomes_a_real_column_id(): void
    {
        $this->fakePlatform();

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $definitions = $this->bodiesFor('POST', 'http://forms.stub/api/v1/forms/designer/definitions');
        $settings = $definitions[1]['schema']['fieldSchema'][1]['specialSettings'];

        $this->assertArrayNotHasKey('__targetFormKey', $settings);
        $this->assertSame(100, $settings['sourceSystemId']);
        // frm_customer ??? id??? frm_contract ???
        $this->assertSame(201, $settings['sourceColumnId']);
        // ??????????????????????
        $this->assertSame(300, $settings['sourceDefinitionId']);
    }

    public function test_a_reference_to_a_form_imported_later_still_gets_its_column_id(): void
    {
        // ????????????????????????? sourceColumnId ??????
        // ?? definition ??????????? {system_id, column_id} ????
        $blueprint = $this->blueprint();
        $blueprint['forms']['frm_customer']['fieldSchema'][] = [
            'id' => 'fld_cus_ref',
            'code' => 'contract',
            'label' => '????',
            'type' => 'select_data',
            'order' => 3,
            'parentId' => null,
            'specialSettings' => ['__targetFormKey' => 'frm_contract'],
        ];

        $this->fakePlatform(blueprint: $blueprint);

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $definitions = $this->bodiesFor('POST', 'http://forms.stub/api/v1/forms/designer/definitions');
        $settings = $definitions[0]['schema']['fieldSchema'][2]['specialSettings'];

        $this->assertSame(202, $settings['sourceColumnId']);
        $this->assertArrayNotHasKey('sourceDefinitionId', $settings);
    }

    // ---------- ?? ----------

    public function test_objects_already_in_the_id_map_are_not_created_twice(): void
    {
        $this->fakePlatform(idMap: [
            'app' => ['id' => 100],
            'columns' => ['grp_sales' => 200, 'frm_customer' => 201, 'frm_contract' => 202],
            'definitions' => ['frm_customer' => 300],
        ]);

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        // ????????????????????
        $this->assertSame([
            'POST http://forms.stub/api/v1/forms/designer/definitions',
            'GET http://company.stub/api/v1/system-apps/100/columns/202/publish',
            'PUT http://company.stub/api/v1/system-apps/100/columns/202/publish',
            'POST http://print.stub/api/v1/print-templates',
            'POST http://workflow.stub/api/v1/approval-flows',
            'POST http://workflow.stub/api/v1/approval-flows/500/enable',
            'POST http://datafactory.stub/api/v1/datasets/cube-menu',
            'POST http://datafactory.stub/api/v1/flows/save',
            'POST http://datafactory.stub/api/v1/flows/600/publish',
            'POST http://datafactory.stub/api/v1/flows/600/schedule',
        ], $this->writeSequence());

        $finish = $this->lastFinishPayload();
        $this->assertSame('succeeded', $finish['status']);
        // ???????? done?????????????
        $this->assertSame(9, $finish['progress']['done']);
    }

    public function test_a_flow_created_but_not_enabled_is_only_enabled_on_resume(): void
    {
        $this->fakePlatform(idMap: [
            'app' => ['id' => 100],
            'columns' => ['grp_sales' => 200, 'frm_customer' => 201, 'frm_contract' => 202],
            'definitions' => ['frm_customer' => 300, 'frm_contract' => 301],
            'prints' => [self::PRINT_NAME => 400],
            'flows' => ['frm_contract' => ['id' => 507, 'enabled' => false]],
            'data_flows' => ['contract_amount_by_month' => ['id' => 607, 'published' => true]],
        ]);

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        // ??????????????????????
        $this->assertSame(
            ['POST http://workflow.stub/api/v1/approval-flows/507/enable'],
            $this->writeSequence(),
        );
        $this->assertSame('succeeded', $this->lastFinishPayload()['status']);
    }

    // ---------- ???? ----------

    public function test_a_failed_column_stops_before_definitions_and_is_resumable(): void
    {
        $this->fakePlatform(overrides: function (ClientRequest $request): mixed {
            if (str_contains($request->url(), '/columns')
                && (json_decode($request->body(), true)['client_node_id'] ?? '') === 'frm_contract') {
                return Http::response(['message' => '???????'], 409);
            }

            return null;
        });

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();

        $this->assertSame('failed', $finish['status']);
        // ????????????????
        $this->assertNotContains('POST http://forms.stub/api/v1/forms/designer/definitions', $this->writeSequence());
        $this->assertSame('columns', $finish['errors'][0]['step']);
        $this->assertSame('frm_contract', $finish['errors'][0]['object_key']);
        $this->assertSame(409, $finish['errors'][0]['http_status']);
        // ??????????????????????
        $this->assertSame(['grp_sales' => 200, 'frm_customer' => 201], $finish['id_map']['columns']);
    }

    public function test_a_child_whose_parent_failed_is_skipped_rather_than_reparented_to_the_root(): void
    {
        $this->fakePlatform(overrides: function (ClientRequest $request): mixed {
            if (str_contains($request->url(), '/columns')
                && (json_decode($request->body(), true)['client_node_id'] ?? '') === 'grp_sales') {
                return Http::response(['message' => '????'], 500);
            }

            return null;
        });

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();

        $this->assertSame('failed', $finish['status']);
        $this->assertCount(3, $finish['errors']);
        $this->assertSame(['grp_sales', 'frm_customer', 'frm_contract'], array_column($finish['errors'], 'object_key'));
        $this->assertArrayNotHasKey('columns', $finish['id_map']);
    }

    public function test_a_failed_print_template_leaves_the_import_partially_succeeded(): void
    {
        $this->fakePlatform(overrides: function (ClientRequest $request): mixed {
            if (str_contains($request->url(), 'print.stub')) {
                return Http::response(['message' => 'Mongo ?????'], 503);
            }

            return null;
        });

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();

        // ????????????????????????????
        $this->assertSame('partially_succeeded', $finish['status']);
        $this->assertSame('prints', $finish['errors'][0]['step']);
        $this->assertContains('POST http://workflow.stub/api/v1/approval-flows', $this->writeSequence());
        $this->assertSame(['frm_customer' => 300, 'frm_contract' => 301], $finish['id_map']['definitions']);
    }

    public function test_an_unreachable_workflow_service_is_reported_as_a_missing_approval_flow(): void
    {
        // ???????workflow-service ????????????????
        $this->fakePlatform(overrides: function (ClientRequest $request): mixed {
            if (str_contains($request->url(), 'workflow.stub')) {
                throw new ConnectionException('Connection refused');
            }

            return null;
        });

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();

        $this->assertSame('partially_succeeded', $finish['status']);
        $this->assertSame('flows', $finish['errors'][0]['step']);
        $this->assertStringContainsString('Connection refused', $finish['errors'][0]['message']);
    }

    public function test_skip_flows_leaves_the_workflow_service_untouched(): void
    {
        $this->fakePlatform();

        $this->postJson('/api/v1/ai/sessions/7/import', ['skip_flows' => true], $this->authHeader())
            ->assertOk();

        foreach ($this->writeSequence() as $call) {
            $this->assertStringNotContainsString('workflow.stub', $call);
        }

        $finish = $this->lastFinishPayload();
        $this->assertSame('succeeded', $finish['status']);
        // ????????????????????? 100%
        $this->assertSame(8, $finish['progress']['total']);
    }

    // ---------- 数据工厂 ----------

    public function test_a_data_flow_is_registered_saved_published_and_scheduled(): void
    {
        $this->fakePlatform();

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        // 数据源按表单注册，system_id 是这一趟新建的应用，column_id 是它的栏目
        $source = $this->bodiesFor('POST', 'http://datafactory.stub/api/v1/datasets/cube-menu')[0];
        $this->assertSame(1, $source['app_id']);
        $this->assertSame(100, $source['system_id']);
        $this->assertSame(202, $source['column_id']);
        $this->assertSame(
            ['contract_no', 'customer'],
            array_column($source['fields'], 'field_code'),
        );

        $saved = $this->bodiesFor('POST', 'http://datafactory.stub/api/v1/flows/save')[0];
        $this->assertSame(self::DATA_FLOW_NAME, $saved['flow_name']);
        // 新建不带 flow_id，否则数据工厂会去找一条不存在的流
        $this->assertArrayNotHasKey('flow_id', $saved);
        // 占位符换成了注册出来的 source_code
        $this->assertSame('cube_100_202', $saved['nodes'][0]['config']['dataset_code']);
        $this->assertSame([['from_client_id' => 'n_input', 'to_client_id' => 'n_output']], $saved['edges']);

        $schedule = $this->bodiesFor('POST', 'http://datafactory.stub/api/v1/flows/600/schedule')[0];
        $this->assertTrue($schedule['is_enabled']);
        $this->assertSame('daily_1', $schedule['preset_key']);
    }

    public function test_two_reports_on_one_form_share_a_single_data_source_with_the_union_of_fields(): void
    {
        // 数据源按表单 upsert，各注册各的会把对方要用的字段挤掉，输出表就少列
        $blueprint = $this->blueprint();
        $blueprint['data_flows'] = [
            $this->dataFlow('by_month', '按月统计', 10, ['contract_no']),
            $this->dataFlow('by_customer', '按客户统计', 20, ['customer']),
        ];

        $this->fakePlatform(blueprint: $blueprint);

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $sources = $this->bodiesFor('POST', 'http://datafactory.stub/api/v1/datasets/cube-menu');

        $this->assertCount(1, $sources);
        $this->assertSame(['contract_no', 'customer'], array_column($sources[0]['fields'], 'field_code'));
        $this->assertCount(2, $this->bodiesFor('POST', 'http://datafactory.stub/api/v1/flows/save'));
    }

    public function test_reports_are_built_in_priority_order(): void
    {
        $blueprint = $this->blueprint();
        $blueprint['data_flows'] = [
            $this->dataFlow('nice_to_have', '锦上添花', 90),
            $this->dataFlow('must_have', '必须有的', 5),
        ];

        $this->fakePlatform(blueprint: $blueprint);

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $this->assertSame(
            ['必须有的', '锦上添花'],
            array_column($this->bodiesFor('POST', 'http://datafactory.stub/api/v1/flows/save'), 'flow_name'),
        );
    }

    public function test_a_used_up_quota_stops_at_the_boundary_instead_of_failing_the_import(): void
    {
        $blueprint = $this->blueprint();
        $blueprint['data_flows'] = [
            $this->dataFlow('first', '第一张', 10),
            $this->dataFlow('second', '第二张', 20),
            $this->dataFlow('third', '第三张', 30),
        ];

        $this->fakePlatform(blueprint: $blueprint, overrides: function (ClientRequest $request): mixed {
            if (str_ends_with($request->url(), '/flows/save')
                && (json_decode($request->body(), true)['flow_name'] ?? '') !== '第一张') {
                return Http::response([
                    'ok' => false,
                    'code' => 'PLAN_DATA_FACTORY_QUOTA_EXCEEDED',
                    'message' => '数据流数量已达到当前套餐上限（1个）',
                ], 409);
            }

            return null;
        });

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();

        // 系统本身是建好的，只是报表少了几张
        $this->assertSame('partially_succeeded', $finish['status']);
        $this->assertSame(100, $finish['system_app_id']);
        $this->assertSame(['id' => 600, 'published' => true], $finish['id_map']['data_flows']['first']);

        // 额度是硬墙，撞一次就停，不再拿第三张去撞
        $saved = array_column($this->bodiesFor('POST', 'http://datafactory.stub/api/v1/flows/save'), 'flow_name');
        $this->assertSame(['第一张', '第二张'], $saved);

        $this->assertCount(1, $finish['errors']);
        $this->assertSame('data_flows', $finish['errors'][0]['step']);
        $this->assertStringContainsString('额度已用完', $finish['errors'][0]['message']);
        $this->assertStringContainsString('第二张', $finish['errors'][0]['message']);
    }

    /**
     * 额度截断连带的报表页失败要标成同一个业务码。
     *
     * 上游（ai-service）靠「失败是否全都出自额度」来决定这次算不算已发布，
     * 漏标一个，系统就会被判成发布失败，用户既进不去也改不了。
     */
    public function test_a_report_page_left_without_its_report_is_marked_as_a_quota_shortfall(): void
    {
        $this->fakePlatform(
            blueprint: $this->blueprintWithPages(),
            overrides: fn (ClientRequest $request): mixed => str_ends_with($request->url(), '/flows/save')
                ? Http::response([
                    'ok' => false,
                    'code' => 'PLAN_DATA_FACTORY_QUOTA_EXCEEDED',
                    'message' => '数据流数量已达到当前套餐上限（0个）',
                ], 409)
                : null,
        );

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();

        $this->assertSame('partially_succeeded', $finish['status']);
        $this->assertSame(
            ['PLAN_DATA_FACTORY_QUOTA_EXCEEDED', 'PLAN_DATA_FACTORY_QUOTA_EXCEEDED'],
            array_column($finish['errors'], 'remote_code'),
            '报表页的失败也要带上额度的业务码，否则上游会把它当成真的故障',
        );
        $this->assertSame(['data_flows', 'pages'], array_column($finish['errors'], 'step'));

        // 驾驶舱绑的是表单，和数据工厂没关系，额度再满也照样建出来
        $this->assertArrayHasKey('frm_cockpit', $finish['id_map']['pages']);
        $this->assertArrayNotHasKey('frm_view_contract_amount_by_month', $finish['id_map']['pages']);
    }

    /**
     * 刚生成的系统表单必然是空的，数据工厂发布时分组节点推不出输出列（422
     * 「输出字段无法从上游推导」）。这不是蓝图的错：画布留着、标成软失败，
     * 等表单有了数据按同一条记录续传补发布；系统主体照样算发布成功。
     */
    public function test_a_report_whose_source_form_is_still_empty_is_saved_and_marked_as_a_soft_failure(): void
    {
        $this->fakePlatform(
            blueprint: $this->blueprintWithPages(),
            overrides: fn (ClientRequest $request): mixed => str_contains($request->url(), '/flows/')
                && str_ends_with($request->url(), '/publish')
                ? Http::response([
                    'ok' => false,
                    'message' => '发布校验未通过',
                    'errors' => ['publish' => ['输出字段无法从上游推导，请检查输入/关联/合并/分组/清洗/筛选与输出可见列']],
                ], 422)
                : null,
        );

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();

        $this->assertSame('partially_succeeded', $finish['status']);
        $this->assertSame(['DATA_FLOW_SOURCE_EMPTY'], array_column($finish['errors'], 'remote_code'));
        $this->assertSame(['data_flows'], array_column($finish['errors'], 'step'));
        $this->assertStringContainsString('还没有任何数据', $finish['errors'][0]['message']);

        // 画布已保存、未发布：续传时只补发布，不再建第二条占额度
        $this->assertSame(['id' => 600, 'published' => false], $finish['id_map']['data_flows']['contract_amount_by_month']);
        // 报表页照建（指向已保存的数据流），数据到了自然就有
        $this->assertArrayHasKey('frm_view_contract_amount_by_month', $finish['id_map']['pages']);
    }

    public function test_a_report_that_could_not_be_scheduled_is_still_recorded_as_built(): void
    {
        // cron 服务器连不上不该让已经发布好的报表算白干，否则用户会重来一遍、再建一条
        $this->fakePlatform(overrides: function (ClientRequest $request): mixed {
            if (str_contains($request->url(), '/schedule')) {
                return Http::response(['ok' => false, 'message' => '定时任务同步失败'], 502);
            }

            return null;
        });

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();

        $this->assertSame('partially_succeeded', $finish['status']);
        $this->assertSame(
            ['id' => 600, 'published' => true],
            $finish['id_map']['data_flows']['contract_amount_by_month'],
        );
        $this->assertStringContainsString('定时刷新没配上', $finish['errors'][0]['message']);
    }

    public function test_a_published_report_is_not_rebuilt_on_resume(): void
    {
        $this->fakePlatform(idMap: [
            'app' => ['id' => 100],
            'columns' => ['grp_sales' => 200, 'frm_customer' => 201, 'frm_contract' => 202],
            'definitions' => ['frm_customer' => 300, 'frm_contract' => 301],
            'prints' => [self::PRINT_NAME => 400],
            'flows' => ['frm_contract' => ['id' => 500, 'enabled' => true]],
            'data_flows' => ['contract_amount_by_month' => ['id' => 600, 'published' => true]],
        ]);

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $this->assertSame([], $this->writeSequence());
        $this->assertSame(9, $this->lastFinishPayload()['progress']['done']);
    }

    public function test_a_saved_but_unpublished_report_is_only_published_on_resume(): void
    {
        $this->fakePlatform(idMap: [
            'app' => ['id' => 100],
            'columns' => ['grp_sales' => 200, 'frm_customer' => 201, 'frm_contract' => 202],
            'definitions' => ['frm_customer' => 300, 'frm_contract' => 301],
            'prints' => [self::PRINT_NAME => 400],
            'flows' => ['frm_contract' => ['id' => 500, 'enabled' => true]],
            'data_flows' => ['contract_amount_by_month' => ['id' => 607, 'published' => false]],
        ]);

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        // 不再存一遍画布：那会再占一个额度，建出一条重名的流
        $this->assertSame([
            'POST http://datafactory.stub/api/v1/flows/607/publish',
            'POST http://datafactory.stub/api/v1/flows/607/schedule',
        ], $this->writeSequence());
        $this->assertSame('succeeded', $this->lastFinishPayload()['status']);
    }

    public function test_an_unreachable_data_factory_leaves_the_rest_of_the_system_intact(): void
    {
        $this->fakePlatform(overrides: function (ClientRequest $request): mixed {
            if (str_contains($request->url(), 'datafactory.stub')) {
                throw new ConnectionException('Connection refused');
            }

            return null;
        });

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();

        $this->assertSame('partially_succeeded', $finish['status']);
        $this->assertSame('data_flows', $finish['errors'][0]['step']);
        $this->assertStringContainsString('Connection refused', $finish['errors'][0]['message']);
        // 表单、打印、审批流该建的都建了
        $this->assertSame(['frm_customer' => 300, 'frm_contract' => 301], $finish['id_map']['definitions']);
    }

    public function test_skip_data_flows_leaves_the_data_factory_untouched(): void
    {
        $this->fakePlatform();

        $this->postJson('/api/v1/ai/sessions/7/import', ['skip_data_flows' => true], $this->authHeader())
            ->assertOk();

        foreach ($this->writeSequence() as $call) {
            $this->assertStringNotContainsString('datafactory.stub', $call);
        }

        $this->assertSame('succeeded', $this->lastFinishPayload()['status']);
    }

    // ---------- ?? ----------

    public function test_abandon_deletes_attachments_before_the_app(): void
    {
        $this->fakePlatform(idMap: [
            'app' => ['id' => 100],
            'columns' => ['grp_sales' => 200],
            'prints' => [self::PRINT_NAME => 400],
            'flows' => ['frm_contract' => ['id' => 500, 'enabled' => true]],
            'data_flows' => ['contract_amount_by_month' => ['id' => 600, 'published' => true]],
        ]);

        $this->postJson('/api/v1/ai/sessions/7/import/abandon', [], $this->authHeader())->assertOk();

        // ???????????? forceDeleteAllForApp ??????
        $this->assertSame([
            'DELETE http://datafactory.stub/api/v1/flows/600',
            'DELETE http://workflow.stub/api/v1/approval-flows/500',
            'DELETE http://print.stub/api/v1/print-templates/400',
            'DELETE http://company.stub/api/v1/system-apps/100',
        ], $this->writeSequence());

        $this->assertSame('rolled_back', $this->lastFinishPayload()['status']);
    }

    public function test_abandon_records_objects_it_could_not_delete(): void
    {
        $this->fakePlatform(
            idMap: ['app' => ['id' => 100], 'flows' => ['frm_contract' => ['id' => 500, 'enabled' => true]]],
            overrides: function (ClientRequest $request): mixed {
                if ($request->method() === 'DELETE' && str_contains($request->url(), 'workflow.stub')) {
                    return Http::response(['message' => '??????????'], 422);
                }

                return null;
            },
        );

        $this->postJson('/api/v1/ai/sessions/7/import/abandon', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();

        // ???? rolled_back???????????????????????
        $this->assertSame('rolled_back', $finish['status']);
        $this->assertSame('flows', $finish['errors'][0]['step']);
        $this->assertContains('DELETE http://company.stub/api/v1/system-apps/100', $this->writeSequence());
    }

    public function test_abandon_without_any_run_returns_not_found(): void
    {
        $this->fakePlatform(latestRun: null);

        $this->postJson('/api/v1/ai/sessions/7/import/abandon', [], $this->authHeader())
            ->assertStatus(404)
            ->assertJsonPath('code', 'AI_IMPORT_RUN_NOT_FOUND');
    }

    // ---------- ???? ----------

    public function test_local_atomic_mode_writes_nothing(): void
    {
        $this->fakePlatform();
        config(['atomic.mode' => 'local']);

        // local ????????????????????????? 501
        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())
            ->assertStatus(501);

        $this->assertSame([], $this->writeSequence());
    }

    public function test_a_rejected_claim_is_passed_through_untouched(): void
    {
        // precheck ??????????????? ai-service ??????????
        $this->fakePlatform(claim: Http::response([
            'code' => 'STAGE_CONFLICT',
            'message' => '??????????????????????????',
        ], 422));

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())
            ->assertStatus(422)
            ->assertJsonPath('code', 'STAGE_CONFLICT');

        $this->assertSame([], $this->writeSequence());
    }

    public function test_an_unreachable_ai_service_does_not_start_an_import(): void
    {
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), 'users.stub')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            }

            if (str_contains($request->url(), '/companies/me/subscription')) {
                return Http::response(['status' => 'active'], 200);
            }

            throw new ConnectionException('Connection refused');
        });

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())
            ->assertStatus(502)
            ->assertJsonPath('code', 'AI_SERVICE_UNREACHABLE');
    }

    public function test_tenant_headers_are_forwarded_to_every_service(): void
    {
        $this->fakePlatform();

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        Http::assertSent(function (ClientRequest $request): bool {
            if (! str_contains($request->url(), 'print.stub')) {
                return false;
            }

            return ($request->header('X-Company-Id')[0] ?? '') === '1'
                && ($request->header('X-User-Id')[0] ?? '') === '5'
                // ???????? X-System-Id ? body ?? system_id ??
                && ($request->header('X-System-Id')[0] ?? '') === '100';
        });
    }

    // ---------- ??? ----------

    /** ???????? id ?????????????????? */
    private const PRINT_NAME = '????????';

    /** 数据流在 id_map 里按版式 code 存，名字只用来核对建出来的是不是这一张 */
    private const DATA_FLOW_NAME = '合同金额月度统计';

    /**
     * @param  array<string, mixed>|null  $blueprint
     * @param  array<string, mixed>  $idMap  ???????
     * @param  (callable(ClientRequest): mixed)|null  $overrides  ?? null ????????
     * @param  mixed  $claim  ? null ??? claim ???
     * @param  mixed  $latestRun  false ?????????null ?????????
     */
    private function fakePlatform(
        ?array $blueprint = null,
        array $idMap = [],
        ?callable $overrides = null,
        mixed $claim = null,
        mixed $latestRun = false,
    ): void {
        $blueprint ??= $this->blueprint();

        Http::fake(function (ClientRequest $request) use ($blueprint, $idMap, $overrides, $claim, $latestRun) {
            $url = $request->url();
            $method = $request->method();
            $body = json_decode($request->body() ?: '[]', true);
            $body = is_array($body) ? $body : [];

            if (str_contains($url, 'users.stub')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            }

            // subscription.write.guard ??????????????????????
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['status' => 'active', 'readonly' => false], 200);
            }

            if (str_contains($url, 'ai.stub')) {
                $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $body];

                if (str_ends_with($url, '/import-runs')) {
                    return $claim ?? Http::response([
                        'data' => [
                            'run' => ['id' => 9, 'status' => 'running', 'id_map' => $idMap],
                            'blueprint' => $blueprint,
                        ],
                    ], 200);
                }

                if (str_ends_with($url, '/latest')) {
                    $run = $latestRun === false
                        ? ['id' => 9, 'status' => 'failed', 'id_map' => $idMap]
                        : $latestRun;

                    return Http::response(['data' => ['run' => $run]], 200);
                }

                return Http::response(['data' => ['run' => ['id' => 9]]], 200);
            }

            $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $body];

            if ($overrides !== null && ($override = $overrides($request)) !== null) {
                return $override;
            }

            // 栏目发布配置：GET 回「从未发布」的空配置（id 为 null），PUT 回保存结果
            if (str_ends_with($url, '/publish') && str_contains($url, '/columns/')) {
                return $method === 'GET'
                    ? Http::response(['id' => null, 'definition_id' => null, 'status' => 0, 'scopes' => []], 200)
                    : Http::response(['id' => 1, 'definition_id' => $body['definition_id'] ?? null, 'status' => 1], 200);
            }

            // 数据工厂的返回体形状和别的服务不一样：id 藏在 data 里，还分几种
            if (str_contains($url, 'datafactory.stub') && $method === 'POST') {
                if (str_contains($url, '/datasets/cube-menu')) {
                    return Http::response(
                        ['ok' => true, 'data' => ['source_code' => 'cube_100_'.($body['column_id'] ?? 0)]],
                        201,
                    );
                }

                if (str_ends_with($url, '/flows/save')) {
                    return Http::response([
                        'ok' => true,
                        'data' => ['flow_id' => (int) ($body['flow_id'] ?? 0) ?: $this->nextId['data_flows']++],
                    ], 200);
                }

                return Http::response(['ok' => true, 'data' => []], 200);
            }

            if ($method === 'DELETE') {
                return Http::response(['message' => 'ok'], 200);
            }

            return Http::response(['id' => $this->issueId($url), 'version' => 1], 201);
        });
    }

    private function issueId(string $url): int
    {
        $kind = match (true) {
            // 页面定义的 URL 里也有 /columns，必须排在栏目前面
            str_contains($url, '/dashboard/definition'), str_contains($url, '/aggregate/definition') => 'pages',
            str_contains($url, '/columns') => 'columns',
            str_contains($url, '/forms/designer/definitions') => 'definitions',
            str_contains($url, '/print-templates') => 'prints',
            str_contains($url, '/approval-flows') => 'flows',
            default => 'app',
        };

        return $this->nextId[$kind]++;
    }

    /** @return array<string, mixed> */
    private function blueprint(): array
    {
        return [
            'app' => ['name' => '??????', 'description' => 'CRM'],
            'columns' => [
                ['key' => 'grp_sales', 'name' => '????', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_customer', 'name' => '????', 'node_type' => 'form', 'parent_key' => 'grp_sales'],
                ['key' => 'frm_contract', 'name' => '????', 'node_type' => 'flow_form', 'parent_key' => 'grp_sales'],
            ],
            'forms' => [
                'frm_customer' => [
                    'formSchema' => ['labelPosition' => 'top'],
                    'fieldSchema' => [
                        [
                            'id' => 'fld_cus_name',
                            'code' => 'name',
                            'label' => '????',
                            'type' => 'input',
                            'order' => 1,
                            'parentId' => null,
                        ],
                        [
                            'id' => 'fld_cus_phone',
                            'code' => 'phone',
                            'label' => '????',
                            'type' => 'input',
                            'order' => 2,
                            'parentId' => null,
                        ],
                    ],
                    'runtimeState' => [],
                ],
                'frm_contract' => [
                    'formSchema' => ['labelPosition' => 'top'],
                    'fieldSchema' => [
                        [
                            'id' => 'fld_con_no',
                            'code' => 'contract_no',
                            'label' => '????',
                            'type' => 'input',
                            'order' => 1,
                            'parentId' => null,
                        ],
                        [
                            'id' => 'fld_con_cus',
                            'code' => 'customer',
                            'label' => '????',
                            'type' => 'select_data',
                            'order' => 2,
                            'parentId' => null,
                            'specialSettings' => [
                                '__targetFormKey' => 'frm_customer',
                                'sourceFormName' => '????',
                            ],
                        ],
                    ],
                    'runtimeState' => [],
                ],
            ],
            'print_templates' => [
                [
                    '__columnKey' => 'frm_contract',
                    'name' => self::PRINT_NAME,
                    'is_default' => true,
                    'data' => ['version' => '3.0', 'cells' => []],
                ],
            ],
            'approval_flows' => [
                [
                    '__columnKey' => 'frm_contract',
                    'form_name' => '????',
                    'flow' => [
                        'nodes' => [['id' => 'appr_1', 'type' => 'approval', 'name' => '??????']],
                        'settings' => ['revokeRule' => 'before_approve'],
                    ],
                ],
            ],
            'data_flows' => [$this->dataFlow('contract_amount_by_month', self::DATA_FLOW_NAME, 10)],
            'precheck' => ['passed' => true],
        ];
    }

    /**
     * 基础蓝图 + 一个驾驶舱 + 一个报表页。
     *
     * 单独一份而不是直接加进 blueprint()：别的用例数的是「一共写了几个对象」，
     * 往基础蓝图里塞两个页面会让它们全部对不上。
     *
     * @return array<string, mixed>
     */
    private function blueprintWithPages(): array
    {
        return array_replace($this->blueprint(), [
            'columns' => array_merge($this->blueprint()['columns'], [
                ['key' => 'frm_cockpit', 'name' => '驾驶舱', 'node_type' => 'dashboard', 'parent_key' => null],
                [
                    'key' => 'frm_view_contract_amount_by_month',
                    'name' => '合同金额月报',
                    'node_type' => 'aggregate',
                    'parent_key' => null,
                ],
            ]),
            'dashboards' => [
                [
                    '__columnKey' => 'frm_cockpit',
                    'name' => '驾驶舱',
                    'widgets' => [
                        [
                            'kind' => 'bar',
                            'title' => '客户按名称分布',
                            'column_key' => 'frm_customer',
                            'dimension' => ['code' => 'name', 'label' => '客户名称'],
                            'metric' => ['code' => 'name', 'label' => '客户名称', 'aggregation' => 'count'],
                            'position' => ['x' => 0, 'y' => 0, 'w' => 30, 'h' => 32],
                        ],
                    ],
                ],
            ],
            'aggregate_pages' => [
                [
                    '__columnKey' => 'frm_view_contract_amount_by_month',
                    'name' => '合同金额月报',
                    'pattern_code' => 'contract_amount_by_month',
                    'dataset_name' => '合同金额月报',
                    'fields' => ['月份', '合同金额'],
                ],
            ],
        ]);
    }

    /**
     * 某个接口收到的请求体。
     *
     * @return array<string, mixed>
     */
    private function bodyOf(string $urlFragment): array
    {
        foreach ($this->calls as $call) {
            if (str_contains($call['url'], $urlFragment)) {
                return $call['body'];
            }
        }

        return [];
    }

    /**
     * 一条最小可发布的数据流：输入 → 输出。
     *
     * 输入节点的 dataset_code 是占位符，导入时才换成数据工厂注册出来的 source_code —— 这是这组用例要盯的东西。
     *
     * @param  array<int, string>  $fieldCodes
     * @return array<string, mixed>
     */
    private function dataFlow(
        string $patternCode,
        string $name,
        int $priority,
        array $fieldCodes = ['contract_no', 'customer'],
    ): array {
        return [
            '__columnKey' => 'frm_contract',
            'form_name' => '合同',
            'pattern_code' => $patternCode,
            'name' => $name,
            'kind' => 'report',
            'priority' => $priority,
            'schedule' => 'daily_1',
            'dataset_name' => $name,
            'params' => [],
            'slots' => [],
            'data' => [
                'nodes' => [
                    [
                        'client_id' => 'n_input',
                        'type' => 'input',
                        'name' => '输入',
                        'pos_x' => 0,
                        'pos_y' => 160,
                        'config' => [
                            'dataset_code' => '{{cube:frm_contract}}',
                            'select_field_codes' => $fieldCodes,
                        ],
                    ],
                    [
                        'client_id' => 'n_output',
                        'type' => 'output',
                        'name' => '输出',
                        'pos_x' => 260,
                        'pos_y' => 160,
                        'config' => ['dataset_name' => $name],
                    ],
                ],
                'edges' => [['from_client_id' => 'n_input', 'to_client_id' => 'n_output']],
            ],
        ];
    }

    /** @return array<string, string> */
    private function authHeader(): array
    {
        return ['X-Company-Id' => '1', 'X-User-Id' => '5'];
    }

    /**
     * ???????????? ai-service ????????????
     *
     * @return array<int, string>
     */
    private function writeSequence(): array
    {
        return array_values(array_map(
            fn (array $call): string => $call['method'].' '.$call['url'],
            array_filter($this->calls, fn (array $call): bool => ! str_contains($call['url'], 'ai.stub')),
        ));
    }

    /** @return array<int, array<string, mixed>> */
    private function bodiesFor(string $method, string $url): array
    {
        return array_values(array_map(
            fn (array $call): array => $call['body'],
            array_filter(
                $this->calls,
                fn (array $call): bool => $call['method'] === $method && $call['url'] === $url,
            ),
        ));
    }

    /** @return array<string, mixed> */
    private function lastFinishPayload(): array
    {
        foreach (array_reverse($this->calls) as $call) {
            if (str_ends_with($call['url'], '/finish')) {
                return $call['body'];
            }
        }

        $this->fail('????? ai-service ??????');
    }
}

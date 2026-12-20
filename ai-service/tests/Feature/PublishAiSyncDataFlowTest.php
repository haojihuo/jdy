<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 已发布的系统在工作台里改完报表之后的差异同步。
 *
 * 数据流和别的产物不一样：它在数据工厂里有一张物化出来的输出表。改了图不重新发布，
 * 用户看到的还是旧数字；删了流不删掉那张表，会留下一张永远不再刷新、却看起来很正常的报表。
 * 这两件事都在这里钉住。
 */
class PublishAiSyncDataFlowTest extends TestCase
{
    /** @var array<int, array{method: string, url: string, body: array}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->calls = [];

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

    public function test_an_unchanged_report_is_left_alone(): void
    {
        $blueprint = $this->blueprint();

        $this->fakePlatform($blueprint, $blueprint);

        $this->postJson('/api/v1/ai/sessions/7/sync', [], $this->authHeader())->assertStatus(202);

        // 一次都不该碰数据工厂：重新发布会把输出表整个重算一遍，白烧一次全量
        foreach ($this->writeSequence() as $call) {
            $this->assertStringNotContainsString('datafactory.stub', $call);
        }
    }

    /**
     * 老版本导入出来的表单没有 form_publish 记录，员工打不开；同步时哪怕字段没变也要查一遍、缺了补默认权限。
     */
    public function test_an_unchanged_form_without_a_publish_record_gets_the_default_one_on_sync(): void
    {
        $blueprint = $this->blueprintWithContractForm();

        $this->fakePlatform($blueprint, $blueprint, idMap: [
            'app' => ['id' => 100],
            'columns' => ['frm_contract' => 202],
            'definitions' => ['frm_contract' => 301],
            'data_flows' => ['contract_amount_by_month' => ['id' => 600, 'published' => true]],
        ]);

        $this->postJson('/api/v1/ai/sessions/7/sync', [], $this->authHeader())->assertStatus(202);

        $publishUrl = 'http://company.stub/api/v1/system-apps/100/columns/202/publish';
        $this->assertSame(['GET '.$publishUrl, 'PUT '.$publishUrl], $this->writeSequence(), '字段没变不该重存定义，只补发布');
        $publish = $this->bodiesFor('PUT', $publishUrl)[0];
        $this->assertSame('202', $publish['form_key']);
        $this->assertSame([['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 0]], $publish['scopes']);

        $finish = $this->lastFinishPayload();
        $this->assertSame('succeeded', $finish['status']);
        $this->assertContains('补齐表单「合同」的默认权限（全员 · 本人数据）', $finish['changes']);
    }

    /** 管理员配过的表单权限，同步不能冲掉，也不该在变更清单里出现 */
    public function test_a_form_the_admin_already_published_is_not_touched_on_sync(): void
    {
        $blueprint = $this->blueprintWithContractForm();

        $this->fakePlatform($blueprint, $blueprint, idMap: [
            'app' => ['id' => 100],
            'columns' => ['frm_contract' => 202],
            'definitions' => ['frm_contract' => 301],
            'data_flows' => ['contract_amount_by_month' => ['id' => 600, 'published' => true]],
        ], overrides: static function (ClientRequest $request) {
            if ($request->method() === 'GET' && str_ends_with($request->url(), '/columns/202/publish')) {
                return Http::response([
                    'id' => 3,
                    'definition_id' => null,
                    'status' => 1,
                    'scopes' => [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'iam_user_ids' => [8]]],
                ], 200);
            }

            return null;
        });

        $this->postJson('/api/v1/ai/sessions/7/sync', [], $this->authHeader())->assertStatus(202);

        $this->assertSame(['GET http://company.stub/api/v1/system-apps/100/columns/202/publish'], $this->writeSequence());
        $this->assertSame([], $this->lastFinishPayload()['changes']);
    }

    /** 基础蓝图加一张「合同」表单定义（基础蓝图 forms 为空，只盯报表） */
    private function blueprintWithContractForm(): array
    {
        $blueprint = $this->blueprint();
        $blueprint['forms'] = [
            'frm_contract' => [
                'formSchema' => ['title' => '合同'],
                'fieldSchema' => [['id' => 'contract_no', 'type' => 'input', 'label' => '合同编号']],
                'runtimeState' => [],
            ],
        ];

        return $blueprint;
    }

    public function test_an_edited_report_is_saved_in_place_and_published_again(): void
    {
        $published = $this->blueprint();
        $current = $this->blueprint();
        $current['data_flows'][0]['data']['nodes'][0]['config']['select_field_codes'] = ['contract_no', 'amount'];

        $this->fakePlatform($current, $published);

        $this->postJson('/api/v1/ai/sessions/7/sync', [], $this->authHeader())->assertStatus(202);

        $this->assertSame([
            'POST http://datafactory.stub/api/v1/datasets/cube-menu',
            'POST http://datafactory.stub/api/v1/flows/save',
            'POST http://datafactory.stub/api/v1/flows/600/publish',
            'POST http://datafactory.stub/api/v1/flows/600/schedule',
        ], $this->writeSequence());

        // 带上 flow_id 才是整图替换；不带会再建一条重名的流，还多占一个额度
        $saved = $this->bodiesFor('POST', 'http://datafactory.stub/api/v1/flows/save')[0];
        $this->assertSame(600, $saved['flow_id']);
        $this->assertSame('cube_100_202', $saved['nodes'][0]['config']['dataset_code']);

        $finish = $this->lastFinishPayload();
        $this->assertSame('succeeded', $finish['status']);
        $this->assertContains('更新数据工厂报表「合同金额月度统计」', $finish['changes']);
    }

    public function test_a_removed_report_is_deleted_together_with_its_output_table(): void
    {
        $published = $this->blueprint();
        $current = $this->blueprint();
        $current['data_flows'] = [];

        $this->fakePlatform($current, $published);

        $this->postJson('/api/v1/ai/sessions/7/sync', [], $this->authHeader())->assertStatus(202);

        $this->assertSame(['DELETE http://datafactory.stub/api/v1/flows/600'], $this->writeSequence());

        $deleted = $this->bodiesFor('DELETE', 'http://datafactory.stub/api/v1/flows/600')[0];
        $this->assertTrue($deleted['drop_physical_tables']);

        $finish = $this->lastFinishPayload();
        $this->assertContains('删除数据工厂报表「合同金额月度统计」', $finish['changes']);
        // 地址簿里也要抹掉，否则下一次同步会拿一个已经不存在的 id 去覆盖
        $this->assertArrayNotHasKey('contract_amount_by_month', $finish['id_map']['data_flows'] ?? []);
    }

    public function test_a_brand_new_report_is_created(): void
    {
        $published = $this->blueprint();
        $published['data_flows'] = [];
        $current = $this->blueprint();

        $this->fakePlatform($current, $published, idMap: [
            'app' => ['id' => 100],
            'columns' => ['frm_contract' => 202],
        ]);

        $this->postJson('/api/v1/ai/sessions/7/sync', [], $this->authHeader())->assertStatus(202);

        $saved = $this->bodiesFor('POST', 'http://datafactory.stub/api/v1/flows/save')[0];
        $this->assertArrayNotHasKey('flow_id', $saved);

        $finish = $this->lastFinishPayload();
        $this->assertContains('新增数据工厂报表「合同金额月度统计」', $finish['changes']);
        $this->assertSame(
            ['id' => 600, 'published' => true],
            $finish['id_map']['data_flows']['contract_amount_by_month'],
        );
    }

    public function test_a_failed_report_does_not_stop_the_rest_of_the_sync(): void
    {
        $published = $this->blueprint();
        $current = $this->blueprint();
        $current['app']['name'] = '合同管理（改）';
        $current['data_flows'][0]['name'] = '合同金额季度统计';

        $this->fakePlatform($current, $published, overrides: function (ClientRequest $request): mixed {
            if (str_ends_with($request->url(), '/publish')) {
                return Http::response(['ok' => false, 'message' => '发布校验未通过'], 422);
            }

            return null;
        });

        $this->postJson('/api/v1/ai/sessions/7/sync', [], $this->authHeader())->assertStatus(202);

        $finish = $this->lastFinishPayload();

        $this->assertSame('partially_succeeded', $finish['status']);
        $this->assertSame('data_flows', $finish['errors'][0]['step']);
        // 改名照样推下去了
        $this->assertContains('系统改名为「合同管理（改）」', $finish['changes']);
    }

    /**
     * 报表连带它的报表页一起是新的：栏目要先建出来，页面定义才有地方落。
     */
    public function test_a_new_report_page_is_created_together_with_its_column(): void
    {
        $published = $this->blueprint();
        $published['data_flows'] = [];
        $current = $this->blueprint();
        $current['columns'][] = [
            'key' => 'frm_view_contract_amount_by_month',
            'name' => '合同金额月报',
            'node_type' => 'aggregate',
            'parent_key' => null,
        ];
        $current['aggregate_pages'] = [
            [
                '__columnKey' => 'frm_view_contract_amount_by_month',
                'name' => '合同金额月报',
                'pattern_code' => 'contract_amount_by_month',
                'dataset_name' => '合同金额月报',
                'fields' => ['月份', '合同金额'],
            ],
        ];

        $this->fakePlatform($current, $published, idMap: [
            'app' => ['id' => 100],
            'columns' => ['frm_contract' => 202],
        ]);

        $this->postJson('/api/v1/ai/sessions/7/sync', [], $this->authHeader())->assertStatus(202);

        $sequence = $this->writeSequence();
        $columnUrl = 'http://company.stub/api/v1/system-apps/100/columns';
        $pageUrl = $columnUrl.'/1/aggregate/definition';

        $this->assertContains('POST '.$columnUrl, $sequence);
        // 页面定义必须排在建栏目之后：栏目 id 是那一步才拿到的
        $this->assertGreaterThan(
            array_search('POST '.$columnUrl, $sequence, true),
            array_search('POST '.$pageUrl, $sequence, true),
        );

        $schema = $this->bodiesFor('POST', $pageUrl)[0]['schema'];
        $this->assertSame(600, $schema['source']['flowId']);
        $this->assertSame(['月份', '合同金额'], $schema['selectedFields']);

        // 存完草稿紧跟发布，否则运行态读不到
        $publishUrl = $columnUrl.'/1/publish';
        $this->assertContains('PUT '.$publishUrl, $sequence);
        $this->assertGreaterThan(
            array_search('POST '.$pageUrl, $sequence, true),
            array_search('PUT '.$publishUrl, $sequence, true),
        );
        $publish = $this->bodiesFor('PUT', $publishUrl)[0];
        $this->assertSame(1, $publish['definition_id']);
        $this->assertSame(
            [['data_scope' => 'manage_all', 'member_scope' => 'all', 'sort_order' => 0]],
            $publish['scopes'],
        );

        $finish = $this->lastFinishPayload();
        $this->assertContains('新增报表页「合同金额月报」', $finish['changes']);
        $this->assertSame(1, $finish['id_map']['pages']['frm_view_contract_amount_by_month']);
    }

    /**
     * 报表页内容变了要重存一版并把发布记录挪过去；用户在系统设置里改过的可见范围不能被冲回默认值。
     */
    public function test_republishing_a_changed_page_keeps_the_scopes_the_user_configured(): void
    {
        $published = $this->blueprint();
        $published['columns'][] = [
            'key' => 'frm_view_contract_amount_by_month',
            'name' => '合同金额月报',
            'node_type' => 'aggregate',
            'parent_key' => null,
        ];
        $published['aggregate_pages'] = [
            [
                '__columnKey' => 'frm_view_contract_amount_by_month',
                'name' => '合同金额月报',
                'pattern_code' => 'contract_amount_by_month',
                'dataset_name' => '合同金额月报',
                'fields' => ['月份'],
            ],
        ];
        $current = $published;
        $current['aggregate_pages'][0]['fields'] = ['月份', '合同金额'];

        $this->fakePlatform($current, $published, idMap: [
            'app' => ['id' => 100],
            'columns' => ['frm_contract' => 202, 'frm_view_contract_amount_by_month' => 205],
            'pages' => ['frm_view_contract_amount_by_month' => 7],
        ], overrides: static function (ClientRequest $request) {
            if ($request->method() === 'GET' && str_ends_with($request->url(), '/columns/205/publish')) {
                return Http::response([
                    'id' => 3,
                    'definition_id' => 7,
                    'status' => 1,
                    'scopes' => [
                        ['id' => 11, 'data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 0, 'iam_user_ids' => []],
                        ['id' => 12, 'data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 1, 'iam_user_ids' => [31, 32]],
                    ],
                ], 200);
            }

            return null;
        });

        $this->postJson('/api/v1/ai/sessions/7/sync', [], $this->authHeader())->assertStatus(202);

        $publishUrl = 'http://company.stub/api/v1/system-apps/100/columns/205/publish';
        $publish = $this->bodiesFor('PUT', $publishUrl)[0];
        $this->assertSame(1, $publish['definition_id'], '发布记录要指到刚存的新版本上');
        $this->assertSame([
            ['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 0],
            ['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 1, 'iam_user_ids' => [31, 32]],
        ], $publish['scopes']);

        $finish = $this->lastFinishPayload();
        $this->assertContains('更新报表页「合同金额月报」', $finish['changes']);
    }

    // ---------- 脚手架 ----------

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     * @param  array<string, mixed>  $idMap
     * @param  (callable(ClientRequest): mixed)|null  $overrides
     */
    private function fakePlatform(
        array $current,
        array $published,
        array $idMap = [],
        ?callable $overrides = null,
    ): void {
        $idMap = $idMap !== [] ? $idMap : [
            'app' => ['id' => 100],
            'columns' => ['frm_contract' => 202],
            'data_flows' => ['contract_amount_by_month' => ['id' => 600, 'published' => true]],
        ];

        Http::fake(function (ClientRequest $request) use ($current, $published, $idMap, $overrides) {
            $url = $request->url();
            $method = $request->method();
            $body = json_decode($request->body() ?: '[]', true);
            $body = is_array($body) ? $body : [];

            if (str_contains($url, 'users.stub')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            }

            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['status' => 'active', 'readonly' => false], 200);
            }

            if (str_contains($url, 'ai.stub')) {
                $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $body];

                if (str_ends_with($url, '/sync-runs')) {
                    return Http::response(['data' => [
                        'run' => ['id' => 9, 'system_app_id' => 100, 'id_map' => $idMap],
                        'blueprint' => $current,
                        'published_blueprint' => $published,
                    ]], 200);
                }

                return Http::response(['data' => ['run' => ['id' => 9]]], 200);
            }

            $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $body];

            if ($overrides !== null && ($override = $overrides($request)) !== null) {
                return $override;
            }

            // 栏目发布配置：默认当作从未发布过
            if (str_ends_with($url, '/publish') && str_contains($url, '/columns/')) {
                return $method === 'GET'
                    ? Http::response(['id' => null, 'definition_id' => null, 'status' => 0, 'scopes' => []], 200)
                    : Http::response(['id' => 1, 'definition_id' => $body['definition_id'] ?? null, 'status' => 1], 200);
            }

            if (str_contains($url, '/datasets/cube-menu')) {
                return Http::response(
                    ['ok' => true, 'data' => ['source_code' => 'cube_100_'.($body['column_id'] ?? 0)]],
                    201,
                );
            }

            if (str_ends_with($url, '/flows/save')) {
                return Http::response(
                    ['ok' => true, 'data' => ['flow_id' => (int) ($body['flow_id'] ?? 0) ?: 600]],
                    200,
                );
            }

            return Http::response(['ok' => true, 'id' => 1, 'data' => []], 200);
        });
    }

    /** @return array<string, mixed> */
    private function blueprint(): array
    {
        return [
            'app' => ['name' => '合同管理'],
            'columns' => [
                ['key' => 'frm_contract', 'name' => '合同', 'node_type' => 'form', 'parent_key' => null],
            ],
            'forms' => [],
            'print_templates' => [],
            'approval_flows' => [],
            'data_flows' => [
                [
                    '__columnKey' => 'frm_contract',
                    'form_name' => '合同',
                    'pattern_code' => 'contract_amount_by_month',
                    'name' => '合同金额月度统计',
                    'kind' => 'report',
                    'priority' => 10,
                    'schedule' => 'daily_1',
                    'dataset_name' => '合同金额月度统计',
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
                                    'select_field_codes' => ['contract_no'],
                                ],
                            ],
                            [
                                'client_id' => 'n_output',
                                'type' => 'output',
                                'name' => '输出',
                                'pos_x' => 260,
                                'pos_y' => 160,
                                'config' => ['dataset_name' => '合同金额月度统计'],
                            ],
                        ],
                        'edges' => [['from_client_id' => 'n_input', 'to_client_id' => 'n_output']],
                    ],
                ],
            ],
        ];
    }

    /** @return array<string, string> */
    private function authHeader(): array
    {
        return ['X-Company-Id' => '1', 'X-User-Id' => '5'];
    }

    /** @return array<int, string> */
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

        $this->fail('没有把同步结果报回 ai-service');
    }
}

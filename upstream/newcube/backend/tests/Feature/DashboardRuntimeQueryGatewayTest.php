<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DashboardRuntimeQueryGatewayTest extends TestCase
{
    public function test_runtime_query_returns_same_dataset_without_form_access_enforce(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'viewer',
                ], 200);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && preg_match('#/columns/88/publish/effective-access$#', $path)) {
                return Http::response([
                    'can_read' => true,
                    'can_create' => false,
                    'can_mutate' => false,
                    'is_super_admin' => false,
                    'data_scope' => 'manage_all',
                ], 200);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && preg_match('#/columns/88/dashboard/published$#', $path)) {
                return Http::response([
                    'id' => 501,
                    'system_app_id' => 3,
                    'column_id' => 88,
                    'version' => 2,
                    'schema' => [
                        'pageType' => 'dashboard',
                        'pageName' => '经营看板',
                        'widgets' => [
                            [
                                'widgetId' => 'w1',
                                'widgetType' => 'bar',
                                'dataSource' => [
                                    'sourceType' => 'form',
                                    'sourceId' => 'form:14',
                                    'sourceName' => '成绩表',
                                ],
                                'dataBinding' => [
                                    'dimensions' => [
                                        ['fieldId' => 'name', 'fieldName' => '姓名'],
                                    ],
                                    'metrics' => [
                                        ['fieldId' => 'score', 'fieldName' => '分数', 'aggregation' => 'sum'],
                                    ],
                                    'filters' => [],
                                ],
                            ],
                            [
                                'widgetId' => 'f1',
                                'widgetType' => 'filter',
                                'dataBinding' => [
                                    'dimensions' => [
                                        ['fieldId' => 'class_name', 'fieldName' => '班级'],
                                    ],
                                    'filters' => [
                                        ['fieldId' => 'class_name', 'operator' => 'in'],
                                    ],
                                ],
                                'style' => [
                                    'targetWidgetIds' => ['w1'],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub')
                && $request->method() === 'GET'
                && str_contains($path, '/designer/data-sources/display-fields')) {
                return Http::response([
                    'definition_id' => 9001,
                    'form_title' => '成绩表',
                    'items' => [
                        [
                            'field_id' => 'f1',
                            'code' => 'name',
                            'label' => '姓名',
                            'type' => 'text',
                            'order' => 1,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'f2',
                            'code' => 'score',
                            'label' => '分数',
                            'type' => 'number',
                            'order' => 2,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'f3',
                            'code' => 'secret',
                            'label' => '机密',
                            'type' => 'text',
                            'order' => 3,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'f4',
                            'code' => 'class_name',
                            'label' => '班级',
                            'type' => 'text',
                            'order' => 4,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => null,
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub')
                && $request->method() === 'GET'
                && str_contains($path, '/forms/instances')) {
                self::assertSame('', $request->header('X-Form-Access-Enforce')[0] ?? '');
                self::assertSame('12', $request->header('X-Company-Id')[0] ?? '');
                self::assertSame('3', $request->header('X-System-Id')[0] ?? '');

                return Http::response([
                    'items' => [
                        [
                            'root_values' => [
                                'name' => '张三',
                                'score' => 90,
                                'secret' => 'should-not-leak',
                                'class_name' => '一班',
                            ],
                        ],
                    ],
                    'pagination' => [
                        'total' => 1,
                        'page' => 1,
                        'per_page' => 100,
                        'last_page' => 1,
                    ],
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query', [], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('published', true)
            ->assertJsonPath('definition_id', 501)
            ->assertJsonPath('datasets.form:14.rows.0.name', '张三')
            ->assertJsonPath('datasets.form:14.rows.0.score', 90)
            ->assertJsonPath('datasets.form:14.rows.0.class_name', '一班')
            ->assertJsonMissingPath('datasets.form:14.rows.0.secret')
            ->assertJsonPath('widgets.w1.datasetId', 'form:14');
    }

    public function test_runtime_query_table_paginates_and_summarizes_filtered_rows(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'viewer',
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'effective-access')) {
                return Http::response([
                    'can_read' => true,
                    'data_scope' => 'manage_all', 'created_by_user_ids' => null, // jdy2-xj
                    'is_super_admin' => false,
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'dashboard/published')) {
                return Http::response([
                    'id' => 501,
                    'schema' => [
                        'widgets' => [
                            [
                                'widgetId' => 't1',
                                'widgetType' => 'table',
                                'dataSource' => [
                                    'sourceType' => 'form',
                                    'sourceId' => 'form:14',
                                    'sourceName' => '成绩表',
                                ],
                                'dataBinding' => [
                                    'dimensions' => [
                                        ['fieldId' => 'name', 'fieldName' => '姓名'],
                                    ],
                                    'metrics' => [
                                        ['fieldId' => 'score', 'fieldName' => '分数'],
                                    ],
                                ],
                                'style' => [
                                    'sortField' => 'score',
                                ],
                            ],
                            [
                                'widgetId' => 'f1',
                                'widgetType' => 'filter',
                                'dataBinding' => [
                                    'filters' => [
                                        ['fieldId' => 'class_name', 'operator' => 'eq'],
                                    ],
                                ],
                                'style' => [
                                    'targetWidgetIds' => ['t1'],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub') && str_contains($path, '/designer/definitions')) {
                return Http::response(['schema' => ['fieldSchema' => []]], 200);
            }
            if (str_contains($url, 'forms.stub') && str_contains($path, '/display-fields')) {
                return Http::response([
                    'definition_id' => 9001,
                    'form_title' => '成绩表',
                    'items' => [
                        [
                            'field_id' => 'a',
                            'code' => 'name',
                            'label' => '姓名',
                            'type' => 'text',
                            'order' => 1,
                            'selectable' => true,
                        ],
                        [
                            'field_id' => 'b',
                            'code' => 'score',
                            'label' => '分数',
                            'type' => 'number',
                            'order' => 2,
                            'selectable' => true,
                        ],
                        [
                            'field_id' => 'c',
                            'code' => 'class_name',
                            'label' => '班级',
                            'type' => 'text',
                            'order' => 3,
                            'selectable' => true,
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub')
                && $request->method() === 'POST'
                && str_contains($path, '/internal/forms/dashboard-query/table')) {
                self::assertSame('', $request->header('X-Form-Access-Enforce')[0] ?? '');
                self::assertSame('12', $request->header('X-Company-Id')[0] ?? '');
                self::assertSame('3', $request->header('X-System-Id')[0] ?? '');

                return Http::response([
                    'items' => [
                        ['name' => '张三', 'score' => 90, 'class_name' => '一班'],
                    ],
                    'page' => 1,
                    'per_page' => 1,
                    'total' => 2,
                    'has_more' => true,
                    'summary' => ['score' => 160],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query/table', [
            'widget_id' => 't1',
            'page' => 1,
            'per_page' => 1,
            'sort_field' => 'score',
            'sort_order' => 'desc',
            'filters' => [
                ['fieldId' => 'class_name', 'operator' => 'eq', 'value' => ['一班']],
            ],
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('has_more', true)
            ->assertJsonPath('items.0.name', '张三')
            ->assertJsonPath('summary.score', 160);
    }

    public function test_runtime_query_table_embeds_subform_rows_without_expanding_main_rows(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'viewer',
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'effective-access')) {
                return Http::response([
                    'can_read' => true,
                    'data_scope' => 'manage_all', 'created_by_user_ids' => null, // jdy2-xj
                    'is_super_admin' => false,
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'dashboard/published')) {
                return Http::response([
                    'id' => 501,
                    'schema' => [
                        'widgets' => [
                            [
                                'widgetId' => 't1',
                                'widgetType' => 'table',
                                'dataSource' => [
                                    'sourceType' => 'form',
                                    'sourceId' => 'form:14',
                                    'sourceName' => '订单',
                                ],
                                'dataBinding' => [
                                    'dimensions' => [
                                        ['fieldId' => 'title', 'fieldName' => '标题'],
                                        ['fieldId' => 'order_lines.sku', 'fieldName' => 'SKU'],
                                        ['fieldId' => 'order_lines.qty', 'fieldName' => '数量'],
                                    ],
                                    'metrics' => [],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub') && str_contains($path, '/designer/definitions')) {
                return Http::response(['schema' => ['fieldSchema' => []]], 200);
            }
            if (str_contains($url, 'forms.stub') && str_contains($path, '/display-fields')) {
                return Http::response([
                    'definition_id' => 9001,
                    'form_title' => '订单',
                    'items' => [
                        [
                            'field_id' => 'root_title',
                            'code' => 'title',
                            'label' => '标题',
                            'type' => 'text',
                            'order' => 1,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'sf_lines',
                            'code' => 'order_lines',
                            'label' => '明细',
                            'type' => 'subform',
                            'order' => 2,
                            'selectable' => false,
                            'is_subform_container' => true,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'sf_sku',
                            'code' => 'sku',
                            'label' => 'SKU',
                            'type' => 'text',
                            'order' => 3,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => 'sf_lines',
                        ],
                        [
                            'field_id' => 'sf_qty',
                            'code' => 'qty',
                            'label' => '数量',
                            'type' => 'number',
                            'order' => 4,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => 'sf_lines',
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub')
                && $request->method() === 'POST'
                && str_contains($path, '/internal/forms/dashboard-query/table')) {
                self::assertSame('', $request->header('X-Form-Access-Enforce')[0] ?? '');
                $body = $request->data();
                self::assertSame(['title'], $body['field_ids'] ?? null);
                self::assertSame([
                    [
                        'container_code' => 'order_lines',
                        'container_field_id' => 'sf_lines',
                        'value_keys' => ['sku', 'qty'],
                    ],
                ], $body['subform_specs'] ?? null);

                return Http::response([
                    'items' => [
                        [
                            'title' => '订单A',
                            '__subforms' => [
                                'order_lines' => [
                                    ['sku' => 'A01', 'qty' => 2],
                                    ['sku' => 'B02', 'qty' => 1],
                                ],
                            ],
                        ],
                    ],
                    'page' => 1,
                    'per_page' => 100,
                    'total' => 1,
                    'has_more' => false,
                    'summary' => [],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query/table', [
            'widget_id' => 't1',
            'page' => 1,
            'per_page' => 100,
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.title', '订单A')
            ->assertJsonPath('items.0.__subforms.order_lines.0.sku', 'A01')
            ->assertJsonPath('items.0.__subforms.order_lines.1.sku', 'B02')
            ->assertJsonPath('columns.0.fieldId', 'title')
            ->assertJsonPath('columns.1.fieldId', 'order_lines')
            ->assertJsonPath('columns.1.fieldType', 'subform')
            ->assertJsonPath('columns.1.children.0.fieldId', 'sku')
            ->assertJsonPath('columns.1.children.1.fieldId', 'qty')
            ->assertJsonCount(1, 'items');
    }

    public function test_runtime_query_rejects_without_dashboard_view_permission(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'viewer',
                ], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, 'effective-access')) {
                return Http::response([
                    'can_read' => false,
                    'is_super_admin' => false,
                ], 200);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query', [], [
            'Authorization' => 'Bearer 1|fake-token',
        ])->assertStatus(403);
    }

    public function test_runtime_query_draft_table_uses_designable_and_draft_schema(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'designer',
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($path, '/system-apps/designable')) {
                return Http::response([['id' => 3, 'name' => 'demo']], 200);
            }

            if (str_contains($url, 'effective-access')) { // jdy2-xj: source form access
                return Http::response(['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_all', 'created_by_user_ids' => null], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($path, 'dashboard/definition')) {
                return Http::response([
                    'id' => 77,
                    'schema' => [
                        'widgets' => [
                            [
                                'widgetId' => 't1',
                                'widgetType' => 'table',
                                'dataSource' => [
                                    'sourceType' => 'form',
                                    'sourceId' => 'form:14',
                                    'sourceName' => '成绩表',
                                ],
                                'dataBinding' => [
                                    'dimensions' => [
                                        ['fieldId' => 'name', 'fieldName' => '姓名'],
                                        ['fieldId' => 'scores.chinese', 'fieldName' => '语文'],
                                        ['fieldId' => 'scores.math', 'fieldName' => '数学'],
                                    ],
                                    'metrics' => [],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub') && str_contains($path, '/designer/definitions')) {
                return Http::response(['schema' => ['fieldSchema' => []]], 200);
            }
            if (str_contains($url, 'forms.stub') && str_contains($path, '/display-fields')) {
                return Http::response([
                    'definition_id' => 9001,
                    'items' => [
                        [
                            'field_id' => 'f_name',
                            'code' => 'name',
                            'label' => '姓名',
                            'type' => 'text',
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'sf_scores',
                            'code' => 'scores',
                            'label' => '成绩',
                            'type' => 'subform',
                            'selectable' => false,
                            'is_subform_container' => true,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'sf_chinese',
                            'code' => 'chinese',
                            'label' => '语文',
                            'type' => 'number',
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => 'sf_scores',
                        ],
                        [
                            'field_id' => 'sf_math',
                            'code' => 'math',
                            'label' => '数学',
                            'type' => 'number',
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => 'sf_scores',
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub')
                && $request->method() === 'POST'
                && str_contains($path, '/internal/forms/dashboard-query/table')) {
                self::assertSame('', $request->header('X-Form-Access-Enforce')[0] ?? '');
                $body = $request->data();
                self::assertSame(['name'], $body['field_ids'] ?? null);
                self::assertSame('scores', $body['subform_specs'][0]['container_code'] ?? null);

                return Http::response([
                    'items' => [
                        [
                            'name' => '张三',
                            '__subforms' => [
                                'scores' => [
                                    ['chinese' => 90, 'math' => 88],
                                    ['chinese' => 80, 'math' => 92],
                                ],
                            ],
                        ],
                    ],
                    'page' => 1,
                    'per_page' => 100,
                    'total' => 1,
                    'has_more' => false,
                    'summary' => [],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query/draft-table', [
            'widget_id' => 't1',
            'page' => 1,
            'per_page' => 100,
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('items.0.name', '张三')
            ->assertJsonPath('items.0.__subforms.scores.1.math', 92)
            ->assertJsonPath('columns.1.fieldType', 'subform')
            ->assertJsonPath('columns.1.fieldId', 'scores');
    }

    public function test_runtime_query_draft_table_rejects_without_designable_scope(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'viewer',
                ], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, 'designable')) {
                return Http::response([['id' => 99, 'name' => 'other']], 200);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query/draft-table', [
            'widget_id' => 't1',
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])->assertStatus(403);
    }

    public function test_runtime_query_nests_subform_rows_for_chart_widgets(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'viewer',
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'effective-access')) {
                return Http::response([
                    'can_read' => true,
                    'data_scope' => 'manage_all', 'created_by_user_ids' => null, // jdy2-xj
                    'is_super_admin' => false,
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'dashboard/published')) {
                return Http::response([
                    'id' => 501,
                    'schema' => [
                        'widgets' => [
                            [
                                'widgetId' => 'line1',
                                'widgetType' => 'line',
                                'dataSource' => [
                                    'sourceType' => 'form',
                                    'sourceId' => 'form:14',
                                    'sourceName' => '成绩表',
                                ],
                                'dataBinding' => [
                                    'dimensions' => [
                                        ['fieldId' => 'class_name', 'fieldName' => '班级'],
                                    ],
                                    'metrics' => [
                                        [
                                            'fieldId' => 'scores.chinese',
                                            'fieldName' => '语文',
                                            'aggregation' => 'avg',
                                        ],
                                    ],
                                    'filters' => [],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub') && str_contains($path, '/designer/definitions')) {
                return Http::response(['schema' => ['fieldSchema' => []]], 200);
            }
            if (str_contains($url, 'forms.stub') && str_contains($path, '/display-fields')) {
                return Http::response([
                    'definition_id' => 9001,
                    'form_title' => '成绩表',
                    'items' => [
                        [
                            'field_id' => 'f_class',
                            'code' => 'class_name',
                            'label' => '班级',
                            'type' => 'text',
                            'order' => 1,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'sf_scores',
                            'code' => 'scores',
                            'label' => '成绩',
                            'type' => 'subform',
                            'order' => 2,
                            'selectable' => false,
                            'is_subform_container' => true,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'f_chinese',
                            'code' => 'chinese',
                            'label' => '语文',
                            'type' => 'number',
                            'order' => 3,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => 'sf_scores',
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub')
                && $request->method() === 'POST'
                && str_contains($path, 'dashboard-query/table')) {
                self::assertSame('', $request->header('X-Form-Access-Enforce')[0] ?? '');
                $body = $request->data();
                self::assertSame(['class_name'], $body['field_ids'] ?? null);
                self::assertSame('scores', $body['subform_specs'][0]['container_code'] ?? null);
                self::assertSame(['chinese'], $body['subform_specs'][0]['value_keys'] ?? null);

                return Http::response([
                    'items' => [
                        [
                            'class_name' => '1班',
                            '__subforms' => [
                                'scores' => [
                                    ['chinese' => 90],
                                    ['chinese' => 80],
                                ],
                            ],
                        ],
                    ],
                    'page' => 1,
                    'per_page' => 100,
                    'total' => 1,
                    'has_more' => false,
                    'summary' => [],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$path], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query', [], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('datasets.form:14.rows.0.class_name', '1班')
            ->assertJsonPath('datasets.form:14.rows.0.scores.0.chinese', 90)
            ->assertJsonPath('datasets.form:14.rows.0.scores.1.chinese', 80)
            ->assertJsonMissingPath('datasets.form:14.rows.0.__subforms')
            ->assertJsonPath('datasets.form:14.fields.1.fieldType', 'subform')
            ->assertJsonPath('datasets.form:14.fields.1.children.0.fieldId', 'scores.chinese');
    }

    public function test_draft_dataset_nests_subform_rows_for_design_charts(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'designer',
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'designable')) {
                return Http::response([['id' => 3, 'name' => 'demo']], 200);
            }

            if (str_contains($url, 'forms.stub') && str_contains($path, '/designer/definitions')) {
                return Http::response(['schema' => ['fieldSchema' => []]], 200);
            }
            if (str_contains($url, 'forms.stub') && str_contains($path, '/display-fields')) {
                return Http::response([
                    'definition_id' => 9001,
                    'form_title' => '成绩表',
                    'items' => [
                        [
                            'field_id' => 'sf_scores',
                            'code' => 'scores',
                            'label' => '成绩',
                            'type' => 'subform',
                            'order' => 1,
                            'selectable' => false,
                            'is_subform_container' => true,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'f_math',
                            'code' => 'math',
                            'label' => '数学',
                            'type' => 'number',
                            'order' => 2,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => 'sf_scores',
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub')
                && $request->method() === 'POST'
                && str_contains($path, 'dashboard-query/table')) {
                self::assertSame('', $request->header('X-Form-Access-Enforce')[0] ?? '');

                return Http::response([
                    'items' => [
                        [
                            '__subforms' => [
                                'scores' => [
                                    ['math' => 95],
                                ],
                            ],
                        ],
                    ],
                    'page' => 1,
                    'per_page' => 100,
                    'total' => 1,
                    'has_more' => false,
                    'summary' => [],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$path], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query/draft-dataset', [
            'dataset_id' => 'form:14',
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('datasetId', 'form:14')
            ->assertJsonPath('datasetName', '成绩表')
            ->assertJsonPath('rows.0.scores.0.math', 95)
            ->assertJsonMissingPath('rows.0.__subforms');
    }

    public function test_runtime_query_table_forwards_subform_filters_to_forms(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);

        $capturedFilters = null;
        $capturedSpecs = null;

        Http::fake(function (Request $request) use (&$capturedFilters, &$capturedSpecs) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'viewer',
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'effective-access')) {
                return Http::response(['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_all', 'created_by_user_ids' => null], 200); // jdy2-xj
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'dashboard/published')) {
                return Http::response([
                    'id' => 501,
                    'schema' => [
                        'widgets' => [
                            [
                                'widgetId' => 't1',
                                'widgetType' => 'table',
                                'dataSource' => [
                                    'sourceType' => 'form',
                                    'sourceId' => 'form:14',
                                    'sourceName' => '成绩表',
                                ],
                                'dataBinding' => [
                                    'dimensions' => [
                                        ['fieldId' => 'class_name', 'fieldName' => '班级'],
                                        ['fieldId' => 'scores.chinese', 'fieldName' => '成绩.语文'],
                                        ['fieldId' => 'scores.math', 'fieldName' => '成绩.数学'],
                                    ],
                                    'metrics' => [],
                                    'filters' => [],
                                ],
                            ],
                            [
                                'widgetId' => 'f1',
                                'widgetType' => 'filter',
                                'dataBinding' => [
                                    'dimensions' => [
                                        ['fieldId' => 'scores.chinese', 'fieldName' => '成绩.语文'],
                                    ],
                                    'filters' => [
                                        ['fieldId' => 'scores.chinese', 'operator' => 'gte', 'value' => []],
                                    ],
                                ],
                                'style' => [
                                    'filterKind' => 'range',
                                    'targetWidgetIds' => ['t1'],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub') && str_contains($path, '/designer/definitions')) {
                return Http::response(['schema' => ['fieldSchema' => []]], 200);
            }
            if (str_contains($url, 'forms.stub') && str_contains($path, '/display-fields')) {
                return Http::response([
                    'definition_id' => 9001,
                    'form_title' => '成绩表',
                    'items' => [
                        [
                            'field_id' => 'f_class',
                            'code' => 'class_name',
                            'label' => '班级',
                            'type' => 'text',
                            'order' => 1,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'sf_scores',
                            'code' => 'scores',
                            'label' => '成绩',
                            'type' => 'subform',
                            'order' => 2,
                            'selectable' => false,
                            'is_subform_container' => true,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'f_chinese',
                            'code' => 'chinese',
                            'label' => '语文',
                            'type' => 'number',
                            'order' => 3,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => 'sf_scores',
                        ],
                        [
                            'field_id' => 'f_math',
                            'code' => 'math',
                            'label' => '数学',
                            'type' => 'number',
                            'order' => 4,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => 'sf_scores',
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub')
                && $request->method() === 'POST'
                && str_contains($path, 'dashboard-query/table')) {
                $body = $request->data();
                $capturedFilters = $body['filters'] ?? null;
                $capturedSpecs = $body['subform_specs'] ?? null;

                return Http::response([
                    'items' => [
                        [
                            'class_name' => '1班',
                            '__subforms' => [
                                'scores' => [
                                    ['chinese' => 95, 'math' => 88],
                                ],
                            ],
                        ],
                    ],
                    'page' => 1,
                    'per_page' => 100,
                    'total' => 1,
                    'has_more' => false,
                    'summary' => [],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$path], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query/table', [
            'widget_id' => 't1',
            'page' => 1,
            'filters' => [
                ['fieldId' => 'scores.chinese', 'operator' => 'gte', 'value' => [60]],
                ['fieldId' => 'scores.math', 'operator' => 'gte', 'value' => [80]],
                ['fieldId' => 'class_name', 'operator' => 'eq', 'value' => ['1班']],
            ],
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.__subforms.scores.0.chinese', 95);

        self::assertIsArray($capturedFilters);
        self::assertContains(
            ['fieldId' => 'scores.chinese', 'operator' => 'gte', 'value' => [60]],
            $capturedFilters
        );
        self::assertContains(
            ['fieldId' => 'scores.math', 'operator' => 'gte', 'value' => [80]],
            $capturedFilters
        );
        self::assertContains(
            ['fieldId' => 'class_name', 'operator' => 'eq', 'value' => ['1班']],
            $capturedFilters
        );
        self::assertIsArray($capturedSpecs);
        self::assertSame('scores', $capturedSpecs[0]['container_code'] ?? null);
    }

    public function test_runtime_query_table_rejects_unknown_subform_filter_field(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'viewer',
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'effective-access')) {
                return Http::response(['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_all', 'created_by_user_ids' => null], 200); // jdy2-xj
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'dashboard/published')) {
                return Http::response([
                    'id' => 501,
                    'schema' => [
                        'widgets' => [
                            [
                                'widgetId' => 't1',
                                'widgetType' => 'table',
                                'dataSource' => [
                                    'sourceType' => 'form',
                                    'sourceId' => 'form:14',
                                ],
                                'dataBinding' => [
                                    'dimensions' => [
                                        ['fieldId' => 'class_name', 'fieldName' => '班级'],
                                    ],
                                    'metrics' => [],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$path], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query/table', [
            'widget_id' => 't1',
            'filters' => [
                ['fieldId' => 'scores.chinese', 'operator' => 'gte', 'value' => [60]],
            ],
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])->assertStatus(422);
    }

    public function test_runtime_query_includes_subform_filter_field_for_chart_dataset(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);

        $sawSubformSpec = false;

        Http::fake(function (Request $request) use (&$sawSubformSpec) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'viewer',
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'effective-access')) {
                return Http::response(['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_all', 'created_by_user_ids' => null], 200); // jdy2-xj
            }

            if (str_contains($url, 'company.stub') && str_contains($url, 'dashboard/published')) {
                return Http::response([
                    'id' => 501,
                    'schema' => [
                        'widgets' => [
                            [
                                'widgetId' => 'line1',
                                'widgetType' => 'line',
                                'dataSource' => [
                                    'sourceType' => 'form',
                                    'sourceId' => 'form:14',
                                    'sourceName' => '成绩表',
                                ],
                                'dataBinding' => [
                                    'dimensions' => [
                                        ['fieldId' => 'class_name', 'fieldName' => '班级'],
                                    ],
                                    'metrics' => [
                                        [
                                            'fieldId' => 'total_score',
                                            'fieldName' => '总成绩',
                                            'aggregation' => 'avg',
                                        ],
                                    ],
                                ],
                            ],
                            [
                                'widgetId' => 'f1',
                                'widgetType' => 'filter',
                                'dataBinding' => [
                                    'dimensions' => [
                                        ['fieldId' => 'scores.chinese', 'fieldName' => '成绩.语文'],
                                    ],
                                    'filters' => [
                                        ['fieldId' => 'scores.chinese', 'operator' => 'gte'],
                                    ],
                                ],
                                'style' => [
                                    'filterKind' => 'range',
                                    'targetWidgetIds' => ['line1'],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub') && str_contains($path, '/designer/definitions')) {
                return Http::response(['schema' => ['fieldSchema' => []]], 200);
            }
            if (str_contains($url, 'forms.stub') && str_contains($path, '/display-fields')) {
                return Http::response([
                    'definition_id' => 9001,
                    'form_title' => '成绩表',
                    'items' => [
                        [
                            'field_id' => 'f_class',
                            'code' => 'class_name',
                            'label' => '班级',
                            'type' => 'text',
                            'order' => 1,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'f_total',
                            'code' => 'total_score',
                            'label' => '总成绩',
                            'type' => 'number',
                            'order' => 2,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'sf_scores',
                            'code' => 'scores',
                            'label' => '成绩',
                            'type' => 'subform',
                            'order' => 3,
                            'selectable' => false,
                            'is_subform_container' => true,
                            'subform_field_id' => null,
                        ],
                        [
                            'field_id' => 'f_chinese',
                            'code' => 'chinese',
                            'label' => '语文',
                            'type' => 'number',
                            'order' => 4,
                            'selectable' => true,
                            'is_subform_container' => false,
                            'subform_field_id' => 'sf_scores',
                        ],
                    ],
                ], 200);
            }

            if (str_contains($url, 'forms.stub')
                && $request->method() === 'POST'
                && str_contains($path, 'dashboard-query/table')) {
                $body = $request->data();
                $sawSubformSpec = ($body['subform_specs'][0]['container_code'] ?? null) === 'scores'
                    && in_array('chinese', $body['subform_specs'][0]['value_keys'] ?? [], true);

                return Http::response([
                    'items' => [
                        [
                            'class_name' => '1班',
                            'total_score' => 200,
                            '__subforms' => [
                                'scores' => [
                                    ['chinese' => 95],
                                    ['chinese' => 50],
                                ],
                            ],
                        ],
                    ],
                    'page' => 1,
                    'per_page' => 100,
                    'total' => 1,
                    'has_more' => false,
                    'summary' => [],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$path], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query', [], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('datasets.form:14.rows.0.scores.0.chinese', 95)
            ->assertJsonPath('datasets.form:14.rows.0.scores.1.chinese', 50);

        self::assertTrue($sawSubformSpec);
    }

    public function test_runtime_query_loads_data_factory_dataset_rows_keyed_by_field_code(): void
    {
        $this->configureDataFactoryGateway();

        $sawRowsCall = false;
        Http::fake(function (Request $request) use (&$sawRowsCall) {
            $stub = $this->dataFactoryStub($request, [
                [
                    'widgetId' => 'w1',
                    'widgetType' => 'bar',
                    'dataSource' => [
                        'sourceType' => 'data_factory',
                        'sourceId' => 'data_factory:7',
                        'sourceName' => '销售汇总',
                    ],
                    'dataBinding' => [
                        'dimensions' => [['fieldId' => 'region', 'fieldName' => '大区']],
                        'metrics' => [['fieldId' => 'amount', 'fieldName' => '金额', 'aggregation' => 'sum']],
                        'filters' => [],
                    ],
                ],
            ]);
            if ($stub !== null) {
                return $stub;
            }

            if (str_contains($request->url(), '/internal/data-factory/dashboard-query/rows')) {
                $sawRowsCall = true;
                self::assertSame('12', $request->header('X-Company-Id')[0] ?? '');
                self::assertSame('3', $request->header('X-System-Id')[0] ?? '');
                self::assertSame(3, $request->data()['app_id'] ?? null);
                self::assertSame(7, $request->data()['flow_id'] ?? null);

                return Http::response([
                    'flow_id' => 7,
                    'dataset_name' => '销售汇总',
                    'last_update_time' => '2026-09-19 08:00:00',
                    'items' => [
                        ['region' => '华东', 'amount' => 120.5],
                        ['region' => '华北', 'amount' => 80],
                    ],
                    'page' => 1,
                    'per_page' => 500,
                    'total' => 2,
                    'has_more' => false,
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$request->url()], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query', [], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('datasets.data_factory:7.sourceType', 'data_factory')
            ->assertJsonPath('datasets.data_factory:7.last_update_time', '2026-09-19 08:00:00')
            ->assertJsonPath('datasets.data_factory:7.rows.0.region', '华东')
            ->assertJsonPath('datasets.data_factory:7.rows.0.amount', 120.5)
            ->assertJsonPath('widgets.w1.datasetId', 'data_factory:7');

        self::assertTrue($sawRowsCall);
    }

    public function test_runtime_query_table_pushes_latest_n_and_filters_to_data_factory(): void
    {
        $this->configureDataFactoryGateway();

        $rowsPayload = null;
        Http::fake(function (Request $request) use (&$rowsPayload) {
            $stub = $this->dataFactoryStub($request, [
                [
                    'widgetId' => 't1',
                    'widgetType' => 'table',
                    'dataSource' => [
                        'sourceType' => 'data_factory',
                        'sourceId' => 'data_factory:7',
                        'sourceName' => '销售汇总',
                    ],
                    'dataBinding' => [
                        'dimensions' => [['fieldId' => 'region', 'fieldName' => '大区']],
                        'metrics' => [['fieldId' => 'amount', 'fieldName' => '金额']],
                    ],
                    'style' => ['sortField' => 'amount'],
                ],
            ]);
            if ($stub !== null) {
                return $stub;
            }

            if (str_contains($request->url(), '/internal/data-factory/dashboard-query/rows')) {
                $rowsPayload = $request->data();

                return Http::response([
                    'flow_id' => 7,
                    'dataset_name' => '销售汇总',
                    'last_update_time' => '2026-09-19 08:00:00',
                    'items' => [
                        ['region' => '华东', 'amount' => 120.5],
                        ['region' => '华北', 'amount' => '80'],
                    ],
                    'page' => 1,
                    'per_page' => 25,
                    'total' => 2,
                    'has_more' => false,
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$request->url()], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query/table', [
            'widget_id' => 't1',
            'page' => 1,
            'per_page' => 25,
            'filters' => [
                ['fieldId' => 'region', 'operator' => 'eq', 'value' => '华东'],
            ],
        ], ['Authorization' => 'Bearer 1|fake-token'])
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('has_more', false)
            ->assertJsonPath('items.0.region', '华东')
            // 合计只统计窗口内的这 N 条，数字字符串同样计入
            ->assertJsonPath('summary.amount', 200.5)
            ->assertJsonPath('last_update_time', '2026-09-19 08:00:00');

        self::assertIsArray($rowsPayload);
        self::assertSame(25, $rowsPayload['latest_n'] ?? null);
        self::assertSame('amount', $rowsPayload['sort_field'] ?? null);
        self::assertSame(
            [['field_code' => 'region', 'operator' => 'eq', 'value' => '华东']],
            $rowsPayload['filters'] ?? null
        );
    }

    public function test_data_factory_flow_list_hides_physical_table_name(): void
    {
        $this->configureDataFactoryGateway();

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'designer'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/system-apps/designable')) {
                return Http::response(['items' => [['id' => 3]]], 200);
            }
            if (str_contains($url, '/internal/data-factory/dashboard-query/flows')) {
                return Http::response([
                    'items' => [[
                        'flow_id' => 7,
                        'flow_name' => '销售汇总流',
                        'dataset_name' => '销售汇总',
                        'table_name' => 'df_rt_3_7_sales_ab12',
                        'last_update_time' => '2026-09-19 08:00:00',
                        'status' => 'ready',
                        'field_count' => 4,
                    ]],
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $res = $this->getJson('/api/v1/system-apps/3/dashboard/data-factory/flows', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('items.0.datasetId', 'data_factory:7')
            ->assertJsonPath('items.0.datasetName', '销售汇总')
            ->assertJsonPath('items.0.lastUpdateTime', '2026-09-19 08:00:00');

        self::assertStringNotContainsString('df_rt_', $res->getContent());
    }

    public function test_data_factory_internal_paths_are_not_reachable_through_proxy(): void
    {
        $this->configureDataFactoryGateway();

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'users.stub') && str_contains($request->url(), '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'viewer'], 200);
            }

            return Http::response(['message' => 'should not be proxied'], 500);
        });

        $this->getJson('/api/v1/data-factory/internal/data-factory/dashboard-query/flows?app_id=3', [
            'Authorization' => 'Bearer 1|fake-token',
        ])->assertStatus(404);
    }

    public function test_aggregate_keeps_widget_filter_group_apart_from_page_filters(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.data_factory_url' => 'http://datafactory.stub',
        ]);

        $formsPayload = null;
        $factoryPayload = null;
        Http::fake(function (Request $request) use (&$formsPayload, &$factoryPayload) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'viewer'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, 'effective-access')) {
                return Http::response(['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_all', 'created_by_user_ids' => null], 200); // jdy2-xj
            }
            if (str_contains($url, 'company.stub') && str_contains($url, 'dashboard/published')) {
                $widgetId = str_contains($path, '/columns/88/') ? 'bar-form' : 'bar-factory';
                $sourceId = $widgetId === 'bar-form' ? 'form:14' : 'data_factory:7';
                $sourceType = $widgetId === 'bar-form' ? 'form' : 'data_factory';

                return Http::response([
                    'id' => 501,
                    'schema' => [
                        'widgets' => [[
                            'widgetId' => $widgetId,
                            'widgetType' => 'bar',
                            'dataSource' => [
                                'sourceType' => $sourceType,
                                'sourceId' => $sourceId,
                                'sourceName' => '成绩',
                            ],
                            'dataBinding' => [
                                'dimensions' => [['fieldId' => 'class_name', 'fieldName' => '班级']],
                                'metrics' => [['fieldId' => 'score', 'fieldName' => '分数', 'aggregation' => 'sum']],
                                'filterMatchMode' => 'any',
                                'filters' => [
                                    ['fieldId' => 'score', 'operator' => 'eq', 'value' => 0],
                                    ['fieldId' => 'note', 'operator' => 'eq', 'value' => ''],
                                    ['fieldId' => 'note', 'operator' => 'between', 'value' => ['', '10']],
                                    ['fieldId' => 'created_on', 'operator' => 'recent_days', 'value' => ['7']],
                                    ['fieldId' => 'class_name', 'operator' => 'is_empty'],
                                ],
                            ],
                        ]],
                    ],
                ], 200);
            }
            if (str_contains($url, 'forms.stub') && str_contains($path, '/designer/definitions')) {
                return Http::response(['schema' => ['fieldSchema' => []]], 200);
            }
            if (str_contains($url, 'forms.stub') && str_contains($path, '/display-fields')) {
                return Http::response([
                    'definition_id' => 9001,
                    'form_title' => '成绩表',
                    'items' => [
                        ['field_id' => 'f_class', 'code' => 'class_name', 'label' => '班级', 'type' => 'text', 'selectable' => true],
                        ['field_id' => 'f_score', 'code' => 'score', 'label' => '分数', 'type' => 'number', 'selectable' => true],
                        ['field_id' => 'f_note', 'code' => 'note', 'label' => '备注', 'type' => 'text', 'selectable' => true],
                        ['field_id' => 'f_created', 'code' => 'created_on', 'label' => '日期', 'type' => 'date', 'selectable' => true],
                    ],
                ], 200);
            }
            if (str_contains($url, 'forms.stub') && str_contains($path, 'dashboard-query/aggregate')) {
                $formsPayload = $request->data();

                return Http::response([
                    'categories' => ['1班'],
                    'periods' => [],
                    'series' => [[
                        'fieldId' => 'score',
                        'name' => '分数',
                        'aggregation' => 'sum',
                        'values' => [0],
                    ]],
                    'totals' => ['score' => 0],
                    'comparison' => ['mode' => 'none'],
                ], 200);
            }
            if (str_contains($url, 'datafactory.stub') && str_contains($path, '/flows/7/fields')) {
                return Http::response([
                    'flow_id' => 7,
                    'source_forms' => [],
                    'flow_name' => '成绩流',
                    'dataset_name' => '成绩',
                    'fields' => [
                        ['field_code' => 'class_name', 'field_name' => '班级', 'field_type' => 'string'],
                        ['field_code' => 'score', 'field_name' => '分数', 'field_type' => 'number'],
                        ['field_code' => 'note', 'field_name' => '备注', 'field_type' => 'string'],
                        ['field_code' => 'created_on', 'field_name' => '日期', 'field_type' => 'date'],
                    ],
                ], 200);
            }
            if (str_contains($url, 'datafactory.stub') && str_contains($path, 'dashboard-query/aggregate')) {
                $factoryPayload = $request->data();

                return Http::response([
                    'categories' => ['1班'],
                    'periods' => [],
                    'series' => [[
                        'field_code' => 'score',
                        'name' => '分数',
                        'aggregation' => 'sum',
                        'values' => [0],
                    ]],
                    'totals' => ['score' => 0],
                    'comparison' => ['mode' => 'none'],
                    'last_update_time' => '2026-10-16 08:00:00',
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$path], 500);
        });

        $today = new \DateTimeImmutable('today', new \DateTimeZone('Asia/Shanghai'));
        $recent = [
            $today->sub(new \DateInterval('P6D'))->format('Y-m-d'),
            $today->format('Y-m-d'),
        ];
        $pageFilters = [
            ['fieldId' => 'class_name', 'operator' => 'eq', 'value' => '1班'],
        ];

        $this->postJson('/api/v1/system-apps/3/columns/88/dashboard/runtime-query/aggregate', [
            'widget_id' => 'bar-form',
            'filters' => $pageFilters,
        ], ['Authorization' => 'Bearer 1|fake-token'])->assertOk();

        self::assertSame($pageFilters, $formsPayload['filters']);
        self::assertSame('any', $formsPayload['filter_group']['match_mode']);
        self::assertSame([
            ['fieldId' => 'score', 'operator' => 'eq', 'value' => [0]],
            ['fieldId' => 'note', 'operator' => 'between', 'value' => ['', '10']],
            ['fieldId' => 'created_on', 'operator' => 'between', 'value' => $recent],
            ['fieldId' => 'class_name', 'operator' => 'is_empty', 'value' => [null]],
        ], $formsPayload['filter_group']['filters']);

        $this->postJson('/api/v1/system-apps/3/columns/89/dashboard/runtime-query/aggregate', [
            'widget_id' => 'bar-factory',
            'filters' => $pageFilters,
        ], ['Authorization' => 'Bearer 1|fake-token'])->assertOk();

        self::assertSame([
            ['field_code' => 'class_name', 'operator' => 'eq', 'value' => '1班'],
        ], $factoryPayload['filters']);
        self::assertSame('any', $factoryPayload['filter_group']['match_mode']);
        self::assertSame([
            ['field_code' => 'score', 'operator' => 'eq', 'value' => [0]],
            ['field_code' => 'note', 'operator' => 'between', 'value' => ['', '10']],
            ['field_code' => 'created_on', 'operator' => 'between', 'value' => $recent],
            ['field_code' => 'class_name', 'operator' => 'is_empty', 'value' => [null]],
        ], $factoryPayload['filter_group']['filters']);
    }

    private function configureDataFactoryGateway(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.data_factory_url' => 'http://datafactory.stub',
        ]);
    }

    /**
     * 鉴权 / 已发布 Schema / 数据工厂字段 schema 的公共桩；未命中返回 null 由调用方处理。
     *
     * @param  list<array<string, mixed>>  $widgets
     */
    private function dataFactoryStub(Request $request, array $widgets): mixed
    {
        $url = $request->url();

        if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
            return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'viewer'], 200);
        }
        if (str_contains($url, 'company.stub') && str_contains($url, 'effective-access')) {
            return Http::response(['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_all', 'created_by_user_ids' => null], 200); // jdy2-xj
        }
        if (str_contains($url, 'company.stub') && str_contains($url, 'dashboard/published')) {
            return Http::response(['id' => 501, 'schema' => ['widgets' => $widgets]], 200);
        }
        if (str_contains($url, '/internal/data-factory/dashboard-query/flows/7/fields')) {
            return Http::response([
                'flow_id' => 7,
                'source_forms' => [], // jdy2-xj
                'flow_name' => '销售汇总流',
                'dataset_name' => '销售汇总',
                'last_update_time' => '2026-09-19 08:00:00',
                'fields' => [
                    ['field_code' => 'region', 'field_name' => '大区', 'field_type' => 'string'],
                    ['field_code' => 'amount', 'field_name' => '金额', 'field_type' => 'number'],
                ],
            ], 200);
        }

        return null;
    }
}

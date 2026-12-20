<?php

namespace Tests\Feature;

use Tests\TestCase;

class FormInstanceQueryTest extends TestCase
{
    private const URL = '/api/v1/forms/instances/query';

    public function test_requires_company_header(): void
    {
        $this->postJson(self::URL, ['definition_id' => 1])->assertStatus(422);
    }

    public function test_requires_definition_id(): void
    {
        $this->postJson(self::URL, ['field_ids' => ['name']], ['X-Company-Id' => '1'])
            ->assertStatus(422);
    }

    public function test_rejects_unknown_sort_order(): void
    {
        $this->postJson(self::URL, [
            'definition_id' => 1,
            'sort_order' => 'sideways',
        ], ['X-Company-Id' => '1'])->assertStatus(422);
    }

    public function test_rejects_unknown_filter_match_mode(): void
    {
        $this->postJson(self::URL, [
            'definition_id' => 1,
            'filter_match_mode' => 'maybe',
        ], ['X-Company-Id' => '1'])->assertStatus(422);
    }

    public function test_rejects_over_long_keyword(): void
    {
        $this->postJson(self::URL, [
            'definition_id' => 1,
            'keyword' => str_repeat('x', 129),
        ], ['X-Company-Id' => '1'])->assertStatus(422);
    }

    public function test_accepts_full_payload_shape(): void
    {
        // tenant 关闭时返回 503；这里只校验完整请求体能通过校验层
        config(['tenant.enabled' => false]);

        $response = $this->postJson(self::URL, [
            'definition_id' => 1,
            'field_ids' => ['code', 'name'],
            'page' => 2,
            'per_page' => 20,
            'status' => 'submitted',
            'sort_field' => 'code',
            'sort_order' => 'desc',
            'with_subform_counts' => true,
            'with_status_counts' => true,
            'filter_match_mode' => 'any',
            'filters' => [
                ['fieldId' => 'code', 'operator' => 'contains', 'value' => ['A']],
                ['fieldId' => 'qty', 'operator' => 'range', 'value' => ['1', '10']],
                ['fieldId' => 'tags', 'operator' => 'contains_all', 'value' => ['x', 'y']],
                ['fieldId' => 'lines.price', 'operator' => 'gte', 'value' => ['100']],
            ],
            'keyword' => '小王',
            'keyword_field_ids' => ['code', 'name'],
            'field_types' => ['qty' => 'number', 'lines.price' => 'number'],
            'subform_specs' => [
                [
                    'container_code' => 'lines',
                    'container_field_id' => 'sf_lines',
                    'value_keys' => ['price', 'qty'],
                ],
            ],
        ], [
            'X-Company-Id' => '1',
            'X-System-Id' => '3',
        ]);

        $this->assertNotEquals(422, $response->status());
    }

    /**
     * 数据可见范围必须与 FormInstanceService::listInstances 一致：
     * can_read=0 时不允许返回任何数据，且不能因为「没有筛选条件」就退化成全量。
     */
    public function test_denies_read_when_access_header_says_no(): void
    {
        config(['tenant.enabled' => true, 'tenant.mongodb_enabled' => false]);

        $response = $this->postJson(self::URL, [
            'definition_id' => 1,
            'field_ids' => ['code'],
        ], [
            'X-Company-Id' => '1',
            'X-System-Id' => '3',
            'X-Form-Access-Enforce' => '1',
            'X-Form-Can-Read' => '0',
            'X-Form-Created-By-In' => '*',
        ]);

        // can_read=0 在触达 Mongo 之前就短路成空结果，因此不会因 mongo 未启用而 503
        $response->assertStatus(200);
        $response->assertJsonPath('items', []);
        $response->assertJsonPath('pagination.total', 0);
    }

    /**
     * 声明了 with_status_counts 的调用方，即便被权限短路成空结果也要拿到这个键：
     * 视图页签靠它显示各状态条数，缺键会让页签沿用上一次的数字。
     */
    public function test_status_counts_key_is_present_even_on_empty_result(): void
    {
        config(['tenant.enabled' => true, 'tenant.mongodb_enabled' => false]);

        $response = $this->postJson(self::URL, [
            'definition_id' => 1,
            'with_status_counts' => true,
        ], [
            'X-Company-Id' => '1',
            'X-System-Id' => '3',
            'X-Form-Access-Enforce' => '1',
            'X-Form-Can-Read' => '0',
            'X-Form-Created-By-In' => '*',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('status_counts', []);
    }

    /**
     * X-Form-Created-By-In 为空串表示「可读创建人集合为空」，必须强制空结果，
     * 对应 listInstances 里的 whereRaw('1 = 0')。
     */
    public function test_forces_empty_result_when_created_by_allowlist_is_empty(): void
    {
        config(['tenant.enabled' => true, 'tenant.mongodb_enabled' => false]);

        $response = $this->postJson(self::URL, [
            'definition_id' => 1,
            'field_ids' => ['code'],
        ], [
            'X-Company-Id' => '1',
            'X-System-Id' => '3',
            'X-Form-Access-Enforce' => '1',
            'X-Form-Can-Read' => '1',
            'X-Form-Created-By-In' => '',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('items', []);
        $response->assertJsonPath('pagination.total', 0);
    }
}

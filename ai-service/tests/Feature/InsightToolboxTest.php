<?php

namespace Tests\Feature;

use App\Insight\Semantic\SemanticCardBuilder;
use App\Insight\Tools\InsightToolbox;
use App\Insight\Tools\TimeResolver;
use App\Insight\Tools\ToolContext;
use App\Insight\Tools\ToolException;
use App\Models\AiFormSemantic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 工具层：全量用户走内部聚合、受限用户走 instances/query + 本地聚合；
 * 字段 / 选项 / 时间都按语义卡校验与对齐；步骤与硬限可观测。
 */
class InsightToolboxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['atomic.forms_url' => 'http://forms.test', 'atomic.company_url' => 'http://company.test']);
    }

    private function field(string $id, string $code, string $label, string $type, array $settings = []): array
    {
        return ['id' => $id, 'parentId' => null, 'code' => $code, 'label' => $label, 'type' => $type, 'required' => false, 'specialSettings' => $settings];
    }

    private function seedCards(): void
    {
        $builder = new SemanticCardBuilder;
        $daily = $builder->build(['key' => 'frm_daily', 'name' => '生产日报', 'node_type' => 'form', 'description' => '每天的产出'], [
            $this->field('f1', 'report_date', '报工日期', 'date_time'),
            $this->field('f2', 'line', '产线', 'select', ['options' => [['label' => '一线'], ['label' => '二线']]]),
            $this->field('f3', 'qty', '合格数量', 'number'),
            $this->field('f4', 'operator', '操作工', 'member_picker'),
        ]);
        AiFormSemantic::query()->create([
            'company_id' => 7, 'system_app_id' => 18, 'column_id' => 102, 'definition_id' => 502, 'column_key' => 'frm_daily',
            'name' => '生产日报', 'node_type' => 'form', 'card' => $daily, 'source' => 'generated', 'fingerprint' => 'x', 'stale' => false,
        ]);

        $wo = $builder->build(['key' => 'frm_wo', 'name' => '工单', 'node_type' => 'form'], [
            $this->field('f1', 'wo_no', '工单号', 'serial_number'),
            $this->field('f2', 'plan_qty', '计划数量', 'number'),
        ]);
        AiFormSemantic::query()->create([
            'company_id' => 7, 'system_app_id' => 18, 'column_id' => 101, 'definition_id' => 501, 'column_key' => 'frm_wo',
            'name' => '工单', 'node_type' => 'form', 'card' => $wo, 'source' => 'generated', 'fingerprint' => 'y', 'stale' => false,
        ]);
    }

    private function context(): ToolContext
    {
        $cards = AiFormSemantic::query()->where('system_app_id', 18)->orderBy('id')->get();

        return ToolContext::make(7, 42, 18, '生产管理', $cards);
    }

    public function test_list_and_describe_use_cards_and_scope(): void
    {
        $this->seedCards();
        Http::fake(['company.test/*' => Http::response(['data_scope' => 'manage_all', 'created_by_user_ids' => null, 'can_read' => true])]);

        $ctx = $this->context();
        $tools = new InsightToolbox;

        $list = $tools->execute('list_forms', [], $ctx);
        $this->assertSame(['frm_daily', 'frm_wo'], array_column($list['forms'], 'form_key'));
        $this->assertSame('report_date=报工日期', $list['forms'][0]['business_date']);
        $this->assertSame(['qty=合格数量'], $list['forms'][0]['metrics']);
        // 清单不再逐表拉权限（60 张表 = 60 次 company-service 调用）；范围跟着 describe_form / aggregate 走
        $this->assertArrayNotHasKey('your_scope', $list['forms'][0]);

        $desc = $tools->execute('describe_form', ['form_key' => '生产日报'], $ctx);
        $this->assertSame('frm_daily', $desc['form_key']);
        $this->assertSame(['一线', '二线'], array_column($desc['fields'], null, 'code')['line']['options']);

        $this->assertSame(2, $ctx->callsUsed());
        $this->assertSame('正在查看「生产日报」的字段', $ctx->steps()[1]['title']);
        $this->assertSame('done', $ctx->steps()[1]['status']);
    }

    public function test_full_scope_aggregate_uses_internal_endpoint_when_no_drafts(): void
    {
        $this->seedCards();
        Http::fake([
            'company.test/*' => Http::response(['data_scope' => 'manage_all', 'created_by_user_ids' => null, 'can_read' => true]),
            'forms.test/api/v1/forms/instances/query' => Http::response(['items' => [], 'pagination' => ['page' => 1, 'per_page' => 1, 'total' => 0, 'last_page' => 1]]),
            'forms.test/api/v1/internal/forms/dashboard-query/aggregate' => Http::response([
                'categories' => ['一线', '二线'], 'periods' => [],
                'series' => [['fieldId' => 'qty', 'name' => '产量', 'aggregation' => 'sum', 'values' => [120, 80]]],
                'totals' => ['qty' => 200], 'comparison' => ['mode' => 'none'],
            ]),
        ]);

        $out = (new InsightToolbox)->execute('aggregate', [
            'form_key' => 'frm_daily',
            'metrics' => [['field' => 'qty', 'aggregation' => 'sum', 'name' => '产量']],
            'dimensions' => [['field' => 'line']],
            'filters' => [['field' => 'line', 'operator' => 'in', 'value' => ['一 线', '2线']]],
            'time' => ['start' => '2026-10-01', 'end' => '2026-10-15'],
        ], $this->context());

        $this->assertSame([['group' => '一线', '产量' => 120], ['group' => '二线', '产量' => 80]], $out['rows']);
        $this->assertSame(['产量' => 200], $out['totals']);
        $this->assertSame('报工日期 2026-10-01 ~ 2026-10-15', $out['time']);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'dashboard-query/aggregate')) {
                return false;
            }
            $body = $request->data();

            return $body['definition_id'] === 502
                && $request->hasHeader('X-System-Id', '18')
                && $body['field_types'] === ['report_date' => 'date_time', 'qty' => 'number']
                && $body['filters'][0] === ['fieldId' => 'line', 'operator' => 'in', 'value' => ['一线', '2线']]
                && $body['filters'][1] === ['fieldId' => 'report_date', 'operator' => 'between', 'value' => ['2026-10-01', '2026-10-15']]
                && $body['dimensions'] === [['fieldId' => 'line']]
                && $body['metrics'][0]['aggregation'] === 'sum'
                && $body['limit'] === 50;
        });
        // 草稿计数那一次：status=draft, per_page=1
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'instances/query') && $r->data()['status'] === 'draft' && $r->data()['per_page'] === 1);
    }

    public function test_limited_scope_aggregate_pulls_visible_rows_and_aggregates_locally(): void
    {
        $this->seedCards();
        Http::fake([
            'company.test/*' => Http::response(['data_scope' => 'self', 'created_by_user_ids' => [42], 'can_read' => true]),
            'forms.test/api/v1/forms/instances/query' => Http::response([
                'items' => [
                    ['status' => 'submitted', 'created_by' => 42, 'root_values' => ['report_date' => '2026-10-01', 'line' => '一线', 'qty' => 30]],
                    ['status' => 'submitted', 'created_by' => 42, 'root_values' => ['report_date' => '2026-10-02', 'line' => '一线', 'qty' => 20]],
                    ['status' => 'draft', 'created_by' => 42, 'root_values' => ['report_date' => '2026-10-02', 'line' => '二线', 'qty' => 99]],
                ],
                'pagination' => ['page' => 1, 'per_page' => 200, 'total' => 3, 'last_page' => 1],
            ]),
        ]);

        $out = (new InsightToolbox)->execute('aggregate', [
            'form_key' => 'frm_daily',
            'metrics' => [['field' => 'qty', 'aggregation' => 'sum']],
            'dimensions' => [['field' => 'report_date', 'granularity' => 'year_month_day']],
        ], $this->context());

        $this->assertSame('仅本人数据', $out['scope']);
        $this->assertSame([['group' => '2026-10-01', '合格数量合计' => 30], ['group' => '2026-10-02', '合格数量合计' => 20]], $out['rows']);
        $this->assertSame(['合格数量合计' => 50], $out['totals']);

        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'dashboard-query'));
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'instances/query')
            && $r->hasHeader('X-Form-Access-Enforce', '1')
            && $r->hasHeader('X-Form-Created-By-In', '42')
            && $r->data()['status'] === 'submitted');
    }

    public function test_compare_periods_runs_two_aggregates_and_computes_change(): void
    {
        $this->seedCards();
        Http::fake([
            'company.test/*' => Http::response(['data_scope' => 'manage_all', 'created_by_user_ids' => null, 'can_read' => true]),
            'forms.test/api/v1/forms/instances/query' => Http::response(['items' => [], 'pagination' => ['total' => 0]]),
            'forms.test/api/v1/internal/forms/dashboard-query/aggregate' => Http::sequence()
                ->push(['categories' => [], 'periods' => [], 'series' => [['fieldId' => 'qty', 'name' => 'x', 'aggregation' => 'sum', 'values' => []]], 'totals' => ['qty' => 150], 'comparison' => []])
                ->push(['categories' => [], 'periods' => [], 'series' => [['fieldId' => 'qty', 'name' => 'x', 'aggregation' => 'sum', 'values' => []]], 'totals' => ['qty' => 120], 'comparison' => []]),
        ]);

        $out = (new InsightToolbox)->execute('compare_periods', [
            'form_key' => 'frm_daily',
            'metric' => ['field' => 'qty', 'aggregation' => 'sum'],
            'time' => ['start' => '2026-10-01', 'end' => '2026-10-31'],
            'mode' => 'previous',
        ], $this->context());

        $this->assertSame('2026-09-01 ~ 2026-09-30', $out['previous_period']);
        $this->assertSame(['current' => 150, 'previous' => 120, 'diff' => 30, 'change_pct' => 25.0], $out['total']);
    }

    public function test_validation_errors_are_explained_to_the_model(): void
    {
        $this->seedCards();
        Http::fake(['company.test/*' => Http::response(['data_scope' => 'manage_all', 'created_by_user_ids' => null, 'can_read' => true])]);
        $tools = new InsightToolbox;
        $ctx = $this->context();

        try {
            $tools->execute('aggregate', ['form_key' => 'frm_nope', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum']]], $ctx);
            $this->fail('expected exception');
        } catch (ToolException $e) {
            $this->assertSame('unknown_form', $e->toolCode);
            $this->assertStringContainsString('frm_daily=生产日报', $e->getMessage());
        }

        try {
            $tools->execute('aggregate', ['form_key' => 'frm_daily', 'metrics' => [['field' => 'line', 'aggregation' => 'sum']]], $ctx);
            $this->fail('expected exception');
        } catch (ToolException $e) {
            $this->assertSame('invalid_metric', $e->toolCode);
            $this->assertStringContainsString('qty', $e->getMessage());
        }

        try {
            $tools->execute('aggregate', ['form_key' => 'frm_wo', 'metrics' => [['field' => 'plan_qty', 'aggregation' => 'sum']], 'time' => ['start' => '2026-10-01', 'end' => '2026-10-02']], $ctx);
            $this->fail('expected exception');
        } catch (ToolException $e) {
            $this->assertSame('no_date_field', $e->toolCode);
        }

        $this->assertSame('failed', $ctx->steps()[0]['status']);
        $this->assertSame(3, $ctx->callsUsed());

        // 硬限
        for ($i = $ctx->callsUsed(); $i < ToolContext::MAX_TOOL_CALLS; $i++) {
            $tools->execute('resolve_time', ['phrase' => '今天'], $ctx);
        }
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('上限');
        $tools->execute('resolve_time', ['phrase' => '今天'], $ctx);
    }

    public function test_time_resolver_handles_common_phrases(): void
    {
        $now = new \DateTimeImmutable('2026-10-16 10:00:00', new \DateTimeZone('Asia/Shanghai')); // 周五
        $t = new TimeResolver;

        $this->assertSame(['2026-10-16', '2026-10-16'], [$t->resolve('今天', $now)['start'], $t->resolve('今天', $now)['end']]);
        $this->assertSame(['2026-10-15', '2026-10-15'], [$t->resolve('昨天', $now)['start'], $t->resolve('昨天', $now)['end']]);
        $this->assertSame(['2026-10-12', '2026-10-18'], [$t->resolve('本周', $now)['start'], $t->resolve('本周', $now)['end']]);
        $this->assertSame(['2026-10-05', '2026-10-11'], [$t->resolve('上周', $now)['start'], $t->resolve('上周', $now)['end']]);
        $this->assertSame(['2026-10-01', '2026-10-31'], [$t->resolve('本月', $now)['start'], $t->resolve('本月', $now)['end']]);
        $this->assertSame(['2026-09-01', '2026-09-30'], [$t->resolve('上个月', $now)['start'], $t->resolve('上个月', $now)['end']]);
        $this->assertSame(['2026-10-10', '2026-10-16'], [$t->resolve('最近7天', $now)['start'], $t->resolve('最近7天', $now)['end']]);
        $this->assertSame(['2026-07-01', '2026-09-30'], [$t->resolve('第三季度', $now)['start'], $t->resolve('第三季度', $now)['end']]);
        $this->assertSame(['2026-10-01', '2026-12-31'], [$t->resolve('本季度', $now)['start'], $t->resolve('本季度', $now)['end']]);
        $this->assertSame(['2026-09-01', '2026-09-30'], [$t->resolve('9月', $now)['start'], $t->resolve('9月', $now)['end']]);
        $this->assertSame(['2025-11-01', '2025-11-30'], [$t->resolve('11月', $now)['start'], $t->resolve('11月', $now)['end']]);
        $this->assertSame(['2026-10-01', '2026-10-15'], [$t->resolve('2026-10-01 到 2026-10-15', $now)['start'], $t->resolve('2026-10-01 到 2026-10-15', $now)['end']]);
        $this->assertSame(['2025-01-01', '2025-12-31'], [$t->resolve('去年', $now)['start'], $t->resolve('去年', $now)['end']]);

        $month = $t->resolve('本月', $now);
        $this->assertSame(['start' => '2026-09-01', 'end' => '2026-09-30'], array_intersect_key($month['previous'], ['start' => 1, 'end' => 1]));
        $this->assertSame('2025-10-01', $month['same_period_last_year']['start']);
    }
}

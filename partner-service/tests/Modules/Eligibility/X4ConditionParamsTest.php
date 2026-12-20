<?php

namespace Tests\Modules\Eligibility;

use App\Modules\Eligibility\Services\MetricService;
use App\Modules\Eligibility\Services\RuleEvaluator;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Flow\FakeMetrics;
use Tests\Modules\Flow\FlowTestCase;

/**
 * X4（R3 P1-7）：平台条件编辑器曾按 value_type / p.key 读指标目录，而目录给的是 type / {name, label}，
 * 参数被存成 params["undefined"]。前端已改为按目录形状读；后端对已存的坏数据做兼容（求值时、保存时都修）。
 */
class X4ConditionParamsTest extends FlowTestCase
{
    public function test_metric_catalog_contract_the_editor_relies_on(): void
    {
        $items = collect($this->adm('GET', 'metrics')->assertOk()->json('data'))->keyBy('key');
        // 前端 normalizeMetric：value_type ← type，参数 key ← name，显示名 ← label
        $this->assertSame('int', $items['records_added_nd']['type']);
        $this->assertSame('days', $items['records_added_nd']['params'][0]['name']);
        $this->assertSame('近 N 天', $items['records_added_nd']['params'][0]['label']);
        $this->assertSame('bool', $items['cert_passed']['type']);
        $this->assertSame('list', $items['cert_types']['type']);
        $this->assertArrayNotHasKey('compute', $items['cert_passed']);
    }

    public function test_repair_params(): void
    {
        // 单参数指标：值还给唯一的参数
        $this->assertSame(['days' => 7], RuleEvaluator::repairParams('records_added_nd', ['undefined' => 7]));
        // 已有正确键时不覆盖
        $this->assertSame(['days' => 30], RuleEvaluator::repairParams('records_added_nd', ['undefined' => 7, 'days' => 30]));
        // 多参数指标：无法判断归属，丢掉（回落默认值）
        $this->assertSame([], RuleEvaluator::repairParams('login_days_streak', ['undefined' => 'max']));
        // 正常数据原样
        $this->assertSame(['days' => 90], RuleEvaluator::repairParams('records_added_nd', ['days' => 90]));

        $tree = ['logic' => 'AND', 'items' => [
            ['metric' => 'records_added_nd', 'params' => ['undefined' => 7], 'cmp' => 'gte', 'value' => 1],
            ['logic' => 'OR', 'items' => [['metric' => 'login_days_streak', 'params' => ['undefined' => 'x'], 'cmp' => 'gte', 'value' => 3]]],
        ]];
        $fixed = RuleEvaluator::repairTree($tree);
        $this->assertSame(['days' => 7], $fixed['items'][0]['params']);
        $this->assertArrayNotHasKey('params', $fixed['items'][1]['items'][0]);
        $this->assertSame([['metric' => 'records_added_nd', 'params' => ['days' => 7]], ['metric' => 'login_days_streak', 'params' => []]], RuleEvaluator::metricLeaves($tree));
    }

    public function test_evaluate_passes_repaired_params(): void
    {
        $spy = new class extends FakeMetrics
        {
            public array $params = [];

            public function value(int $companyId, string $key, array $params = [], bool $force = false): array
            {
                $this->params[] = [$key, $params];

                return parent::value($companyId, $key, $params, $force);
            }
        };
        $spy->set(7, ['records_added_nd' => 5]);
        $this->app->instance(MetricService::class, $spy);
        $r = app(RuleEvaluator::class)->evaluate(['logic' => 'AND', 'items' => [['metric' => 'records_added_nd', 'params' => ['undefined' => 14], 'cmp' => 'gte', 'value' => 3]]], 7);
        $this->assertTrue($r['passed']);
        $this->assertSame([['records_added_nd', ['days' => 14]]], $spy->params);
    }

    public function test_saving_threshold_stores_repaired_tree(): void
    {
        $tree = ['logic' => 'AND', 'items' => [['metric' => 'records_added_nd', 'params' => ['undefined' => 7], 'cmp' => 'gte', 'value' => 10]]];
        $this->adm('POST', 'thresholds', ['code' => 'TH_X4', 'name' => '旧数据', 'rule_tree' => $tree])->assertOk();
        $stored = json_decode((string) DB::table('pe_threshold_sets')->where('code', 'TH_X4')->value('rule_tree'), true);
        $this->assertSame(['days' => 7], $stored['items'][0]['params']);
    }

    public function test_threshold_admin_requires_platform(): void
    {
        $this->json('GET', '/api/v1/partner/admin/flow/metrics', [], $this->gw(self::CO))->assertStatus(403);
    }
}

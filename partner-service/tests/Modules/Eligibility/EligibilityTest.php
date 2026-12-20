<?php

namespace Tests\Modules\Eligibility;

use App\Modules\Eligibility\Metrics\MetricCatalog;
use App\Modules\Eligibility\Services\RuleEvaluator;
use Tests\Modules\Flow\FlowTestCase;

/** 门槛：指标目录、AND/OR 两层树、暂不可用、刷新限频、平台配置 */
class EligibilityTest extends FlowTestCase
{
    public function test_catalog_has_at_least_45_metrics_with_guides(): void
    {
        $all = MetricCatalog::describe();
        $this->assertGreaterThanOrEqual(45, count($all));
        foreach ($all as $m) {
            $this->assertArrayHasKey('key', $m);
            $this->assertContains($m['mode'], ['R', 'D']);
        }
    }

    public function test_and_or_tree(): void
    {
        $ev = app(RuleEvaluator::class);
        $this->metrics->set(5, ['cert_passed' => false, 'cube_systems' => 5, 'login_days_streak' => 1]);
        $tree = ['logic' => 'AND', 'items' => [
            ['logic' => 'OR', 'items' => [['metric' => 'cert_passed', 'cmp' => 'true'], ['metric' => 'cube_systems', 'cmp' => 'gte', 'value' => 3]]],
            ['metric' => 'login_days_streak', 'cmp' => 'gte', 'value' => 1],
        ]];
        $r = $ev->evaluate($tree, 5);
        $this->assertTrue($r['passed']);
        $this->metrics->set(5, ['cube_systems' => 1]);
        $r = $ev->evaluate($tree, 5);
        $this->assertFalse($r['passed']);
        $failed = array_column(RuleEvaluator::failedLeaves($r), 'key');
        $this->assertContains('cube_systems', $failed);
        $this->assertNotContains('login_days_streak', $failed);
        $this->assertNotEmpty(RuleEvaluator::validateTree(['logic' => 'AND', 'items' => [['logic' => 'OR', 'items' => [['logic' => 'AND', 'items' => []]]]]]), '最多两层');
        $this->assertNotEmpty(RuleEvaluator::validateTree(['logic' => 'AND', 'items' => [['metric' => 'nope', 'cmp' => 'eq', 'value' => 1]]]));
    }

    public function test_unavailable_metric_never_passes(): void
    {
        $this->metrics->set(6, ['role_score' => '__na__']);
        $r = app(RuleEvaluator::class)->evaluate(['logic' => 'AND', 'items' => [['metric' => 'role_score', 'params' => ['role_type_code' => 'SW_SP'], 'cmp' => 'gte', 'value' => 80]]], 6);
        $this->assertFalse($r['passed']);
        $this->assertFalse($r['items'][0]['available']);
    }

    public function test_refresh_is_rate_limited(): void
    {
        $this->co('POST', 'flow/eligibility/refresh')->assertOk();
        $this->co('POST', 'flow/eligibility/refresh')->assertStatus(409)->assertJsonPath('data.state', 'RATE_LIMITED');
    }

    public function test_admin_threshold_crud_preview_and_binding(): void
    {
        $tree = ['logic' => 'AND', 'items' => [['metric' => 'cube_systems', 'cmp' => 'gte', 'value' => 1]]];
        $this->adm('POST', 'thresholds', ['code' => 'TH_T', 'name' => '测试', 'rule_tree' => $tree])->assertOk();
        $this->adm('POST', 'thresholds', ['code' => 'TH_BAD', 'name' => '坏', 'rule_tree' => ['logic' => 'AND', 'items' => [['metric' => 'x', 'cmp' => 'eq']]]])->assertStatus(422);
        $this->adm('POST', 'thresholds/preview', ['set_code' => 'TH_T', 'company_id' => self::CO])->assertOk()->assertJsonPath('data.passed', true);
        $this->adm('PUT', 'threshold-bindings', ['role_type_code' => 'CHANNEL', 'purpose' => 'onboard', 'set_code' => 'TH_T'])->assertOk();
        $this->adm('GET', 'metrics')->assertOk();
        $this->adm('GET', 'condition-sets')->assertOk()->assertJsonFragment(['code' => 'TH_T']);
    }
}

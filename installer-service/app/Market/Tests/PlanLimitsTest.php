<?php

namespace App\Market\Tests;

use App\Market\Support\PlanLimits;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 安装前按企业套餐检查，以及数据流定时按套餐的最短间隔收紧 */
final class PlanLimitsTest extends TestCase
{
    private function plan(array $over = []): PlanLimits
    {
        config(['installer_market.billing' => ['url' => 'http://billing.test', 'token' => 't'], 'installer_market.limits.df_min_schedule_minutes' => 10]);
        Http::fake(['*' => Http::response(['code' => 'OK', 'data' => $over + ['edition_name' => '免费版', 'enforce' => true, 'exempt' => false,
            'features' => ['f_docgen' => 0, 'f_ai_tools' => 1],
            'meters' => ['max_cube_systems' => ['limit' => 1, 'used' => 1, 'enforce' => true], 'max_forms_per_system' => ['limit' => 10, 'used' => 0, 'enforce' => true],
                'df_min_schedule_minutes' => ['limit' => 30, 'enforce' => true]]]])]);

        return new PlanLimits();
    }

    public function test_blocks_what_the_plan_cannot_hold(): void
    {
        $req = ['quotas' => ['max_forms_per_system' => 15], 'plan_features' => ['f_docgen', 'f_ai_tools']];
        $items = array_column($this->plan()->check(22, $req, true), null, 'key');
        $this->assertSame('error', $items['quota:max_cube_systems']['level']);
        $this->assertSame('error', $items['quota:max_forms_per_system']['level']);
        $this->assertStringContainsString('15 张', $items['quota:max_forms_per_system']['msg']);
        $this->assertSame('warn', $items['feature']['level'], '缺功能只提醒，不拦');
        $this->assertStringNotContainsString('AI 小工具', $items['feature']['msg']);
        $this->assertArrayNotHasKey('quota:max_cube_systems', array_column($this->plan()->check(22, $req, false), null, 'key'), '装进已有系统不占系统数');
    }

    public function test_schedule_follows_plan(): void
    {
        $this->assertSame(30, $this->plan()->scheduleMinutes(22));
    }

    public function test_no_limits_when_not_enforced(): void
    {
        $p = $this->plan(['enforce' => false]);
        $this->assertSame([], $p->check(22, ['quotas' => ['max_forms_per_system' => 99]], true));
        $this->assertSame(10, $p->scheduleMinutes(22));
    }

    public function test_billing_down_means_no_check(): void
    {
        config(['installer_market.billing' => ['url' => 'http://billing.test', 'token' => 't'], 'installer_market.limits.df_min_schedule_minutes' => 10]);
        Http::fake(['*' => Http::response('x', 500)]);
        $this->assertSame([], (new PlanLimits())->check(22, ['quotas' => ['max_forms_per_system' => 99]], true));
        $this->assertSame(10, (new PlanLimits())->scheduleMinutes(22));
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 平台报表（用量排行、成本毛利）不算沙箱；真客户的数一分不差。 */
class SandboxReportTest extends TestCase
{
    private function use(int $cid, int $used, int $overageMicros = 0): void
    {
        DB::table('usage_monthly')->insert(['company_id' => $cid, 'meter_key' => 'ai_points', 'month' => now('Asia/Shanghai')->format('Ym'),
            'used' => $used, 'plan_used' => $used, 'overage_micros' => $overageMicros, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function report(string $which, array $q = []): array
    {
        return $this->getJson('/api/v1/billing/admin/reports/'.$which.'?'.http_build_query($q), $this->admin())->assertOk()->json('data');
    }

    public function test_sandbox_is_left_out_and_real_numbers_do_not_move(): void
    {
        $this->putOn(5, 'PRO');
        $this->use(5, 800, 5_000_000);
        $this->use(6, 300);              // 没有订阅的企业照旧算
        $usage = $this->report('usage');
        $cost = $this->report('cost');
        $this->assertCount(2, $usage['items']);

        $this->putOn(10, 'SANDBOX', null);
        $this->use(10, 999_999, 9_000_000);
        $this->putOn(11, 'SANDBOX', null);
        $this->use(11, 888_888);
        DB::table('subscriptions')->where('company_id', 11)->update(['status' => 'VOID']);   // 拆掉、登记作废的
        $this->assertSame($usage, $this->report('usage'));
        $this->assertSame($cost, $this->report('cost'));
        $this->assertSame([5, 6], array_column($this->report('usage', ['limit' => 2])['items'], 'company_id'), '沙箱不能占掉名次');
    }
}

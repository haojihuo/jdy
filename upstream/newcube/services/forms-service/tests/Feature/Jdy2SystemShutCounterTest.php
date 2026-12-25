<?php

namespace Tests\Feature;

use App\Jdy2Counter\CounterBook;
use App\Jdy2Counter\CounterRejected;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** jdy2 overlay（契约 product/60 §9）：自动加减的目标系统关了、删了，加的不让提交，减的（作废、退回）照常。只和第二期自动加减有关，正式没上第二期时不带。真实临时库；没给 JDY2_E2E_COMPANY_ID 就跳过。 */
class Jdy2SystemShutCounterTest extends TestCase
{
    public function test_closed_or_deleted_target_refuses_additions_only(): void
    {
        $company = (int) env('JDY2_E2E_COMPANY_ID', 0);
        if ($company <= 0) {
            $this->markTestSkipped('JDY2_E2E_COMPANY_ID 未设置');
        }
        config(['tenant.enabled' => true]);
        app(TenantConnectionManager::class)->configureMysql($company);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $db = DB::connection($conn);
        $this->assertStringContainsString('tmp', $db->getDatabaseName(), '只许跑在临时库上');
        $db->beginTransaction();
        try {
            $sys = (int) $db->table('system_apps')->max('id');
            $this->assertGreaterThan(0, $sys);
            $db->table('system_apps')->where('id', $sys)->update(['closed_at' => null]);
            $db->table('jdy2_system_trash')->where('system_id', $sys)->delete();
            $say = function (string $n) use ($conn, $sys): string {
                try {
                    app(CounterBook::class)->assertTargets($conn, ['x:1:t1' => $n], ['x:1:t1' => '3'], [1 => (object) ['system_id' => $sys, 'column_id' => 1]], [], 'self');

                    return '';
                } catch (CounterRejected $e) {
                    return $e->getMessage();
                }
            };
            $this->assertStringNotContainsString('已关闭', $say('5'), '使用中：走原来的判断');
            $db->table('system_apps')->where('id', $sys)->update(['closed_at' => now()]);
            $this->assertStringContainsString('所在的系统已关闭', $say('5'));
            $this->assertSame('', $say('1'), '减少不拦');
            $db->table('jdy2_system_trash')->insert(['system_id' => $sys, 'name' => 'x', 'snapshot' => '{}', 'deleted_by' => 1, 'deleted_at' => now(), 'expires_at' => now(), 'status' => 'KEPT', 'created_at' => now(), 'updated_at' => now()]);
            $this->assertStringContainsString('所在的系统已删除', $say('5'));
            $this->assertSame('', $say('1'));
        } finally {
            $db->rollBack();
        }
    }
}

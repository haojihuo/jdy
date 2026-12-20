<?php

namespace Tests\Feature;

use App\Log\Partitions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 只在真 MySQL 上跑（LOG_TEST_MYSQL=1 + DB_* 指向临时库 jdy2_tmp_W1*）：分区、幂等、只追加账号的权限。
 * 默认（sqlite）跳过。
 */
class MysqlPartitionTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('LOG_TEST_MYSQL') !== '1') {
            $this->markTestSkipped('LOG_TEST_MYSQL!=1');
        }
        parent::setUp();
    }

    public function test_tables_are_partitioned_monthly_and_ensure_is_idempotent(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $st = Partitions::status();
        foreach (Partitions::TABLES as $t) {
            $this->assertTrue($st[$t]['partitioned'], $t);
            $this->assertSame(CarbonImmutable::now('UTC')->addMonths(3)->format('Ym'), $st[$t]['last_month'], $t);
        }
        $this->assertSame(array_fill_keys(Partitions::TABLES, 'ok'), Partitions::ensure(3));
        $more = Partitions::ensure(5);
        $this->assertStringStartsWith('added p', $more['login_logs']);
        $this->assertSame(CarbonImmutable::now('UTC')->addMonths(5)->format('Ym'), Partitions::status()['audit_logs']['last_month']);
        $this->artisan('log:partitions', ['--months' => 5])->assertExitCode(0);
    }

    public function test_ingest_lands_in_the_right_partition_and_old_rows_in_p_old(): void
    {
        $this->ingest([
            ['kind' => 'audit', 'source_id' => 'm1', 'module' => 'x', 'action' => 'y', 'result' => 'success'],
            ['kind' => 'audit', 'source_id' => 'm2', 'module' => 'x', 'action' => 'y', 'result' => 'success', 'at' => '2024-01-05T00:00:00Z'],
        ])->assertJsonPath('data.accepted', 2);
        $rows = DB::select("SELECT PARTITION_NAME n, TABLE_ROWS r FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs'");
        $names = array_map(fn ($r) => $r->n, $rows);
        $this->assertContains('p_old', $names);
        $this->assertContains('p'.gmdate('Ym'), $names);
        $this->assertSame(1, (int) DB::selectOne('SELECT COUNT(*) c FROM audit_logs PARTITION (p_old)')->c);
        $this->assertSame(1, (int) DB::selectOne('SELECT COUNT(*) c FROM audit_logs PARTITION (p'.gmdate('Ym').')')->c);
        // 重投去重
        $this->ingest([['kind' => 'audit', 'source_id' => 'm1', 'module' => 'x', 'action' => 'y', 'result' => 'success']])->assertJsonPath('data.duplicates', 1);
    }
}

<?php

namespace Tests\Feature;

use App\Domain\SystemApps\Jdy2Close\CloseSchema;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** 企业库加列加表（契约 product/60 §2.1）：同时来、建不成、断了再来。真实 MySQL 临时库；没给 JDY2_E2E_COMPANY_ID 就跳过。 */
class Jdy2CloseSchemaE2ETest extends TestCase
{
    private const T = TenantConnectionManager::MYSQL_CONNECTION;

    private int $cid = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cid = (int) env('JDY2_E2E_COMPANY_ID', 0);
        if ($this->cid <= 0) {
            $this->markTestSkipped('JDY2_E2E_COMPANY_ID 未设置');
        }
        app(TenantConnectionManager::class)->configureMysql($this->cid);
        $this->assertStringContainsString('tmp', DB::connection(self::T)->getDatabaseName(), '只许跑在临时库上');
        $this->undo();
    }

    protected function tearDown(): void
    {
        if ($this->cid > 0) {
            CloseSchema::ensure(self::T, 10);
        }
        parent::tearDown();
    }

    private function undo(): void
    {
        $s = Schema::connection(self::T);
        foreach (['closed_at', 'closed_by'] as $c) {
            $s->hasColumn('system_apps', $c) && $s->dropColumns('system_apps', $c);
        }
        $s->dropIfExists('jdy2_system_closures');
        $s->dropIfExists('jdy2_system_trash');
    }

    private function rows(): string
    {
        return json_encode(DB::connection(self::T)->table('system_apps')->orderBy('id')->get(['id', 'name', 'code', 'created_at', 'updated_at']));
    }

    public function test_many_requests_at_once_none_fails(): void
    {
        $before = $this->rows();
        for ($round = 0; $round < 5; $round++) {
            $this->undo();
            DB::purge(self::T);
            $at = microtime(true) + 1.0;
            $pids = [];
            for ($i = 0; $i < 8; $i++) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    $ok = 1;
                    try {
                        app(TenantConnectionManager::class)->configureMysql($this->cid);
                        DB::purge(self::T);
                        DB::connection(self::T)->select('select 1');
                        time_sleep_until($at);
                        app(TenantMysqlMigrationService::class)->ensureSchema($this->cid); // 不许抛错
                        DB::connection(self::T)->table('system_apps')->count(); // 原有查询照常
                        $ok = 0;
                    } catch (\Throwable $e) {
                        fwrite(STDERR, $e->getMessage()."\n");
                    }
                    posix_kill(posix_getpid(), $ok === 0 ? SIGKILL : SIGTERM); // 不走测试框架的收尾
                }
                $pids[] = $pid;
            }
            foreach ($pids as $pid) {
                pcntl_waitpid($pid, $status);
                $this->assertSame(SIGKILL, pcntl_wtermsig($status), '有请求报错');
            }
            $this->assertTrue(CloseSchema::ready(self::T));
        }
        $this->assertSame($before, $this->rows());
    }

    public function test_table_busy_gives_up_quickly_and_old_features_go_on(): void
    {
        config(['database.connections.other' => config('database.connections.'.self::T)]);
        $other = DB::connection('other');
        $other->beginTransaction();
        $other->table('system_apps')->count(); // 别人的长事务占着这张表
        $wait = DB::connection(self::T)->scalar('select @@session.lock_wait_timeout');
        $t = microtime(true);
        app(TenantMysqlMigrationService::class)->ensureSchema($this->cid);
        $this->assertLessThan(8, microtime(true) - $t);
        $this->assertFalse(CloseSchema::ready(self::T));
        $this->assertSame($wait, DB::connection(self::T)->scalar('select @@session.lock_wait_timeout'));
        $this->assertGreaterThanOrEqual(0, DB::connection(self::T)->table('system_apps')->count());
        $other->rollBack();
        app(TenantMysqlMigrationService::class)->ensureSchema($this->cid);
        $this->assertTrue(CloseSchema::ready(self::T), '占着的人走了，下一次就补上');
    }

    public function test_continues_from_half_done_and_never_inside_a_transaction(): void
    {
        DB::connection(self::T)->statement('alter table system_apps add column closed_at datetime null');
        DB::connection(self::T)->beginTransaction();
        $this->assertFalse(CloseSchema::ensure(self::T));
        DB::connection(self::T)->rollBack();
        $this->assertTrue(CloseSchema::ensure(self::T));
        $this->assertTrue(CloseSchema::ensure(self::T));
    }
}

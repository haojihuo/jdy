<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Tasks\LaneLocks;
use App\Tasks\TaskRegistry;
use App\Tasks\TaskRunner;
use App\Tenant\HttpProductionWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Jdy2\TenantKit\Merge\WriteFailure;
use Jdy2\TenantKit\Store\Db as KitDb;
use Jdy2\TenantKit\Store\TableNames;
use Jdy2\TenantKit\Tests\Support\SqliteTenant;
use PDO;
use Tests\Support\FakeHandler;
use Tests\TestCase;

/**
 * XB2：RB2 P1-1（企业写锁原子获取）、P1-2（撤销口专用口令 + 只撤登记过的对象）、P2-1（新旧 worker 交接窗口互斥）。
 * 真并发见 CompanyLockMysqlTest（MySQL 临时库）。
 */
final class XB2Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FakeHandler::$recovered = [];
        app(TaskRegistry::class)->set('sandbox_clone', FakeHandler::class);
    }

    private function task(string $key, int $company, string $status = 'PENDING'): Task
    {
        return Task::query()->create(['kind' => 'sandbox_clone', 'lane' => 'sandbox', 'status' => $status, 'idempotency_key' => $key, 'payload' => ['mode' => 'ok'], 'lock_company_id' => $company]);
    }

    private function holder(int $company): ?int
    {
        $v = DB::table('installer_company_locks')->where('company_id', $company)->value('task_id');

        return $v === null ? null : (int) $v;
    }

    public function test_losing_claim_of_same_task_does_not_delete_winners_lock(): void
    {
        // 竞态 B：两个 worker 抢同一条任务，输家原来会按 task_id 把赢家的锁删掉
        $runner = app(TaskRunner::class);
        $a = $this->task('a', 3);
        $stale = Task::query()->findOrFail($a->id); // 输家手里的旧对象（还是 PENDING）
        $this->assertTrue($runner->claim($a, 'sandbox#1'));
        $this->assertFalse($runner->claim($stale, 'market#1'));
        $this->assertSame((int) $a->id, $this->holder(3), '赢家的锁还在');
        $this->assertSame('sandbox#1', $a->refresh()->worker_slot);
        $b = $this->task('b', 3);
        $this->assertFalse($runner->claim($b, 'market#2'), '同企业下一个写任务仍拿不到锁');
    }

    public function test_pending_holder_counts_as_holding(): void
    {
        // 竞态 A：锁行的持有者还是 PENDING（升级前的代码留下的中间态）——不再被抢
        $runner = app(TaskRunner::class);
        $b = $this->task('b', 4);
        DB::table('installer_company_locks')->insert(['company_id' => 4, 'task_id' => $b->id, 'locked_at' => now()]);
        $c = $this->task('c', 4);
        $this->assertFalse($runner->claim($c, 'market#1'));
        $this->assertSame((int) $b->id, $this->holder(4));
        $this->assertTrue($runner->claim($b, 'sandbox#1'), '持有者自己照常领取');
        // 持有者结束后才能接手
        $runner->run($b);
        $this->assertNull($this->holder(4));
        $this->assertTrue($runner->claim($c, 'market#1'));
        // 持有者任务行不在了（残留锁行）：接手
        DB::table('installer_company_locks')->insert(['company_id' => 5, 'task_id' => 999999, 'locked_at' => now()]);
        $d = $this->task('d', 5);
        $this->assertTrue($runner->claim($d, 'sandbox#1'));
        $this->assertSame((int) $d->id, $this->holder(5));
    }

    public function test_unlock_only_removes_own_lock(): void
    {
        $runner = app(TaskRunner::class);
        $a = $this->task('a', 6);
        $this->assertTrue($runner->claim($a, 'sandbox#1'));
        DB::table('installer_company_locks')->insert(['company_id' => 7, 'task_id' => 424242, 'locked_at' => now()]);
        $runner->run($a);
        $this->assertNull($this->holder(6));
        $this->assertSame(424242, $this->holder(7), '别人的锁不动');
    }

    public function test_lane_worker_yields_to_a_pre_upgrade_worker(): void
    {
        $t = $this->task('t', 8);
        $locks = new LaneLocks();
        // 旧代码 worker：只拿 installer-work.lock，不拿 GEN2
        $legacy = fopen($locks->path(LaneLocks::LEGACY), 'c');
        flock($legacy, LOCK_EX);
        try {
            $this->artisan('installer:work', ['--lane' => 'sandbox'])->expectsOutputToContain('升级前的 installer:work 仍在运行')->assertExitCode(0);
            $this->assertSame('PENDING', $t->refresh()->status);
            // 新代码的 cron 兜底 worker：LEGACY + GEN2 都拿着 → lane worker 照常跑
            $gen2 = fopen($locks->path(LaneLocks::GEN2), 'c');
            flock($gen2, LOCK_EX);
            try {
                $this->artisan('installer:work', ['--lane' => 'sandbox'])->assertExitCode(0);
                $this->assertSame('SUCCEEDED', $t->refresh()->status);
            } finally {
                flock($gen2, LOCK_UN);
                fclose($gen2);
            }
        } finally {
            flock($legacy, LOCK_UN);
            fclose($legacy);
        }
    }

    private function httpWriter(): HttpProductionWriter
    {
        $db = new KitDb(new PDO('sqlite::memory:'));
        SqliteTenant::create($db);

        return new HttpProductionWriter(501, 1001, $db, new TableNames());
    }

    public function test_undo_endpoints_use_installer_only_token_and_registered_objects(): void
    {
        config(['installer.services.undo_token' => 'undo-tok', 'installer.services.internal_service_token' => 'svc-tok']);
        Http::fake(['*' => Http::response(['code' => 'OK', 'data' => ['deleted' => true]])]);
        $w = $this->httpWriter();

        // 没登记：一个都不调
        foreach ([fn () => $w->deleteDefinition(1, 2, 3), fn () => $w->unpublishForm(1, 2), fn () => $w->restorePrintTemplate(1, 9)] as $call) {
            try {
                $call();
                $this->fail('没登记的对象不能撤');
            } catch (WriteFailure $e) {
                $this->assertSame(403, $e->httpStatus);
            }
        }
        Http::assertNothingSent();

        $w->limitUndoTo([
            ['op' => 'definition_saved', 'app' => 1, 'col' => 2, 'def' => 3],
            ['op' => 'form_published', 'app' => 1, 'col' => 2],
            ['op' => 'print_deleted', 'app' => 1, 'col' => 2, 'tpl' => 9],
            ['op' => 'column_created', 'app' => 1, 'col' => 77],
        ]);
        $this->assertTrue($w->deleteDefinition(1, 2, 3));
        $w->unpublishForm(1, 2);
        $w->restorePrintTemplate(1, 9);
        try {
            $w->deleteDefinition(1, 2, 4);
            $this->fail('登记的是 #3，不能删 #4');
        } catch (WriteFailure $e) {
            $this->assertSame(403, $e->httpStatus);
        }
        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => $r->hasHeader('X-Installer-Undo-Token', 'undo-tok') && $r->hasHeader('X-Service-Name', 'installer-service')
            && $r->hasHeader('X-Internal-Service-Token', 'svc-tok') && $r->hasHeader('X-Company-Id', '501'));
        // ME：撤销口仍只认专用口令（服务端 Jdy2SandboxUndoToken），共享内部口令照带——上游 INTERNAL_TOKEN_ENFORCE 打开后不带会被全局中间件 401；
        // 没配共享口令时不带空头
        config(['installer.services.internal_service_token' => '']);
        $w->unpublishForm(1, 2);
        Http::assertSent(fn ($r) => $r->hasHeader('X-Installer-Undo-Token', 'undo-tok') && ! $r->hasHeader('X-Internal-Service-Token'));
        config(['installer.services.internal_service_token' => 'svc-tok']);

        // 没配专用口令：不调
        config(['installer.services.undo_token' => '']);
        try {
            $w->unpublishForm(1, 2);
            $this->fail('没配口令不能调');
        } catch (WriteFailure $e) {
            $this->assertSame(403, $e->httpStatus);
        }
        Http::assertSentCount(4);
    }

    public function test_http_writer_reads_current_publish_scopes(): void
    {
        $w = $this->httpWriter();
        $this->assertNull($w->currentPublishScopes(1, 2));
    }
}

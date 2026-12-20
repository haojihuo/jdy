<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Tasks\Dispatcher;
use App\Tasks\LaneLocks;
use App\Tasks\LaneRegistry;
use App\Tasks\TaskRegistry;
use App\Tasks\TaskRunner;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeHandler;
use Tests\TestCase;

/**
 * W1：分通道调度（市场契约 3.7）、同一企业同时只跑 1 个写任务、建任务后立即派发、被杀 worker 按名额锁判断补偿。
 */
final class W1SchedulerTest extends TestCase
{
    /** @var list<string> */
    public static array $kicked = [];

    protected function setUp(): void
    {
        parent::setUp();
        FakeHandler::$recovered = [];
        self::$kicked = [];
        $this->app->instance(Dispatcher::class, new class extends Dispatcher
        {
            public function kick(string $lane): bool
            {
                W1SchedulerTest::$kicked[] = $lane;

                return true;
            }
        });
        $reg = app(TaskRegistry::class);
        $reg->set('sandbox_clone', FakeHandler::class);
        // 模拟市场注册：处理器 + 通道
        $reg->set('install', FakeHandler::class);
        $reg->set('package_verify', FakeHandler::class);
        app(LaneRegistry::class)->register('market', 2, ['install']);
        app(LaneRegistry::class)->register('review', 1, ['package_verify'], false);
    }

    private function task(string $key, string $kind = 'sandbox_clone', int $company = 0, string $status = 'PENDING', array $extra = []): Task
    {
        return Task::query()->create($extra + ['kind' => $kind, 'lane' => app(TaskRegistry::class)->lane($kind), 'status' => $status, 'idempotency_key' => $key, 'payload' => ['mode' => 'ok'], 'lock_company_id' => $company]);
    }

    public function test_lane_registry_is_the_task_registry(): void
    {
        $reg = app(TaskRegistry::class);
        $this->assertSame($reg, app(LaneRegistry::class));
        $this->assertSame('market', $reg->lane('install'));
        $this->assertSame('sandbox', $reg->lane('delegation_publish'));
        $this->assertSame(['sandbox' => 1, 'review' => 1, 'market' => 2], $reg->lanes());
        $this->assertSame(0, $reg->writeCompanyId('package_verify', ['origin_company_id' => 5]), 'review 通道注册时关了企业锁');
        $this->assertSame(5, $reg->writeCompanyId('install', ['company_id' => 5]), '没实现 WritesCompany：按 payload 企业号加锁');
        $this->assertSame(0, $reg->writeCompanyId('delegation_snapshot', ['origin_company_id' => 5]), '只读快照不锁');
        $this->assertSame(9, $reg->writeCompanyId('delegation_publish', ['origin_company_id' => 9]));
        $this->expectException(\InvalidArgumentException::class);
        app(LaneRegistry::class)->register('Bad Lane', 1, []);
    }

    public function test_store_assigns_lane_and_company_lock_then_dispatches(): void
    {
        $r = $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'install', 'idempotency_key' => 'i:1', 'payload' => ['company_id' => 7, 'mode' => 'ok']], $this->token())->assertStatus(201)->json('data');
        $this->assertSame('market', $r['lane']);
        $t = Task::query()->findOrFail($r['id']);
        $this->assertSame(7, (int) $t->lock_company_id);
        $this->assertSame(['market'], self::$kicked, '建完立即拉起该通道的 worker，不等 cron');
        // 幂等重放不再派发
        $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'install', 'idempotency_key' => 'i:1', 'payload' => ['company_id' => 7]], $this->token())->assertOk();
        $this->assertSame(['market'], self::$kicked);
        $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'nope', 'idempotency_key' => 'i:2', 'payload' => ['x' => 1]], $this->token())->assertStatus(422);
    }

    public function test_same_company_runs_one_write_task_at_a_time(): void
    {
        $runner = app(TaskRunner::class);
        $a = $this->task('a', 'install', 3);
        $b = $this->task('b', 'sandbox_clone', 3);
        $c = $this->task('c', 'sandbox_clone', 4);
        $d = $this->task('d', 'package_verify', 0);
        $this->assertTrue($runner->claim($a, 'market#1'));
        $this->assertFalse($runner->claim($b, 'sandbox#1'), '同一企业已有写任务在跑');
        $this->assertSame('PENDING', $b->refresh()->status);
        $this->assertTrue($runner->claim($c, 'sandbox#1'), '别的企业不受影响');
        $this->assertTrue($runner->claim($d, 'review#1'), '只读任务不加锁');
        $this->assertSame((int) $a->id, (int) DB::table('installer_company_locks')->where('company_id', 3)->value('task_id'));

        $runner->run($a);
        $this->assertSame('SUCCEEDED', $a->refresh()->status);
        $this->assertNull(DB::table('installer_company_locks')->where('company_id', 3)->value('task_id'), '结束释放');
        $this->assertTrue($runner->claim($b, 'sandbox#1'));
        $this->assertSame('sandbox#1', $b->refresh()->worker_slot);
    }

    public function test_stale_lock_row_is_taken_over(): void
    {
        $runner = app(TaskRunner::class);
        $old = $this->task('old', 'install', 3, 'SUCCEEDED');
        DB::table('installer_company_locks')->insert(['company_id' => 3, 'task_id' => $old->id, 'locked_at' => now()]);
        $t = $this->task('t', 'install', 3);
        $this->assertTrue($runner->claim($t, 'market#1'));
        $this->assertSame((int) $t->id, (int) DB::table('installer_company_locks')->where('company_id', 3)->value('task_id'));
    }

    public function test_lane_worker_only_runs_its_lane(): void
    {
        $m = $this->task('m', 'install', 1);
        $s = $this->task('s', 'sandbox_clone', 2);
        $this->artisan('installer:work', ['--lane' => 'market'])->assertExitCode(0);
        $this->assertSame('SUCCEEDED', $m->refresh()->status);
        $this->assertSame('market#1', $m->worker_slot);
        $this->assertSame('PENDING', $s->refresh()->status);
        $this->artisan('installer:work', ['--lane' => 'nope'])->assertExitCode(1);
        // cron 兜底（不带 --lane）跑所有通道
        $this->artisan('installer:work')->assertExitCode(0);
        $this->assertSame('SUCCEEDED', $s->refresh()->status);
    }

    public function test_full_lane_exits_and_task_waits(): void
    {
        $s = $this->task('s', 'sandbox_clone', 2);
        $fp = fopen((new LaneLocks())->path('sandbox#1'), 'c');
        flock($fp, LOCK_EX);
        try {
            $this->artisan('installer:work', ['--lane' => 'sandbox'])->expectsOutputToContain('名额都在运行')->assertExitCode(0);
            $this->artisan('installer:work')->assertExitCode(0);
            $this->assertSame('PENDING', $s->refresh()->status, 'cron 兜底也不超过通道名额');
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
        $this->artisan('installer:work', ['--lane' => 'sandbox'])->assertExitCode(0);
        $this->assertSame('SUCCEEDED', $s->refresh()->status);
    }

    public function test_running_task_recovered_only_when_its_slot_is_free(): void
    {
        $alive = $this->task('alive', 'install', 1, 'RUNNING', ['worker_slot' => 'market#2']);
        $dead = $this->task('dead', 'install', 2, 'RUNNING', ['worker_slot' => 'market#1']);
        $fp = fopen((new LaneLocks())->path('market#2'), 'c');
        flock($fp, LOCK_EX);
        try {
            $this->artisan('installer:work', ['--lane' => 'sandbox'])->assertExitCode(0);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
        $this->assertSame('COMPENSATED', $dead->refresh()->status, '名额锁没人拿着 = worker 已死');
        $this->assertSame('RUNNING', $alive->refresh()->status, '名额锁还被拿着 = worker 活着，不能抢着补偿');
        $this->assertSame([$dead->id], FakeHandler::$recovered);
    }

    public function test_dispatcher_command_detaches_and_can_be_disabled(): void
    {
        $d = new Dispatcher();
        $cmd = $d->command('sandbox');
        $this->assertStringContainsString("'installer:work' '--lane=sandbox'", $cmd);
        $this->assertStringEndsWith('< /dev/null &', $cmd);
        config(['installer.dispatch.enabled' => false]);
        $this->assertFalse($d->kick('sandbox'));
    }
}

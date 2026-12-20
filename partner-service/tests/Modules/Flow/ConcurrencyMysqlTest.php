<?php

namespace Tests\Modules\Flow;

use App\Modules\Flow\Runtime\Engine;
use App\Modules\Flow\Runtime\ReviewService;
use Illuminate\Support\Facades\DB;

/**
 * 真并发（MySQL 行锁 + 乐观锁）：两个子进程同一时刻推进同一节点 / 认领同一任务，只能成功一个。
 * 只在 MySQL 上跑：FLOW_MYSQL_CONCURRENCY=1 DB_CONNECTION=mysql DB_DATABASE=<临时库>；sqlite 内存库跳过。
 * 不包事务（数据要对子进程可见），用临时库，跑完整库删除。
 */
class ConcurrencyMysqlTest extends FlowTestCase
{
    protected array $connectionsToTransact = [];

    /** 不包事务，数据会留下：每个用例都 migrate:fresh 一次 */
    protected function beforeRefreshingDatabase(): void
    {
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
    }

    /** 数据已提交：让后面的用例重新 migrate:fresh，避免残留数据影响别的测试 */
    protected function tearDown(): void
    {
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    protected function setUp(): void
    {
        if (getenv('FLOW_MYSQL_CONCURRENCY') !== '1' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('需要 MySQL 临时库与 pcntl');
        }
        parent::setUp();
    }

    /** @param callable(int):void $fn @return list<string> 每个子进程的结果（ok 或错误码） */
    private function race(int $n, callable $fn): array
    {
        $dir = sys_get_temp_dir().'/flowrace'.getmypid();
        @mkdir($dir);
        $at = microtime(true) + 1.0;
        $pids = [];
        for ($k = 0; $k < $n; $k++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge();
                DB::reconnect();
                $this->app->forgetScopedInstances();
                while (microtime(true) < $at) {
                    usleep(200);
                }
                try {
                    $fn($k);
                    $res = 'ok';
                } catch (\Throwable $e) {
                    $res = method_exists($e, 'getStatusCode') ? (string) $e->getStatusCode() : (property_exists($e, 'errorCode') ? $e->errorCode : get_class($e));
                }
                file_put_contents($dir.'/'.$k, $res);
                posix_kill(posix_getpid(), SIGKILL); // 不跑 PHPUnit 的收尾
            }
            $pids[] = $pid;
        }
        foreach ($pids as $p) {
            pcntl_waitpid($p, $status);
        }
        DB::purge();
        DB::reconnect();
        $out = [];
        for ($k = 0; $k < $n; $k++) {
            $out[] = (string) @file_get_contents($dir.'/'.$k);
            @unlink($dir.'/'.$k);
        }
        @rmdir($dir);

        return $out;
    }

    public function test_concurrent_submit_only_one_advances(): void
    {
        [, $i] = $this->apply();
        $run = $this->currentRun($i->instance_no);
        $res = $this->race(4, function () use ($i, $run) {
            app(Engine::class)->submit(DB::table('pf_instances')->where('id', $i->id)->first(), (int) $run->id, $this->profileData(), (int) $run->rev, ['type' => 'company', 'id' => 10]);
        });
        $this->assertSame(1, count(array_filter($res, fn ($r) => $r === 'ok')), json_encode($res));
        $this->assertSame(1, DB::table('pf_node_runs')->where('instance_id', $i->id)->where('node_id', 'files')->count());
    }

    public function test_concurrent_claim_only_one_wins(): void
    {
        [, $i] = $this->apply();
        $this->submitCurrent($i->instance_no, $this->profileData())->assertOk();
        $this->submitCurrent($i->instance_no, $this->filesData())->assertOk();
        $task = DB::table('pf_tasks')->where('instance_id', $i->id)->where('status', 'pending')->first();
        $res = $this->race(2, function (int $k) use ($task) {
            app(ReviewService::class)->claim((int) $task->id, 901 + $k);
        });
        $this->assertSame(1, count(array_filter($res, fn ($r) => $r === 'ok')), json_encode($res));
    }
}

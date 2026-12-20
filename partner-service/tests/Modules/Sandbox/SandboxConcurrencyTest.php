<?php

namespace Tests\Modules\Sandbox;

use Illuminate\Support\Facades\DB;

/**
 * 真并发（多进程）：同一委托单同时 create / publish，只有一个生效（attempt 乐观锁、sbx_sandboxes 行 FOR UPDATE）。
 * sqlite 没有行锁，默认跳过。只在服务器临时库跑（库名必须含 tmp，跑完删库）：
 *   SANDBOX_CONCURRENCY=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=jdy2_tmp_partner_G DB_USERNAME=… DB_PASSWORD=… \
 *     php vendor/bin/phpunit tests/Modules/Sandbox/SandboxConcurrencyTest.php
 */
final class SandboxConcurrencyTest extends SandboxTestCase
{
    private const WORKERS = 6;

    protected function setUp(): void
    {
        if (getenv('SANDBOX_CONCURRENCY') !== '1' || ! function_exists('pcntl_fork') || getenv('DB_CONNECTION') !== 'mysql' || ! str_contains((string) getenv('DB_DATABASE'), 'tmp')) {
            $this->markTestSkipped('需要 SANDBOX_CONCURRENCY=1、pcntl 和名字带 tmp 的 MySQL 临时库');
        }
        parent::setUp();
    }

    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    private function fork(callable $work): void
    {
        DB::disconnect();
        $pids = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::reconnect();
                usleep(random_int(0, 2000));
                try {
                    $work($i);
                } catch (\App\Support\PartnerException) {
                    // 输掉竞争的进程拿到 STATE_CONFLICT，属预期
                } catch (\Throwable $e) {
                    fwrite(STDERR, 'worker '.$i.': '.$e->getMessage()."\n");
                }
                posix_kill(getmypid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        DB::reconnect();
    }

    public function test_concurrent_create_runs_once(): void
    {
        $this->delegation();
        $this->fork(fn () => $this->svc()->create(7, self::CUSTOMER, [5], false));
        $row = DB::table('sbx_sandboxes')->where('delegation_id', 7)->first();
        $this->assertSame(1, (int) $row->attempt);
        $this->assertSame('CREATING', $row->state);
        $this->assertNotNull($row->clone_task_id);
    }

    public function test_concurrent_publish_creates_one_publish(): void
    {
        $this->delegation();
        $this->submission();
        $this->readySandbox();
        $this->svc()->snapshotForReview(7, 1);
        $this->fork(fn () => $this->svc()->publish(7, 1, []));
        $this->assertSame(1, DB::table('sbx_publishes')->where('delegation_id', 7)->count());
        $this->assertSame('PUBLISHING', DB::table('sbx_sandboxes')->where('delegation_id', 7)->value('state'));
    }
}

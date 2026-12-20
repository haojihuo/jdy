<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Tasks\TaskRunner;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * XB2（RB2 P1-1）：企业写锁在 MySQL 上的真并发。sqlite 没有行锁，默认跳过。
 * 只在服务器临时库跑（库名必须含 tmp），例如：
 *   INSTALLER_CONCURRENCY=1 DB_CONNECTION=mysql DB_SOCKET=/var/run/mysqld/mysqld.sock DB_DATABASE=jdy2_tmp_b2_XB2 DB_USERNAME=root \
 *     php vendor/bin/phpunit tests/Feature/CompanyLockMysqlTest.php
 * 不能用 RefreshDatabase 的外层事务（子进程看不到未提交数据），改成 migrate:fresh 真提交。
 *
 * 每个用例跑若干轮，每轮 fork WORKERS 个进程在同一瞬间（共同的起跑时间点）调 claim()：
 *  - 竞态 B：都抢同一条任务 → 恰好 1 个成功，锁行持有者就是它、状态 RUNNING；
 *  - 竞态 A：同一企业的不同任务各被一个进程抢 → 恰好 1 个成功、只有 1 条 RUNNING，锁行持有者 = 那一条；
 *  - 混合：一半进程抢同一条，另一半抢同一企业的其它任务 → 同上。
 */
final class CompanyLockMysqlTest extends TestCase
{
    private const WORKERS = 8;

    private const ROUNDS = 25;

    protected function setUp(): void
    {
        if (getenv('INSTALLER_CONCURRENCY') !== '1' || ! function_exists('pcntl_fork') || getenv('DB_CONNECTION') !== 'mysql' || ! str_contains((string) getenv('DB_DATABASE'), 'tmp')) {
            $this->markTestSkipped('需要 INSTALLER_CONCURRENCY=1、pcntl 和名字带 tmp 的 MySQL 临时库');
        }
        parent::setUp();
    }

    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    private function task(string $key, int $company): int
    {
        return (int) Task::query()->create(['kind' => 'sandbox_clone', 'lane' => 'sandbox', 'status' => 'PENDING', 'idempotency_key' => $key, 'payload' => ['mode' => 'ok'], 'lock_company_id' => $company])->id;
    }

    /**
     * @param  callable(int): int  $pick  第 i 个进程抢哪条任务
     * @return list<int> 抢到的任务 id（每个成功的进程一条）
     */
    private function race(callable $pick): array
    {
        $out = sys_get_temp_dir().'/xb2-claim-'.getmypid().'-'.bin2hex(random_bytes(3));
        @mkdir($out);
        $start = microtime(true) + 0.3;
        DB::disconnect();
        $pids = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::reconnect();
                $id = $pick($i);
                $t = Task::query()->findOrFail($id);
                while (microtime(true) < $start) {
                    usleep(200);
                }
                try {
                    $ok = app(TaskRunner::class)->claim($t, 'w#'.$i);
                } catch (\Throwable $e) {
                    fwrite(STDERR, 'worker '.$i.': '.get_class($e).' '.$e->getMessage()."\n");
                    $ok = false;
                }
                file_put_contents($out.'/'.$i, $ok ? (string) $id : '');
                posix_kill(getmypid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        DB::reconnect();
        $won = [];
        foreach (glob($out.'/*') as $f) {
            $v = trim((string) file_get_contents($f));
            if ($v !== '') {
                $won[] = (int) $v;
            }
            unlink($f);
        }
        rmdir($out);

        return $won;
    }

    private function assertExclusive(int $company, array $won, string $msg): void
    {
        $this->assertCount(1, $won, $msg.'：恰好一个进程领到');
        $running = DB::table('installer_tasks')->where('lock_company_id', $company)->where('status', 'RUNNING')->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertSame([$won[0]], $running, $msg.'：同一企业只有一条 RUNNING');
        $this->assertSame($won[0], (int) DB::table('installer_company_locks')->where('company_id', $company)->value('task_id'), $msg.'：锁行持有者 = 正在跑的那条');
    }

    public function test_same_task_claimed_concurrently_keeps_winner_lock(): void
    {
        for ($r = 0; $r < self::ROUNDS; $r++) {
            $company = 1000 + $r;
            $id = $this->task('b'.$r, $company);
            $won = $this->race(fn (int $i) => $id);
            $this->assertExclusive($company, $won, '第 '.$r.' 轮');
            // 输家没把锁删掉：同企业新任务仍然领不到
            $next = Task::query()->findOrFail($this->task('b'.$r.'n', $company));
            $this->assertFalse(app(TaskRunner::class)->claim($next, 'late'));
        }
    }

    public function test_different_tasks_of_same_company_run_one_at_a_time(): void
    {
        for ($r = 0; $r < self::ROUNDS; $r++) {
            $company = 2000 + $r;
            $ids = [];
            for ($i = 0; $i < self::WORKERS; $i++) {
                $ids[] = $this->task('a'.$r.'-'.$i, $company);
            }
            $won = $this->race(fn (int $i) => $ids[$i]);
            $this->assertExclusive($company, $won, '第 '.$r.' 轮');
        }
    }

    public function test_mixed_race(): void
    {
        for ($r = 0; $r < self::ROUNDS; $r++) {
            $company = 3000 + $r;
            $ids = [];
            for ($i = 0; $i < self::WORKERS / 2; $i++) {
                $ids[] = $this->task('m'.$r.'-'.$i, $company);
            }
            $won = $this->race(fn (int $i) => $i % 2 === 0 ? $ids[0] : $ids[intdiv($i, 2)]);
            $this->assertExclusive($company, $won, '第 '.$r.' 轮');
        }
    }

    public function test_finished_holder_is_taken_over_by_exactly_one(): void
    {
        for ($r = 0; $r < self::ROUNDS; $r++) {
            $company = 4000 + $r;
            $old = $this->task('o'.$r, $company);
            DB::table('installer_tasks')->where('id', $old)->update(['status' => 'SUCCEEDED']);
            DB::table('installer_company_locks')->insert(['company_id' => $company, 'task_id' => $old, 'locked_at' => now()]);
            $ids = [];
            for ($i = 0; $i < self::WORKERS; $i++) {
                $ids[] = $this->task('t'.$r.'-'.$i, $company);
            }
            $won = $this->race(fn (int $i) => $ids[$i]);
            $this->assertExclusive($company, $won, '第 '.$r.' 轮（残留锁接手）');
        }
    }
}

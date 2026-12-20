<?php

namespace Tests\Concurrency;

use App\Modules\Core\Services\PartnerEntitlements;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Core\CoreTestCase;

/**
 * 真并发：多进程同时 acquire 同一主体的 p_* 计数，永远不会超发（计数行 FOR UPDATE）；同一幂等键只记一次。
 * sqlite 没有行锁，默认跳过。在服务器临时库上手工跑（只用 /tmp/jdy2-partner-A 与临时库 jdy2_tmp_partner_A，跑完删库）：
 *   PARTNER_CONCURRENCY=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=jdy2_tmp_partner_A DB_USERNAME=… DB_PASSWORD=… \
 *     php vendor/bin/phpunit tests/Concurrency/CoreAcquireConcurrencyTest.php
 * 不能用 RefreshDatabase 的外层事务（子进程看不到未提交数据），改成 migrate:fresh 真提交；库名必须含 tmp。
 */
final class CoreAcquireConcurrencyTest extends CoreTestCase
{
    private const WORKERS = 8;

    protected function setUp(): void
    {
        if (getenv('PARTNER_CONCURRENCY') !== '1' || ! function_exists('pcntl_fork') || getenv('DB_CONNECTION') !== 'mysql' || ! str_contains((string) getenv('DB_DATABASE'), 'tmp')) {
            $this->markTestSkipped('需要 PARTNER_CONCURRENCY=1、pcntl 和名字带 tmp 的 MySQL 临时库');
        }
        parent::setUp();
    }

    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    /** @param callable(int):void $work */
    private function fork(callable $work): void
    {
        DB::disconnect();
        $pids = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::reconnect();
                try {
                    $work($i);
                } catch (\Throwable $e) {
                    // 超限是预期结果，其它异常打出来
                    if (! str_contains($e->getMessage(), '已用完')) {
                        fwrite(STDERR, 'worker '.$i.': '.$e->getMessage()."\n");
                    }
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

    public function test_stock_never_over_issued(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $sid = $this->subjectId($mid);
        $planId = DB::table('pt_plans')->where('code', 'SW_CERT')->value('id');
        DB::table('pt_plan_entitlements')->where('plan_id', $planId)->where('key', 'p_concurrent_delegations')->update(['value' => 3]);
        $this->fork(function (int $i) use ($sid) {
            $ent = app(PartnerEntitlements::class);
            for ($k = 0; $k < 3; $k++) {
                try {
                    $ent->acquire($sid, 'p_concurrent_delegations', "dlg:$i:$k");
                } catch (\App\Support\PartnerException $e) {
                    // PARTNER_QUOTA_EXCEEDED
                }
            }
        });
        $this->assertSame(3, (int) DB::table('pt_entitlement_counters')->where('subject_id', $sid)->where('key', 'p_concurrent_delegations')->value('used'));
        $this->assertSame(3, DB::table('pt_entitlement_slots')->where('subject_id', $sid)->where('key', 'p_concurrent_delegations')->whereNull('released_at')->count());
    }

    public function test_same_idempotency_key_counts_once(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $sid = $this->subjectId($mid);
        $this->fork(fn () => app(PartnerEntitlements::class)->acquire($sid, 'p_search_daily', 'search:same'));
        $this->assertSame(1, (int) DB::table('pt_entitlement_counters')->where('subject_id', $sid)->where('key', 'p_search_daily')->value('used'));
    }
}

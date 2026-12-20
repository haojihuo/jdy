<?php

namespace Tests\Modules\Coop;

use App\Modules\Coop\Services\PoolService;
use Illuminate\Support\Facades\DB;

/**
 * 真并发：8 个进程同时领同一条线索，领取数永远 ≤ 3（契约 §10.5）。
 * sqlite 没有行锁，默认跳过。在服务器临时库上手工跑（只用 /tmp/jdy2-partner-D 与临时库 jdy2_tmp_partner_D，跑完删库）：
 *   COOP_CONCURRENCY=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=jdy2_tmp_partner_D DB_USERNAME=… DB_PASSWORD=… \
 *     php vendor/bin/phpunit --filter PoolConcurrencyTest
 * 不能用 RefreshDatabase 的事务包裹（子进程看不到未提交数据），这里改成 migrate:fresh 真提交。
 */
final class PoolConcurrencyTest extends CoopTestCase
{
    protected function setUp(): void
    {
        if (getenv('COOP_CONCURRENCY') !== '1' || ! function_exists('pcntl_fork') || getenv('DB_CONNECTION') !== 'mysql') {
            $this->markTestSkipped('需要 COOP_CONCURRENCY=1、pcntl 和 MySQL 临时库');
        }
        parent::setUp();
    }

    /** 覆盖 RefreshDatabase：真提交，不开外层事务 */
    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    public function test_concurrent_claims_never_exceed_three(): void
    {
        $sids = range(1, 8);
        foreach ($sids as $sid) {
            $this->partner($sid);
            $this->partners->ent[$sid]['p_pool_monthly_claims'] = 10;
        }
        $leadId = DB::table('pd_leads')->insertGetId(['type' => 'profile', 'company_id' => self::CO, 'status' => 'open', 'expire_at' => now()->addDays(30),
            'created_at' => now(), 'updated_at' => now()]);
        // 父进程先断开，避免子进程退出时关掉共享的连接
        DB::disconnect();
        $pids = [];
        foreach ($sids as $sid) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge();
                usleep(random_int(0, 2000));
                try {
                    app(PoolService::class)->claim($this->partnerCtx($sid), $leadId);
                } catch (\Throwable) {
                    // 领满 / 冲突是预期结果
                }
                DB::disconnect();
                posix_kill(posix_getpid(), SIGKILL);   // 不跑析构与 PHPUnit 收尾
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        DB::purge();
        $claims = DB::table('pd_lead_claims')->where('lead_id', $leadId)->count();
        $this->assertLessThanOrEqual(3, $claims);
        $this->assertSame(3, $claims, '8 家抢 3 个名额，应正好领满');
        $this->assertSame(3, (int) DB::table('pd_leads')->find($leadId)->claim_count);
        $this->artisan('migrate:fresh');
    }
}

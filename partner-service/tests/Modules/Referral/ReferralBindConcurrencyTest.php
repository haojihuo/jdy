<?php

namespace Tests\Modules\Referral;

use App\Modules\Referral\Binding\BindingEngine;
use Illuminate\Support\Facades\DB;

/**
 * 真并发：多进程同时对同一企业 bind（网关回调 + 对账补绑撞在一起），只会有一条 pr_bindings、一条推荐合作、一个 referral.bound 事件。
 * sqlite 没有行锁，默认跳过。在服务器临时库上手工跑（只用 /tmp/jdy2-promo-PR 与临时库 jdy2_tmp_promo_PR，跑完删库）：
 *   PARTNER_CONCURRENCY=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=jdy2_tmp_promo_PR DB_USERNAME=… DB_PASSWORD=… \
 *     php vendor/bin/phpunit tests/Modules/Referral/ReferralBindConcurrencyTest.php
 * 不用 RefreshDatabase 的外层事务（子进程看不到未提交数据），改 migrate:fresh；库名必须含 tmp。FakeCentral 随 fork 复制进子进程。
 */
final class ReferralBindConcurrencyTest extends ReferralTestCase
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

    public function test_concurrent_bind_same_company_binds_once(): void
    {
        [$sid, , $code] = $this->partner(100);
        $raw = $this->ticket($code);
        $this->register(7001, $raw)->assertOk();
        $this->central->addCompany(8001, 7001, now()->toDateTimeString());

        $this->fork(function (int $i) use ($raw) {
            // 一半带票据（网关回调），一半不带（对账/缺 cookie）
            app(BindingEngine::class)->bind(7001, 8001, $i % 2 === 0 ? $raw : null);
        });

        $this->assertSame(1, DB::table('pr_bindings')->where('company_id', 8001)->count());
        $this->assertSame($sid, (int) DB::table('pr_bindings')->where('company_id', 8001)->value('subject_id'));
        $this->assertSame('BOUND', DB::table('pr_tickets')->where('user_id', 7001)->value('status'));
        $this->assertSame(1, DB::table('pd_cooperations')->where('company_id', 8001)->where('origin', 'referral')->count());
        // 之后再调一次仍是幂等结果
        $again = app(BindingEngine::class)->bind(7001, 8001, $raw);
        $this->assertSame('bound', $again['result']);
    }
}

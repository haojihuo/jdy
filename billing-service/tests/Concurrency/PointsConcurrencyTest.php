<?php

namespace Tests\Concurrency;

use App\Billing\Points\PointsService;
use App\Billing\Support\BillingException;
use App\Billing\UsageService;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * 统一点数的真并发（多进程 + MySQL 行锁）。和 MysqlConcurrencyTest 一样默认跳过，只在一次性库上跑：
 *   DB_CONNECTION=mysql DB_DATABASE=wrap_xx_test ... BILLING_TEST_MYSQL=1 BILLING_POINTS_MODE=true php vendor/bin/phpunit tests/Concurrency/PointsConcurrencyTest.php
 *
 * 一个企业一个点数余额，几个服务同时扣：ai-service 按动作冻结 / 结算（PointsService），page-service 按老计量项预留（page_assist_runs 折 50 点），
 * ai-service 的文字识别按老计量项严格记账（ocr_calls 折 5 点）。不管怎么抢：不透支、冻结 + 已扣 + 剩余 = 总量、重试只扣一次。
 */
class PointsConcurrencyTest extends BaseTestCase
{
    private const WORKERS = 8;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('BILLING_TEST_MYSQL') !== '1' || DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('需要 BILLING_TEST_MYSQL=1、MySQL 和 pcntl');
        }
        if (! str_contains((string) DB::getDatabaseName(), 'test')) {
            $this->markTestSkipped('库名里必须带 test，防止误清正式库');
        }
        config(['points.enabled' => true, 'billing.enforce' => true]);
        Artisan::call('migrate:fresh', ['--force' => true]);
        $this->seed(CatalogSeeder::class);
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

    private function setupCompany(int $cid, int $pack): void
    {
        app(\App\Billing\SubscriptionService::class)->assign($cid, 'FREE', null, null, 0, 'test'); // 每月送 100
        DB::table('pack_instances')->insert([
            'company_id' => $cid, 'pack_code' => 'PACK_PTS_500', 'meter_key' => 'points', 'total' => $pack, 'used' => 0, 'source' => 'GRANT',
            'starts_at' => now()->subDay(), 'expires_at' => now()->addYear(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_many_services_spending_one_balance_never_overdraw(): void
    {
        $this->setupCompany(5, 400); // 一共 500 点
        $this->fork(function (int $i): void {
            $points = app(PointsService::class);
            $usage = app(UsageService::class);
            for ($n = 0; $n < 6; $n++) {
                try {
                    switch (($i + $n) % 3) {
                        case 0: // ai-service：报告 5 点，冻结 → 结算，结算再重试一次
                            $h = $points->hold(5, ['action' => 'ai_report', 'units' => 1, 'idempotency_key' => "rep-$i-$n"], 'ai-service');
                            $points->hold(5, ['action' => 'ai_report', 'units' => 1, 'idempotency_key' => "rep-$i-$n"], 'ai-service'); // 重发冻结
                            $points->settle(5, (int) $h['hold_id'], [], 'ai-service');
                            $points->settle(5, (int) $h['hold_id'], [], 'ai-service'); // 重发结算
                            break;
                        case 1: // page-service：页面助手 1 次 = 50 点，按老计量项预留，做成提交
                            $r = $usage->reserve(5, 'page_assist_runs', 1, 600, "pa-$i-$n", 'page-service');
                            $usage->commit(5, ['meter' => 'page_assist_runs', 'qty' => '1', 'reservation_id' => $r['reservation_id'], 'idempotency_key' => "pa-c-$i-$n"], 'page-service');
                            break;
                        default: // 文字识别：严格记账 5 点（不够就 402，不记）；一半失败退回
                            if ($n % 2 === 0) {
                                $usage->commit(5, ['meter' => 'ocr_calls', 'qty' => '1', 'strict' => true, 'idempotency_key' => "ocr-$i-$n"], 'ai-service');
                            } else {
                                $h = $points->hold(5, ['action' => 'ocr', 'units' => 1, 'idempotency_key' => "ocrh-$i-$n"], 'ai-service');
                                $points->cancel(5, (int) $h['hold_id']);
                            }
                    }
                } catch (BillingException $e) {
                    if ($e->errorCode !== 'QUOTA_EXCEEDED') {
                        throw $e;
                    }
                }
            }
        });

        $m = DB::table('usage_monthly')->where('company_id', 5)->where('meter_key', 'points')->first();
        $packUsed = (int) DB::table('pack_instances')->where('company_id', 5)->where('meter_key', 'points')->sum('used');
        $charged = -(float) DB::table('point_events')->where('company_id', 5)->where('kind', 'CHARGE')->sum('points');
        $ledger = (int) DB::table('usage_ledger')->where('company_id', 5)->where('meter_key', 'points')->sum('qty');
        // 不透支：套餐部分不超过 100，包不超过 400，没有「超出照记」
        $this->assertLessThanOrEqual(100, (int) $m->plan_used);
        $this->assertLessThanOrEqual(400, $packUsed);
        $this->assertSame(0, (int) DB::table('usage_ledger')->where('company_id', 5)->sum('overflow_qty'));
        // 账一致：流水扣的 = 账本记的 = 套餐 + 包
        $this->assertEquals($ledger, $charged);
        $this->assertSame($ledger, (int) $m->plan_used + $packUsed);
        // 没有残留冻结
        $this->assertSame(0, (int) $m->reserved);
        $this->assertSame(0, DB::table('reservations')->where('company_id', 5)->where('status', 'ACTIVE')->count());
        // 重试只扣一次：每笔结算一行账
        $settled = DB::table('usage_ledger')->where('company_id', 5)->where('idempotency_key', 'like', 'settle:%')->count();
        $this->assertSame($settled, DB::table('point_events')->where('company_id', 5)->where('kind', 'CHARGE')->where('action', 'ai_report')->count());
        fwrite(STDERR, sprintf("\n[points] 扣了 %d 点（套餐 %d + 包 %d），结算 %d 笔报告\n", $ledger, (int) $m->plan_used, $packUsed, $settled));
        // 余额全抢光了（500 点够不了 8×6 个动作）
        $this->assertGreaterThan(450, $ledger);
    }

    public function test_concurrent_same_key_holds_create_one_hold(): void
    {
        $this->setupCompany(6, 0);
        $this->fork(function (int $i): void {
            try {
                app(PointsService::class)->hold(6, ['action' => 'ai_build', 'units' => 10, 'idempotency_key' => 'same-build'], 'ai-service');
            } catch (BillingException) {
            }
        });
        $this->assertSame(1, DB::table('reservations')->where('company_id', 6)->where('idempotency_key', 'same-build')->count());
        $this->assertSame(20, (int) DB::table('usage_monthly')->where('company_id', 6)->where('meter_key', 'points')->value('reserved'));
        $this->assertSame(1, DB::table('point_events')->where('company_id', 6)->where('kind', 'HOLD')->count());
    }
}

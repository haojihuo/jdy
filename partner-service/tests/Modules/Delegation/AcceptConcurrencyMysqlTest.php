<?php

namespace Tests\Modules\Delegation;

use App\Modules\Delegation\Services\DelegationService;
use Illuminate\Support\Facades\DB;

/**
 * W4（F §5 第 23 条）：接受委托时「占权益 + 改状态」的 MySQL 真并发。
 * sqlite 没有行锁，默认跳过。在服务器临时库上跑（只用 /tmp/jdy2-b2-W4 与临时库 jdy2_tmp_b2_W4，跑完删库）：
 *   PARTNER_CONCURRENCY=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=jdy2_tmp_b2_W4 DB_USERNAME=… DB_PASSWORD=… \
 *     php vendor/bin/phpunit tests/Modules/Delegation/AcceptConcurrencyMysqlTest.php
 * 不能用 RefreshDatabase 的外层事务（子进程看不到未提交数据），改成 migrate:fresh 真提交；库名必须含 tmp。
 * 子进程继承父进程的 Http::fake（users / company / billing 假应答），各自重连 MySQL。
 */
final class AcceptConcurrencyMysqlTest extends DelegationTestCase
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

    private function limit(int $concurrent, int $staff = 20): void
    {
        $planId = DB::table('pt_plans')->where('code', 'SW_STD')->value('id');
        DB::table('pt_plan_entitlements')->where('plan_id', $planId)->where('key', 'p_concurrent_delegations')->update(['value' => $concurrent]);
        DB::table('pt_plan_entitlements')->where('plan_id', $planId)->where('key', 'p_delegation_staff')->update(['value' => $staff]);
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
                    // 状态冲突 / 超限是预期结果，其它异常打出来
                    if (! $e instanceof \App\Support\PartnerException) {
                        fwrite(STDERR, 'worker '.$i.': '.get_class($e).' '.$e->getMessage()."\n");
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

    private function acceptAs(int $id): void
    {
        $svc = app(DelegationService::class);
        $subject = app(\App\Modules\Core\Services\PartnerDirectory::class)->subject($this->partnerSid);
        $svc->accept($svc->find($id), $subject, 60, null, [['user_id' => 61, 'role' => 'lead']], true);
    }

    private function activeSlots(string $key, string $slotKey): int
    {
        return DB::table('pt_entitlement_slots')->where('subject_id', $this->partnerSid)->where('key', $key)->where('slot_key', $slotKey)->whereNull('released_at')->count();
    }

    private function used(string $key): int
    {
        return (int) DB::table('pt_entitlement_counters')->where('subject_id', $this->partnerSid)->where('key', $key)->value('used');
    }

    public function test_same_delegation_accepted_concurrently_only_once(): void
    {
        $this->limit(5);
        $id = $this->sent();
        $this->fork(fn () => $this->acceptAs($id));
        $this->assertSame('READY', $this->st($id));
        $this->assertSame(1, DB::table('dlg_events')->where('delegation_id', $id)->where('event', 'accepted')->count(), '只有一个接受成功');
        $this->assertSame(1, $this->activeSlots('p_concurrent_delegations', 'dlg:'.$id));
        $this->assertSame(1, $this->used('p_concurrent_delegations'), '输掉的并发接受不能多占，也不能把赢家的还掉');
        $this->assertSame(1, $this->used('p_delegation_staff'));
    }

    public function test_concurrent_accepts_never_exceed_limit(): void
    {
        $this->limit(3);
        $ids = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $ids[] = $this->sent();
        }
        $this->fork(fn (int $i) => $this->acceptAs($ids[$i]));
        $accepted = DB::table('dlg_delegations')->whereIn('id', $ids)->where('status', 'READY')->count();
        $this->assertSame(3, $accepted);
        $this->assertSame(5, DB::table('dlg_delegations')->whereIn('id', $ids)->where('status', 'PENDING_ACCEPT')->count());
        $this->assertSame(3, $this->used('p_concurrent_delegations'));
        $this->assertSame(3, DB::table('pt_entitlement_slots')->where('subject_id', $this->partnerSid)->where('key', 'p_concurrent_delegations')->whereNull('released_at')->count());
    }

    public function test_accept_racing_cancel_never_leaks_slots(): void
    {
        $this->limit(20);
        $ids = [];
        for ($i = 0; $i < self::WORKERS / 2; $i++) {
            $ids[] = $this->sent();
        }
        // 偶数号进程接受、奇数号进程取消同一张单
        $this->fork(function (int $i) use ($ids) {
            $id = $ids[intdiv($i, 2)];
            if ($i % 2 === 0) {
                $this->acceptAs($id);
            } else {
                $svc = app(DelegationService::class);
                $svc->cancel($svc->find($id), 50);
            }
        });
        $accepted = 0;
        foreach ($ids as $id) {
            $st = $this->st($id);
            $this->assertContains($st, ['READY', 'CANCELLED']);
            $this->assertSame($st === 'READY' ? 1 : 0, $this->activeSlots('p_concurrent_delegations', 'dlg:'.$id), "委托 {$id}（{$st}）的同时委托数占用不对");
            $accepted += $st === 'READY' ? 1 : 0;
        }
        $this->assertSame($accepted, $this->used('p_concurrent_delegations'));
        $this->assertSame($accepted > 0 ? 1 : 0, $this->used('p_delegation_staff'), '席位按人计：61 在任何在途委托里就占 1 个');
    }
}

<?php

namespace Tests\Modules\Govern;

use App\Modules\Govern\Services\GovernSwitch;
use Illuminate\Support\Facades\DB;

/** 真并发，只在 MySQL 上跑：同时批准、批准对撤回、批准对过期、同商品两张单、申诉对到期删除、两个定时任务、上架对暂停 */
final class RaceTest extends GovernCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('只在 MySQL + pcntl 上跑');
        }
        DB::commit();
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach (DB::select("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'migrations'") as $row) {
                DB::table($row->t)->delete();
            }
            DB::beginTransaction();
        }
        parent::tearDown();
    }

    /** @param list<callable> $fns 每个在自己的进程里同时跑；返回各自的结果 */
    private function race(array $fns): array
    {
        $f = tempnam(sys_get_temp_dir(), 'mktgov');
        $go = microtime(true) + 0.25;
        $pids = [];
        foreach ($fns as $i => $fn) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge();
                DB::reconnect();
                DB::select('select 1');
                usleep((int) max(0, ($go - microtime(true)) * 1e6));
                try {
                    $out = $fn();
                } catch (\Throwable $e) {
                    $out = get_class($e).': '.mb_substr($e->getMessage(), 0, 300);
                }
                file_put_contents($f, json_encode([$i, $out])."\n", FILE_APPEND | LOCK_EX);
                posix_kill(posix_getpid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $p) {
            pcntl_waitpid($p, $s);
        }
        DB::purge();
        DB::reconnect();
        $res = [];
        foreach (file($f) as $l) {
            [$i, $o] = json_decode($l, true);
            $res[$i] = $o;
        }
        unlink($f);
        ksort($res);
        $this->assertCount(count($fns), $res);

        return $res;
    }

    private function http(\Illuminate\Testing\TestResponse $r): string
    {
        return $r->status().' '.($r->json('data.status') ?? $r->json('code')).($r->status() >= 500 ? ' '.mb_substr((string) $r->getContent(), 0, 300) : '');
    }

    private function no5xx(array $res): void
    {
        foreach ($res as $x) {
            $this->assertDoesNotMatchRegularExpression('/^5|Exception|Error/', is_string($x) ? $x : json_encode($x));
        }
    }

    public function test_simultaneous_approvals_execute_once(): void
    {
        for ($n = 0; $n < 5; $n++) {
            $pid = $this->goods();
            $rid = $this->open($pid, 'PRODUCT_OFF_SHELF', ['level' => 'SEVERE']);
            $res = $this->race(array_map(fn ($u) => fn () => $this->http($this->ok($rid, $u)), range(901, 908)));
            $this->no5xx($res);
            $this->assertCount(1, array_filter($res, fn ($x) => $x === '200 EXECUTED'), json_encode($res));
            $this->assertSame([1, 1, 1], [DB::table('mkt_product_status_log')->where('product_id', $pid)->where('to', 'FORCE_DELISTED')->count(), DB::table('mkt_product_holds')->where('product_id', $pid)->count(),
                DB::table('mkt_notifications')->where('company_id', 70)->where('event', 'govern.product.disposed')->where('ref', 'like', '%'.$rid.'%')->count()]);
        }
    }

    public function test_approve_against_withdraw_and_reject(): void
    {
        for ($n = 0; $n < 8; $n++) {
            $pid = $this->goods();
            $rid = $this->open($pid, 'PRODUCT_PAUSE');
            $res = $this->race([fn () => $this->http($this->ok($rid)), fn () => $this->http($this->postJson(self::A."product-requests/{$rid}/withdraw", [], $this->admin())),
                fn () => $this->http($this->postJson(self::A."product-requests/{$rid}/reject", ['note' => '不同意'], $this->admin(902)))]);
            $this->no5xx($res);
            $this->assertCount(1, array_filter($res, fn ($x) => str_starts_with($x, '200')), json_encode($res));
            $st = $this->row('mkt_dual_reviews', $rid)->status;
            $this->assertSame($st === 'EXECUTED' ? 'PAUSED' : 'ON_SALE', $this->st($pid));
        }
    }

    public function test_approve_against_expiry(): void
    {
        for ($n = 0; $n < 6; $n++) {
            $pid = $this->goods();
            $rid = $this->open($pid, 'PRODUCT_PAUSE');
            DB::table('mkt_dual_reviews')->where('id', $rid)->update(['expires_at' => now()->addSeconds(1)->toDateTimeString()]);
            $res = $this->race([fn () => usleep(random_int(300000, 900000)) ?? $this->http($this->ok($rid)), fn () => usleep(random_int(300000, 900000)) ?? $this->sweep()['expired']]);
            $this->no5xx([$res[0]]);
            $st = $this->row('mkt_dual_reviews', $rid)->status;
            $this->assertContains($st, ['EXECUTED', 'EXPIRED']);
            $this->assertSame($st === 'EXECUTED' ? 'PAUSED' : 'ON_SALE', $this->st($pid));
        }
    }

    public function test_only_one_request_per_product(): void
    {
        for ($n = 0; $n < 5; $n++) {
            $pid = $this->goods();
            $acts = ['PRODUCT_PAUSE', 'PRODUCT_OFF_SHELF', 'PRODUCT_FORCE_DELETE'];
            $fns = array_map(fn ($i) => fn () => $this->http($this->ask($pid, $acts[$i % 3], [], 900 + $i)), range(0, 5));
            $fns[] = fn () => $this->http($this->postJson(self::A."products/{$pid}/force-delist", ['reason' => '侵权'], $this->admin(910)));
            $fns[] = fn () => $this->http($this->postJson(self::A."product-board/{$pid}/emergency-pause", ['reason_code' => 'MALWARE', 'reason' => '后门', 'follow_action' => 'PRODUCT_PAUSE'], $this->admin(911)));
            $res = $this->race($fns);
            $this->no5xx($res);
            $this->assertSame(1, DB::table('mkt_dual_reviews')->where('product_id', $pid)->where('status', 'PENDING')->count(), json_encode($res));
            $this->assertLessThanOrEqual(1, DB::table('mkt_product_holds')->where('product_id', $pid)->count());
        }
    }

    public function test_appeal_against_due_deletion(): void
    {
        GovernSwitch::set('delete_enabled', 'on', 't', 't');
        for ($n = 0; $n < 8; $n++) {
            $pid = $this->goods();
            $this->done($pid, 'PRODUCT_FORCE_DELETE');
            $h = $this->hold($pid, 'DELETE');
            GovernSwitch::set('delete_only_ids', (string) $pid, 't', 't');
            // 申诉期最后一刻提交，同时定时任务认为已经到期
            DB::table('mkt_product_holds')->where('id', $h->id)->update(['appeal_due_at' => now()->addMinute(), 'delete_due_at' => now()->subSecond()]);
            $res = $this->race([fn () => $this->http($this->postJson(self::P."holds/{$h->id}/appeals", ['kind' => 'APPEAL', 'content' => '我们有原创证明，请重新核对'], $this->gw(70))), fn () => $this->sweep(true)['deleted'], fn () => $this->sweep(true)['deleted']]);
            $this->no5xx([$res[0]]);
            $open = DB::table('mkt_product_appeals')->where('hold_id', $h->id)->where('status', 'OPEN')->count();
            $gone = $this->row('mkt_products', $pid)->deleted_at !== null;
            $this->assertSame(1, $open + (int) $gone, '有申诉就不删，删了就不能再申诉：'.json_encode($res));
            $this->assertLessThanOrEqual(1, $res[1] + $res[2]);
        }
    }

    public function test_two_sweeps_resume_once(): void
    {
        for ($n = 0; $n < 5; $n++) {
            $pid = $this->goods();
            $this->postJson(self::A."product-board/{$pid}/emergency-pause", ['reason_code' => 'MALWARE', 'reason' => '后门', 'follow_action' => 'PRODUCT_PAUSE'], $this->admin())->assertOk();
            DB::table('mkt_dual_reviews')->update(['expires_at' => now()->subSecond()]);
            DB::table('mkt_product_holds')->update(['until_at' => now()->subSecond()]);
            $this->race([fn () => $this->sweep(), fn () => $this->sweep(), fn () => $this->sweep()]);
            $this->assertSame('ON_SALE', $this->st($pid));
            $this->assertSame([1, 1], [DB::table('mkt_product_status_log')->where('product_id', $pid)->where('to', 'ON_SALE')->count(), DB::table('mkt_notifications')->where('event', 'govern.product.resumed')->where('company_id', 70)->where('ref', 'like', '%'.$this->hold($pid, 'EMERGENCY')->id.'%')->count()]);
        }
    }

    public function test_partner_unpublish_against_force_delist(): void
    {
        for ($n = 0; $n < 8; $n++) {
            $pid = $this->goods();
            $rid = $this->open($pid, 'PRODUCT_OFF_SHELF', ['level' => 'SEVERE']);
            $res = $this->race([fn () => $this->http($this->ok($rid, 901, ['ack_changes' => true])), fn () => $this->http($this->postJson(self::P."products/{$pid}/unpublish", [], $this->gw(70)))]);
            $this->no5xx($res);
            $this->assertSame(['EXECUTED', 'FORCE_DELISTED'], [$this->row('mkt_dual_reviews', $rid)->status, $this->st($pid)], json_encode($res));
        }
    }

    public function test_partner_publish_against_takedown(): void
    {
        for ($n = 0; $n < 8; $n++) {
            $pid = $this->goods(['status' => 'PAUSED']);
            $rid = $this->open($pid, 'PRODUCT_OFF_SHELF', ['level' => 'NONE']);
            $res = $this->race([fn () => $this->http($this->ok($rid, 901, ['ack_changes' => true])), fn () => $this->http($this->postJson(self::P."products/{$pid}/publish", [], $this->gw(70)))]);
            $this->no5xx($res);
            if ($this->row('mkt_dual_reviews', $rid)->status === 'EXECUTED') {
                $this->assertSame('OFF_SHELF', $this->st($pid), json_encode($res));
            }
        }
    }
}

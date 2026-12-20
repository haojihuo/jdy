<?php

namespace Tests\Concurrency;

use App\Modules\Core\Services\PartnerOrders;
use App\Modules\Flow\Runtime\Outbox;
use App\Modules\Flow\Runtime\PaymentService;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Flow\FlowTestCase;

/** 入驻流程的真并发（product/fix-handoff/M2.md §9）：付款、撤回、审核、建单应答撞在一起 */
final class FlowRaceTest extends FlowTestCase
{
    use RacesOnMysql;

    private function payment(string $no): object
    {
        return DB::table('pf_payments')->where('instance_id', $this->inst($no)->id)->orderByDesc('id')->first();
    }

    private function walletRefunds(): int
    {
        return $this->countCalls('POST /typed-wallets/refund-to-cash');
    }

    private function withdrawByApplicant(string $no): int
    {
        return $this->co('POST', "flow/applications/{$no}/withdraw", ['reason' => '不办了'])->status();
    }

    /** 自建缴费单没单号：通知和核对同时到，只入账一次、流程只往下走一步 */
    public function test_flow_payment_callback_and_sync_book_once(): void
    {
        $no = $this->startCustomPayment();
        $bo = (string) $this->payment($no)->order_no;
        DB::table('pf_payments')->where('id', $this->payment($no)->id)->update(['order_no' => null, 'status' => 'CREATING', 'created_at' => now()->subMinutes(5)]);
        $this->remote($bo, 'PAID');
        $cb = [fn () => $this->callbackOf($bo)];
        $sync = [fn () => [app(PaymentService::class)->sync()]];
        $res = $this->raceAll([$cb, $sync, $cb, $sync]);
        app(PaymentService::class)->sync();
        $this->assertSame([$bo, 'PAID'], [$this->payment($no)->order_no, $this->payment($no)->status], json_encode($res));
        $this->assertSame(1, DB::table('pf_events')->where('event_type', 'payment_paid')->count());
        $this->assertSame(1, DB::table('pf_node_runs')->where('instance_id', $this->inst($no)->id)->where('node_id', 'rv')->count());
        $this->assertSame(0, $this->walletRefunds());
    }

    /** 付款和撤回同时到：要么撤不了、照常往下走；要么撤了、钱退一次 */
    public function test_flow_payment_and_withdraw_together(): void
    {
        $no = $this->startCustomPayment();
        $bo = (string) $this->payment($no)->order_no;
        $this->remote($bo, 'PAID');
        $res = $this->raceAll([[fn () => $this->callbackOf($bo)], [fn () => $this->withdrawByApplicant($no)], [fn () => [app(PaymentService::class)->sync()]]]);
        // 撤回先成功、通知后到时，还靠补发和核对收尾
        $this->travel(7)->hours();
        $this->callbackOf($bo);
        app(Outbox::class)->dispatch();
        app(PaymentService::class)->sync();
        $this->assertSame('PAID', $this->payment($no)->status, json_encode($res));
        $withdrawn = $res[1] === '200';
        $this->assertSame($withdrawn ? 'withdrawn' : 'running', $this->inst($no)->status, json_encode($res));
        $this->assertSame($withdrawn ? 1 : 0, $this->walletRefunds());
    }

    /** 建单应答还没到就撤回：单号照样存下，两边都关 */
    public function test_flow_withdraw_while_create_reply_is_on_the_way(): void
    {
        $this->billingDown = true;
        $no = $this->startCustomPayment();
        $this->billingDown = false;
        $this->assertNull($this->payment($no)->order_no);
        DB::table('pf_outbox')->update(['next_at' => now()->subMinute()]);
        $this->createReplyDelay = 500;
        $res = $this->raceAll([[fn () => [app(Outbox::class)->dispatch()]], [fn () => $this->withdrawByApplicant($no), 250]]);
        $this->createReplyDelay = 0;
        $this->assertSame('200', $res[1], json_encode($res));
        $this->travel(7)->hours();
        app(Outbox::class)->dispatch();
        app(PaymentService::class)->sync();
        $this->assertCount(1, $this->billing()['orders']);
        $bo = (string) array_key_first($this->billing()['orders']);
        $this->assertSame([$bo, 'CLOSED'], [$this->payment($no)->order_no, $this->payment($no)->status]);
        $this->assertSame('CLOSED', $this->remoteStatus($bo));
    }

    /** 撤回和审核同时发生：只有一个最终结果，身份和流程一致，不留能付的单 */
    public function test_withdraw_and_review_together(): void
    {
        foreach (['approve', 'reject'] as $n => $action) {
            foreach ([[0, 0], [0, 30], [30, 0]] as $k => [$d1, $d2]) {
                $company = 1100 + $n * 10 + $k;
                $this->metrics->set($company, ['cert_passed' => true, 'login_days_streak' => 40, 'cube_systems' => 3, 'admin_realname' => true]);
                [$mid, $i] = $this->apply('SW_CERT', $company);
                $no = (string) $i->instance_no;
                foreach ([$this->profileData(), $this->filesData()] as $data) {
                    $run = $this->currentRun($no);
                    $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/submit", ['data' => $data, 'rev' => (int) $run->rev], $company)->assertOk();
                }
                $run = $this->currentRun($no);
                $task = DB::table('pf_tasks')->where('node_run_id', $run->id)->where('status', 'pending')->orderBy('id')->first();
                $this->adm('POST', "tasks/{$task->id}/claim")->assertOk();
                $res = $this->raceAll([
                    [fn () => $this->adm('POST', "tasks/{$task->id}/actions", ['action' => $action, 'comment' => '意见', 'rev' => (int) $run->rev])->status(), $d1],
                    [fn () => $this->co('POST', "flow/applications/{$no}/withdraw", ['reason' => '不办了'], $company)->status(), $d2],
                ]);
                $this->assertContains($res[0], ['200', '409'], json_encode($res));
                $this->assertContains($res[1], ['200', '409'], json_encode($res));
                $this->assertContains('200', $res, json_encode($res));
                $end = $res[1] === '200' ? 'withdrawn' : 'rejected';
                $this->assertSame($end, $this->inst($no)->status, $action.json_encode($res));
                $this->assertSame(strtoupper($end), $this->mstatus($mid), $action.json_encode($res));
                $this->assertSame(1, DB::table('pf_events')->where('instance_id', $i->id)->where('event_type', 'ended')->count());
                $this->assertSame(0, DB::table('pf_tasks')->where('instance_id', $i->id)->where('status', 'pending')->count());
                DB::table('pt_billing_orders')->where('ref_id', (string) $mid)->update(['updated_at' => now()->subHours(7)]);
                app(PartnerOrders::class)->poll();
                foreach ($this->billing()['orders'] as $o) {
                    $this->assertNotSame('PENDING', $o['status'], json_encode([$res, $o]));
                }
            }
        }
    }
}

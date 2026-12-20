<?php

namespace Tests\Modules\Flow;

use App\Modules\Flow\Runtime\PaymentService;
use Illuminate\Support\Facades\DB;

/** 运行时规则：只补差缴费、超时动作、双人干预、乐观锁、幂等、续费 / 升级事件 */
class RuntimeRulesTest extends FlowTestCase
{
    /** 建一个用「自建订单」的资料变更类流程：表单 → 缴费（固定 100 元）→ 审核 → 通过（审核可退回到表单） */
    private function customPayFlow(): void
    {
        $this->adm('POST', 'flows', ['flow_code' => 'T_PAY', 'name' => '测试缴费', 'purpose' => 'reactivate'])->assertStatus(201);
        $graph = ['nodes' => [
            ['id' => 'start', 'type' => 'start', 'name' => '开始'],
            ['id' => 'f', 'type' => 'form', 'name' => '原因', 'config' => ['fields' => [['id' => 'r', 'code' => 'r', 'label' => '原因', 'type' => 'input_text', 'required' => true]]]],
            ['id' => 'pay', 'type' => 'payment', 'name' => '缴费', 'config' => ['fee_source' => 'custom', 'items' => [['fee_kind' => 'other', 'name' => '恢复费', 'amount' => ['source' => 'fixed', 'cents' => 10000]]]]],
            ['id' => 'rv', 'type' => 'review', 'name' => '审核', 'config' => ['post_code' => 'PARTNER_REVIEW', 'mode' => 'any', 'timeout_action' => 'auto_reject', 'sla_hours' => 1]],
            ['id' => 'end', 'type' => 'end_pass', 'name' => '通过'],
        ], 'edges' => [
            ['source' => 'start', 'target' => 'f'], ['source' => 'f', 'target' => 'pay'], ['source' => 'pay', 'target' => 'rv', 'port' => 'paid'],
            ['source' => 'rv', 'target' => 'end', 'port' => 'pass'],
        ]];
        $this->adm('PUT', 'flows/T_PAY/draft', ['graph' => $graph])->assertOk();
        $this->adm('POST', 'flows/T_PAY/publish')->assertOk();
        $this->adm('PUT', 'bindings', ['items' => [['role_type_code' => 'SW_SP', 'purpose' => 'reactivate', 'flow_code' => 'T_PAY']]])->assertOk();
    }

    private function startReactivate(): string
    {
        $mid = $this->activeMembership(self::CO);
        DB::table('pt_memberships')->where('id', $mid)->update(['status' => 'SUSPENDED']);
        $r = $this->co('POST', 'flow/applications', ['purpose' => 'reactivate', 'role_type_code' => 'SW_SP', 'membership_id' => $mid])->assertStatus(201);

        return (string) $r->json('data.instance_no');
    }

    public function test_payment_only_charges_difference_after_return(): void
    {
        $this->customPayFlow();
        $no = $this->startReactivate();
        $this->submitCurrent($no, ['values' => ['r' => '恢复']])->assertOk();
        $pay = DB::table('pf_payments')->where('instance_id', $this->inst($no)->id)->first();
        app(\App\Modules\Flow\Runtime\Outbox::class)->dispatch();
        $pay = DB::table('pf_payments')->where('id', $pay->id)->first();
        $this->assertSame('PENDING', $pay->status);
        $this->assertSame(10000, (int) $pay->amount_cents);
        $this->assertTrue(app(PaymentService::class)->onPaid(['order_no' => $pay->order_no, 'status' => 'PAID']));
        $this->assertSame('review', $this->currentRun($no)->node_type);

        // 审核退回到表单，再次提交后经过缴费节点：已付 ≥ 应付，不再建单
        $this->review($no, 'return', ['target_node_id' => 'f', 'comment' => '补充'])->assertOk();
        $this->submitCurrent($no, ['values' => ['r' => '恢复2']])->assertOk();
        $this->assertSame(1, DB::table('pf_payments')->where('instance_id', $this->inst($no)->id)->count());
        $payRun = DB::table('pf_node_runs')->where('instance_id', $this->inst($no)->id)->where('node_id', 'pay')->orderByDesc('id')->first();
        $this->assertTrue(json_decode($payRun->data, true)['already_paid']);
        $this->assertSame('review', $this->currentRun($no)->node_type);

        // 重复到账回调幂等
        $this->assertFalse(app(PaymentService::class)->onPaid(['order_no' => $pay->order_no, 'status' => 'PAID']));
    }

    public function test_payment_partial_difference_creates_order_for_gap_only(): void
    {
        $this->customPayFlow();
        $no = $this->startReactivate();
        $this->submitCurrent($no, ['values' => ['r' => '恢复']])->assertOk();
        $i = $this->inst($no);
        $first = DB::table('pf_payments')->where('instance_id', $i->id)->first();
        // 已付 60 元（模拟早先的部分支付），关掉本单后重新进入缴费：只对差额 40 元建单
        DB::table('pf_payments')->where('id', $first->id)->update(['status' => 'PAID', 'lines' => json_encode([['kind' => 'other', 'name' => '恢复费', 'amount_cents' => 6000]]), 'amount_cents' => 6000, 'paid_cents' => 6000]);
        $this->engine()->tx(function () use ($no) {
            $inst = $this->engine()->lock($this->inst($no)->id);
            $this->engine()->returnTo($inst, (int) $inst->current_run_id, 'f', '测试', ['type' => 'platform', 'id' => 901]);
        });
        $this->submitCurrent($no, ['values' => ['r' => '恢复']])->assertOk();
        $second = DB::table('pf_payments')->where('instance_id', $i->id)->orderByDesc('id')->first();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(4000, (int) $second->amount_cents);
    }

    public function test_review_timeout_auto_reject_and_enterprise_timeout_close(): void
    {
        $this->customPayFlow();
        $no = $this->startReactivate();
        $this->submitCurrent($no, ['values' => ['r' => '恢复']])->assertOk();
        $pay = DB::table('pf_payments')->where('instance_id', $this->inst($no)->id)->first();
        app(PaymentService::class)->onPaid(['ref_id' => $pay->id, 'status' => 'PAID']);
        $this->travel(2)->hours();
        $this->tick();
        $this->assertSame('rejected', $this->inst($no)->status);
        // 失败结束：自建单按退款策略退（other 类转人工）
        $this->assertSame('MANUAL_REQUIRED', DB::table('pf_payments')->where('id', $pay->id)->value('refund_status'));

        // 企业节点超时（默认关闭申请）
        [$mid, $i] = $this->apply('SW_CERT', self::OTHER);
        $this->travel(15)->days();
        $this->tick();
        $this->assertSame('expired', $this->inst($i->instance_no)->status);
        $this->assertSame('REJECTED', $this->mstatus($mid));
    }

    public function test_payment_timeout_closes_order_and_expires(): void
    {
        [$mid, $no] = $this->toPayment();
        $this->assertSame('payment', $this->currentRun($no)->node_type);
        $this->travel(73)->hours();
        $this->tick();
        $this->assertSame('expired', $this->inst($no)->status);
        $this->assertSame('CLOSED', DB::table('pf_payments')->where('instance_id', $this->inst($no)->id)->value('status'));
        $this->assertSame('REJECTED', $this->mstatus($mid));
    }

    public function test_dual_review_intervention(): void
    {
        [$mid, $no] = $this->toPayment();
        // 跳过缴费需要双人：发起人自己复核被拒
        $r = $this->adm('POST', "instances/{$no}/intervene", ['op' => 'skip', 'reason' => '线下已付'], 901)->assertOk();
        $r->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.dual_review', true);
        $id = (int) $r->json('data.intervention_id');
        $this->adm('POST', "interventions/{$id}/approve", [], 901)->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame('payment', $this->currentRun($no)->node_type);
        $this->adm('POST', "interventions/{$id}/approve", ['comment' => '核实'], 902)->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        // 免缴：A 凭 payment_waived 开通
        $this->assertSame('approved', $this->inst($no)->status);
        $this->assertSame('ACTIVE', $this->mstatus($mid));
    }

    public function test_terminate_needs_second_admin_and_rejects_membership(): void
    {
        [$mid, $i] = $this->apply();
        $r = $this->adm('POST', "instances/{$i->instance_no}/intervene", ['op' => 'terminate', 'reason' => '违规'], 901)->assertOk();
        $this->assertSame('draft', $this->inst($i->instance_no)->status);
        $this->adm('POST', 'interventions/'.$r->json('data.intervention_id').'/approve', [], 902)->assertOk();
        $this->assertSame('terminated', $this->inst($i->instance_no)->status);
        $this->assertSame('REJECTED', $this->mstatus($mid));
    }

    public function test_optimistic_lock_and_idempotency(): void
    {
        [, $i] = $this->apply();
        $no = $i->instance_no;
        $run = $this->currentRun($no);
        // 两人基于同一 rev：先暂存（rev+1），另一人用旧 rev 提交 → 409 STALE_REV
        $this->co('PUT', "flow/applications/{$no}/nodes/{$run->id}/draft", ['data' => ['values' => ['regions' => '杭']], 'rev' => (int) $run->rev])->assertOk();
        $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/submit", ['data' => $this->profileData(), 'rev' => (int) $run->rev])
            ->assertStatus(409)->assertJsonPath('data.state', 'STALE_REV');
        // 同一 Idempotency-Key 重复提交：只推进一次，返回首次结果
        $h = ['Idempotency-Key' => 'k-1'];
        $a = $this->submitCurrent($no, $this->profileData(), $h)->assertOk();
        $b = $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/submit", ['data' => $this->profileData(), 'rev' => 1], self::CO, 10, 'super_admin', $h)->assertOk();
        $this->assertSame($a->json(), $b->json());
        $this->assertSame(1, DB::table('pf_node_runs')->where('instance_id', $i->id)->where('node_id', 'files')->count());
        // 再提交已完成的节点 → 409
        $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/submit", ['data' => $this->profileData(), 'rev' => 99])->assertStatus(409);
    }

    public function test_task_claim_is_exclusive(): void
    {
        [, $no] = $this->toPayment();
        [, $i] = $this->apply('SW_CERT', self::OTHER);
        $this->co('POST', "flow/applications/{$i->instance_no}/nodes/{$this->currentRun($i->instance_no)->id}/submit", ['data' => $this->profileData(), 'rev' => 0], self::OTHER)->assertOk();
        $run = $this->currentRun($i->instance_no);
        $this->co('POST', "flow/applications/{$i->instance_no}/nodes/{$run->id}/submit", ['data' => $this->filesData(), 'rev' => (int) $run->rev], self::OTHER)->assertOk();
        $task = DB::table('pf_tasks')->where('instance_id', $i->id)->where('status', 'pending')->first();
        $this->adm('POST', "tasks/{$task->id}/claim", [], 901)->assertOk();
        $this->adm('POST', "tasks/{$task->id}/claim", [], 902)->assertStatus(409);
        $this->adm('POST', "tasks/{$task->id}/actions", ['action' => 'approve', 'comment' => 'ok'], 902)->assertStatus(403);
        // 驳回 / 退回必须写意见
        $this->adm('POST', "tasks/{$task->id}/actions", ['action' => 'reject', 'comment' => ''], 901)->assertStatus(422);
    }

    public function test_renewal_due_starts_renew_flow_and_payment_uses_core_order(): void
    {
        $mid = $this->activeMembership(self::CO, 'SW_SP', 'SW_CERT');
        DB::table('pt_memberships')->where('id', $mid)->update(['expires_at' => now()->addDays(20)]);
        $m = app(\App\Modules\Core\Services\PartnerLifecycle::class)->get($mid);
        \App\Modules\Core\Events\PartnerEvents::emit('membership.renewal_due', app(\App\Modules\Core\Services\PartnerLifecycle::class)->common($m) + ['renew_flow_code' => 'RENEW_DEFAULT', 'days_left' => 20], 'membership.renewal_due:'.$mid.':t');
        $i = DB::table('pf_instances')->where('membership_id', $mid)->where('purpose', 'renew')->first();
        $this->assertNotNull($i);
        $this->assertSame('running', $i->status);
        $pay = DB::table('pf_payments')->where('instance_id', $i->id)->first();
        $this->assertSame('core', $pay->source);
        $this->pay($pay->order_no);
        $this->assertSame('approved', $this->inst($i->instance_no)->status);
        // 重复事件不重复建实例
        \App\Modules\Core\Events\PartnerEvents::emit('membership.renewal_due', ['membership_id' => $mid, 'renew_flow_code' => 'RENEW_DEFAULT'] + app(\App\Modules\Core\Services\PartnerLifecycle::class)->common($m), 'membership.renewal_due:'.$mid.':t');
        $this->assertSame(1, DB::table('pf_instances')->where('membership_id', $mid)->where('purpose', 'renew')->count());
    }

    public function test_upgrade_requested_runs_upgrade_flow(): void
    {
        $mid = $this->activeMembership(self::CO, 'SW_SP', 'SW_STD');
        DB::table('pt_plans')->where('code', 'SW_CERT')->update(['upgrade_flow_code' => 'UPGRADE_DEFAULT']);
        $up = $this->co('POST', "memberships/{$mid}/upgrade", ['to_plan_code' => 'SW_CERT']);
        $this->assertSame(200, $up->status(), (string) $up->getContent());
        $i = DB::table('pf_instances')->where('membership_id', $mid)->where('purpose', 'upgrade')->first();
        $this->assertNotNull($i, '升级事件应建流程实例');
        $this->review($i->instance_no)->assertOk();
        $pay = DB::table('pf_payments')->where('instance_id', $i->id)->first();
        if ($pay !== null && $pay->status === 'PENDING') {
            $this->pay($pay->order_no);
        }
        $this->assertSame('approved', $this->inst($i->instance_no)->status);
        $this->assertSame('SW_CERT', DB::table('pt_memberships')->where('id', $mid)->value('plan_code'));
    }
}

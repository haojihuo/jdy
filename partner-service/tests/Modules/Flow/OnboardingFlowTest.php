<?php

namespace Tests\Modules\Flow;

use Illuminate\Support\Facades\DB;

/** 入驻主链路：A 的申请入口 → B 建实例 → 表单 / 上传 / 审核 / 缴费（A 的订单）→ A 开通 */
class OnboardingFlowTest extends FlowTestCase
{
    public function test_full_onboarding_activates_membership(): void
    {
        $this->wallets['DEPOSIT'] = 0; // 保证金钱包为空：缴费单 = 年费 9800 + 保证金 5000
        [$mid, $i] = $this->apply();
        $this->assertNotNull($i, 'membership.applied 后应自动建流程实例');
        $this->assertSame('SW_CERT_JOIN', $i->flow_code);
        $this->assertSame('draft', $i->status);
        $this->assertSame('ONBOARDING', $this->mstatus($mid));
        $no = $i->instance_no;

        $this->co('GET', "flow/by-membership/{$mid}")->assertOk()->assertJsonPath('data.instance_no', $no)->assertJsonPath('data.current.type', 'form');
        $this->submitCurrent($no, $this->profileData())->assertOk()->assertJsonPath('data.status', 'running');
        $this->submitCurrent($no, $this->filesData())->assertOk();
        $this->assertSame('review', $this->currentRun($no)->node_type);
        $this->review($no)->assertOk();

        // 缴费节点：用 A 的入驻缴费单（年费 9800 + 保证金 5000）
        $run = $this->currentRun($no);
        $this->assertSame('payment', $run->node_type);
        $p = $this->co('GET', "flow/applications/{$no}/nodes/{$run->id}/payment")->assertOk();
        $this->assertSame('core', $p->json('data.source'));
        $orderNo = (string) $p->json('data.current.order_no');
        $this->assertNotSame('', $orderNo);
        $this->assertSame(1480000, (int) $p->json('data.current.amount_cents'));

        $this->pay($orderNo);
        $this->assertSame('approved', $this->inst($no)->status);
        $this->assertSame('ACTIVE', $this->mstatus($mid));
    }

    public function test_threshold_is_forced_at_apply_and_frozen_into_instance(): void
    {
        $this->metrics->set(self::CO, ['login_days_streak' => 3]);
        $r = $this->co('POST', 'memberships', ['role_type_code' => 'SW_SP', 'plan_code' => 'SW_CERT']);
        $r->assertStatus(412)->assertJsonPath('code', 'ELIGIBILITY_NOT_MET');
        $this->assertContains('login_days_streak', array_column((array) $r->json('data.items'), 'key'));
        $this->assertTrue(collect($this->metrics->calls)->contains(fn ($c) => $c['key'] === 'login_days_streak' && $c['force']), '申请时必须强制重算');
        $this->assertSame(0, DB::table('pt_memberships')->count());

        $this->metrics->set(self::CO, ['login_days_streak' => 30]);
        [, $i] = $this->apply();
        $snap = json_decode($i->threshold_snapshot, true);
        $this->assertTrue($snap['passed']);
        $streak = collect($snap['items'])->firstWhere('key', 'login_days_streak');
        $this->assertSame(30, $streak['actual']);
        // 之后指标变化不影响已冻结的门槛
        $this->metrics->set(self::CO, ['login_days_streak' => 0]);
        $this->co('GET', "flow/applications/{$i->instance_no}")->assertOk()
            ->assertJsonPath('data.threshold.passed', true);
        $this->assertSame($i->threshold_snapshot, $this->inst($i->instance_no)->threshold_snapshot);
    }

    public function test_enterprise_eligibility_progress_shape(): void
    {
        $this->metrics->set(self::CO, ['cube_systems' => '__na__']);
        $r = $this->co('GET', 'flow/eligibility?role_type_code=SW_SP&plan_code=SW_CERT')->assertOk();
        $r->assertJsonPath('data.set_code', 'TH_SW_CERT')->assertJsonPath('data.passed', false);
        $item = collect($r->json('data.items'))->firstWhere('key', 'cube_systems');
        foreach (['passed', 'actual', 'required', 'guide_url', 'available'] as $k) {
            $this->assertArrayHasKey($k, $item);
        }
        $this->assertFalse($item['available']);
    }

    public function test_return_keeps_previous_data_and_prefills(): void
    {
        [, $i] = $this->apply();
        $no = $i->instance_no;
        $this->submitCurrent($no, $this->profileData())->assertOk();
        $this->submitCurrent($no, $this->filesData(1))->assertOk();
        $filesRun = DB::table('pf_node_runs')->where('instance_id', $i->id)->where('node_id', 'files')->first();
        $this->review($no, 'return', ['target_node_id' => 'files', 'comment' => '执照不清晰'])->assertOk();

        $run = $this->currentRun($no);
        $this->assertSame('files', $run->node_id);
        $this->assertSame(2, (int) $run->attempt);
        // 旧运行数据保留（superseded），新运行带退回提示和预填
        $old = DB::table('pf_node_runs')->where('id', $filesRun->id)->first();
        $this->assertSame('superseded', $old->status);
        $this->assertSame('f1', json_decode($old->data, true)['slots']['license'][0]['id']);
        $page = $this->co('GET', "flow/applications/{$no}/nodes/{$run->id}")->assertOk();
        $page->assertJsonPath('data.notice.reason', '执照不清晰')->assertJsonPath('data.prefill.source', 'previous')
            ->assertJsonPath('data.prefill.data.slots.license.0.id', 'f1');
        // 表单节点的数据也还在
        $this->assertNotNull(DB::table('pf_node_runs')->where('instance_id', $i->id)->where('node_id', 'profile')->value('data'));
    }

    public function test_withdraw_before_payment_withdraws_membership(): void
    {
        [$mid, $i] = $this->apply();
        $this->co('POST', "flow/applications/{$i->instance_no}/withdraw", ['reason' => '不做了'])->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->assertSame('WITHDRAWN', $this->mstatus($mid));
    }

    public function test_withdraw_in_core_ends_flow_instance(): void
    {
        [$mid, $i] = $this->apply();
        $this->co('POST', "memberships/{$mid}/withdraw", ['reason' => '在身份页撤回'])->assertOk();
        $this->assertSame('withdrawn', $this->inst($i->instance_no)->status);
    }

    public function test_reject_sets_cooldown_and_blocks_reapply(): void
    {
        [$mid, $i] = $this->apply();
        $this->submitCurrent($i->instance_no, $this->profileData())->assertOk();
        $this->submitCurrent($i->instance_no, $this->filesData())->assertOk();
        $this->review($i->instance_no, 'reject', ['comment' => '资料不符'])->assertOk();
        $this->assertSame('rejected', $this->inst($i->instance_no)->status);
        $this->assertNotNull($this->inst($i->instance_no)->cooldown_until);
        $this->assertSame('REJECTED', $this->mstatus($mid));
        $this->co('POST', 'memberships', ['role_type_code' => 'SW_SP', 'plan_code' => 'SW_CERT'])->assertStatus(409)->assertJsonPath('code', 'COOLDOWN');
    }

    public function test_exit_flow_starts_exit_settlement(): void
    {
        $mid = $this->activeMembership(self::CO, 'SW_SP', 'SW_CERT');
        $this->co('POST', "memberships/{$mid}/exit", ['reason' => '业务调整'])->assertOk();
        $i = DB::table('pf_instances')->where('membership_id', $mid)->where('purpose', 'exit')->first();
        $this->assertNotNull($i);
        $this->assertSame('EXIT_DEFAULT', $i->flow_code);
        $this->submitCurrent($i->instance_no, ['values' => ['reason' => '业务调整']])->assertOk();
        $this->review($i->instance_no)->assertOk();
        $this->assertSame('approved', $this->inst($i->instance_no)->status);
        $this->assertContains($this->mstatus($mid), ['EXITING', 'EXITED']);
    }

    public function test_natural_person_channel_skips_threshold(): void
    {
        // 自然人没有企业：企业类指标对它一律不可用，若按兜底门槛 TH_CHANNEL 求值必然不满足
        $r = $this->co('POST', 'memberships', ['role_type_code' => 'CHANNEL', 'plan_code' => 'CHANNEL_STD', 'subject_type' => 'NATURAL_PERSON', 'display_name' => '张三'], self::CO, 10, 'employee');
        $this->assertSame(201, $r->status(), (string) $r->getContent());
        $mid = (int) $r->json('data.membership.id');
        $i = DB::table('pf_instances')->where('membership_id', $mid)->first();
        $this->assertNotNull($i, 'threshold_skipped=true 时应照常建流程实例');
        $this->assertSame(0, (int) $i->company_id);
        $this->assertNull(json_decode((string) $i->threshold_snapshot, true));
        $this->assertNotContains('admin_realname', array_column($this->metrics->calls, 'key'));
        $this->assertSame('ONBOARDING', $this->mstatus($mid));
        // 本人可见；同企业的其他人看不到
        $this->co('GET', "flow/applications/{$i->instance_no}", [], self::CO, 10, 'employee')->assertOk();
        $this->co('GET', "flow/applications/{$i->instance_no}", [], self::CO, 12, 'super_admin')->assertStatus(404);
    }

    public function test_standard_plan_free_flow(): void
    {
        $this->fillAgreements();
        [$mid, $i] = $this->apply('SW_STD');
        $this->assertSame('SW_STD_JOIN', $i->flow_code);
        $run = $this->currentRun($i->instance_no);
        DB::table('pf_node_runs')->where('id', $run->id)->update(['entered_at' => now()->subMinute()]);
        $this->submitCurrent($i->instance_no, ['checked' => ['truthful'], 'agreement_accepted' => true])->assertOk();
        $this->assertSame('approved', $this->inst($i->instance_no)->status);
        $this->assertSame('ACTIVE', $this->mstatus($mid));
    }
}

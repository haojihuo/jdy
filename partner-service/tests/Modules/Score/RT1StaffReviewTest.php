<?php

namespace Tests\Modules\Score;

use App\Modules\Core\Services\BillingClient;
use App\Modules\Core\Services\DualReview;
use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Flow\Runtime\Interventions;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Score\Services\Appeals;
use App\Modules\Score\Services\PenaltyBills;
use App\Modules\Score\Services\Rules;
use App\Modules\Score\Services\ScoreEvents;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Jdy2\OpsClient\SameStaff;

/** RT1：任何一方查不到员工身份、对照表没有 / 坏了 / 过期，伙伴中心的双审一律拒绝，不退回按账号比。901 发起、903 审核。 */
class RT1StaffReviewTest extends ScoreTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->reviewPostMembers([901, 903]);
    }

    private function no(callable $f, string $why): void
    {
        try {
            $f();
        } catch (PartnerException|FlowException $e) {
            $this->assertContains($e->errorCode, self::STAFF_REFUSED, $why.' '.$e->getMessage());

            return;
        }
        $this->fail($why.'：应该拒绝');
    }

    private function bill(array $x = []): string
    {
        static $n = 0;
        $mid = $this->activeMembership(2500 + ++$n);
        DB::table('ps_penalty_bills')->insert($x + ['bill_no' => 'PB-RT'.$n, 'subject_id' => $this->subjectId($mid), 'company_id' => 2500 + $n, 'amount_cents' => 100, 'violation_type' => 'FAKE_INFO',
            'description' => 'x', 'billing_no' => 'PN'.$n, 'created_by' => 901, 'status' => 'PENDING_REVIEW', 'created_at' => now(), 'updated_at' => now()]);

        return 'PB-RT'.$n;
    }

    /** 审核单：普通动作、资金动作、系统发起的资金动作（两位审核人都要登记） */
    public function test_review_tickets(): void
    {
        $ran = 0;
        foreach (['UNFLAG', 'WALLET_REFUND'] as $a) {
            DualReview::executor($a, function () use (&$ran): array {
                $ran++;

                return [];
            });
        }
        $go = fn (int $id, int $u) => $this->postJson("/api/v1/partner/admin/reviews/{$id}/approve", [], $this->admin($u));
        foreach (['UNFLAG', 'WALLET_REFUND'] as $a) {
            $id = DualReview::system($a, 'company', '5', ['company_id' => 5], '测试', 901);
            $this->eachBadStaffMap(901, 903, fn (string $why) => $this->assertStaffRefused($go($id, 903), $a.'：'.$why));
            $this->assertSame('PENDING', DB::table('pt_admin_requests')->where('id', $id)->value('status'));
            $this->ok($go($id, 903));
        }
        $this->assertSame(2, $ran);
        $id = DualReview::system('WALLET_REFUND', 'company', '6', ['company_id' => 6], '系统发起');
        $this->eachBadStaffMap(0, 901, fn (string $why) => $this->assertStaffRefused($go($id, 901), '第一位：'.$why));
        $this->ok($go($id, 901));
        $this->eachBadStaffMap(901, 903, fn (string $why) => $this->assertStaffRefused($go($id, 903), '第二位：'.$why));
        $this->assertSame(2, $ran);
        $this->ok($go($id, 903));
        $this->assertSame(3, $ran);
        // 查不到发起人的旧单子可以直接驳回收尾
        $id = DualReview::system('UNFLAG', 'company', '7', [], '旧单', 8888);
        SameStaff::useMap([903 => 1]);
        $this->assertStaffRefused($go($id, 903), '旧单');
        $this->postJson("/api/v1/partner/admin/reviews/{$id}/reject", ['note' => 'x'], $this->admin(903))->assertOk();
        // 发起时就拦
        $mid = $this->activeMembership(2499);
        $this->eachBadStaffMap(0, 901, function (string $why) use ($mid): void {
            $r = \Illuminate\Http\Request::create('/');
            $r->attributes->set('user_id', 901);
            $this->no(fn () => app(DualReview::class)->request($r, 'UNFLAG', 'membership', (string) $mid, [], '原因'), $why);
        });
        $this->assertSame(0, DB::table('pt_admin_requests')->where('target_type', 'membership')->count());
    }

    public function test_score_model_suggestion_and_appeal(): void
    {
        $mid = $this->activeMembership(2401);
        $sid = $this->subjectId($mid);
        $ev = app(ScoreEvents::class);
        $this->eachBadStaffMap(0, 901, fn (string $why) => $this->no(fn () => $ev->manual($mid, 5, '加分', 901), '手工加分：'.$why));
        $e = (int) $ev->manual($mid, 5, '加分', 901)->id;
        $this->eachBadStaffMap(901, 903, fn (string $why) => $this->no(fn () => $ev->approve($e, 903), '批准加分：'.$why));
        $this->assertSame('PENDING_APPROVAL', DB::table('ps_score_events')->where('id', $e)->value('status'));
        $ev->approve($e, 903);

        DB::table('ps_appeals')->insert(['appeal_no' => 'AP-RT1', 'subject_id' => $sid, 'target_type' => 'SCORE_EVENT', 'target_id' => (string) $e, 'reason' => 'x', 'status' => 'PENDING', 'original_operator_id' => 901, 'created_at' => now(), 'updated_at' => now()]);
        $this->eachBadStaffMap(901, 903, fn (string $why) => $this->no(fn () => app(Appeals::class)->decide('AP-RT1', 903, 'REJECTED', 'x'), '申诉：'.$why));
        $this->assertSame('PENDING', DB::table('ps_appeals')->where('appeal_no', 'AP-RT1')->value('status'));
        // 系统作出的处理：没有原处理人，只查复核人
        DB::table('ps_appeals')->where('appeal_no', 'AP-RT1')->update(['original_operator_id' => null]);
        $this->eachBadStaffMap(0, 903, fn (string $why) => $this->no(fn () => app(Appeals::class)->decide('AP-RT1', 903, 'REJECTED', 'x'), '系统处罚的申诉：'.$why));
        $this->assertSame('REJECTED', app(Appeals::class)->decide('AP-RT1', 903, 'REJECTED', 'x')->status);

        $md = DB::table('ps_models')->insertGetId(['role_type_code' => 'SW_SP', 'version' => 99, 'status' => 'PENDING_APPROVAL', 'config' => '{}', 'published_by' => 901, 'created_at' => now(), 'updated_at' => now()]);
        $this->eachBadStaffMap(901, 903, fn (string $why) => $this->assertStaffRefused($this->postJson("/api/v1/partner/admin/score/models/{$md}/approve", [], $this->admin(903)), '评分模型：'.$why));
        $this->assertSame('PENDING_APPROVAL', DB::table('ps_models')->where('id', $md)->value('status'));

        $this->endShadow();
        $rule = DB::table('ps_penalty_rules')->where('action', 'FORCE_EXIT')->value('code');
        $s = DB::table('ps_suggestions')->insertGetId(['rule_code' => $rule, 'subject_id' => $sid, 'membership_id' => $mid, 'trigger' => 'x', 'mode' => 'CONFIRM', 'action' => 'FORCE_EXIT', 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
        $this->eachBadStaffMap(0, 901, fn (string $why) => $this->no(fn () => app(Rules::class)->confirm($s, 901, null), '清退第一人：'.$why));
        $this->assertSame('CONFIRMED', app(Rules::class)->confirm($s, 901, null)->status);
        $this->eachBadStaffMap(901, 903, fn (string $why) => $this->no(fn () => app(Rules::class)->confirm($s, 903, null), '清退第二人：'.$why));
        $this->assertSame('CONFIRMED', DB::table('ps_suggestions')->where('id', $s)->value('status'));
    }

    public function test_penalty_bills(): void
    {
        $svc = app(PenaltyBills::class);
        $a = $this->bill();
        $c = $this->bill(['status' => 'CANCEL_PENDING', 'prev_status' => 'FROZEN', 'cancel_requested_by' => 901]);
        $f = $this->bill(['status' => 'FROZEN']);
        $x = $this->bill(['status' => 'EXECUTED']);
        $this->eachBadStaffMap(901, 903, function (string $why) use ($svc, $a, $c, $x): void {
            $this->no(fn () => $svc->approve($a, 903, null), '通过：'.$why);
            $this->no(fn () => $svc->approveCancel($c, 903, null), '通过撤销：'.$why);
            $this->no(fn () => $svc->reverse($x, 901, 903, 'x'), '执行后撤销：'.$why);
            $this->no(fn () => app(BillingClient::class)->createPenalty(5, ['operator_id' => 901, 'approver_id' => 903]), '直接建单：'.$why);
            $this->no(fn () => app(DelegationService::class)->forceTerminatePublishing((object) ['id' => 1], 903, 901, 'x'), '强制终止发布：'.$why);
        });
        $this->eachBadStaffMap(0, 901, function (string $why) use ($svc, $f, $x): void {
            $this->no(fn () => $svc->requestCancel($f, 901, '撤'), '申请撤销：'.$why);
            $this->no(fn () => $svc->requestReverse($x, 901, '撤'), '申请执行后撤销：'.$why);
            $this->no(fn () => $svc->create(['subject_id' => DB::table('ps_penalty_bills')->value('subject_id'), 'amount_cents' => 1, 'violation_type' => 'X', 'description' => 'x'], 901), '开单：'.$why);
        });
        $this->assertSame(['PENDING_REVIEW', 'CANCEL_PENDING', 'FROZEN', 'EXECUTED'], DB::table('ps_penalty_bills')->orderBy('id')->pluck('status')->all());
        // 驳回不要求登记：旧单子靠它收尾
        SameStaff::useMap([]);
        $this->assertSame('REJECTED', $svc->reject($a, 903, null)->status);
        $this->assertSame('FROZEN', $svc->rejectCancel($c, 903, null)->status);
    }

    public function test_flow_intervention_and_referral_change(): void
    {
        $iv = DB::table('pf_interventions')->insertGetId(['instance_id' => 1, 'op' => 'terminate', 'params' => '{}', 'reason' => 'x', 'requested_by' => 901, 'status' => 'PENDING', 'created_at' => now(), 'updated_at' => now()]);
        $this->eachBadStaffMap(901, 903, fn (string $why) => $this->no(fn () => app(Interventions::class)->review($iv, true, null, ['id' => 903, 'type' => 'platform', 'name' => 'x']), '流程干预：'.$why));
        $this->assertSame('PENDING', DB::table('pf_interventions')->where('id', $iv)->value('status'));
        $inst = (object) ['id' => 1, 'current_run_id' => null, 'status' => 'running'];
        $this->eachBadStaffMap(0, 901, fn (string $why) => $this->no(fn () => app(Interventions::class)->request($inst, 'terminate', [], 'x', ['id' => 901, 'type' => 'platform', 'name' => 'x']), '发起干预：'.$why));

        $u = '/api/v1/partner/admin/referral/changes';
        $b = DB::table('pr_bindings')->insertGetId(['company_id' => 777, 'subject_id' => $this->subjectId($this->activeMembership(2410)), 'status' => 'ACTIVE', 'source' => 'platform', 'created_at' => now(), 'updated_at' => now()] + $this->bindingDefaults());
        $this->assertGreaterThan(0, $b);
        $body = ['company_id' => 777, 'action' => 'UNBIND', 'reason' => '虚假注册查实'];
        $this->eachBadStaffMap(0, 901, fn (string $why) => $this->assertStaffRefused($this->postJson($u, $body, $this->admin(901)), '发起改绑：'.$why));
        $id = $this->postJson($u, $body, $this->admin(901))->assertOk()->json('data.id');
        $this->eachBadStaffMap(901, 903, fn (string $why) => $this->assertStaffRefused($this->postJson("{$u}/{$id}/approve", [], $this->admin(903)), '复核改绑：'.$why));
        $this->assertSame('ACTIVE', DB::table('pr_bindings')->where('id', $b)->value('status'));
        $this->postJson("{$u}/{$id}/approve", [], $this->admin(903))->assertOk();
        // 企业申请的：第一位审核人也要登记
        DB::table('pr_binding_changes')->where('id', $id)->update(['status' => 'PENDING', 'action' => 'COMPANY_REQUEST', 'first_reviewer_id' => null, 'open_key' => 1]);
        DB::table('pr_bindings')->where('id', $b)->update(['status' => 'ACTIVE']);
        $this->eachBadStaffMap(0, 901, fn (string $why) => $this->assertStaffRefused($this->postJson("{$u}/{$id}/approve", ['action' => 'UNBIND'], $this->admin(901)), '企业申请初审：'.$why));
    }

    private function bindingDefaults(): array
    {
        $out = [];
        foreach (DB::getSchemaBuilder()->getColumns('pr_bindings') as $c) {
            if (! $c['nullable'] && $c['default'] === null && ! $c['auto_increment']) {
                $out[$c['name']] = str_contains($c['type'], 'int') ? 1 : (str_contains($c['name'], '_at') || str_contains($c['type'], 'date') ? now() : 'x');
            }
        }

        return array_diff_key($out, array_flip(['id', 'company_id', 'subject_id', 'status', 'source', 'created_at', 'updated_at']));
    }
}

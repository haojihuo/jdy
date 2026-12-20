<?php

namespace Tests\Modules\Score;

use App\Modules\Core\Services\DualReview;
use App\Modules\Score\Services\Appeals;
use App\Modules\Score\Services\PenaltyBills;
use App\Modules\Score\Services\ScoreEvents;
use App\Support\PartnerException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Jdy2\OpsClient\SameStaff;

/** S13-2：伙伴中心的双人操作按「是不是同一位员工」判。901、902 是同一位员工的两个账号，903 是另一个人。 */
class S13DualReviewTest extends ScoreTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->reviewPostMembers([901, 902, 903]);
        SameStaff::useMap([901 => 7, 902 => 7, 903 => 8]);
    }

    protected function tearDown(): void
    {
        SameStaff::useMap(null);
        parent::tearDown();
    }

    private function refused(callable $f): void
    {
        try {
            $f();
            $this->fail('同一员工的另一个账号不应该通过');
        } catch (PartnerException $e) {
            $this->assertSame('DUAL_REVIEW_REQUIRED', $e->errorCode ?? $e->getCode());
        }
    }

    /** 系统发起的资金单：第一位和第二位审核人必须是两个员工 */
    public function test_system_money_ticket_needs_two_staff(): void
    {
        $ran = 0;
        DualReview::executor('WALLET_REFUND', function () use (&$ran): array {
            $ran++;

            return [];
        });
        $id = DualReview::system('WALLET_REFUND', 'company', '5', ['company_id' => 5], '退款');
        $this->ok($this->postJson("/api/v1/partner/admin/reviews/{$id}/approve", [], $this->admin(901)));
        $this->postJson("/api/v1/partner/admin/reviews/{$id}/approve", [], $this->admin(902))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame([0, 'PENDING'], [$ran, DB::table('pt_admin_requests')->where('id', $id)->value('status')]);
        $this->ok($this->postJson("/api/v1/partner/admin/reviews/{$id}/approve", [], $this->admin(903)));
        $this->assertSame([1, 'EXECUTED'], [$ran, DB::table('pt_admin_requests')->where('id', $id)->value('status')]);
    }

    public function test_score_event_appeal_and_model_need_another_staff(): void
    {
        $mid = $this->activeMembership(2401);
        $sid = $this->subjectId($mid);
        $base = ['subject_id' => $sid, 'membership_id' => $mid, 'type_code' => 'X', 'type_name' => 'x', 'points' => 5, 'created_at' => now(), 'updated_at' => now()];
        $e = DB::table('ps_score_events')->insertGetId($base + ['event_uid' => 's13-1', 'status' => 'PENDING_APPROVAL', 'created_by' => 901]);
        $this->refused(fn () => app(ScoreEvents::class)->approve($e, 902));
        $this->assertSame('PENDING_APPROVAL', DB::table('ps_score_events')->where('id', $e)->value('status'));
        app(ScoreEvents::class)->approve($e, 903);
        $this->assertSame('ACTIVE', DB::table('ps_score_events')->where('id', $e)->value('status'));

        $a = DB::table('ps_appeals')->insertGetId(['appeal_no' => 'AP-S13', 'subject_id' => $sid, 'target_type' => 'SCORE_EVENT', 'target_id' => (string) $e, 'reason' => 'x', 'status' => 'PENDING', 'original_operator_id' => 901, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, (int) DB::table('ps_appeals')->where('id', $a)->count());
        $m = new \ReflectionMethod(Appeals::class, 'decide');
        $args = fn (int $u) => array_map(fn (\ReflectionParameter $p) => match (true) {
            (string) $p->getType() === Request::class => request(), in_array($p->getName(), ['no', 'appealNo'], true) => 'AP-S13', $p->getName() === 'id' => $a,
            $p->getName() === 'result' => 'REJECTED', $p->getName() === 'userId' => $u, default => 'n',
        }, $m->getParameters());
        $this->refused(fn () => $m->invokeArgs(app(Appeals::class), $args(902)));
        $this->assertSame('PENDING', DB::table('ps_appeals')->where('id', $a)->value('status'));

        $md = DB::table('ps_models')->insertGetId(['role_type_code' => 'SW_SP', 'version' => 99, 'status' => 'PENDING_APPROVAL', 'config' => '{}', 'published_by' => 901, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson("/api/v1/partner/admin/score/models/{$md}/approve", [], $this->admin(902))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame('PENDING_APPROVAL', DB::table('ps_models')->where('id', $md)->value('status'));
    }

    public function test_penalty_reverse_backstop_and_system_operator_account(): void
    {
        DB::table('ps_penalty_bills')->insert(['bill_no' => 'PB-S13', 'status' => 'EXECUTED', 'created_at' => now(), 'updated_at' => now()] + $this->billDefaults());
        $this->refused(fn () => app(PenaltyBills::class)->reverse('PB-S13', 901, 902, 'x'));
        // 系统操作账号（1）和 903 是同一位员工：billing 侧发起人就是它，所以 903 不能复核系统发起的资金单
        config(['partner.system_operator_id' => 1]);
        SameStaff::useMap([1 => 8, 903 => 8]);
        $this->refused(fn () => DualReview::assertReviewers(0, 903, true));
    }

    /** @return array<string, mixed> */
    private function billDefaults(): array
    {
        $mid = $this->activeMembership(2402);

        return ['subject_id' => $this->subjectId($mid), 'company_id' => 2402, 'amount_cents' => 100, 'violation_type' => 'FAKE_INFO', 'description' => 'x', 'billing_no' => 'PN1', 'created_by' => 901];
    }
}

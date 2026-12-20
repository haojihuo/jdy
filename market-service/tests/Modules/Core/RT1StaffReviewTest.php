<?php

namespace Tests\Modules\Core;

use App\Modules\AfterSale\Services\AfterSales;
use App\Modules\Listing\Services\ReviewPipeline;
use App\Modules\Service\Services\WorkOrders;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;
use Jdy2\OpsClient\SameStaff;
use Tests\TestCase;

/** RT1：任何一方查不到员工身份、对照表没有 / 坏了 / 过期，应用市场的双审一律拒绝，不退回按账号比。900 发起、901 审核。 */
class RT1StaffReviewTest extends TestCase
{
    private function no(callable $f, string $why): void
    {
        try {
            $f();
        } catch (MarketException $e) {
            $this->assertContains($e->errorCode, self::STAFF_REFUSED, $why.' '.$e->getMessage());

            return;
        }
        $this->fail($why.'：应该拒绝');
    }

    /** 所有走通用审核单的动作（发授权、收回、下架、召回、赔付、改价、市场开关……）都在这里判 */
    public function test_dual_review_ticket(): void
    {
        [$pid] = $this->makeProduct();
        $req = fn () => $this->postJson('/api/v1/market/admin/licenses/grant', ['company_id' => 5, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'reason' => '补发'], $this->admin(900));
        $this->eachBadStaffMap(0, 900, fn (string $why) => $this->assertStaffRefused($req(), '发起：'.$why));
        $this->assertSame(0, DB::table('mkt_dual_reviews')->count());
        $rid = $req()->assertOk()->json('data.review_id');
        $go = fn () => $this->postJson("/api/v1/market/admin/dual-reviews/{$rid}/approve", [], $this->admin(901));
        $this->eachBadStaffMap(900, 901, fn (string $why) => $this->assertStaffRefused($go(), '审批：'.$why));
        $this->assertSame([0, 'PENDING'], [DB::table('lic_licenses')->count(), DB::table('mkt_dual_reviews')->where('id', $rid)->value('status')]);
        $go()->assertOk();
        // 查不到发起人的旧单子可以驳回收尾
        $old = DB::table('mkt_dual_reviews')->insertGetId(['action' => 'LICENSE_GRANT', 'target_type' => 'x', 'target_id' => '1', 'payload' => '{}', 'reason' => 'x', 'requested_by' => 88888, 'status' => 'PENDING', 'open_key' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson("/api/v1/market/admin/dual-reviews/{$old}/approve", [], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'REQUESTER_NOT_REGISTERED');
        $this->postJson("/api/v1/market/admin/dual-reviews/{$old}/reject", ['note' => 'x'], $this->admin(901))->assertOk();
    }

    private function review(int $partner, int $by): int
    {
        [$pid] = $this->makeProduct(['status' => 'IN_REVIEW', 'owner_partner_id' => $partner, 'owner_company_id' => $partner > 0 ? 70 : 1], [], false);

        return (int) DB::table('mkl_reviews')->insertGetId(['review_no' => 'RV'.$pid, 'product_id' => $pid, 'owner_partner_id' => $partner, 'owner_company_id' => $partner > 0 ? 70 : 1, 'kind' => 'LISTING', 'level' => 'L2',
            'stage' => 'MANUAL_REVIEW', 'status' => 'MANUAL', 'reports' => '{}', 'flags' => '[]', 'submitted_by' => $by, 'open_key' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** 服务商提审的不能误伤：提审人不是员工也照常能审；平台自营的两个人都要登记 */
    public function test_listing_review(): void
    {
        $svc = app(ReviewPipeline::class);
        $own = $this->review(0, 900);
        $this->eachBadStaffMap(900, 901, fn (string $why) => $this->no(fn () => $svc->approve($own, 901, null), '自营：'.$why));
        $this->assertSame('MANUAL', DB::table('mkl_reviews')->where('id', $own)->value('status'));
        $svc->approve($own, 901, null);
        $theirs = $this->review(7, 88888);
        $this->eachBadStaffMap(0, 901, fn (string $why) => $this->no(fn () => $svc->approve($theirs, 901, null), '服务商：'.$why));
        $svc->approve($theirs, 901, null);
        $this->assertSame(['APPROVED', 'APPROVED'], DB::table('mkl_reviews')->orderBy('id')->pluck('status')->all());
        // 自营提审时就拦
        [$pid] = $this->makeProduct(['status' => 'DRAFT'], [], false);
        $p = (array) DB::table('mkt_products')->where('id', $pid)->first();
        $this->eachBadStaffMap(0, 900, fn (string $why) => $this->no(fn () => $svc->open($p, null, ['level' => 'L2', 'diff_score' => 0, 'reasons' => []], 900, false), '自营提审：'.$why));
    }

    /** 平台的人裁定退款 = 发起一张等财务审核的退款：裁定人必须登记过，不然财务那边只看得到一个陌生账号 */
    public function test_platform_refund_decisions(): void
    {
        $a = (object) ['id' => 1, 'refund_lines' => '[]', 'responsible' => 'PARTNER', 'owner_partner_id' => 0, 'as_no' => 'A', 'order_no' => 'O', 'status' => 'PLATFORM_ARBITRATION'];
        $wo = (object) ['id' => 1];
        $this->eachBadStaffMap(0, 900, function (string $why) use ($a, $wo): void {
            $this->no(fn () => app(AfterSales::class)->arbitrate($a, 900, ['winner' => 'BUYER']), '裁定买家胜：'.$why);
            $this->no(fn () => app(AfterSales::class)->retry($a, 900), '重试退款：'.$why);
            $this->no(fn () => app(AfterSales::class)->partnerAct($a, 'agree', 'PLATFORM', 900, []), '自营同意退款：'.$why);
            $this->no(fn () => app(WorkOrders::class)->terminate($wo, 2000, 'platform', 900, 'x'), '裁定终止：'.$why);
        });
        $this->assertTrue(SameStaff::staffOf(900) === 900);
    }
}

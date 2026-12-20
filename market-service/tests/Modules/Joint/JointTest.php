<?php

namespace Tests\Modules\Joint;

use App\Modules\Core\Services\Features;
use App\Modules\Joint\Services\JointAgreements;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Service\Ms2Fakes;
use Tests\TestCase;

/** MS2 · Joint：份额 / 最低到手校验、各方同意（记 IP）、生效写分摊、退出暂停 14 天、期满下架、开关、越权 */
class JointTest extends TestCase
{
    use Ms2Fakes;

    private int $bundle;

    private int $a;

    private int $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMs2();
        Features::override(['joint_bundle' => true]);
        [$this->a, $sa] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70, 'title' => 'A 应用']);
        [$this->b, $sb] = $this->makeProduct(['owner_partner_id' => 8, 'owner_company_id' => 80, 'title' => 'B 应用']);
        [$this->bundle] = $this->makeProduct(['product_type' => 'BUNDLE', 'bundle_kind' => 'JOINT', 'owner_partner_id' => 7, 'owner_company_id' => 70, 'status' => 'DRAFT', 'title' => '联合方案'],
            ['list_price_cents' => 100000], false);
        foreach ([[$this->a, $sa], [$this->b, $sb]] as $i => [$p, $s]) {
            DB::table('mkt_bundle_items')->insert(['bundle_product_id' => $this->bundle, 'child_product_id' => $p, 'child_sku_id' => $s, 'sort' => $i, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function parties(int $shareB = 4000, int $minB = 0): array
    {
        return ['bundle_product_id' => $this->bundle, 'terms' => '售后各管各的', 'parties' => [
            ['child_product_id' => $this->a, 'share_bp' => 10000 - $shareB],
            ['child_product_id' => $this->b, 'share_bp' => $shareB, 'min_net_cents' => $minB, 'after_sale_duty' => 'B 负责数据导入'],
        ]];
    }

    public function test_agreement_lifecycle(): void
    {
        $this->seller(7);
        $url = '/api/v1/market/partner/joint-bundles';
        $this->postJson($url, ['bundle_product_id' => $this->bundle, 'parties' => [['child_product_id' => $this->a, 'share_bp' => 6000], ['child_product_id' => $this->b, 'share_bp' => 3000]]], $this->gw(70))
            ->assertStatus(422);
        $this->postJson($url, $this->parties(4000, 50000), $this->gw(70))->assertStatus(422)->assertJsonPath('code', 'JOINT_MIN_NET');
        $no = $this->postJson($url, $this->parties(), $this->gw(70))->assertOk()->json('data.agreement_no');
        $this->assertFalse(app(JointAgreements::class)->readyForReview($this->bundle));
        // B 不是牵头方：不能提交；第三方伙伴看不到
        $this->seller(8);
        $this->postJson("$url/$no/submit", [], $this->gw(80))->assertStatus(403);
        $this->seller(9);
        $this->getJson("$url/$no", $this->gw(90))->assertStatus(404);
        $this->seller(7);
        $this->postJson("$url/$no/submit", [], $this->gw(70))->assertOk()->assertJsonPath('data.status', 'PENDING_CONSENT');
        $this->assertSame('PENDING', DB::table('mkt_bundle_items')->where('child_product_id', $this->b)->value('partner_confirm_status'));
        $this->seller(8);
        $this->postJson("$url/$no/agree", [], $this->gw(80))->assertOk()->assertJsonPath('data.status', 'ACTIVE');
        $this->assertNotNull(DB::table('mkj_parties')->where('partner_subject_id', 8)->value('consent_ip'));
        $item = DB::table('mkt_bundle_items')->where('child_product_id', $this->b)->first();
        $this->assertSame(['CONFIRMED', 'FIXED', 40000], [$item->partner_confirm_status, $item->alloc_mode, (int) $item->alloc_fixed_cents]);
        $this->assertTrue(app(JointAgreements::class)->readyForReview($this->bundle));

        // 上架后 B 退出 → 暂停 14 天 → 期满下架
        DB::table('mkt_products')->where('id', $this->bundle)->update(['status' => 'ON_SALE']);
        $this->postJson("$url/$no/exit", ['reason' => '不做了'], $this->gw(80))->assertOk()->assertJsonPath('data.status', 'PAUSED');
        $this->assertSame('PAUSED', DB::table('mkt_products')->where('id', $this->bundle)->value('status'));
        $this->travel(15)->days();
        $this->artisan('market:joint-sweep')->assertExitCode(0);
        $this->travelBack();
        $this->assertSame('TERMINATED', DB::table('mkj_agreements')->where('agreement_no', $no)->value('status'));
        $this->assertSame('OFF_SHELF', DB::table('mkt_products')->where('id', $this->bundle)->value('status'));
    }

    public function test_partner_exit_event_pauses_and_switch_off_blocks_writes(): void
    {
        $this->seller(7);
        $url = '/api/v1/market/partner/joint-bundles';
        $no = $this->postJson($url, $this->parties(), $this->gw(70))->assertOk()->json('data.agreement_no');
        $this->postJson("$url/$no/submit", [], $this->gw(70))->assertOk();
        $this->seller(8);
        $this->postJson("$url/$no/agree", [], $this->gw(80))->assertOk();
        $this->postJson('/api/v1/internal/market/partner-events', ['event_uid' => 'x1', 'type' => 'membership.exited', 'subject_id' => 8], $this->internal('partner'))->assertOk();
        $this->assertSame('PAUSED', DB::table('mkj_agreements')->where('agreement_no', $no)->value('status'));
        Features::override(['joint_bundle' => false]);
        $this->seller(7);
        $this->postJson($url, $this->parties(), $this->gw(70))->assertStatus(403)->assertJsonPath('data.feature', 'joint_bundle');
        // 平台强制终止
        $this->postJson("/api/v1/market/admin/joint-bundles/$no/terminate", ['reason' => '违规'], $this->admin())->assertOk()->assertJsonPath('data.status', 'TERMINATED');
    }
}

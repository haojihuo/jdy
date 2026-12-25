<?php

namespace Tests\Modules\Govern;

use App\Modules\Catalog\Services\VersionRecall;
use Illuminate\Support\Facades\DB;

/** 处理单这边批准，召回 / 终止协议由另一半（VersionRecall、JointAgreements）执行。另一半没合进来时跳过 */
final class WithRecallTest extends GovernCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(VersionRecall::class)) {
            $this->markTestSkipped('召回程序还没合进来');
        }
    }

    private function second(int $pid): array
    {
        $v1 = (int) DB::table('mkt_products')->where('id', $pid)->value('current_version_id');
        DB::table('mkt_product_versions')->where('id', $v1)->update(['review_status' => 'SUPERSEDED', 'version_no' => 1]);
        $v2 = (int) DB::table('mkt_product_versions')->insertGetId(['product_id' => $pid, 'version' => '2.0.0', 'version_no' => 2, 'package_sha256' => str_repeat('b', 64), 'review_status' => 'RELEASED', 'released_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('mkt_products')->where('id', $pid)->update(['current_version_id' => $v2]);

        return [$v1, $v2];
    }

    public function test_recall_through_request(): void
    {
        $pid = $this->goods();
        [$v1, $v2] = $this->second($pid);
        DB::table('lic_installations')->insert(['installation_id' => 'r1', 'license_id' => 1, 'company_id' => 5, 'product_id' => $pid, 'version_id' => $v2, 'state' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $pre = $this->postJson(self::A.'product-requests/preview', ['product_id' => $pid, 'action' => 'PRODUCT_RECALL', 'reason_code' => 'MALWARE', 'reason' => 'x', 'version_id' => $v2], $this->admin())->json('data.recall');
        $this->assertSame([$v1, 1], [$pre['replacement']['id'], $pre['companies']]);
        $this->done($pid, 'PRODUCT_RECALL', ['version_id' => $v2, 'reason_code' => 'MALWARE', 'reason' => '内部线索XYZ']);
        $this->assertSame([$v1, 'ON_SALE'], [(int) $this->row('mkt_products', $pid)->current_version_id, $this->st($pid)]);
        $msg = DB::table('mkt_notifications')->where('company_id', 5)->get();
        $this->assertCount(1, $msg);
        $this->assertStringNotContainsString('内部线索', $msg[0]->content);
        $this->assertStringContainsString('恶意代码', $msg[0]->content);
        // 再召回最后一个：没有替代 → 下架；之后不能申请上架
        $this->done($pid, 'PRODUCT_RECALL', ['version_id' => $v1, 'public_reason' => '有严重问题']);
        $this->assertSame(['OFF_SHELF', null], [$this->st($pid), $this->row('mkt_products', $pid)->current_version_id]);
        $this->ask($pid, 'PRODUCT_RELIST')->assertStatus(409);
        $this->ask($pid, 'PRODUCT_RECALL', ['version_id' => $v1])->assertStatus(409);
    }

    public function test_recall_of_platform_product_and_stop_sale(): void
    {
        [$pid] = $this->makeProduct();
        [, $v2] = $this->second($pid);
        $this->done($pid, 'PRODUCT_RECALL', ['version_id' => $v2, 'stop_sale' => true]);
        $this->assertSame('OFF_SHELF', $this->st($pid));
    }

    public function test_emergency_resume_after_recall(): void
    {
        $pid = $this->goods();
        $v = (int) $this->row('mkt_products', $pid)->current_version_id;
        $rid = $this->open($pid, 'PRODUCT_RECALL', ['version_id' => $v]);
        $this->postJson(self::A."product-board/{$pid}/emergency-pause", ['reason_code' => 'MALWARE', 'reason' => '后门', 'follow_action' => 'PRODUCT_PAUSE'], $this->admin(902))->assertOk()->assertJsonPath('data.review_id', $rid);
        $this->ok($rid, 901, ['ack_changes' => true])->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertSame(['OFF_SHELF', 'LIFTED'], [$this->st($pid), $this->hold($pid, 'EMERGENCY')->status]);
    }

    public function test_joint_terminate_uses_the_same_ticket(): void
    {
        [$bundle] = $this->makeProduct(['product_type' => 'BUNDLE', 'bundle_kind' => 'JOINT', 'owner_partner_id' => 7, 'owner_company_id' => 70, 'title' => 'MKTMGR-联合'], ['list_price_cents' => 100000], false);
        DB::table('mkj_agreements')->insert(['agreement_no' => 'JA1', 'bundle_product_id' => $bundle, 'kind' => 'JOINT', 'lead_partner_id' => 7, 'lead_company_id' => 70, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $url = self::A.'joint-bundles/JA1/terminate';
        \App\Modules\Govern\Services\GovernSwitch::set('use_product_requests', 'on', 't', 't'); // 终止要两个人，和新页面一起打开
        $rid = (int) $this->postJson($url, ['reason' => '违规'], $this->admin())->assertStatus(202)->json('data.review_id');
        $this->ask($bundle, 'PRODUCT_PAUSE', [], 902)->assertStatus(409)->assertJsonPath('code', 'REQUEST_EXISTS');
        $this->assertSame('终止联合组合协议', $this->getJson(self::A."product-requests/{$rid}", $this->admin(901))->assertOk()->json('data.action_text'));
        $this->ok($rid)->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertSame('TERMINATED', DB::table('mkj_agreements')->value('status'));
        $this->assertNotSame('ON_SALE', $this->st($bundle));
    }
}

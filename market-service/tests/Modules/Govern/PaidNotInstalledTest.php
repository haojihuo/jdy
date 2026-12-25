<?php

namespace Tests\Modules\Govern;

use App\Modules\Govern\Services\GovernSwitch;
use App\Modules\License\Services\Stranded;
use Illuminate\Support\Facades\DB;

/** 付了钱还没装的客户：预览写明、必须写安排、普通删除先提醒、真删除后通知一次（契约 61 §6.5） */
final class PaidNotInstalledTest extends GovernCase
{
    private const WARN = 'govern.product.delete_notice';

    private const GONE = 'market.install.unavailable';

    private function buy(int $pid, int $company, array $x = []): void
    {
        $no = 'MOPN'.$pid.'C'.$company;
        $vid = $x['version_id'] ?? DB::table('mkt_products')->where('id', $pid)->value('current_version_id');
        $oid = DB::table('mkt_orders')->insertGetId(['order_no' => $no, 'company_id' => $company, 'user_id' => $company * 10, 'status' => 'PAID', 'title' => 't', 'pay_cents' => 10000, 'paid_cents' => 10000, 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('mkt_order_lines')->insert($x + ['order_id' => $oid, 'order_no' => $no, 'line_no' => 1, 'company_id' => $company, 'product_id' => $pid, 'version_id' => $vid, 'sku_id' => 1, 'product_type' => 'APP_SYSTEM',
            'title' => 'MKTMGR-商品', 'fulfill_type' => 'INSTALL', 'pay_cents' => 10000, 'status' => 'TO_INSTALL', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function needStranded(): void
    {
        class_exists(Stranded::class) || $this->markTestSkipped('Stranded 还没合进来');
    }

    private function pre(int $pid, string $action, array $x = []): array
    {
        return $this->postJson(self::A.'product-requests/preview', $x + ['product_id' => $pid, 'action' => $action, 'reason_code' => 'MALWARE', 'reason' => 'x', 'level' => 'GENERAL'], $this->admin())->assertOk()->json('data');
    }

    public function test_preview_plan_and_detail(): void
    {
        $this->needStranded();
        $pid = $this->goods();
        $this->assertFalse($this->pre($pid, 'PRODUCT_FORCE_DELETE')['stranded']['need_plan']);
        $this->buy($pid, 5);
        $this->buy($pid, 6, ['status' => 'DELIVERED', 'installed_at' => now()]); // 已装好
        $this->buy($pid, 7, ['refunded_cents' => 10000]);                       // 已全退
        $d = $this->pre($pid, 'PRODUCT_FORCE_DELETE');
        $this->assertEquals(['companies' => 1, 'lines' => 1, 'pay_cents' => 10000, 'need_plan' => true], $d['stranded']);
        $this->assertStringContainsString('有 1 家客户付了钱还没装', implode('', $d['will']));
        $this->assertStringContainsString('7 天内仍可安装', implode('', $d['will']));
        $this->assertStringContainsString('还没装的不能再装', implode('', $this->pre($pid, 'PRODUCT_FORCE_DELETE', ['urgent' => true])['will']));
        $this->assertArrayNotHasKey('stranded', $this->pre($pid, 'PRODUCT_PAUSE'));

        foreach ([[], ['stranded_plan' => '   ']] as $x) {
            $this->ask($pid, 'PRODUCT_FORCE_DELETE', $x)->assertStatus(422)->assertJsonPath('data.errors.stranded_plan.0', '请写明这些客户怎么安排');
        }
        $this->ask($pid, 'PRODUCT_FORCE_DELETE', ['stranded_plan' => str_repeat('长', 301)])->assertStatus(422);
        $this->assertSame(0, DB::table('mkt_dual_reviews')->count());
        $rid = $this->open($pid, 'PRODUCT_FORCE_DELETE', ['stranded_plan' => '全额退款，客服逐个联系']);
        $show = $this->getJson(self::A."product-requests/{$rid}", $this->admin(901))->assertOk()->json('data');
        $this->assertSame(['全额退款，客服逐个联系', 1], [$show['stranded_plan'], $show['stranded']['companies']]);
        // 别的动作不要求，也不存
        $other = $this->goods();
        $this->buy($other, 5);
        $o = $this->open($other, 'PRODUCT_OFF_SHELF', ['stranded_plan' => 'x']);
        $this->assertNull($this->getJson(self::A."product-requests/{$o}", $this->admin(901))->json('data.stranded_plan'));
    }

    public function test_recall_counts_only_when_nothing_else_can_be_installed(): void
    {
        $this->needStranded();
        $pid = $this->goods();
        $v = (int) $this->row('mkt_products', $pid)->current_version_id;
        $this->buy($pid, 5);
        $this->assertSame(1, $this->pre($pid, 'PRODUCT_RECALL', ['version_id' => $v])['stranded']['companies']);
        $this->ask($pid, 'PRODUCT_RECALL', ['version_id' => $v])->assertStatus(422);
        $old = DB::table('mkt_product_versions')->insertGetId(['product_id' => $pid, 'version' => '0.9.0', 'version_no' => 0, 'package_sha256' => str_repeat('b', 64), 'review_status' => 'SUPERSEDED', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(0, $this->pre($pid, 'PRODUCT_RECALL', ['version_id' => $v])['stranded']['companies']);                       // 有替代
        $this->assertSame(1, $this->pre($pid, 'PRODUCT_RECALL', ['version_id' => $v, 'stop_sale' => true])['stranded']['companies']); // 同时停售
        $this->buy($pid, 6, ['version_id' => $old]);
        $this->assertSame(0, $this->pre($pid, 'PRODUCT_RECALL', ['version_id' => $old])['stranded']['companies']);                     // 召回旧版，能装当前版
        // 批准：只有真的装不了的那家收到
        $this->done($pid, 'PRODUCT_RECALL', ['version_id' => $v, 'stop_sale' => true, 'stranded_plan' => '退款']);
        $this->assertSame([1, 0], [$this->notes(self::GONE, 5), $this->notes(self::GONE, 6)]);
    }

    public function test_urgent_delete_tells_buyers_once_without_internal_words(): void
    {
        $this->needStranded();
        $pid = $this->goods();
        $this->buy($pid, 5);
        $rid = $this->open($pid, 'PRODUCT_FORCE_DELETE', ['urgent' => true, 'reason_code' => 'MALWARE', 'reason' => '写给伙伴的线索XYZ', 'stranded_plan' => '安排ABC', 'internal_note' => '备注QQQ']);
        $this->assertSame(0, $this->notes(self::GONE));
        $this->ok($rid)->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $m = DB::table('mkt_notifications')->where('company_id', 5)->get();
        $this->assertCount(1, $m);
        $this->assertSame([self::GONE, 50], [$m[0]->event, (int) $m[0]->user_id]);
        $this->assertStringContainsString('恶意代码', $m[0]->content);
        $this->assertDoesNotMatchRegularExpression('/XYZ|ABC|QQQ/', $m[0]->content.$m[0]->title);
        $this->at('+8 days');
        $this->sweep();
        $this->assertSame(1, $this->notes(self::GONE));
    }

    public function test_normal_delete_warns_first(): void
    {
        $pid = $this->goods();
        $this->buy($pid, 5);
        $this->buy($pid, 6, ['status' => 'DELIVERED', 'installed_at' => now()]);
        $rid = $this->open($pid, 'PRODUCT_FORCE_DELETE', ['reason' => '写给伙伴的线索XYZ', 'public_reason' => '开发方不再维护', 'stranded_plan' => '安排ABC']);
        $this->assertSame(0, $this->notes(self::WARN));
        $this->ok($rid)->assertOk();
        $m = DB::table('mkt_notifications')->whereIn('company_id', [5, 6])->get();
        $this->assertCount(1, $m); // 只有没装的那家，且只有提醒，没有「装不了」
        $this->assertSame([self::WARN, 5, 50], [$m[0]->event, (int) $m[0]->company_id, (int) $m[0]->user_id]);
        $day = \App\Modules\Govern\Services\Disposals::day($this->hold($pid, 'DELETE')->delete_due_at);
        $this->assertStringContainsString($day, $m[0]->title);
        $this->assertStringContainsString('开发方不再维护', $m[0]->content);
        $this->assertDoesNotMatchRegularExpression('/XYZ|ABC/', $m[0]->content);
        $this->assertDoesNotMatchRegularExpression('/申请售后|退款/', $m[0]->title.$m[0]->content); // 这时还能装，点了也提交不了
        $this->needStranded();
        $this->at('+7 days +1 second');
        $this->sweep(); // 默认只列清单，不删，也不通知
        $this->assertSame(0, $this->notes(self::GONE));
        GovernSwitch::set('delete_enabled', 'on', 't', 't');
        GovernSwitch::set('delete_only_ids', (string) $pid, 't', 't');
        $this->sweep(true);
        $this->sweep(true);
        $this->assertNotNull($this->row('mkt_products', $pid)->deleted_at);
        $this->assertSame([1, 1, 0], [$this->notes(self::GONE), $this->notes(self::GONE, 5), $this->notes(self::GONE, 6)]);
        $this->assertStringContainsString('开发方不再维护', (string) DB::table('mkt_notifications')->where('event', self::GONE)->value('content'));
    }

    public function test_own_product_delete_tells_buyers_and_failure_does_not_undo_it(): void
    {
        $this->needStranded();
        foreach ([false, true] as $broken) {
            [$pid] = $this->makeProduct(['status' => 'OFF_SHELF', 'title' => 'MKTMGR-自营']);
            $this->buy($pid, 5);
            $this->assertSame(1, $this->getJson(self::A."product-board/{$pid}/delete-impact", $this->admin())->assertOk()->json('data.stranded.companies'));
            $broken && $this->app->bind(Stranded::class, fn () => throw new \RuntimeException('x'));
            $this->postJson(self::A."product-board/{$pid}/delete", ['reason' => '内部原因XYZ', 'confirm_title' => 'MKTMGR-自营'], $this->admin())->assertOk();
            $this->assertNotNull($this->row('mkt_products', $pid)->deleted_at);
        }
        $this->assertSame(1, $this->notes(self::GONE, 5));
        $this->assertStringNotContainsString('XYZ', (string) DB::table('mkt_notifications')->where('event', self::GONE)->value('content'));
    }

    public function test_old_entries_and_emergency_do_not_ask_for_a_plan(): void
    {
        $pid = $this->goods();
        $this->buy($pid, 5);
        $this->postJson(self::A."products/{$pid}/force-delist", ['reason' => '违规'], $this->admin())->assertOk();
        $b = $this->goods();
        $this->buy($b, 5);
        $this->postJson(self::A."product-board/{$b}/emergency-pause", ['reason_code' => 'MALWARE', 'reason' => '后门', 'follow_action' => 'PRODUCT_FORCE_DELETE', 'level' => 'GENERAL'], $this->admin(902))->assertOk();
    }
}

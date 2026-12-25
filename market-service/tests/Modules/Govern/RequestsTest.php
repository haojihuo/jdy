<?php

namespace Tests\Modules\Govern;

use App\Modules\Core\Services\DualReview;
use App\Modules\Govern\Services\GovernSwitch;
use App\Modules\Govern\Services\ProductHolds;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;
use Jdy2\OpsClient\SameStaff;

/** 处理单：发起、批准、驳回、撤回、过期、失效；每个动作批准后的结果（契约 61 §4.3~§4.6） */
final class RequestsTest extends GovernCase
{
    public function test_off_shelf_levels_holds_and_partner_cannot_relist(): void
    {
        foreach (['NONE' => 'OFF_SHELF', 'GENERAL' => 'FORCE_DELISTED', 'SEVERE' => 'FORCE_DELISTED'] as $level => $to) {
            $pid = $this->goods(['on_sale_to' => now()->addDays(3)]);
            $rid = $this->done($pid, 'PRODUCT_OFF_SHELF', ['level' => $level]);
            $this->assertSame($to, $this->st($pid));
            $h = $this->hold($pid, 'OFF');
            $this->assertSame(['ACTIVE', $rid, $level], [$h->status, (int) $h->review_id, $h->level]);
            $this->assertNull(DB::table('mkt_products')->where('id', $pid)->value('on_sale_to'));
            // 伙伴自己再上架：违规下架状态不对；不扣分的下架靠限制拦
            $this->postJson(self::P."products/{$pid}/publish", [], $this->gw(70))->assertStatus(409);
            $this->assertSame($to, $this->st($pid));
        }
        $log = DB::table('mkt_product_status_log')->where('product_id', $pid)->where('to', 'FORCE_DELISTED')->value('ctx');
        $this->assertSame('SEVERE', json_decode($log, true)['level']);
        $this->assertSame(3, $this->notes('govern.product.disposed', 70));
    }

    public function test_sale_hold_blocks_publish_and_leaves_no_schedule(): void
    {
        $pid = $this->goods();
        $this->done($pid, 'PRODUCT_OFF_SHELF', ['level' => 'NONE']);
        $this->postJson(self::P."products/{$pid}/publish", ['on_sale_from' => now()->addDay()->toDateTimeString()], $this->gw(70))->assertStatus(409)->assertJsonPath('code', 'SALE_HOLD');
        $this->assertNull(DB::table('mkt_products')->where('id', $pid)->value('on_sale_from'));
    }

    public function test_partner_unpublishing_first_does_not_void_the_takedown(): void
    {
        $pid = $this->goods();
        $rid = $this->open($pid, 'PRODUCT_OFF_SHELF', ['level' => 'NONE']);
        $this->postJson(self::P."products/{$pid}/unpublish", [], $this->gw(70))->assertOk();
        $r = $this->ok($rid)->assertStatus(409)->assertJsonPath('code', 'CHANGES_NEED_ACK');
        $this->assertSame('status', $r->json('data.diff.0.field'));
        $this->assertSame('PENDING', $this->row('mkt_dual_reviews', $rid)->status);
        $this->ok($rid, 901, ['ack_changes' => true])->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertSame('ACTIVE', $this->hold($pid, 'OFF')->status);
        $this->postJson(self::P."products/{$pid}/publish", [], $this->gw(70))->assertStatus(409)->assertJsonPath('code', 'SALE_HOLD');
    }

    public function test_relist_goes_stale_on_any_change_and_frees_the_product(): void
    {
        $sku = fn (int $pid) => DB::table('mkt_skus')->where('product_id', $pid);
        $changes = [
            fn ($pid) => $sku($pid)->update(['list_price_cents' => 12345]),
            fn ($pid) => $sku($pid)->update(['seats' => 9]),
            fn ($pid) => DB::table('mkt_products')->where('id', $pid)->update(['cas' => DB::raw('cas + 1')]),
            fn ($pid) => DB::table('mkt_products')->where('id', $pid)->update(['current_version_id' => 99999]),
        ];
        foreach ($changes as $change) {
            $pid = $this->goods();
            $this->done($pid, 'PRODUCT_PAUSE');
            $rid = $this->open($pid, 'PRODUCT_RELIST');
            $change($pid);
            $this->ok($rid, 901, ['ack_changes' => true])->assertStatus(409)->assertJsonPath('code', 'REQUEST_STALE');
            $v = $this->row('mkt_dual_reviews', $rid);
            $this->assertSame(['STALE', null, null], [$v->status, $v->guard_key, $v->open_key]);
            $this->assertSame('PAUSED', $this->st($pid));
        }
        $this->assertSame(4, DB::table('mkt_notifications')->where('event', 'govern.request.closed')->where('user_id', 900)->where('title', 'like', '%已失效%')->count());
        DB::table('mkt_products')->where('id', $pid)->update(['current_version_id' => DB::table('mkt_product_versions')->where('product_id', $pid)->value('id')]);
        $this->done($pid, 'PRODUCT_RELIST');
        $this->assertSame('ON_SALE', $this->st($pid));
        $this->assertSame('LIFTED', $this->hold($pid, 'PAUSE')->status);
    }

    public function test_installs_and_orders_changes_do_not_count_as_changes(): void
    {
        $pid = $this->goods();
        $rid = $this->open($pid, 'PRODUCT_PAUSE');
        DB::table('lic_installations')->insert(['installation_id' => 'i1', 'license_id' => 1, 'company_id' => 5, 'product_id' => $pid, 'state' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $this->ok($rid)->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertSame('PAUSED', $this->st($pid));
    }

    public function test_cannot_approve_own_even_with_another_account(): void
    {
        SameStaff::useMap([900 => 5, 905 => 5]);
        $pid = $this->goods();
        $rid = $this->open($pid, 'PRODUCT_PAUSE');
        foreach ([900, 905] as $u) {
            $this->ok($rid, $u)->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
            $this->postJson(self::A."dual-reviews/{$rid}/approve", [], $this->admin($u))->assertStatus(409);
            $this->postJson(self::A."product-requests/{$rid}/reject", ['note' => '不行'], $this->admin($u))->assertStatus(409);
        }
        $todo = fn (int $u) => $this->getJson(self::A.'product-requests?tab=todo', $this->admin($u))->assertOk()->json('data.total');
        $this->assertSame([0, 0, 1], [$todo(900), $todo(905), $todo(901)]);
        $this->assertSame([0, 1], [$this->getJson(self::A.'todo-summary', $this->admin(905))->json('data.product_requests'), $this->getJson(self::A.'todo-summary', $this->admin(901))->json('data.product_requests')]);
        $this->postJson(self::A."product-requests/{$rid}/withdraw", [], $this->admin(901))->assertStatus(403);
        $this->postJson(self::A."product-requests/{$rid}/withdraw", [], $this->admin(905))->assertOk()->assertJsonPath('data.status', 'WITHDRAWN');
        $this->ok($rid)->assertStatus(409)->assertJsonPath('code', 'REQUEST_CLOSED');
        $this->assertSame('ON_SALE', $this->st($pid));
    }

    public function test_requester_and_approver_are_checked_again(): void
    {
        $pid = $this->goods();
        $rid = $this->open($pid, 'PRODUCT_PAUSE');
        $this->staff->down = true;
        $this->ok($rid)->assertStatus(503);
        $this->assertSame('PENDING', $this->row('mkt_dual_reviews', $rid)->status);
        $this->staff->down = false;
        $this->staff->gone = [901];
        $this->ok($rid)->assertStatus(403);
        $this->assertSame('PENDING', $this->row('mkt_dual_reviews', $rid)->status);
        $this->staff->gone = [900];
        $this->ok($rid)->assertStatus(409)->assertJsonPath('code', 'REQUEST_STALE');
        $this->assertSame(['STALE', 'ON_SALE'], [$this->row('mkt_dual_reviews', $rid)->status, $this->st($pid)]);
    }

    public function test_one_open_request_per_product_across_old_and_new_entries(): void
    {
        $pid = $this->goods();
        $vid = (int) DB::table('mkt_products')->where('id', $pid)->value('current_version_id');
        $rid = (int) $this->postJson(self::A.'product-requests', ['product_id' => $pid, 'action' => 'PRODUCT_PAUSE', 'reason_code' => 'QUALITY', 'reason' => '投诉多'], $this->admin() + ['X-User-Name' => rawurlencode('张三<b>')])->assertOk()->json('data.review_id');
        $r = $this->ask($pid, 'PRODUCT_OFF_SHELF', [], 901)->assertStatus(409)->assertJsonPath('code', 'REQUEST_EXISTS')->assertJsonPath('data.review_id', $rid);
        $this->assertStringContainsString('张三发起', $r->json('message'));
        $this->postJson(self::A."products/{$pid}/force-delist", ['reason' => '侵权'], $this->admin())->assertStatus(409)->assertJsonPath('code', 'REQUEST_EXISTS');
        $this->postJson(self::A."products/{$pid}/recall", ['version_id' => $vid, 'reason' => 'x'], $this->admin())->assertStatus(409)->assertJsonPath('code', 'REQUEST_EXISTS');
        // 过期的不挡新单
        $this->at('+3 days +1 second');
        $this->ask($pid, 'PRODUCT_OFF_SHELF')->assertOk();
        $this->assertSame('EXPIRED', $this->row('mkt_dual_reviews', $rid)->status);
    }

    public function test_expiry_boundaries(): void
    {
        $pid = $this->goods();
        $rid = $this->open($pid, 'PRODUCT_PAUSE');
        $this->at('+3 days -2 seconds');
        $this->assertSame(0, $this->sweep()['expired']);
        $this->at('+3 seconds');
        $this->ok($rid)->assertStatus(409)->assertJsonPath('code', 'REQUEST_EXPIRED');
        $this->assertSame(['EXPIRED', 'ON_SALE'], [$this->row('mkt_dual_reviews', $rid)->status, $this->st($pid)]);
        $this->assertSame(0, $this->sweep()['expired']);
        $this->assertSame(1, $this->notes('govern.request.closed'));
    }

    public function test_execution_failure_marks_failed_but_retryable_stays_pending(): void
    {
        // 价格不合规则：上架失败 → FAILED，商品和限制都没动
        $pid = $this->goods();
        $this->done($pid, 'PRODUCT_PAUSE');
        $rid = $this->open($pid, 'PRODUCT_RELIST');
        DualReview::executor('PRODUCT_RELIST', function (array $p) {
            DB::table('mkt_products')->where('id', $p['product_id'])->update(['title' => '改了一半']);
            throw new MarketException('PRICE_TOO_LOW', '价格太低', 422);
        });
        $this->ok($rid)->assertOk()->assertJsonPath('data.status', 'FAILED')->assertJsonPath('data.result.error', '价格太低');
        $this->assertSame(['FAILED', null], [$this->row('mkt_dual_reviews', $rid)->status, $this->row('mkt_dual_reviews', $rid)->guard_key]);
        $this->assertSame(['PAUSED', 'MKTMGR-商品'], [$this->st($pid), DB::table('mkt_products')->where('id', $pid)->value('title')]);
        $this->assertSame('ACTIVE', $this->hold($pid, 'PAUSE')->status);
        // 临时错误：503 / 正在打包 → 单子还在
        $rid = $this->open($pid, 'PRODUCT_RELIST');
        foreach ([MarketException::upstream('partner'), new MarketException('PRODUCT_BUSY', '忙', 409)] as $e) {
            DualReview::executor('PRODUCT_RELIST', fn () => throw $e);
            $this->ok($rid)->assertStatus($e->status);
            $this->assertSame('PENDING', $this->row('mkt_dual_reviews', $rid)->status);
        }
        // 程序错误不把细节带给页面
        DualReview::executor('PRODUCT_RELIST', fn () => throw new \RuntimeException('SQL secret'));
        $this->assertStringNotContainsString('secret', $this->ok($rid)->assertOk()->assertJsonPath('data.status', 'FAILED')->getContent());
    }

    public function test_busy_product_keeps_request_pending(): void
    {
        $pid = $this->goods();
        $rid = $this->open($pid, 'PRODUCT_FORCE_DELETE', ['urgent' => true, 'reason_code' => 'MALWARE']);
        $b = DB::table('mkl_builds')->insertGetId(['product_id' => $pid, 'owner_partner_id' => 7, 'company_id' => 70, 'source_type' => 'system', 'status' => 'RUNNING', 'created_at' => now(), 'updated_at' => now()]);
        $this->ok($rid)->assertStatus(409)->assertJsonPath('code', 'PRODUCT_BUSY');
        $this->assertSame(['PENDING', 'ON_SALE'], [$this->row('mkt_dual_reviews', $rid)->status, $this->st($pid)]);
        DB::table('mkl_builds')->where('id', $b)->update(['status' => 'DONE']);
        $this->ok($rid)->assertOk()->assertJsonPath('data.status', 'EXECUTED');
    }

    public function test_urgent_delete_and_restore(): void
    {
        $pid = $this->goods();
        foreach ([['company_id' => 5, 'state' => 'ACTIVE'], ['company_id' => 6, 'state' => 'UNINSTALLED']] as $i => $x) {
            DB::table('lic_installations')->insert($x + ['installation_id' => 'd'.$i, 'license_id' => 1, 'product_id' => $pid, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->done($pid, 'PRODUCT_FORCE_DELETE', ['urgent' => true, 'reason_code' => 'MALWARE', 'internal_note' => '内部线索XYZ']);
        $p = $this->row('mkt_products', $pid);
        $this->assertSame('FORCE_DELISTED', $p->status);
        $this->assertNotNull($p->deleted_at);
        $this->assertTrue(ProductHolds::installStopped($pid));
        $this->assertSame([1, 1], [$this->notes('govern.product.install_stop'), $this->notes('govern.product.install_stop', 5)]);
        $this->assertSame(0, DB::table('mkt_notifications')->whereIn('company_id', [5, 70])->where('content', 'like', '%内部线索%')->count());
        // 7 天后收尾：停止安装继续有效
        $this->at('+7 days +1 second');
        $this->sweep();
        $this->sweep();
        $this->assertSame('DONE', $this->hold($pid, 'DELETE')->status);
        $this->assertTrue(ProductHolds::installStopped($pid));
        // 找回：停在已下架，停止安装解除，由伙伴自己上架
        $this->done($pid, 'PRODUCT_RESTORE');
        $p = $this->row('mkt_products', $pid);
        $this->assertSame(['OFF_SHELF', null], [$p->status, $p->deleted_at]);
        $this->assertFalse(ProductHolds::installStopped($pid));
        $this->postJson(self::P."products/{$pid}/publish", [], $this->gw(70))->assertOk();
        $this->assertSame('ON_SALE', $this->st($pid));
    }

    public function test_input_rules(): void
    {
        $pid = $this->goods();
        $bad = [
            ['reason_code' => 'NOPE'], ['reason_code' => 'OTHER', 'reason' => '太短'], ['reason_code' => 'PARTNER_ASK', 'level' => 'GENERAL'], ['urgent' => true], ['level' => 'X'], ['reason' => '   '],
            ['evidence' => [['url' => 'javascript:alert(1)']]], ['evidence' => [['url' => '//evil.example/x']]], ['evidence' => array_fill(0, 10, ['url' => '/a.png'])],
        ];
        foreach ($bad as $x) {
            $this->ask($pid, 'PRODUCT_OFF_SHELF', $x)->assertStatus(422);
        }
        $this->ask($pid, 'PRODUCT_FORCE_DELIST')->assertStatus(422);
        // 下架、强制删除：违规轻重必须自己选，空的、没带都拒绝；暂停不用选
        foreach (['PRODUCT_OFF_SHELF', 'PRODUCT_FORCE_DELETE'] as $a) {
            foreach ([['level' => ''], ['level' => null], ['level' => null, 'reason_code' => 'PARTNER_ASK'], ['level' => null, 'reason_code' => 'MALWARE', 'urgent' => true]] as $x) {
                $this->assertArrayHasKey('level', $this->ask($pid, $a, $x)->assertStatus(422)->json('data.errors'));
                $this->postJson(self::A.'product-requests/preview', $x + ['product_id' => $pid, 'action' => $a, 'reason_code' => 'QUALITY', 'reason' => 'x'], $this->admin())->assertStatus(422);
            }
        }
        $this->postJson(self::A.'product-requests/preview', ['product_id' => $pid, 'action' => 'PRODUCT_PAUSE', 'reason_code' => 'QUALITY', 'reason' => 'x'], $this->admin())->assertOk();
        $this->ask($pid, 'PRODUCT_RELIST')->assertStatus(409);
        $this->ask($pid, 'PRODUCT_RESTORE')->assertStatus(409);
        $this->ask(999999, 'PRODUCT_PAUSE')->assertStatus(404);
        [$own] = $this->makeProduct();
        $this->ask($own, 'PRODUCT_OFF_SHELF')->assertStatus(409);
        $this->assertSame(0, DB::table('mkt_dual_reviews')->count());
        $rid = $this->open($pid, 'PRODUCT_OFF_SHELF', ['reason_code' => 'PARTNER_ASK', 'level' => 'NONE', 'evidence' => [['url' => '/files/1.png', 'name' => 'a', 'size' => 3, 'x' => 'drop']]]);
        $this->assertSame('NONE', $this->row('mkt_dual_reviews', $rid)->level);
        $this->assertSame([['file_id' => '', 'url' => '/files/1.png', 'name' => 'a', 'size' => 3]], $this->getJson(self::A."product-requests/{$rid}", $this->admin())->json('data.evidence'));
    }

    public function test_only_platform_admins(): void
    {
        $pid = $this->goods();
        $rid = $this->open($pid, 'PRODUCT_PAUSE');
        foreach ([$this->gw(5), $this->gw(70), $this->gw(1, 900, 'super_admin', true, 77)] as $h) {
            $this->getJson(self::A.'product-board', $h)->assertStatus(403);
            $this->getJson(self::A.'product-requests', $h)->assertStatus(403);
            $this->postJson(self::A."product-requests/{$rid}/approve", [], $h)->assertStatus(403);
            $this->postJson(self::A."product-board/{$pid}/emergency-pause", ['reason_code' => 'MALWARE', 'reason' => 'x', 'follow_action' => 'PRODUCT_PAUSE'], $h)->assertStatus(403);
            $this->postJson(self::A."product-board/{$pid}/notify-partner", ['content' => '您好'], $h)->assertStatus(403);
        }
        $this->assertSame('ON_SALE', $this->st($pid));
    }

    public function test_legacy_endpoints_keep_working_until_switched(): void
    {
        $pid = $this->goods();
        $rid = (int) $this->postJson(self::A."products/{$pid}/force-delist", ['reason' => '侵权'], $this->admin())->assertOk()->json('data.review_id');
        $v = $this->row('mkt_dual_reviews', $rid);
        $this->assertSame([$pid, 'OTHER', 'GENERAL'], [(int) $v->product_id, $v->reason_code, $v->level]);
        DB::table('mkt_products')->where('id', $pid)->update(['title' => '伙伴改了名字']); // 旧页面没有「我看过了」，不能因此批不了
        GovernSwitch::set('use_product_requests', 'on', '测试', '测试');
        $this->postJson(self::A."dual-reviews/{$rid}/approve", [], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'USE_PRODUCT_REQUESTS');
        $this->postJson(self::A."dual-reviews/{$rid}/reject", [], $this->admin(901))->assertStatus(409);
        GovernSwitch::set('use_product_requests', 'off', '测试', '测试');
        $this->postJson(self::A."dual-reviews/{$rid}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertSame('FORCE_DELISTED', $this->st($pid));
        $this->assertSame('ACTIVE', $this->hold($pid, 'OFF')->status);
    }

    public function test_legacy_approve_keeps_old_behaviour_while_switch_is_off(): void
    {
        $ask = fn (int $pid) => (int) $this->postJson(self::A."products/{$pid}/force-delist", ['reason' => '侵权'], $this->admin())->assertOk()->json('data.review_id');
        $go = fn (int $rid) => $this->postJson(self::A."dual-reviews/{$rid}/approve", [], $this->admin(901));
        // 网关查不到员工状态：旧入口照旧能批，新入口不能；查到确实离职的，两边都不能
        $pid = $this->goods();
        $rid = $ask($pid);
        $this->staff->down = true;
        $this->ok($rid)->assertStatus(503);
        $go($rid)->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertSame('FORCE_DELISTED', $this->st($pid));
        $this->staff->down = false;
        $this->staff->gone = [901];
        $rid = $ask($p2 = $this->goods());
        $go($rid)->assertStatus(403);
        $this->assertSame('ON_SALE', $this->st($p2));
        // 执行不了：旧入口报错、单子留着
        $this->staff->gone = [];
        DualReview::executor('PRODUCT_FORCE_DELIST', fn () => throw new MarketException('X', '现在不行', 409));
        $go($rid)->assertStatus(409)->assertJsonPath('code', 'X');
        $this->assertSame('PENDING', $this->row('mkt_dual_reviews', $rid)->status);
        // 新页面没上线：通知里不给打不开的地址，也不提申诉
        $n = DB::table('mkt_notifications')->where('event', 'like', 'govern.%')->get();
        $this->assertNotEmpty($n);
        foreach ($n as $x) {
            $this->assertStringNotContainsString('market-todo', (string) $x->link);
            $this->assertStringNotContainsString('申诉', $x->content);
        }
        GovernSwitch::set('use_product_requests', 'on', 't', 't');
        $this->done($this->goods(), 'PRODUCT_PAUSE');
        $this->assertStringContainsString('前申诉', DB::table('mkt_notifications')->where('event', 'govern.product.disposed')->orderByDesc('id')->value('content'));
        $this->assertStringContainsString('market-todo', DB::table('mkt_notifications')->where('event', 'govern.request.created')->orderByDesc('id')->value('link'));
    }

    public function test_rows_created_before_upgrade_still_work(): void
    {
        $pid = $this->goods();
        $id = DB::table('mkt_dual_reviews')->insertGetId(['action' => 'PRODUCT_FORCE_DELIST', 'target_type' => 'product', 'target_id' => (string) $pid, 'payload' => json_encode(['product_id' => $pid]), 'reason' => '旧单',
            'requested_by' => 900, 'status' => 'PENDING', 'open_key' => 1, 'created_at' => now()->subDays(30), 'updated_at' => now()->subDays(30)]);
        $this->assertSame(0, $this->sweep()['expired']);
        $this->postJson(self::A."dual-reviews/{$id}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertSame('FORCE_DELISTED', $this->st($pid));
    }

    public function test_generic_action_recheck_and_expiry(): void
    {
        $ran = 0;
        DualReview::executor('T_NEW', function () use (&$ran) {
            return ['n' => ++$ran];
        }, ['recheck' => true]);
        DualReview::executor('T_OLD', fn () => throw new MarketException('X', '不行', 409));
        $mk = function (string $a, array $x = []): int {
            $r = \Illuminate\Http\Request::create('/');
            $r->attributes->add(['platform_admin' => true, 'user_id' => 900, 'company_id' => 1]);

            return app(DualReview::class)->request($r, $a, 't', uniqid(), ['k' => 1], '原因', $x);
        };
        $go = fn (int $id) => $this->postJson(self::A."dual-reviews/{$id}/approve", [], $this->admin(901));
        $id = $mk('T_NEW');
        $this->staff->down = true;
        $go($id)->assertStatus(503);
        $this->staff->down = false;
        $this->staff->gone = [900];
        $go($id)->assertStatus(409)->assertJsonPath('code', 'REQUEST_STALE');
        $this->assertSame([0, 'STALE'], [$ran, $this->row('mkt_dual_reviews', $id)->status]);
        // 旧动作不查身份，MarketException 照旧退回待审
        $id = $mk('T_OLD');
        $go($id)->assertStatus(409);
        $this->assertSame('PENDING', $this->row('mkt_dual_reviews', $id)->status);
        $this->staff->gone = [];
        $id = $mk('T_NEW', ['expires_at' => now()->addMinute()->toDateTimeString()]);
        $this->at('+61 seconds');
        $go($id)->assertStatus(409)->assertJsonPath('code', 'REQUEST_EXPIRED');
        $this->assertSame(0, $ran);
        $go($mk('T_NEW'))->assertOk();
        $this->assertSame(1, $ran);
    }

    public function test_preview_creates_nothing(): void
    {
        $pid = $this->goods();
        $vid = (int) DB::table('mkt_products')->where('id', $pid)->value('current_version_id');
        $r = $this->postJson(self::A.'product-requests/preview', ['product_id' => $pid, 'action' => 'PRODUCT_RECALL', 'reason_code' => 'QUALITY', 'reason' => 'x', 'version_id' => $vid], $this->admin())->assertOk();
        $this->assertNull($r->json('data.recall.replacement'));
        $this->assertTrue($r->json('data.recall.is_current'));
        foreach (['PRODUCT_OFF_SHELF', 'PRODUCT_PAUSE', 'PRODUCT_FORCE_DELETE'] as $a) {
            $this->assertNotEmpty($this->postJson(self::A.'product-requests/preview', ['product_id' => $pid, 'action' => $a, 'reason_code' => 'QUALITY', 'reason' => 'x', 'level' => 'GENERAL'], $this->admin())->assertOk()->json('data.will'));
        }
        $this->assertSame([0, 0], [DB::table('mkt_dual_reviews')->count(), DB::table('mkt_notifications')->count()]);
        $this->getJson(self::A.'product-requests/options', $this->admin())->assertOk();
    }
}

<?php

namespace Tests\Modules\Govern;

use App\Modules\Govern\Services\GovernSwitch;
use App\Modules\Joint\Services\JointAgreements;
use App\Modules\Listing\Services\ListingSweep;
use App\Modules\Pricing\Services\PricingSweep;
use Illuminate\Support\Facades\DB;

/** 紧急暂停、到期删除、申诉、直接删除 / 找回、销售关口（契约 61 §1、§4.2、§4.7、§5、§9） */
final class HoldsTest extends GovernCase
{
    private function pause(int $pid, string $follow = 'PRODUCT_OFF_SHELF', int $uid = 900, string $role = 'super_admin', ?string $level = 'SEVERE')
    {
        return $this->postJson(self::A."product-board/{$pid}/emergency-pause", ['reason_code' => 'MALWARE', 'reason' => '发现后门', 'follow_action' => $follow, 'level' => $level], $this->gw(1, $uid, $role, true));
    }

    // ───────────── 紧急暂停 ─────────────

    public function test_emergency_only_by_super_and_auto_resumes(): void
    {
        $pid = $this->goods();
        $this->pause($pid, uid: 900, role: 'admin')->assertStatus(403);
        $this->assertSame('ON_SALE', $this->st($pid));
        $rid = (int) $this->pause($pid)->assertOk()->json('data.review_id');
        $this->assertSame('PAUSED', $this->st($pid));
        $this->ok($rid, 900)->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->at('+24 hours -2 seconds');
        $this->assertSame(0, $this->sweep()['resumed']);
        $this->at('+3 seconds');
        $this->sweep();
        $this->assertSame(['ON_SALE', 'LIFTED', 'EXPIRED'], [$this->st($pid), $this->hold($pid, 'EMERGENCY')->status, $this->row('mkt_dual_reviews', $rid)->status]);
        $this->sweep();
        $this->assertSame(1, $this->notes('govern.product.resumed', 70));
        // 没被批准的 7 天内谁都不能再用；7 天后可以
        $this->pause($pid, uid: 902)->assertStatus(409)->assertJsonPath('code', 'EMERGENCY_USED');
        $this->at('+6 days');
        $this->pause($pid)->assertOk();
    }

    public function test_emergency_approved_becomes_formal_hold_and_can_be_used_again(): void
    {
        $pid = $this->goods();
        $rid = (int) $this->pause($pid)->json('data.review_id');
        $x = $this->ok($rid); $this->assertSame(200, $x->status(), $x->getContent());
        $this->assertSame(['FORCE_DELISTED', 'LIFTED', 'ACTIVE'], [$this->st($pid), $this->hold($pid, 'EMERGENCY')->status, $this->hold($pid, 'OFF')->status]);
        $this->at('+25 hours');
        $this->sweep();
        $this->assertSame('FORCE_DELISTED', $this->st($pid));
        $this->done($pid, 'PRODUCT_RELIST');
        $r = $this->pause($pid);
        $this->assertSame(200, $r->status(), $r->getContent());
    }

    public function test_urgent_does_not_mean_partner_fault(): void
    {
        // 紧急暂停之后要下架、删除的：没选轻重就拒绝，商品照常在售
        $pid = $this->goods();
        foreach (['PRODUCT_OFF_SHELF', 'PRODUCT_FORCE_DELETE'] as $f) {
            foreach ([null, '', 'X'] as $l) {
                $this->assertArrayHasKey('level', $this->pause($pid, $f, level: $l)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->json('data.errors'));
            }
        }
        $this->assertSame(['ON_SALE', 0, 0], [$this->st($pid), DB::table('mkt_dual_reviews')->count(), DB::table('mkt_product_holds')->count()]);
        $this->pause($pid, 'PRODUCT_PAUSE', level: null)->assertOk(); // 继续暂停不扣分，不用选
        // 选什么就是什么：不算违规的，紧急删除也只是已下架，不产生扣分的违规下架
        foreach (['PRODUCT_OFF_SHELF' => 'NONE', 'PRODUCT_FORCE_DELETE' => 'NONE', '' => 'GENERAL'] as $f => $l) {
            $pid = $this->goods();
            $f = $f ?: 'PRODUCT_FORCE_DELETE';
            $rid = (int) $this->pause($pid, $f, level: $l)->assertOk()->json('data.review_id');
            $this->assertSame($l, $this->row('mkt_dual_reviews', $rid)->level);
            $this->ok($rid)->assertOk()->assertJsonPath('data.status', 'EXECUTED');
            $kind = $f === 'PRODUCT_OFF_SHELF' ? 'OFF' : 'DELETE';
            $this->assertSame([$l === 'NONE' ? 'OFF_SHELF' : 'FORCE_DELISTED', $l, $kind === 'DELETE'], [$this->st($pid), $this->hold($pid, $kind)->level, $this->row('mkt_products', $pid)->deleted_at !== null]);
            $this->assertSame($l === 'NONE' ? 0 : 1, DB::table('mkt_product_status_log')->where('product_id', $pid)->where('to', 'FORCE_DELISTED')->count());
        }
    }

    public function test_emergency_reject_and_withdraw_resume_at_once(): void
    {
        foreach (['reject' => 901, 'withdraw' => 900] as $op => $uid) {
            $pid = $this->goods();
            $rid = (int) $this->pause($pid)->json('data.review_id');
            $this->postJson(self::A."product-requests/{$rid}/{$op}", ['note' => '误报'], $this->admin($uid))->assertOk();
            $this->assertSame(['ON_SALE', 'LIFTED'], [$this->st($pid), $this->hold($pid, 'EMERGENCY')->status]);
        }
    }

    public function test_resume_never_overrides_what_happened_meanwhile(): void
    {
        // 伙伴自己下架、伙伴被冻结：只解除限制，不恢复在售
        foreach (['OFF_SHELF', 'LOCKED'] as $to) {
            $pid = $this->goods();
            $this->pause($pid)->assertOk();
            app(\App\Modules\Catalog\Services\ProductStateMachine::class)->transition($pid, $to, '期间发生');
            $this->at('+25 hours');
            $this->sweep();
            $this->assertSame([$to, 'LIFTED'], [$this->st($pid), $this->hold($pid, 'EMERGENCY')->status]);
        }
        // 期间价格变得不合规则 / 版本被召回：停在暂停，两边都通知
        $pid = $this->goods();
        $this->pause($pid)->assertOk();
        DB::table('mkt_product_versions')->where('product_id', $pid)->update(['review_status' => 'YANKED']);
        $this->at('+25 hours');
        $this->sweep();
        $this->assertSame('PAUSED', $this->st($pid));
        $this->assertSame([1, 1], [DB::table('mkt_notifications')->where('company_id', 70)->where('title', 'like', '%但还没恢复销售%')->count(), DB::table('mkt_notifications')->where('company_id', 1)->where('title', 'like', '%没能恢复销售%')->count()]);
    }

    public function test_bundle_does_not_resume_when_a_child_left(): void
    {
        $a = $this->goods();
        $b = $this->goods();
        [$bundle] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70, 'product_type' => 'BUNDLE', 'bundle_kind' => 'SAME_OWNER', 'title' => 'MKTMGR-组合'], [], false);
        foreach ([$a, $b] as $c) {
            DB::table('mkt_bundle_items')->insert(['bundle_product_id' => $bundle, 'child_product_id' => $c, 'child_sku_id' => DB::table('mkt_skus')->where('product_id', $c)->value('id'), 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->pause($bundle)->assertOk();
        app(\App\Modules\Catalog\Services\ProductStateMachine::class)->transition($a, 'OFF_SHELF', '子商品下架');
        $this->at('+25 hours');
        $this->sweep();
        $this->assertSame('PAUSED', $this->st($bundle));
    }

    public function test_emergency_reuses_someone_elses_open_request(): void
    {
        $pid = $this->goods();
        $rid = $this->open($pid, 'PRODUCT_FORCE_DELETE');
        $r = $this->pause($pid, 'PRODUCT_PAUSE', 901)->assertOk();
        $this->assertSame([$rid, true], [$r->json('data.review_id'), $r->json('data.reused_request')]);
        $v = $this->row('mkt_dual_reviews', $rid);
        $this->assertSame([1, 1], [(int) $v->urgent, DB::table('mkt_dual_reviews')->count()]);
        // 别人发起的，点紧急暂停的人可以批；而且不会变成「立即删除」
        $this->ok($rid, 901, ['ack_changes' => true])->assertOk()->assertJsonPath('data.status', 'EXECUTED')->assertJsonPath('data.result.deleted', false);
        $this->assertNull($this->row('mkt_products', $pid)->deleted_at);
    }

    public function test_resume_waits_when_upstream_is_down(): void
    {
        $pid = $this->goods();
        $this->pause($pid)->assertOk();
        $this->at('+25 hours');
        $down = true;
        $this->app->bind(\App\Modules\Listing\Services\Quota::class, fn () => new \App\Modules\Listing\Services\Quota(new \App\Modules\Core\Services\PartnerClient));
        config(['market.partner.url' => 'http://dead.test']);
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
        \Illuminate\Support\Facades\Http::fake(function () use (&$down) {
            return $down ? \Illuminate\Support\Facades\Http::response('', 502) : \Illuminate\Support\Facades\Http::response(['code' => 'OK', 'data' => []]);
        });
        $this->sweep();
        $this->assertSame(['PAUSED', 'ACTIVE'], [$this->st($pid), $this->hold($pid, 'EMERGENCY')->status]);
        $down = false;
        $this->sweep();
        $this->assertSame(['ON_SALE', 'LIFTED'], [$this->st($pid), $this->hold($pid, 'EMERGENCY')->status]);
    }

    // ───────────── 到期删除 ─────────────

    public function test_due_delete_lists_only_unless_everything_is_switched_on(): void
    {
        $pid = $this->goods();
        $other = $this->goods();
        $rid = $this->done($pid, 'PRODUCT_FORCE_DELETE');
        $this->done($other, 'PRODUCT_FORCE_DELETE');
        $gone = fn (int $id) => $this->row('mkt_products', $id)->deleted_at !== null;
        $this->assertFalse($gone($pid));
        GovernSwitch::set('delete_enabled', 'on', 't', 't');
        GovernSwitch::set('delete_only_ids', (string) $pid, 't', 't');
        $this->at('+7 days -2 seconds');
        $this->assertSame([], $this->sweep(true)['due_deletes']);
        $this->at('+3 seconds');
        $this->assertCount(2, $this->sweep(false)['due_deletes']);          // 没带参数
        GovernSwitch::set('delete_enabled', 'off', 't', 't');
        $this->assertCount(2, $this->sweep(true)['due_deletes']);           // 开关关
        GovernSwitch::set('delete_enabled', 'on', 't', 't');
        GovernSwitch::set('delete_only_ids', 'none', 't', 't');
        $this->assertCount(2, $this->sweep(true)['due_deletes']);           // 名单空 = 一个都不删
        $this->assertFalse($gone($pid) || $gone($other));
        $this->assertSame(1, $this->notes('govern.delete.due'));             // 一天一次
        $this->assertSame([2, 2], [$this->getJson(self::A.'product-requests?tab=due_delete', $this->admin(901))->json('data.total'), $this->getJson(self::A.'todo-summary', $this->admin(901))->json('data.due_deletes')]);
        GovernSwitch::set('delete_only_ids', (string) $pid, 't', 't');
        $this->assertSame(1, $this->sweep(true)['deleted']);
        $this->assertSame(0, $this->sweep(true)['deleted']);
        $this->assertSame([true, false, 'DONE'], [$gone($pid), $gone($other), $this->hold($pid, 'DELETE')->status]);
        $this->assertSame(1, $this->notes('govern.product.deleted', 70));
        $this->assertSame(3 + 3, DB::table('mkt_audit_logs')->where('action', 'govern.switch')->count());
        $this->assertNotNull($rid);
    }

    public function test_execute_delete_by_hand(): void
    {
        $pid = $this->goods();
        $rid = $this->done($pid, 'PRODUCT_FORCE_DELETE');
        $go = fn (int $u) => $this->postJson(self::A."product-requests/{$rid}/execute-delete", [], $this->admin($u));
        $go(901)->assertStatus(409);                                          // 没到期
        $hid = (int) $this->hold($pid, 'DELETE')->id;
        $this->at('+7 days +1 second');
        $go(900)->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->staff->gone = [901];
        $go(901)->assertStatus(403);
        $this->staff->gone = [];
        // 有没处理的申诉：不删
        DB::table('mkt_product_appeals')->insert(['hold_id' => $hid, 'product_id' => $pid, 'owner_company_id' => 70, 'kind' => 'APPEAL', 'content' => 'x', 'status' => 'OPEN', 'open_key' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $go(901)->assertStatus(409);
        DB::table('mkt_product_appeals')->update(['status' => 'REJECTED', 'open_key' => null]);
        $go(901)->assertOk()->assertJsonPath('data.already', false);
        $go(901)->assertOk()->assertJsonPath('data.already', true);
        $this->assertNotNull($this->row('mkt_products', $pid)->deleted_at);
        $this->assertSame(1, DB::table('mkt_products')->where('id', $pid)->count());
    }

    // ───────────── 申诉 ─────────────

    private function appeal(int $holdId, array $x = [], int $company = 70, string $role = 'super_admin')
    {
        return $this->postJson(self::P."holds/{$holdId}/appeals", $x + ['kind' => 'APPEAL', 'content' => '我们有原创证明，请重新核对'], $this->gw($company, 10, $role));
    }

    public function test_appeal_scope_and_accept(): void
    {
        $pid = $this->goods();
        $this->done($pid, 'PRODUCT_OFF_SHELF', ['level' => 'SEVERE', 'internal_note' => '内部线索XYZ', 'evidence' => [['url' => '/ev/secret.png']]]);
        $h = (int) $this->hold($pid, 'OFF')->id;
        // 伙伴看得到原因和期限，看不到内部的东西
        $body = $this->getJson(self::P.'products', $this->gw(70))->assertOk()->getContent().$this->getJson(self::P."products/{$pid}", $this->gw(70))->assertOk()->getContent();
        foreach (['内部线索', 'secret.png', 'requested_by', 'deleted_by', 'review_id'] as $no) {
            $this->assertFalse(str_contains($body, $no), "伙伴端回包里有 {$no}：".mb_substr($body, max(0, (int) mb_strpos($body, $no) - 80), 160));
        }
        $this->assertTrue($this->getJson(self::P."products/{$pid}", $this->gw(70))->json('data.hold.can_appeal'));
        $this->appeal($h, [], 80)->assertStatus(404);
        $this->appeal($h, [], 5)->assertStatus(404);
        $this->appeal(99999)->assertStatus(404);
        $this->appeal($h, ['content' => '太短'])->assertStatus(422);
        $aid = (int) $this->appeal($h)->assertOk()->json('data.id');
        $this->appeal($h)->assertStatus(409)->assertJsonPath('code', 'APPEAL_EXISTS');
        $do = fn (string $op, int $u, array $x = []) => $this->postJson(self::A."product-appeals/{$aid}/{$op}", $x + ['reply' => '核对过了'], $this->admin($u));
        $do('accept', 900, ['short_handed' => true, 'short_handed_reason' => '没人'])->assertStatus(409)->assertJsonPath('code', 'APPEAL_CONFLICT');
        $do('accept', 901)->assertStatus(409)->assertJsonPath('code', 'APPEAL_CONFLICT');
        $do('accept', 901, ['short_handed' => true])->assertStatus(422);
        $do('accept', 902, ['reply' => ' '])->assertStatus(422);
        $do('accept', 902)->assertOk()->assertJsonPath('data.product_status', 'OFF_SHELF')->assertJsonPath('data.need_revoke_score', true);
        $do('reject', 902)->assertStatus(409);
        $this->assertSame(['OFF_SHELF', 'LIFTED'], [$this->st($pid), $this->hold($pid, 'OFF')->status]);
        $this->postJson(self::P."products/{$pid}/publish", [], $this->gw(70))->assertOk();
        $this->assertSame('ON_SALE', $this->st($pid));
    }

    public function test_appeal_deadline_reject_and_short_handed(): void
    {
        $pid = $this->goods();
        $this->done($pid, 'PRODUCT_FORCE_DELETE');
        $h = $this->hold($pid, 'DELETE');
        $this->at('+7 days -2 seconds');
        $aid = (int) $this->appeal((int) $h->id)->assertOk()->json('data.id');
        $this->at('+1 day');
        GovernSwitch::set('delete_enabled', 'on', 't', 't');
        GovernSwitch::set('delete_only_ids', (string) $pid, 't', 't');
        $this->assertSame([0, '伙伴的申诉还没处理'], [($s = $this->sweep(true))['deleted'], $s['due_deletes'][0]['why']]);
        $this->postJson(self::A."product-appeals/{$aid}/reject", ['reply' => '证据不足', 'short_handed' => true, 'short_handed_reason' => '只有两个人'], $this->admin(901))->assertOk();
        $a = $this->row('mkt_product_appeals', $aid);
        $this->assertSame(['REJECTED', 1, '只有两个人'], [$a->status, (int) $a->short_handed, $a->short_handed_reason]);
        $this->assertGreaterThan($h->delete_due_at, $this->hold($pid, 'DELETE')->delete_due_at);
        $this->appeal((int) $h->id)->assertStatus(409);
        $this->assertSame(1, $this->sweep(true)['deleted']);
        // 没申诉过、过了 7 天的：不能再申诉；已整改不受限，但只是记录
        $p2 = $this->goods();
        $this->done($p2, 'PRODUCT_OFF_SHELF');
        $h2 = (int) $this->hold($p2, 'OFF')->id;
        $this->at('+7 days +1 second');
        $this->appeal($h2)->assertStatus(409)->assertJsonPath('code', 'APPEAL_EXPIRED');
        $a2 = (int) $this->appeal($h2, ['kind' => 'RECTIFY'])->assertOk()->json('data.id');
        $this->postJson(self::A."product-appeals/{$a2}/accept", ['reply' => '收到'], $this->admin(902))->assertOk()->assertJsonPath('data.lifted', false)->assertJsonPath('data.next', 'PRODUCT_RELIST');
        $this->assertSame('ACTIVE', $this->hold($p2, 'OFF')->status);
    }

    public function test_exited_partner_and_closed_feature_can_still_appeal(): void
    {
        $pid = $this->goods();
        $this->done($pid, 'PRODUCT_FORCE_DELETE', ['urgent' => true, 'reason_code' => 'ILLEGAL']);
        $h = (int) $this->hold($pid, 'DELETE')->id;
        \App\Modules\Core\Services\Features::override(['partner_listing' => false]);
        $this->sellers[70] = ['subject_id' => 0];                              // 伙伴身份全部退出
        \Illuminate\Support\Facades\Cache::flush();
        $this->appeal($h, [], 70, 'admin')->assertStatus(403);
        $aid = (int) $this->appeal($h)->assertOk()->json('data.id');
        $this->postJson(self::A."product-appeals/{$aid}/accept", ['reply' => '误判'], $this->admin(902))->assertOk();
        $p = $this->row('mkt_products', $pid);
        $this->assertSame([null, 'OFF_SHELF'], [$p->deleted_at, $p->status]);
        $this->assertFalse(\App\Modules\Govern\Services\ProductHolds::installStopped($pid));
    }

    public function test_appeal_withdraw(): void
    {
        $pid = $this->goods();
        $this->done($pid, 'PRODUCT_PAUSE');
        $h = (int) $this->hold($pid, 'PAUSE')->id;
        $aid = (int) $this->appeal($h)->json('data.id');
        $this->postJson(self::P."appeals/{$aid}/withdraw", [], $this->gw(80))->assertStatus(404);
        $this->postJson(self::P."appeals/{$aid}/withdraw", [], $this->gw(70))->assertOk();
        $this->postJson(self::P."appeals/{$aid}/withdraw", [], $this->gw(70))->assertStatus(409);
        $this->appeal($h)->assertOk();
    }

    // ───────────── 平台商品直接删除 / 找回 ─────────────

    public function test_delete_and_restore_own_product(): void
    {
        [$pid] = $this->makeProduct(['title' => 'MKTMGR-自营', 'on_sale_to' => now()->addDay(), 'description' => '说明', 'back_category_id' => $this->backCategory(), 'media' => json_encode(['screenshots' => ['a.png', 'b.png', 'c.png']])]);
        $del = fn (array $x = []) => $this->postJson(self::A."product-board/{$pid}/delete", $x + ['reason' => '不做了'], $this->admin());
        DB::table('lic_installations')->insert(['installation_id' => 'z1', 'license_id' => 1, 'company_id' => 5, 'product_id' => $pid, 'state' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue($this->getJson(self::A."product-board/{$pid}/delete-impact", $this->admin())->assertOk()->json('data.need_title'));
        // 在售、暂停：直接调接口也不能删，要先下架
        $why = fn () => collect($this->getJson(self::A."product-board/{$pid}", $this->admin())->json('data.row.actions'))->firstWhere('key', 'delete');
        foreach (['PAUSED', 'ON_SALE', 'OFF_SHELF'] as $to) {
            $del(['confirm_title' => 'MKTMGR-自营'])->assertStatus(409)->assertJsonPath('code', 'OFF_SHELF_FIRST');
            $this->assertSame([false, '商品还在卖或暂停销售，请先下架再删除'], [$why()['enabled'], $why()['why']]);
            $this->assertNull($this->row('mkt_products', $pid)->deleted_at);
            $this->postJson(self::A."products/{$pid}/status", ['to' => $to, 'reason' => 'x'], $this->admin())->assertOk();
        }
        $this->assertTrue($why()['enabled']);
        $del()->assertStatus(422)->assertJsonPath('code', 'CONFIRM_TITLE');
        $del(['confirm_title' => 'MKTMGR'])->assertStatus(422);
        $del(['reason' => ' '])->assertStatus(422);
        $del(['confirm_title' => ' MKTMGR-自营 '])->assertOk()->assertJsonPath('data.already', false);
        $del()->assertOk()->assertJsonPath('data.already', true);
        $p = $this->row('mkt_products', $pid);
        $this->assertSame(['OFF_SHELF', null], [$p->status, $p->on_sale_to]);
        $this->assertSame(1, DB::table('lic_installations')->where('product_id', $pid)->count());
        // 已删除的不能再上架、改状态；但订单、授权还查得到它
        $this->postJson(self::A."products/{$pid}/status", ['to' => 'ON_SALE', 'reason' => 'x'], $this->admin())->assertStatus(409)->assertJsonPath('code', 'PRODUCT_DELETED');
        $this->assertNotNull(app(\App\Modules\Catalog\Services\Catalog::class)->product($pid));
        $back = fn () => $this->postJson(self::A."product-board/{$pid}/restore", ['reason' => '误删'], $this->admin());
        $back()->assertOk()->assertJsonPath('data.status', 'OFF_SHELF');
        $back()->assertOk()->assertJsonPath('data.already', true);
        $this->postJson(self::A."products/{$pid}/status", ['to' => 'ON_SALE', 'reason' => 'x'], $this->admin())->assertOk();
        // 伙伴的商品不能直接删
        $theirs = $this->goods();
        foreach (['delete', 'restore'] as $op) {
            $this->postJson(self::A."product-board/{$theirs}/{$op}", ['reason' => 'x', 'confirm_title' => 'MKTMGR-商品'], $this->admin())->assertStatus(409)->assertJsonPath('code', 'NEED_DUAL_REVIEW');
        }
        // 在售的伙伴商品：强制删除走双人，必须写原因；批准前什么都没变，批准后先下架
        $this->ask($theirs, 'PRODUCT_FORCE_DELETE', ['reason' => ' '])->assertStatus(422);
        $rid = $this->open($theirs, 'PRODUCT_FORCE_DELETE');
        $this->assertSame('ON_SALE', $this->st($theirs));
        $this->ok($rid)->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertSame(['FORCE_DELISTED', null], [$this->st($theirs), $this->row('mkt_products', $theirs)->deleted_at]);
        // 草稿删了再找回还是草稿
        [$d] = $this->makeProduct(['status' => 'DRAFT']);
        $this->postJson(self::A."product-board/{$d}/delete", ['reason' => 'x'], $this->admin())->assertOk();
        $this->postJson(self::A."product-board/{$d}/restore", ['reason' => 'x'], $this->admin())->assertOk()->assertJsonPath('data.status', 'DRAFT');
    }

    public function test_deleted_product_follows_lock_and_partner_cannot_touch_it(): void
    {
        $pid = $this->goods();
        $this->done($pid, 'PRODUCT_FORCE_DELETE', ['urgent' => true, 'reason_code' => 'MALWARE']);
        $sm = app(\App\Modules\Catalog\Services\ProductStateMachine::class);
        $sm->transition($pid, 'LOCKED', '伙伴退出');
        $sm->transition($pid, 'OFF_SHELF', '伙伴恢复');
        foreach ([['put', "products/{$pid}", ['title' => '改名']], ['post', "products/{$pid}/skus", ['name' => 'x', 'pricing_mode' => 'ONE_TIME', 'list_price_cents' => 1]], ['post', "products/{$pid}/submit", []], ['post', "products/{$pid}/publish", []], ['post', "products/{$pid}/build", ['version' => '9.0.0', 'system_id' => 1]]] as [$m, $u, $b]) {
            $this->json(strtoupper($m), self::P.$u, $b, $this->gw(70))->assertStatus(409)->assertJsonPath('code', 'PRODUCT_DELETED');
        }
        $this->getJson(self::P."products/{$pid}", $this->gw(70))->assertOk();
        $live = $this->goods();
        $n = fn (string $qs) => array_column($this->getJson(self::P.'products?'.$qs, $this->gw(70))->assertOk()->json('data.items'), 'id');
        $this->assertSame([[$live, $pid], [$live], [$pid]], [$n(''), $n('deleted=0'), $n('deleted=1')]);
        $this->assertSame([1, 1, 2], array_map(fn ($q) => $this->getJson(self::P.'products?'.$q, $this->gw(70))->json('data.total'), ['deleted=0', 'deleted=1', '']));
        $this->getJson(self::P.'products?deleted=2', $this->gw(70))->assertStatus(422);
        foreach (['', 'deleted=0', 'deleted=1'] as $q) { // 别的伙伴看不到
            $this->assertSame(0, $this->getJson(self::P.'products?'.$q, $this->gw(80))->assertOk()->json('data.total'));
        }
        $this->assertSame([1, 3, 1], (function () { // 分页：总数按筛选后的算
            $this->goods();
            $this->goods();
            $r = $this->getJson(self::P.'products?deleted=0&per_page=2&page=2', $this->gw(70));

            return [count($r->json('data.items')), $r->json('data.total'), $this->getJson(self::P.'products?deleted=1&per_page=2', $this->gw(70))->json('data.total')];
        })());
    }

    // ───────────── 销售关口：同批里别的商品不受影响 ─────────────

    public function test_every_way_back_to_sale_is_gated_and_batches_survive(): void
    {
        $held = $this->goods();
        $free = $this->goods();
        foreach ([$held, $free] as $x) {
            $this->done($x, 'PRODUCT_OFF_SHELF', ['level' => 'NONE']);
        }
        $this->done($free, 'PRODUCT_RELIST');
        app(\App\Modules\Catalog\Services\ProductStateMachine::class)->transition($free, 'OFF_SHELF', 'x');
        DB::table('mkt_products')->whereIn('id', [$held, $free])->update(['on_sale_from' => now()->subMinute()]);
        app(ListingSweep::class)->run();
        $this->assertSame(['OFF_SHELF', 'ON_SALE'], [$this->st($held), $this->st($free)]);

        // 价格恢复
        [$h2, $f2] = [$this->goods(), $this->goods()];
        $this->done($h2, 'PRODUCT_PAUSE');
        app(\App\Modules\Catalog\Services\ProductStateMachine::class)->transition($f2, 'PAUSED', 'x');
        foreach ([$h2, $f2] as $x) {
            DB::table('mkt_products')->where('id', $x)->update(['price_status' => 'NEEDS_ADJUST']);
            DB::table('mkp_adjust_states')->insert(['product_id' => $x, 'since' => now()->subDays(3), 'grace_days' => 1, 'paused_by_price' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        app(PricingSweep::class)->run();
        $this->assertSame(['PAUSED', 'ON_SALE'], [$this->st($h2), $this->st($f2)]);
        $this->assertSame(1, DB::table('mkp_adjust_states')->where('product_id', $h2)->count());
        $this->assertTrue(method_exists(JointAgreements::class, 'activate'));
    }

    public function test_only_platform_decisions_leave_force_delisted(): void
    {
        $pid = $this->goods();
        $this->done($pid, 'PRODUCT_OFF_SHELF', ['level' => 'GENERAL']);
        foreach ([['by' => 'owner'], ['by' => 'schedule'], []] as $ctx) {
            try {
                app(\App\Modules\Catalog\Services\ProductStateMachine::class)->transition($pid, 'OFF_SHELF', 'x', 1, $ctx);
                $this->fail('不该放行');
            } catch (\App\Support\MarketException $e) {
                $this->assertSame(409, $e->status);
            }
        }
        $this->assertSame('FORCE_DELISTED', $this->st($pid));
        // 平台自己的商品：旧的违规下架状态，删除再找回不受影响
        [$own] = $this->makeProduct(['status' => 'FORCE_DELISTED']);
        foreach (['delete', 'restore'] as $op) {
            $this->postJson(self::A."product-board/{$own}/{$op}", ['reason' => 'x'], $this->admin())->assertOk();
        }
        $this->assertNull($this->row('mkt_products', $own)->deleted_at);
    }

    public function test_quota_is_not_leaked_when_going_live_fails(): void
    {
        $pid = $this->goods();
        $this->done($pid, 'PRODUCT_OFF_SHELF', ['level' => 'NONE']);
        try {
            app(\App\Modules\Listing\Services\Listings::class)->goLive((array) $this->row('mkt_products', $pid), 1, 'x');
            $this->fail('应该被拦');
        } catch (\App\Support\MarketException $e) {
            $this->assertSame('SALE_HOLD', $e->errorCode);
        }
        $this->assertSame([[], 0], [$this->quotaUsed, DB::table('mkl_quota_holds')->count()]);
        // 配额满：状态一起退回
        app(\App\Modules\Govern\Services\ProductHolds::class)->lift($pid, ['OFF'], 'x', 1);
        $this->quotaLimit = 0;
        $this->postJson(self::P."products/{$pid}/publish", [], $this->gw(70))->assertStatus(402);
        $this->assertSame('OFF_SHELF', $this->st($pid));
    }

    // ───────────── 其他定时任务 ─────────────

    public function test_sweep_heals_reminds_and_finishes_stuck(): void
    {
        [$a, $b, $c] = [$this->goods(), $this->goods(), $this->goods()];
        $ra = $this->open($a, 'PRODUCT_PAUSE');
        $rb = $this->open($b, 'PRODUCT_PAUSE');
        DB::table('mkt_dual_reviews')->where('id', $ra)->update(['status' => 'REJECTED']);      // 旧程序驳回的，不会清 guard_key
        DB::table('mkt_dual_reviews')->where('id', $rb)->update(['status' => 'EXECUTING', 'updated_at' => now()->subMinutes(11)]);
        $old = DB::table('mkt_dual_reviews')->insertGetId(['action' => 'LICENSE_GRANT', 'target_type' => 't', 'target_id' => '1', 'payload' => '{}', 'reason' => 'r', 'requested_by' => 900, 'status' => 'EXECUTING', 'open_key' => 1, 'created_at' => now(), 'updated_at' => now()->subHour()]);
        $rc = $this->open($c, 'PRODUCT_PAUSE');
        $n = $this->sweep();
        $this->assertSame([1, 1, 0], [$n['healed'], $n['stuck'], $n['reminded']]);
        $this->assertSame(['FAILED', 'EXECUTING'], [$this->row('mkt_dual_reviews', $rb)->status, $this->row('mkt_dual_reviews', $old)->status]);
        $this->ask($a, 'PRODUCT_PAUSE')->assertOk();
        $this->at('+49 hours');
        $this->assertSame(2, $this->sweep()['reminded']);
        $this->assertSame(0, $this->sweep()['reminded']);
        $this->assertNotNull($this->row('mkt_dual_reviews', $rc)->reminded_at);
    }

    public function test_notify_partner_is_plain_text_and_limited(): void
    {
        $pid = $this->goods();
        $go = fn (string $c, int $id = 0) => $this->postJson(self::A.'product-board/'.($id ?: $pid).'/notify-partner', ['content' => $c], $this->admin());
        $go('请更新说明<script>alert(1)</script>')->assertOk()->assertJsonPath('data.already', false);
        $go('请更新说明<script>alert(1)</script>')->assertOk()->assertJsonPath('data.already', true);
        $this->assertStringNotContainsString('<', DB::table('mkt_notifications')->where('event', 'govern.partner.message')->value('content'));
        foreach (range(2, 5) as $i) {
            $go('第几条'.$i)->assertOk();
        }
        $go('第六条')->assertStatus(429);
        $this->assertSame(5, $this->notes('govern.partner.message', 70));
        [$own] = $this->makeProduct();
        $go('您好', $own)->assertStatus(409);
    }

    public function test_unpublish_reason(): void
    {
        $pid = $this->goods();
        GovernSwitch::set('use_product_requests', 'on', 't', 't');
        $u = fn (array $x) => $this->postJson(self::P."products/{$pid}/unpublish", $x, $this->gw(70));
        $u([])->assertStatus(422);
        $u(['reason' => ' a '])->assertStatus(422);
        $u(['reason' => '准备改版'])->assertOk();
        $this->assertSame('伙伴下架：准备改版', DB::table('mkt_product_status_log')->where('product_id', $pid)->orderByDesc('id')->value('reason'));
        $this->assertSame(1, $this->notes('market.listing.unpublished', 1));
    }

    public function test_switch_command_and_migration_rerun(): void
    {
        $this->artisan('market:govern-switch', ['key' => 'delete_enabled', 'value' => 'on'])->assertFailed();
        $this->artisan('market:govern-switch', ['key' => 'delete_only_ids', 'value' => '1,x', '--by' => 'a', '--reason' => 'b'])->assertFailed();
        $this->artisan('market:govern-switch', ['key' => 'delete_only_ids', 'value' => '3,4', '--by' => 'a', '--reason' => 'b'])->assertSuccessful();
        $this->assertSame([3, 4], GovernSwitch::onlyIds());
        $pid = $this->goods();
        $rid = $this->open($pid, 'PRODUCT_PAUSE');
        $this->at('+4 days');
        $this->artisan('market:govern-sweep', ['--report' => true])->expectsOutputToContain('"没结束的单":['.$rid.']')->assertSuccessful();
        $this->assertSame('PENDING', $this->row('mkt_dual_reviews', $rid)->status); // 只看不动
        $this->artisan('market:govern-sweep')->assertSuccessful();
        $this->assertSame('EXPIRED', $this->row('mkt_dual_reviews', $rid)->status);
        $m = require database_path('migrations/2026_12_25_100001_add_market_govern.php');
        $m->up();
        $m->up();
        $cmds = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => $e->command)->filter(fn ($c) => str_contains((string) $c, 'govern-sweep'));
        $this->assertCount(1, $cmds);
        $this->assertStringNotContainsString('execute-deletes', (string) $cmds->first());
    }
}

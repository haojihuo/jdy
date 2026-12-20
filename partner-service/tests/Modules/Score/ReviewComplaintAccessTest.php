<?php

namespace Tests\Modules\Score;

use App\Modules\Score\Services\Relations;
use App\Modules\Score\Services\Reviews;
use Illuminate\Support\Facades\DB;

/** 评价（真实服务、关联企业权重 0）、投诉（必须有合作 / 委托关系、流程、跨企业隔离）、权限（契约 §10.5） */
class ReviewComplaintAccessTest extends ScoreTestCase
{
    public function test_review_requires_real_service_and_related_company_weight_is_zero(): void
    {
        $mid = $this->activeMembership(2301);
        $sid = $this->subjectId($mid);
        // 没有服务记录：不能评
        $this->postJson('/api/v1/partner/score/reviews', ['target' => 'delegation:NOPE', 'stars' => 5], $this->gw(3301))->assertStatus(403);

        $link = $this->delegationLink($mid, 3301, 'D-1');
        app(Reviews::class)->openTask($link, 'DELEGATION', 'D-1');
        // 别家企业拿同一个 target：看不到
        $this->postJson('/api/v1/partner/score/reviews', ['target' => 'delegation:D-1', 'stars' => 5], $this->gw(3302))->assertStatus(403);
        // 普通成员（非对接人）不能评
        $this->postJson('/api/v1/partner/score/reviews', ['target' => 'delegation:D-1', 'stars' => 5], $this->gw(3301, 55, 'member'))->assertStatus(403);
        $this->postJson('/api/v1/partner/score/reviews', ['target' => 'delegation:D-1', 'stars' => 9], $this->gw(3301))->assertStatus(422);
        $r = $this->ok($this->postJson('/api/v1/partner/score/reviews', ['target' => 'delegation:D-1', 'stars' => 4, 'content' => '不错'], $this->gw(3301)));
        $this->assertSame(1.0, (float) DB::table('ps_reviews')->where('id', $r['id'])->value('weight'));
        // 同一任务二次评价：非法迁移
        $this->postJson('/api/v1/partner/score/reviews', ['target' => 'delegation:D-1', 'stars' => 4], $this->gw(3301))->assertStatus(409);

        // 关联企业（同法人 / 同手机号等强信号）评价权重 0
        $rel = app(Relations::class);
        $rel->signal(2301, 'LEGAL_PERSON', 'h-legal');
        $rel->signal(3303, 'LEGAL_PERSON', 'h-legal');
        $link2 = $this->delegationLink($mid, 3303, 'D-2');
        app(Reviews::class)->openTask($link2, 'DELEGATION', 'D-2');
        $r2 = $this->ok($this->postJson('/api/v1/partner/score/reviews', ['target' => 'delegation:D-2', 'stars' => 5, 'recommend' => true], $this->gw(3303)));
        $this->assertSame(0.0, (float) DB::table('ps_reviews')->where('id', $r2['id'])->value('weight'));
        $this->assertSame(0.0, (float) ($rel->relatedWeights(2301)[3303] ?? 1));
        $this->assertTrue($this->ok($this->getJson('/api/v1/internal/partner/relations/check?company_a=2301&company_b=3303', $this->internal()))['related']);
        // 关联企业的好评不加 PRAISE 分
        $this->assertSame(0, DB::table('ps_score_events')->where('subject_id', $sid)->where('type_code', 'PRAISE')->count());
        // 星级聚合只算非关联：1 条 4 星
        $agg = Reviews::aggregate($sid, $rel->relatedWeights(2301));
        $this->assertSame(1, (int) $agg['shares']);
    }

    public function test_complaint_needs_relation_and_is_isolated(): void
    {
        $mid = $this->activeMembership(2302);
        $sid = $this->subjectId($mid);
        $this->postJson('/api/v1/partner/score/complaints', ['subject_id' => $sid, 'type' => array_key_first(\App\Modules\Score\Services\Complaints::TYPES), 'content' => '没关系也投诉'], $this->gw(3311))
            ->assertStatus(403)->assertJsonPath('code', 'RELATION_REQUIRED');

        $this->delegationLink($mid, 3311, 'D-9');
        $type = array_key_first(\App\Modules\Score\Services\Complaints::TYPES);
        $c = $this->ok($this->postJson('/api/v1/partner/score/complaints', ['target' => 'delegation:D-9', 'type' => $type, 'content' => '交付拖延', 'evidence' => ['456']], $this->gw(3311)));
        $no = $c['complaint_no'];
        // 同事由重复投诉
        $this->postJson('/api/v1/partner/score/complaints', ['target' => 'delegation:D-9', 'type' => $type, 'content' => '再投'], $this->gw(3311))->assertStatus(409);
        // 证据登记：投诉方所有、共享给被投诉伙伴企业
        $this->assertTrue(DB::table('pt_files')->where('oss_file_id', 456)->where('owner_company_id', 3311)->where('shared_company_id', 2302)->where('ref_type', 'complaint')->where('ref_id', $no)->exists());
        // 别的企业看不到、撤不了
        $this->getJson('/api/v1/partner/score/complaints/'.$no, $this->gw(3312))->assertStatus(404);
        $this->postJson('/api/v1/partner/score/complaints/'.$no.'/withdraw', [], $this->gw(3312))->assertStatus(404);
        // 未受理的单子对伙伴来说不存在：申辩答 404，不答状态冲突（否则能试出有这张单）
        $this->postJson('/api/v1/partner/score/me/complaints/'.$no.'/defense', ['content' => 'x'], $this->gw(2302))->assertStatus(404);
        // 平台受理 → 伙伴申辩 → 裁定成立 → 扣分
        $this->ok($this->postJson('/api/v1/partner/admin/score/complaints/'.$no.'/accept', [], $this->admin()));
        $this->postJson('/api/v1/partner/admin/score/complaints/'.$no.'/accept', [], $this->admin())->assertStatus(409);
        $this->ok($this->postJson('/api/v1/partner/score/me/complaints/'.$no.'/defense', ['content' => '客户需求变更'], $this->gw(2302)));
        $ruled = $this->ok($this->postJson('/api/v1/partner/admin/score/complaints/'.$no.'/rule', ['ruling' => 'UPHELD', 'note' => '成立'], $this->admin()));
        $this->assertSame('RULED', $ruled['status']);
        $this->assertTrue(DB::table('ps_score_events')->where('subject_id', $sid)->where('type_code', 'like', 'COMPLAINT_%')->exists());
        // 别的伙伴看不到这单
        $other = $this->activeMembership(2303);
        $this->getJson('/api/v1/partner/score/me/complaints/'.$no, $this->gw(2303))->assertStatus(404);
        $this->assertNotNull($other);
    }

    public function test_permissions(): void
    {
        $this->activeMembership(2304);
        // 无网关口令
        $this->getJson('/api/v1/partner/score/me/score')->assertStatus(403);
        $this->getJson('/api/v1/partner/admin/score/settings')->assertStatus(403);
        $this->getJson('/api/v1/internal/partner/scores?subject_ids=1')->assertStatus(403);
        // 非平台管理员调平台接口
        $this->getJson('/api/v1/partner/admin/score/settings', $this->gw(2304))->assertStatus(403);
        $this->putJson('/api/v1/partner/admin/score/settings', ['shadow_days' => 0], $this->gw(2304))->assertStatus(403);
        // 伙伴企业的普通成员（无伙伴岗位）越权读伙伴数据
        $this->getJson('/api/v1/partner/score/me/score', $this->gw(2304, 77, 'member'))->assertStatus(403);
        // 平台管理员正常
        $set = $this->ok($this->getJson('/api/v1/partner/admin/score/settings', $this->admin()));
        $this->assertSame(90, (int) $set['shadow_days']);
        // 伙伴本人：summary（J 概览卡）形状
        $sum = $this->ok($this->getJson('/api/v1/partner/score/summary', $this->gw(2304)));
        foreach (['score', 'total', 'tier', 'tags', 'stars', 'review_count', 'in_protection'] as $k) {
            $this->assertArrayHasKey($k, $sum);
        }
        // 企业端信誉卡不出数字分（Z13）
        $rep = $this->ok($this->getJson('/api/v1/partner/score/reputation/'.$this->subjectId(DB::table('pt_memberships')->where('company_id', 2304)->value('id')), $this->gw(3399)));
        $this->assertArrayNotHasKey('total', $rep);
    }

    public function test_manual_event_and_model_publish_need_second_person(): void
    {
        $mid = $this->activeMembership(2305);
        $e = $this->ok($this->postJson('/api/v1/partner/admin/score/score-events', ['membership_id' => $mid, 'points' => -8, 'reason' => '人工'], $this->admin(901)));
        $this->assertSame('PENDING_APPROVAL', $e['status']);
        $this->postJson('/api/v1/partner/admin/score/score-events/'.$e['id'].'/approve', [], $this->admin(901))->assertStatus(409);
        $this->assertSame('ACTIVE', $this->ok($this->postJson('/api/v1/partner/admin/score/score-events/'.$e['id'].'/approve', [], $this->admin(902)))['status']);

        $model = DB::table('ps_models')->where('role_type_code', 'SW_SP')->where('status', 'ACTIVE')->first();
        $draft = $this->ok($this->postJson('/api/v1/partner/admin/score/models/'.$model->id.'/copy', [], $this->admin(901)));
        $this->postJson('/api/v1/partner/admin/score/models/'.$draft['id'].'/publish', ['effective_at' => now()->addDay()->toDateString()], $this->admin(901))->assertStatus(422);
        $this->ok($this->postJson('/api/v1/partner/admin/score/models/'.$draft['id'].'/publish', ['immediate' => true], $this->admin(901)));
        $this->postJson('/api/v1/partner/admin/score/models/'.$draft['id'].'/approve', [], $this->admin(901))->assertStatus(409);
        $this->assertSame('ACTIVE', $this->ok($this->postJson('/api/v1/partner/admin/score/models/'.$draft['id'].'/approve', [], $this->admin(902)))['status']);
        $this->assertSame('ARCHIVED', DB::table('ps_models')->where('id', $model->id)->value('status'));
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\FakeSources;
use Tests\TestCase;

/**
 * X3（契约 23 C6 + E2）：评分规则版本、试算、变更待审单（提交 / 复核 / 拒绝 / 撤回 / 回滚）、生效后立即重算、
 * cs_health_daily 日快照与趋势、审计（jdy-log-client）。
 */
class ScoreRuleTest extends TestCase
{
    private const BASE = '/api/v1/platform/customer-center';

    protected function setUp(): void
    {
        parent::setUp();
        FakeSources::standard()->install();
        $this->artisan('custops:snapshot')->assertSuccessful();
    }

    /** @return array<string, mixed> */
    private function submit(int $user, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::BASE.'/score-rules/changes', $body + ['base_version' => 1, 'reason' => '活跃权重上调'], $this->gw($user));
    }

    public function test_v1_is_seeded_active_and_snapshot_records_version_and_parts(): void
    {
        $r = $this->getJson(self::BASE.'/score-rules', $this->gw())->assertOk();
        $this->assertSame(1, $r->json('data.active.version'));
        $this->assertSame('active', $r->json('data.active.status'));
        $this->assertEqualsWithDelta(0.35, $r->json('data.active.config.weights.A'), 1e-9);
        $this->assertNotEmpty($r->json('data.schema'));
        $this->assertNull($r->json('data.pending'));
        $this->assertSame(4, $r->json('data.snapshot_companies'));

        $row = $this->getJson(self::BASE.'/customers?keyword=杭州', $this->gw())->assertOk()->json('data.items.0');
        $this->assertSame(1, $row['rules_version']);
        $this->assertSame(['A', 'U', 'B', 'P', 'E'], array_keys($row['score_parts']));

        // 夜间快照同时写了 cs_health_daily（每家一行，记规则版本）
        $this->assertSame(4, DB::table('cs_health_daily')->count());
        $h = DB::table('cs_health_daily')->where('company_id', 12)->first();
        $this->assertSame(1, (int) $h->rules_version);
        $this->assertSame((int) $row['health_score'], (int) $h->health_score);
    }

    public function test_preview_validates_and_does_not_write(): void
    {
        $this->postJson(self::BASE.'/score-rules/preview', ['config' => ['weights' => ['A' => 0.5]]], $this->gw())
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['data' => ['errors' => ['weights']]]);
        $this->postJson(self::BASE.'/score-rules/preview', ['config' => ['bogus' => ['x' => 1]]], $this->gw(901))
            ->assertStatus(422)->assertJsonStructure(['data' => ['errors' => ['bogus.x']]]);
        $this->postJson(self::BASE.'/score-rules/preview', ['config' => ['color' => ['yellow_min' => 80]]], $this->gw(902))
            ->assertStatus(422)->assertJsonStructure(['data' => ['errors' => ['color.yellow_min']]]);

        $before = DB::table('cs_customer_snapshot')->pluck('health_score', 'company_id')->all();
        $r = $this->postJson(self::BASE.'/score-rules/preview', ['config' => ['color' => ['green_min' => 95, 'yellow_min' => 90]]], $this->gw(903))->assertOk();
        $this->assertSame(1, $r->json('data.base_version'));
        $this->assertSame(['color.green_min', 'color.yellow_min'], array_column($r->json('data.items'), 'key'));
        $this->assertSame(2, $r->json('data.preview.total'), '试算只统计默认可见的企业');
        $this->assertSame(0, $r->json('data.preview.after.health_color.green'));
        $this->assertSame($before, DB::table('cs_customer_snapshot')->pluck('health_score', 'company_id')->all(), '试算不写库');
        // 同一人 3 秒内再试算 → 429
        $this->postJson(self::BASE.'/score-rules/preview', ['config' => []], $this->gw(903))->assertStatus(429);
    }

    public function test_submit_then_other_admin_approves_and_scores_are_recomputed(): void
    {
        $c = $this->submit(900, ['title' => '收紧绿色', 'config' => ['color' => ['green_min' => 95, 'yellow_min' => 90]]])->assertStatus(201)->json('data');
        $this->assertSame('pending', $c['status']);
        // X4 §1.1 ReviewChange 形状
        $this->assertSame('update', $c['meta']['kind']);
        $this->assertSame(1, $c['meta']['base_version']);
        $this->assertSame(['color.green_min', 'color.yellow_min'], array_column($c['diff'], 'key'));
        $this->assertSame(['key' => 'color.green_min', 'label' => '健康分档位 · 绿色下限', 'kind' => 'value', 'before' => 70, 'after' => 95], $c['diff'][0]);
        $this->assertNotNull($c['meta']['preview']);
        $this->assertSame('收紧绿色', $c['title']);
        $this->assertSame('活跃权重上调', $c['note']);
        $this->assertSame(900, $c['requested_by']);
        $this->assertTrue($c['requested_by_me']);
        $this->assertSame(['approve' => false, 'reject' => false, 'withdraw' => true], $c['actions'], '提交人不能复核自己的');
        $this->assertSame('customer_score_rules', $c['subject']['type']);
        $this->assertNotEmpty($c['effect']);

        // 列表：X4 同形接口
        $list = $this->getJson(self::BASE.'/score-rules/changes?status=pending', $this->gw(901))->assertOk();
        $this->assertSame(1, $list->json('data.pending_count'));
        $this->assertCount(1, $list->json('data.items'));
        $this->assertFalse($list->json('data.items.0.requested_by_me'));
        $this->assertSame(['approve' => true, 'reject' => true, 'withdraw' => false], $list->json('data.items.0.actions'));
        $this->assertSame([], $this->getJson(self::BASE.'/score-rules/changes?status=history', $this->gw(901))->json('data.items'));
        $this->getJson(self::BASE.'/score-rules/changes?status=approved', $this->gw(901))->assertStatus(422);

        // 只能有一张 pending
        $this->submit(901, ['config' => ['weights' => ['A' => 0.4, 'U' => 0.2]]])->assertStatus(409)->assertJsonPath('code', 'CHANGE_PENDING');
        // 自己不能复核 / 拒绝
        $this->postJson(self::BASE.'/score-rules/changes/'.$c['id'].'/approve', [], $this->gw(900))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->postJson(self::BASE.'/score-rules/changes/'.$c['id'].'/reject', ['reason' => '不行'], $this->gw(900))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        // 别人不能撤回；没有这张单 404
        $this->postJson(self::BASE.'/score-rules/changes/'.$c['id'].'/withdraw', [], $this->gw(901))->assertStatus(403)->assertJsonPath('code', 'NOT_REQUESTER');
        $this->postJson(self::BASE.'/score-rules/changes/999/approve', [], $this->gw(901))->assertStatus(404)->assertJsonPath('code', 'CHANGE_NOT_FOUND');

        $a = $this->postJson(self::BASE.'/score-rules/changes/'.$c['id'].'/approve', ['note' => '同意'], $this->gw(901))->assertOk();
        $this->assertSame('approved', $a->json('data.status'));
        $this->assertSame(2, $a->json('data.meta.result_version'));
        $this->assertSame(4, $a->json('data.meta.rescored'));
        $this->assertSame(901, $a->json('data.reviewed_by'));
        $this->assertSame('同意', $a->json('data.review_note'));
        $this->assertSame(['approve' => false, 'reject' => false, 'withdraw' => false], $a->json('data.actions'));
        $this->assertSame(1, count($this->getJson(self::BASE.'/score-rules/changes?status=history', $this->gw(901))->json('data.items')));
        // 再处理同一张 → 409
        $this->postJson(self::BASE.'/score-rules/changes/'.$c['id'].'/approve', [], $this->gw(902))->assertStatus(409)->assertJsonPath('code', 'CHANGE_NOT_PENDING');

        $idx = $this->getJson(self::BASE.'/score-rules', $this->gw())->json('data');
        $this->assertSame(2, $idx['active']['version']);
        $this->assertSame(900, $idx['active']['created_by']);
        $this->assertSame(901, $idx['active']['approved_by']);
        $this->assertSame(['active', 'retired'], array_column($idx['versions'], 'status'));
        $this->assertSame(1, DB::table('cs_score_rules')->where('status', 'active')->count());

        // 立即按新规则重算：没有绿色了，快照与当天 cs_health_daily 都记 v2
        $this->assertSame(0, DB::table('cs_customer_snapshot')->where('health_color', 'green')->count());
        $this->assertSame(4, DB::table('cs_customer_snapshot')->where('rules_version', 2)->count());
        $this->assertSame(4, DB::table('cs_health_daily')->where('rules_version', 2)->count());
        // 之后的夜间快照也用 v2
        $this->artisan('custops:snapshot')->assertSuccessful();
        $this->assertSame(4, DB::table('cs_customer_snapshot')->where('rules_version', 2)->count());

        // 版本详情带与上一版的 diff
        $v = $this->getJson(self::BASE.'/score-rules/versions/2', $this->gw())->assertOk();
        $this->assertSame(['color.green_min', 'color.yellow_min'], array_column($v->json('data.diff_from_previous'), 'key'));
        $this->getJson(self::BASE.'/score-rules/versions/9', $this->gw())->assertStatus(404);

        // 审计：提交 / 复核走 jdy-log-client，L2 → level 3
        $acts = DB::table('jdy_log_outbox')->get()->map(fn ($r) => json_decode($r->payload, true))->filter(fn ($p) => str_starts_with($p['action'], 'score_rule.'))->values();
        $ok = $acts->where('result', 'success');
        $this->assertSame(['score_rule.change_submit', 'score_rule.change_approve'], $ok->pluck('action')->values()->all());
        $this->assertSame([3, 3], $ok->pluck('level')->values()->all());
        $this->assertSame(901, $ok->last()['actor_user_id']);
        $this->assertTrue($acts->contains(fn ($p) => $p['action'] === 'score_rule.change_approve' && $p['result'] === 'fail' && $p['error_code'] === 'TWO_PERSON_REQUIRED'));
    }

    public function test_reject_withdraw_stale_and_rollback(): void
    {
        $c = $this->submit(900, ['config' => ['weights' => ['A' => 0.4, 'U' => 0.2]]])->assertStatus(201)->json('data');
        $this->postJson(self::BASE.'/score-rules/changes/'.$c['id'].'/reject', [], $this->gw(901))->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->postJson(self::BASE.'/score-rules/changes/'.$c['id'].'/reject', ['reason' => '   '], $this->gw(901))->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->postJson(self::BASE.'/score-rules/changes/'.$c['id'].'/reject', ['reason' => '权重先别动'], $this->gw(901))
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.review_note', '权重先别动');

        $c = $this->submit(900, ['config' => ['weights' => ['A' => 0.4, 'U' => 0.2]]])->assertStatus(201)->json('data');
        $this->postJson(self::BASE.'/score-rules/changes/'.$c['id'].'/withdraw', ['reason' => '想再看看'], $this->gw(900))->assertOk()
            ->assertJsonPath('data.status', 'withdrawn')->assertJsonPath('data.review_note', '想再看看');

        // 没变化不让提交；基准版本不对 409
        $this->submit(900, ['config' => ['weights' => ['A' => 0.35]]])->assertStatus(422)->assertJsonPath('code', 'NO_CHANGE');
        $this->postJson(self::BASE.'/score-rules/changes', ['base_version' => 7, 'reason' => 'x1', 'config' => ['pay' => ['paid' => 50, 'no_overage' => 30]]], $this->gw(900))
            ->assertStatus(409)->assertJsonPath('code', 'STALE_VERSION');
        $this->postJson(self::BASE.'/score-rules/changes', ['base_version' => 1, 'reason' => 'x1'], $this->gw(900))->assertStatus(422);

        // v2 生效
        $c = $this->submit(900, ['config' => ['pay' => ['paid' => 50, 'no_overage' => 30]]])->json('data');
        $this->postJson(self::BASE.'/score-rules/changes/'.$c['id'].'/approve', [], $this->gw(901))->assertOk();

        // 回滚到 v1：同样要另一人复核；基准是 v2
        $this->postJson(self::BASE.'/score-rules/changes', ['base_version' => 2, 'reason' => '效果不好', 'rollback_to' => 2], $this->gw(901))->assertStatus(422);
        $this->postJson(self::BASE.'/score-rules/changes', ['base_version' => 2, 'reason' => '效果不好', 'rollback_to' => 5], $this->gw(901))->assertStatus(404);
        $rb = $this->postJson(self::BASE.'/score-rules/changes', ['base_version' => 2, 'reason' => '效果不好', 'rollback_to' => 1], $this->gw(901))->assertStatus(201)->json('data');
        $this->assertSame('rollback', $rb['meta']['kind']);
        $this->assertSame(1, $rb['meta']['rollback_to']);
        $this->assertSame('回滚到 v1', $rb['title']);
        $this->assertSame(['pay.paid', 'pay.no_overage'], array_column($rb['diff'], 'key'));
        $this->postJson(self::BASE.'/score-rules/changes/'.$rb['id'].'/approve', [], $this->gw(900))->assertOk()->assertJsonPath('data.meta.result_version', 3);
        $v3 = $this->getJson(self::BASE.'/score-rules/versions/3', $this->gw())->json('data');
        $this->assertSame('rollback', $v3['source']);
        $this->assertSame(60, $v3['config']['pay']['paid']);

        // 基准过期的待审单复核时 409（提交后另一张先生效）
        $c1 = $this->postJson(self::BASE.'/score-rules/changes', ['base_version' => 3, 'reason' => '再调', 'config' => ['pay' => ['paid' => 40, 'no_overage' => 40]]], $this->gw(900))->json('data');
        DB::table('cs_score_rules')->where('status', 'active')->update(['status' => 'retired']);
        DB::table('cs_score_rules')->insert(['version' => 4, 'name' => 'x', 'config' => DB::table('cs_score_rules')->where('version', 3)->value('config'),
            'status' => 'active', 'source' => 'change', 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson(self::BASE.'/score-rules/changes/'.$c1['id'].'/approve', [], $this->gw(901))->assertStatus(409)->assertJsonPath('code', 'STALE_VERSION');
        $this->assertSame('pending', DB::table('cs_score_rule_changes')->where('id', $c1['id'])->value('status'), '基准变了单子保持 pending，由复核人拒绝');
    }

    public function test_health_trend_endpoint_and_overview_section(): void
    {
        $day = fn (int $ago) => now('Asia/Shanghai')->subDays($ago)->toDateString();
        foreach ([40 => 50, 10 => 60, 2 => 65] as $ago => $score) {
            DB::table('cs_health_daily')->insert(['company_id' => 12, 'day' => $day($ago), 'rules_version' => 1, 'health_score' => $score,
                'health_color' => 'yellow', 'activity' => 'low', 'activity_score' => 40, 'risk' => 'medium', 'potential' => 'low',
                'risk_reasons' => '["expire_30d"]', 'parts' => '{"A":40,"U":50,"B":60,"P":80,"E":100}', 'created_at' => now(), 'updated_at' => now()]);
        }
        $r = $this->getJson(self::BASE.'/customers/12/health-trend?days=30', $this->gw())->assertOk();
        $items = $r->json('data.items');
        $this->assertSame([$day(10), $day(2), $day(0)], array_column($items, 'date'), '按日升序，只含窗口内');
        $this->assertSame(['A' => 40, 'U' => 50, 'B' => 60, 'P' => 80, 'E' => 100], $items[0]['parts']);
        $this->assertSame(['expire_30d'], $items[0]['risk_reasons']);
        $this->assertCount(4, $this->getJson(self::BASE.'/customers/12/health-trend?days=90', $this->gw())->json('data.items'));
        $this->getJson(self::BASE.'/customers/12/health-trend?days=11', $this->gw())->assertStatus(422);
        $this->getJson(self::BASE.'/customers/999/health-trend', $this->gw())->assertStatus(404);

        $ov = $this->getJson(self::BASE.'/customers/12/overview', $this->gw())->assertOk();
        $this->assertSame('ok', $ov->json('data.sections.health_trend.status'));
        $this->assertCount(3, $ov->json('data.sections.health_trend.data.items'));
        $this->assertSame(1, $ov->json('data.sections.snapshot.data.rules_version'));
    }

    public function test_rule_endpoints_require_platform_admin_via_gateway(): void
    {
        $this->getJson(self::BASE.'/score-rules')->assertStatus(403)->assertJsonPath('code', 'CUSTOPS_FORBIDDEN');
        $this->postJson(self::BASE.'/score-rules/changes', ['base_version' => 1, 'reason' => 'xx', 'config' => ['pay' => ['paid' => 50, 'no_overage' => 30]]], $this->gw(900, false))
            ->assertStatus(403)->assertJsonPath('code', 'PLATFORM_ONLY');
        $this->assertSame(0, DB::table('cs_score_rule_changes')->count());
    }

    public function test_tags_and_refresh_are_audited_through_log_client(): void
    {
        $t = $this->postJson(self::BASE.'/tags', ['name' => '重点客户', 'color' => 'warning'], $this->gw())->assertStatus(201)->json('data');
        $this->putJson(self::BASE.'/customers/12/tags', ['tag_ids' => [$t['id']]], $this->gw())->assertOk();
        $this->postJson(self::BASE.'/customers/12/refresh', [], $this->gw())->assertOk()->assertJsonPath('data.sections.snapshot.data.tags.0.name', '重点客户');
        $acts = DB::table('jdy_log_outbox')->get()->map(fn ($r) => json_decode($r->payload, true));
        foreach (['tag.create', 'customer.tags.update', 'customer.snapshot.refresh'] as $a) {
            $rec = $acts->firstWhere('action', $a);
            $this->assertNotNull($rec, $a);
            $this->assertSame(2, $rec['level'], $a.' 是 L1');
        }
        $this->assertSame(['before' => [], 'after' => [$t['id']]], $acts->firstWhere('action', 'customer.tags.update')['diff']);
        // 单家刷新也写当天的 cs_health_daily
        $this->assertSame(1, DB::table('cs_health_daily')->where('company_id', 12)->count());
    }

    /** RT1：认不出人一律拒绝；查不到提交人的旧单子可以驳回 */
    public function test_unregistered_people_cannot_review(): void
    {
        $body = ['config' => ['color' => ['green_min' => 95, 'yellow_min' => 90]]];
        $this->eachBadStaffMap(0, 900, fn (string $why) => $this->assertStaffRefused($this->submit(900, $body), '提交：'.$why));
        $id = $this->submit(900, $body)->assertStatus(201)->json('data.id');
        $u = self::BASE.'/score-rules/changes/'.$id;
        $this->eachBadStaffMap(900, 901, fn (string $why) => $this->assertStaffRefused($this->postJson($u.'/approve', [], $this->gw(901)), '复核：'.$why));
        $this->assertSame('pending', DB::table('cs_score_rule_changes')->where('id', $id)->value('status'));
        \Jdy2\OpsClient\SameStaff::useMap([901 => 1]);
        $this->postJson($u.'/reject', ['reason' => '提交人没登记'], $this->gw(901))->assertOk()->assertJsonPath('data.status', 'rejected');
    }
}

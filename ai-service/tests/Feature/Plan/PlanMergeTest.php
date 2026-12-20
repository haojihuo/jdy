<?php

namespace Tests\Feature\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Modify\ExecutionReport;
use App\Domain\Generation\Plan\PlanDiff;
use App\Domain\Generation\Plan\ReferenceIndex;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnStream;
use App\Domain\Requirements\RequirementParser;
use App\Models\AiGenBlueprint;
use App\Models\AiGenMessage;
use App\Models\AiGenPlan;
use App\Models\AiGenProposal;
use App\Models\AiGenTurnEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\plan\InspectionFixture;
use Tests\TestCase;

/**
 * 计划模式第一期合并：接入点 D3-1～D3-5 接上之后才能测的用例（T-A3 等），
 * 以及 plan-handoff/B.md 提的接口问题、A 块遗留。模型一律 FakeDeepSeekClient，平台一律打桩。
 */
class PlanMergeTest extends TestCase
{
    use PlanWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPlanWorld();
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response([], 404));
    }

    private function versions(int $session): int
    {
        return AiGenBlueprint::query()->where('session_id', $session)->count();
    }

    /** T-A3（D3-1 + D3-2）：先看方案模式下，会被判成「直接改」的话也先出方案卡；出卡时就存好计划，提示词里有「谁用了谁」 */
    public function test_t_a3_quick_edit_in_plan_mode_becomes_a_proposal_card(): void
    {
        $s = $this->readySession(published: true);
        $this->putJson("/api/v1/ai/sessions/{$s->id}/edit-mode", ['mode' => 'plan'], $this->headers())->assertOk();
        $versions = $this->versions($s->id);

        $this->llm->pushJson(['intent' => 'quick_edit', 'confidence' => 0.95, 'reason' => '加一个字段', 'reply' => '']);
        $this->llm->pushJson($this->proposalJson('整改单加一张整改后照片', [['op' => 'add_field', 'formKey' => 'col_fix', 'afterFieldId' => 'fld_fix_cost',
            'field' => ['key' => 'fix_photo', 'label' => '整改后照片', 'type' => 'image_upload', 'required' => false]]]));

        $r = $this->postJson("/api/v1/ai/sessions/{$s->id}/chat?sync=1", ['text' => '整改单加一个整改后照片'], $this->headers())->assertOk();

        $this->assertSame('proposal', $r->json('data.kind'));
        $this->assertSame($versions, $this->versions($s->id), '方案出来之前蓝图一个版本都不能多');
        $proposal = AiGenProposal::query()->where('session_id', $s->id)->latest('id')->first();
        $this->assertNotNull($proposal);
        // D3-2：出卡时就建好计划（不是等读原型时懒建）
        $this->assertSame(AiGenPlan::STATUS_DRAFT, AiGenPlan::query()->where('proposal_id', $proposal->id)->value('status'));
        $this->assertIsArray($r->json('data.proposal.plan_summary'));
        // 方案卡老的 plan 键不被覆盖
        $this->assertSame('整改单加一张整改后照片', $r->json('data.proposal.plan.summary'));
        $prompt = json_encode($this->llm->calls, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('单据之间谁用了谁', (string) $prompt);
    }

    /** 直接改模式（没发布的默认）下 QUICK_EDIT 不被改道：意图仍是直接改 */
    public function test_direct_mode_keeps_quick_edit(): void
    {
        $s = $this->readySession();
        $this->assertSame('direct', \App\Domain\Generation\Plan\EditMode::effective($s));
        $this->llm->pushJson(['intent' => 'quick_edit', 'confidence' => 0.95, 'reason' => '加一个字段', 'reply' => '']);
        $this->llm->pushJson(['reply' => '好的', 'needs_clarification' => false, 'ops' => [['op' => 'add_field', 'formKey' => 'col_fix', 'afterFieldId' => 'fld_fix_cost',
            'field' => ['key' => 'fix_photo', 'label' => '整改后照片', 'type' => 'image_upload', 'required' => false]]]]);

        $r = $this->postJson("/api/v1/ai/sessions/{$s->id}/chat?sync=1", ['text' => '整改单加一个整改后照片'], $this->headers())->assertOk();
        $this->assertNotSame('plan_mode', $r->json('data.intent.source'));
        $this->assertNotSame('proposal', $r->json('data.kind'));
    }

    /** D3-3：口头「可以」也被 PlanGuard 拦（以前只拦按钮）；只落一条回复；focus_form 在回应顶层 */
    public function test_d3_3_spoken_yes_is_blocked_by_the_plan_guard(): void
    {
        $s = $this->readySession(published: true);
        $p = $this->proposalDroppingRemark($s);
        $versions = $this->versions($s->id);
        $before = AiGenMessage::query()->where('session_id', $s->id)->where('role', 'system')->count();

        $r = $this->postJson("/api/v1/ai/sessions/{$s->id}/chat?sync=1", ['text' => '可以'], $this->headers())->assertOk();

        $this->assertSame('accept_failed', $r->json('data.kind'));
        $this->assertSame('plan.invalid_pending', $r->json('data.rejected.0.code'));
        $this->assertSame('col_fix', $r->json('data.focus_form'));
        $this->assertSame($versions, $this->versions($s->id));
        $this->assertSame(AiGenProposal::STATUS_PENDING, $p->refresh()->status);
        $this->assertSame($before + 1, AiGenMessage::query()->where('session_id', $s->id)->where('role', 'system')->count(), '拦下时只落一条回复');
    }

    /** 按钮被拦：只落一条回复（过渡拦截已删，不会查两遍、落两条） */
    public function test_d3_3_button_block_records_one_message(): void
    {
        $s = $this->readySession(published: true);
        $p = $this->proposalDroppingRemark($s);
        $before = AiGenMessage::query()->where('session_id', $s->id)->count();

        $r = $this->postJson($this->base($s->id, $p->id).'/accept', [], $this->headers())->assertOk();
        $this->assertSame('plan.invalid_pending', $r->json('data.rejected.0.code'));
        $this->assertSame('col_fix', $r->json('data.focus_form'));
        $this->assertSame($before + 1, AiGenMessage::query()->where('session_id', $s->id)->count());
    }

    /** 走回合（202）时 done 载荷的 rejected[] 带 code，focus_form 也带出来（plan-handoff/B.md 第 2 条） */
    public function test_turn_done_payload_carries_plan_codes(): void
    {
        $s = $this->readySession(published: true);
        $this->proposalDroppingRemark($s);

        $r = $this->postJson("/api/v1/ai/sessions/{$s->id}/chat", ['text' => '可以'], $this->headers())->assertStatus(202);
        $turnId = (string) $r->json('data.turn.id');
        $done = AiGenTurnEvent::query()->where('turn_id', $turnId)->where('event', 'done')->value('payload_json');

        $this->assertIsArray($done);
        $this->assertSame('accept_failed', $done['kind']);
        $this->assertSame('plan.invalid_pending', $done['rejected'][0]['code']);
        $this->assertNotSame('', $done['rejected'][0]['message']);
        $this->assertSame('col_fix', $done['focus_form']);
    }

    /** D3-4：执行后回复里有「和原型对账」，段落前后留空行；payload.audit.plan 有结构；计划 confirmed；已发布系统提示要点同步 */
    public function test_d3_4_accept_reconciles_with_blank_lines_and_audit(): void
    {
        $s = $this->readySession(published: true);
        $p = $this->proposalAddingField($s);

        $r = $this->postJson($this->base($s->id, $p->id).'/accept', [], $this->headers())->assertOk();
        $this->assertSame('accepted', $r->json('data.kind'));
        $reply = (string) $r->json('data.reply');

        $this->assertStringContainsString("\n\n和原型对账", $reply);
        $at = mb_strpos($reply, '和原型对账');
        $tail = mb_substr($reply, $at);
        $this->assertStringContainsString('正在用的系统还没变，点「同步到系统」才会更新', $tail);
        // 对账段后面接撤回提示，中间空一行
        $this->assertStringContainsString("\n\n".ExecutionReport::UNDO_HINT, $tail);
        $this->assertStringNotContainsString('已按方案执行', $reply);

        $plan = AiGenPlan::query()->where('proposal_id', $p->id)->first();
        $this->assertSame(AiGenPlan::STATUS_CONFIRMED, $plan->status);
        $this->assertIsArray($plan->reconcile_json);
        $message = AiGenMessage::query()->where('session_id', $s->id)->whereNotNull('blueprint_id')->latest('id')->first();
        $audit = $message->payload_json['audit']['plan'] ?? null;
        $this->assertIsArray($audit);
        $this->assertSame($plan->id, $audit['plan_id']);
        foreach (['expected', 'matched', 'by_form', 'extra', 'estimated_forms'] as $key) {
            $this->assertArrayHasKey($key, $audit);
        }
    }

    /** D3-5：口头「不要了」也把计划标 abandoned */
    public function test_d3_5_spoken_reject_abandons_the_plan(): void
    {
        $s = $this->readySession();
        $p = $this->proposalAddingField($s);
        $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk();

        $this->postJson("/api/v1/ai/sessions/{$s->id}/chat?sync=1", ['text' => '算了'], $this->headers())->assertOk()->assertJsonPath('data.kind', 'rejected');
        $this->assertSame(AiGenPlan::STATUS_ABANDONED, AiGenPlan::query()->where('proposal_id', $p->id)->value('status'));
    }

    /** 过期方案的〔重新出一版〕：前端调 refine 固定句，后端要接受，出新一版、新草稿计划，用户那句话落成消息 */
    public function test_expired_plan_regenerates_through_refine(): void
    {
        $repo = app(BlueprintRepository::class);
        $s = $this->readySession();
        $p = $this->proposalDroppingRemark($s);
        $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk();
        $arr = $repo->latest($s->refresh())->toArray();
        $arr['forms']['col_inspect']['fieldSchema'] = array_values(array_filter($arr['forms']['col_inspect']['fieldSchema'], static fn (array $f): bool => $f['id'] !== 'fld_ins_remark'));
        $repo->save($s->refresh(), Stage::Fields, Blueprint::fromArray($arr), 'human', 42);
        $this->assertSame('expired', $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk()->json('data.plan.status'));

        $sentence = '系统改过了，请按现在的系统重新出一版方案';
        $this->llm->pushJson($this->proposalJson('整改单加一张整改后照片', [['op' => 'add_field', 'formKey' => 'col_fix', 'afterFieldId' => 'fld_fix_cost',
            'field' => ['key' => 'fix_photo', 'label' => '整改后照片', 'type' => 'image_upload', 'required' => false]]]));
        $this->postJson($this->base($s->id, $p->id).'/refine?sync=1', ['text' => $sentence], $this->headers())->assertOk()->assertJsonPath('data.kind', 'proposal');

        $v2 = AiGenProposal::query()->where('session_id', $s->id)->latest('id')->first();
        $this->assertSame(2, (int) $v2->version);
        $this->assertSame(AiGenPlan::STATUS_DRAFT, AiGenPlan::query()->where('proposal_id', $v2->id)->value('status'));
        $this->assertTrue(AiGenMessage::query()->where('session_id', $s->id)->where('role', 'user')->where('content', $sentence)->exists());
        $this->assertTrue($this->getJson($this->base($s->id, $v2->id).'/preview', $this->headers())->assertOk()->json('data.plan.can_accept'));
    }

    /** 方案卡上的计划摘要：在 plan_summary（不覆盖 plan），带 invalid 和 losses */
    public function test_plan_summary_carries_invalid_and_losses(): void
    {
        $s = $this->readySession(published: true);
        $this->proposalDroppingRemark($s);
        $card = $this->getJson("/api/v1/ai/sessions/{$s->id}/proposals/pending", $this->headers())->assertOk()->json('data');

        $this->assertSame('巡检单不要备注了', $card['plan']['summary']);
        $summary = $card['plan_summary'];
        $this->assertSame(1, $summary['invalid_count']);
        $this->assertCount(1, $summary['invalid']);
        $this->assertSame('col_fix', $summary['invalid'][0]['form']);
        $this->assertNotEmpty($summary['invalid'][0]['options']);
        $this->assertArrayHasKey('losses', $summary);
        $this->assertFalse($summary['can_accept']);
    }

    /** 折叠的灰卡片仍放在 cards[] 里，folded_related 只给个数 */
    public function test_folded_related_cards_stay_in_cards(): void
    {
        $base = InspectionFixture::base();
        $cand = InspectionFixture::candidate()->toArray();
        for ($i = 1; $i <= PlanDiff::FOLD_AFTER; $i++) {
            $cand['columns'][] = ['key' => "col_new{$i}", 'name' => "新单据{$i}", 'node_type' => 'form', 'parent_key' => 'grp_insp'];
            $cand['forms']["col_new{$i}"] = \App\Domain\Generation\Contract\FormDocumentFactory::make("新单据{$i}", [InspectionFixture::f("fld_new{$i}", "n{$i}", '说明', 'input_text')]);
        }
        $cand = Blueprint::fromArray($cand);
        $out = PlanDiff::compute($base, $cand, ReferenceIndex::of($base), ReferenceIndex::of($cand), false);

        $this->assertGreaterThan(0, $out['folded_related']);
        $related = array_values(array_filter($out['cards'], static fn (array $c): bool => ($c['state'] ?? '') === 'related'));
        $this->assertCount($out['folded_related'], $related, '折叠的灰卡片仍在 cards[] 里');
        foreach ($related as $card) {
            $this->assertArrayHasKey($card['form'], $out['forms']);
        }
    }

    /** A 遗留：refine 前缀「（说的是『整改单』）」不被硬要求解析成字段 */
    public function test_requirement_parser_skips_the_refine_prefix(): void
    {
        $parsed = (new RequirementParser)->parse('（说的是『整改单』）负责人改成必填');
        foreach ($parsed['items'] as $item) {
            $this->assertStringNotContainsString(')', (string) $item['field']);
            $this->assertStringNotContainsString('说的是', (string) $item['field']);
        }
        $this->assertSame('负责人改成必填', RequirementParser::stripPlanPrefix(RequirementParser::normalize('（说的是『整改单』）负责人改成必填')));
        $this->assertSame("巡检单不要备注了\n负责人改成必填", RequirementParser::stripPlanPrefix(RequirementParser::normalize("巡检单不要备注了\n（说的是『整改单』）负责人改成必填")));
        // 不是前缀的括号照旧
        $this->assertSame('负责人(必填)', RequirementParser::stripPlanPrefix('负责人(必填)'));
    }

    /** A 遗留：TurnStream::say() 落的消息也打 edit_mode */
    public function test_turn_say_tags_edit_mode(): void
    {
        $s = $this->readySession(published: true);
        $turn = TurnStream::begin($s, 'chat', ['edit_mode' => 'plan']);
        $message = $turn->say('好的');
        $this->assertSame('plan', $message->refresh()->edit_mode);

        $other = TurnStream::begin($s->refresh(), 'pipeline', []);
        $this->assertNull($other->say('流水线跑完了')->refresh()->edit_mode);
    }

    /** A 遗留：改完重查那句话读 audit.plan.estimated_forms，说新单据是预计的、实际多了 / 少了几项 */
    public function test_recheck_text_mentions_estimated_new_forms(): void
    {
        $s = $this->readySession();
        $record = app(BlueprintRepository::class)->latestRecord($s);
        $plan = AiGenPlan::query()->create([
            'company_id' => 7, 'session_id' => $s->id, 'proposal_id' => 999, 'version' => 1, 'status' => AiGenPlan::STATUS_CONFIRMED,
            'base_hash' => str_repeat('a', 40), 'preview_hash' => str_repeat('b', 40),
            'preview_json' => ['forms' => ['col_fix' => ['name' => '整改单', 'estimated' => true, 'fields' => [['id' => 'a'], ['id' => 'b']]]]],
        ]);
        $actual = count(Blueprint::fromArray($record->blueprint_json)->fields('col_fix'));
        AiGenMessage::query()->create([
            'session_id' => $s->id, 'stage' => $s->stage->value, 'role' => 'system', 'is_conversation' => true, 'content' => '改好了',
            'blueprint_id' => $record->id,
            'payload_json' => ['audit' => ['unmet' => [], 'changes' => 1, 'plan' => ['plan_id' => $plan->id, 'expected' => 1, 'matched' => 1,
                'by_form' => [['form' => 'col_fix', 'name' => '整改单', 'expected' => 1, 'matched' => 1, 'missing' => [], 'extra' => []]],
                'extra' => [], 'estimated_forms' => ['col_fix']]]],
        ]);

        $text = ExecutionReport::recheckText($s, true);
        $this->assertStringContainsString('「整改单」是新的单据', $text);
        $this->assertStringContainsString('原型里预计 2 项，实际搭了 '.$actual.' 项', $text);

        // 别的企业的计划不读
        $plan->update(['company_id' => 8]);
        $this->assertStringContainsString('以右边实际搭出来的为准', ExecutionReport::recheckText($s, true));
    }

    /** 计划模式总开关关掉：开关置灰、原型 404、不拦「就这样做」、方案卡不带摘要 */
    public function test_master_switch_off(): void
    {
        config(['ai_models.plan.enabled' => false]);
        $s = $this->readySession(published: true);
        $p = $this->proposalDroppingRemark($s);

        $mode = $this->getJson("/api/v1/ai/sessions/{$s->id}", $this->headers())->assertOk()->json('data.edit_mode');
        $this->assertSame(['direct', false], [$mode['value'], $mode['applicable']]);
        $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertNotFound();
        $this->assertNull($this->getJson("/api/v1/ai/sessions/{$s->id}/proposals/pending", $this->headers())->assertOk()->json('data.plan_summary'));
        $r = $this->postJson($this->base($s->id, $p->id).'/accept', [], $this->headers())->assertOk();
        $this->assertNotSame('plan.invalid_pending', $r->json('data.rejected.0.code'));
        $this->assertSame(0, AiGenPlan::query()->count());
    }
}

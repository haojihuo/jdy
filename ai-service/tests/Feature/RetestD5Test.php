<?php

namespace Tests\Feature;

use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\Intent;
use App\Domain\Generation\Chat\IntentRouter;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Modify\ChangeGuard;
use App\Domain\Generation\Modify\ExecutionReport;
use App\Domain\Generation\Modify\ModifyHonesty;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\Modify\RequirementLocks;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnNarrator;
use App\Domain\Requirements\RequirementParser;
use App\Domain\Requirements\RequirementService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Models\AiGenBlueprint;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 复测 D4（product/cube-ai-design/修复后复测-D4-20261217.md）新发现的问题 N2～N7，用复测原话 + 假模型复现。
 * N1（「就要 4 个」）在 tests/Unit/ScopeLimitsTest.php。
 * 夹具照会话 36「物业报修管理」：报修单、派单与完工（要审批，「维修师傅接单」）、回访记录，两张报表、一块驾驶舱。
 */
class RetestD5Test extends TestCase
{
    use RefreshDatabase;

    private const COCKPIT = ['kind' => 'column', 'ids' => ['frm_cockpit']];

    private FakeDeepSeekClient $llm;

    protected function setUp(): void
    {
        parent::setUp();
        ModelHealth::forgetMemo();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response([], 404)]);
        config(['ai_models.providers.kimi.api_key' => '', 'ai_models.providers.zhipu.api_key' => '']);
        $this->llm = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->llm);
    }

    // ---------- N2：选中驾驶舱提「颜色多样一点」 ----------

    public function test_n2_styling_wish_and_unasked_required_field_are_spelled_out_not_matched(): void
    {
        $s = $this->s36();
        $this->llm->respondWith(static fn (): array => ['thinking' => '补完工和回访', 'reply' => '已按您说的补上了完工内容和回访评价，驾驶舱会更丰富。', 'ops' => [
            ['op' => 'add_field', 'formKey' => 'frm_dispatch', 'field' => ['key' => 'finish_note', 'label' => '完工说明', 'type' => 'textarea', 'required' => true]],
            ['op' => 'add_field', 'formKey' => 'frm_follow_up', 'field' => ['key' => 'owner_rating', 'label' => '业主评价', 'type' => 'radio', 'options' => ['满意', '一般', '不满意']]],
        ]]);

        $r = app(ModifyService::class)->modify($s, '需要有师傅完工的内容，驾驶舱颜色多样一点，回访那块不能只有条数', self::COCKPIT, 42);

        $this->assertNotNull($r['record'], (string) $r['reply']);
        // W1：看板能在对话里改了，这一轮没动看板时告诉他怎么说就能改（不再说「改不了」）
        $this->assertStringContainsString('看板的图表类型、配色主题', $r['reply'], '要颜色而这一轮没动看板：要说怎么改');
        $this->assertStringContainsString('「AI 问数」', $r['reply']);
        $this->assertStringContainsString('「完工说明」设成了必填，您没说要必填', $r['reply']);
        $this->assertStringContainsString('「业主评价」，这一项您没提到', $r['reply']);
        $this->assertStringNotContainsString('驾驶舱会更丰富', $r['reply'], '有没做到的，模型那句漂亮话不用');
        $this->assertStringContainsString('改得不对的话', $r['reply']);

        $audit = $this->audit($s);
        $this->assertGreaterThanOrEqual(3, count($audit['unmet']));
        $recheck = ExecutionReport::recheckText($s->refresh(), true);
        $this->assertStringContainsString('没对上', $recheck);
        $this->assertStringNotContainsString('对上了', $recheck);

        // 直接修改的提示词里也要有配色这一条
        $this->assertStringContainsString('配色', (string) $this->llm->calls[0]['messages'][0]['content']);
        $this->assertStringContainsString('配色 / 图表样式的要求', (string) $this->llm->calls[0]['messages'][1]['content']);
    }

    public function test_n2_styling_only_with_nothing_changed_still_says_cannot(): void
    {
        $s = $this->s36();
        $this->llm->respondWith(static fn (): array => ['thinking' => '配色', 'reply' => '驾驶舱的颜色是平台统一的。', 'ops' => [], 'needs_clarification' => false]);

        $r = app(ModifyService::class)->modify($s, '驾驶舱颜色多样一点', self::COCKPIT, 42);

        $this->assertNull($r['record']);
        $this->assertStringContainsString('「AI 问数」', $r['reply']);
    }

    // ---------- N3：「总费用」张冠李戴；「那就先手填吧」答错现状 ----------

    public function test_n3_renaming_the_material_total_to_total_cost_is_called_out(): void
    {
        $s = $this->s36();
        $total = $this->fid($s, 'frm_dispatch', '用料总金额');
        $this->llm->respondWith(static fn (): array => ['thinking' => '人工费', 'reply' => '加了人工费，总费用会自动算。', 'ops' => [
            ['op' => 'add_field', 'formKey' => 'frm_dispatch', 'field' => ['key' => 'labor_cost', 'label' => '人工费', 'type' => 'number']],
            ['op' => 'update_field', 'formKey' => 'frm_dispatch', 'fieldId' => $total, 'set' => ['label' => '总费用']],
        ]]);

        $r = app(ModifyService::class)->modify($s, '派单那张加个人工费，总共多少钱要自动算出来 用料加人工', [], 42);

        $this->assertNotNull($r['record'], (string) $r['reply']);
        $this->assertStringContainsString('「用料总金额」改名成了「总费用」，但它还是按原来的公式自动算', $r['reply']);
        $this->assertStringContainsString('「人工费」不在里面', $r['reply']);
        $this->assertStringNotContainsString('总费用会自动算', $r['reply']);
        $this->assertNotEmpty(array_filter($this->audit($s)['unmet'], static fn (string $l): bool => str_contains($l, '名字和算出来的数对不上')));
        $this->assertStringContainsString('不要把已有的公式项改名', (string) $this->llm->calls[0]['messages'][0]['content']);
    }

    public function test_n3_who_fills_answer_is_checked_against_step_permissions(): void
    {
        $s = $this->s36(withLabor: true);
        $this->llm->respondWith(static fn (): array => ['thinking' => '手填', 'reply' => '好，那就手填。总费用和人工费都在「派单与完工」里，师傅接单时自己填上就行，这次不用改结构。', 'ops' => []]);

        $r = app(ModifyService::class)->modify($s, '那就先手填吧', [], 42);

        $this->assertNull($r['record']);
        $this->assertStringContainsString('「总费用」是自动算的', $r['reply']);
        $this->assertStringContainsString('「人工费」不在里面，这一步的人填不了', $r['reply']);
        $this->assertStringNotContainsString('自己填上就行', $r['reply']);
        // 模型拿到了每一步能填哪几项
        $this->assertStringContainsString('【系统现在的样子】', (string) $this->llm->calls[0]['messages'][1]['content']);
        $this->assertStringContainsString('维修师傅接单', (string) $this->llm->calls[0]['messages'][1]['content']);
    }

    // ---------- N4：「那就」不是字段；回退后旧需求不再套用 ----------

    public function test_n4_filler_words_never_become_fields(): void
    {
        foreach (['那就', '就', '先', '那就先', '手填', '这样'] as $word) {
            $this->assertTrue(RequirementService::isFiller($word), $word);
        }
        foreach (['维修师傅', '人工费', '那就近小区', ''] as $word) {
            $this->assertFalse(RequirementService::isFiller($word), $word);
        }

        $parsed = (new RequirementParser(['派单与完工'], ['维修师傅', '总费用', '人工费']))->parse('那就先手填吧');
        $kept = RequirementService::withoutFillers($parsed['items']);
        $this->assertSame([], array_values(array_filter($kept, static fn (array $i): bool => in_array($i['field'], ['那就', '那就先', '手填'], true))));
    }

    public function test_n4_reverting_a_version_drops_what_was_said_after_it_and_redo_brings_it_back(): void
    {
        $s = $this->s36();
        $sessions = app(SessionService::class);
        $target = AiGenBlueprint::query()->where('session_id', $s->id)->orderByDesc('version')->first();

        $this->travel(5)->seconds();
        $sessions->recordUserSay($s, Stage::Fields, '派单那张 师傅那个别是死的名字，改成选人');
        $sessions->recordUserSay($s, Stage::Fields, '那就先手填吧');
        $this->travel(5)->seconds();

        $texts = app(RequirementService::class)->forGeneration($s->refresh(), $this->latest($s))['texts'];
        $this->assertContains('派单那张 师傅那个别是死的名字，改成选人', $texts);

        $sessions->revertTo($s->refresh(), $target, 42);
        $set = app(RequirementService::class)->forGeneration($s->refresh(), $this->latest($s));
        $this->assertNotContains('派单那张 师傅那个别是死的名字，改成选人', $set['texts'], '回到那一版以后说的话不再算需求');
        $this->assertNotContains('那就先手填吧', $set['texts']);
        $this->assertSame([], array_values(array_filter($set['items'], static fn (array $i): bool => $i['field'] === '那就')));

        // 恢复（重做）以后那几句话重新算数
        $this->travel(5)->seconds();
        $latest = AiGenBlueprint::query()->where('session_id', $s->id)->orderByDesc('version')->first();
        $sessions->revertTo($s->refresh(), $latest, 42, '已恢复', true);
        $this->assertContains('派单那张 师傅那个别是死的名字，改成选人', app(RequirementService::class)->forGeneration($s->refresh(), $this->latest($s))['texts']);
    }

    public function test_n4_a_replayed_instruction_does_not_pick_up_an_older_chain(): void
    {
        $s = $this->s36();
        $sessions = app(SessionService::class);
        $said = '报修单上怎么也有派单时间 师傅 完工啥的，前台接电话的时候哪知道这些，弄掉';
        $card = static fn (string $instruction, string $status) => AiGenProposal::query()->create([
            'session_id' => $s->id, 'version' => 1, 'status' => $status, 'instruction' => $instruction,
            'analysis_json' => ['analysis' => 'x'], 'plan_json' => ['summary' => 'x', 'items' => []], 'ops_json' => [], 'questions_json' => [], 'created_by' => 42,
        ]);

        // 上一轮（后来被回退掉）：同一句话出过卡，之后又说了「改成选人」
        $card($said, AiGenProposal::STATUS_SUPERSEDED);
        $this->travel(5)->seconds();
        $sessions->recordUserSay($s, Stage::Fields, '派单那张 师傅那个改成选人');
        $card('派单那张 师傅那个改成选人', AiGenProposal::STATUS_ACCEPTED);
        $this->travel(5)->seconds();

        // 这一轮：重放同一句，出了新卡，回「行」
        $sessions->recordUserSay($s, Stage::Fields, $said);
        $card($said, AiGenProposal::STATUS_PENDING);
        $sessions->recordUserSay($s, Stage::Fields, '行');

        $texts = app(RequirementService::class)->forTurn($s->refresh(), $this->latest($s), $said, [])['texts'];
        $this->assertNotContains('派单那张 师傅那个改成选人', $texts, '上一轮的话不能套到这一轮的方案上');
        $this->assertContains('行', $texts);
    }

    // ---------- N5：拆表连带删掉的报表、统计列、驾驶舱、审批里的字段权限 ----------

    public function test_n5_splitting_lists_cascading_reports_and_cleans_step_fields(): void
    {
        $before = $this->blueprint();
        $remove = ['完工时间', '维修时长(小时)', '维修结果', '用料明细', '用料总金额', '完工照片'];
        $ops = [['op' => 'add_form', 'key' => 'frm_completion', 'name' => '完工单', 'nodeType' => 'form', 'parentKey' => 'grp_repair', 'purpose' => '师傅完工后填']];
        foreach ($remove as $label) {
            $ops[] = ['op' => 'remove_field', 'formKey' => 'frm_dispatch', 'fieldId' => $this->idIn($before, 'frm_dispatch', $label)];
        }

        $out = (new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog))->apply($before, $ops);
        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $after = $out['blueprint'];

        // 审批那一步不再挂着已经删掉的项
        $node = ChangeDiff::flowOf($after, 'frm_dispatch')['flow']['nodes'][0];
        $alive = array_column($after->fields('frm_dispatch'), 'id');
        foreach ($node['fields'] as $perm) {
            $this->assertContains($perm['fieldId'], $alive, '悬挂的字段权限要清掉');
        }

        $diff = ChangeDiff::between($before, $after);
        $guard = ChangeGuard::inspect($before, $after, $diff, new RequirementLocks, '派单与完工这张单子太长了，拆开吧，派单归派单 完工归完工');
        $losses = implode("\n", $guard['losses']);

        $this->assertStringContainsString('统计报表「各小区维修时长排名」', $losses);
        $this->assertStringContainsString('整张会删掉', $losses);
        $this->assertStringContainsString('统计报表「派单与完工统计」里按「维修时长(小时)」算的那几列会去掉', $losses);
        $this->assertStringContainsString('「物业报修管理驾驶舱」里的「派单与完工·维修时长(小时)」这一块', $losses);
        $this->assertStringContainsString('「维修师傅接单」这一步', implode("\n", $diff->lines()), '这一步能填的项变了，要说出来');

        $text = ChangeGuard::confirmText($guard['losses'], $diff, $after);
        $this->assertSame(1, substr_count($text, '统计报表「各小区维修时长排名」（用到的'), '同一处丢失只列一遍');
        $listed = substr_count(explode('改完会是这样：', $text)[1], "\n- ");
        $this->assertGreaterThanOrEqual(min(12, count($diff->items)), $listed, '「改完会是这样」不再只列 8 项');
    }

    // ---------- N6：「撤错了，恢复回去」 ----------

    public function test_n6_undo_then_redo_with_the_retest_sayings(): void
    {
        $s = $this->s36();
        $this->llm->respondWith(static fn (): array => ['thinking' => '加人工费', 'reply' => '加了人工费。', 'ops' => [
            ['op' => 'add_field', 'formKey' => 'frm_dispatch', 'field' => ['key' => 'labor_cost', 'label' => '人工费', 'type' => 'number']],
        ]]);
        app(ModifyService::class)->modify($s, '派单那张加个人工费', [], 42);
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);
        $this->assertNotNull($this->field($s, 'frm_dispatch', '人工费'));
        $calls = count($this->llm->calls);

        $undo = app(ChatService::class)->chat($s->refresh(), '撤回', [], 42);
        $this->assertTrue($undo['intent']['reverted'], (string) $undo['reply']);
        $this->assertNull($this->field($s, 'frm_dispatch', '人工费'));

        foreach (['哎不对 刚才那个撤回是撤错了，拆开是对的，恢复回去', '撤错了', '刚才那个还原'] as $said) {
            $this->assertTrue(IntentRouter::wantsUndo($said), $said);
        }

        $redo = app(ChatService::class)->chat($s->refresh(), '哎不对 刚才那个撤回是撤错了，拆开是对的，恢复回去', [], 42);
        $this->assertTrue($redo['intent']['reverted'], (string) $redo['reply']);
        $this->assertStringContainsString('已恢复刚才撤回的改动', $redo['reply']);
        $this->assertNotNull($this->field($s, 'frm_dispatch', '人工费'), '恢复回撤回前的样子');
        $this->assertCount($calls, $this->llm->calls, '撤回、恢复都不调模型');

        // 恢复以后这次改动又能撤回；再撤一次、说「刚才那个还原」也能恢复
        $again = app(ChatService::class)->chat($s->refresh(), '撤回', [], 42);
        $this->assertTrue($again['intent']['reverted'], (string) $again['reply']);
        $this->assertNull($this->field($s, 'frm_dispatch', '人工费'));
        $back = app(ChatService::class)->chat($s->refresh(), '刚才那个还原', [], 42);
        $this->assertTrue($back['intent']['reverted'], (string) $back['reply']);
        $this->assertNotNull($this->field($s, 'frm_dispatch', '人工费'));
    }

    public function test_n6_restore_without_a_recent_undo_still_undoes_the_last_change(): void
    {
        $s = $this->s36();
        $this->llm->respondWith(static fn (): array => ['thinking' => '加人工费', 'reply' => '加了人工费。', 'ops' => [
            ['op' => 'add_field', 'formKey' => 'frm_dispatch', 'field' => ['key' => 'labor_cost', 'label' => '人工费', 'type' => 'number']],
        ]]);
        app(ModifyService::class)->modify($s, '派单那张加个人工费', [], 42);
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);

        $out = app(ChatService::class)->chat($s->refresh(), '刚才那个还原', [], 42);

        $this->assertStringContainsString('已撤回上一步的改动', $out['reply']);
        $this->assertNull($this->field($s, 'frm_dispatch', '人工费'));
    }

    // ---------- N7：公式项设成可填；「设了默认值」；回复和实际 ops 一致 ----------

    public function test_n7_formula_fields_cannot_be_made_editable_and_the_lead_must_match(): void
    {
        $s = $this->s36();
        $ids = [];
        foreach (['维修结果', '完工时间', '维修时长(小时)', '用料总金额', '完工照片'] as $label) {
            $ids[$label] = $this->fid($s, 'frm_dispatch', $label);
        }
        $this->llm->respondWith(static fn (): array => ['thinking' => '师傅填完工', 'reply' => '已把「维修师傅接单」这一步设成师傅可填完工时间、维修时长(小时)、用料总金额、完工照片。', 'ops' => [
            ['op' => 'set_node_fields', 'formKey' => 'frm_dispatch', 'nodeId' => 'appr_1', 'fields' => array_map(static fn (string $id): array => ['fieldId' => $id, 'visibility' => 'editable'], array_values($ids))],
        ]]);

        $r = app(ModifyService::class)->modify($s, '那就按你说的那个弄，单子派给哪个师傅就跑到哪个师傅那，他修完了自己填完工', [], 42);

        $this->assertNotNull($r['record'], (string) $r['reply']);
        $node = ChangeDiff::flowOf($this->latest($s), 'frm_dispatch')['flow']['nodes'][0];
        $perm = array_column($node['fields'], 'visibility', 'fieldId');
        $this->assertSame('readonly', $perm[$ids['维修时长(小时)']]);
        $this->assertSame('readonly', $perm[$ids['用料总金额']]);
        $this->assertSame('editable', $perm[$ids['完工照片']]);
        $this->assertStringContainsString('「维修时长(小时)」是自动算的，审批那一步也填不了', $r['reply']);
        $this->assertStringNotContainsString('设成师傅可填完工时间、维修时长(小时)', $r['reply'], '模型那句说自动算的项能填，和实际不一致就不用');
    }

    public function test_n7_select_to_member_does_not_claim_a_default_value(): void
    {
        $before = $this->blueprint();
        $id = $this->idIn($before, 'frm_dispatch', '维修师傅');
        $out = (new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog))->apply($before, [
            ['op' => 'update_field', 'formKey' => 'frm_dispatch', 'fieldId' => $id, 'set' => ['type' => 'member_picker']],
        ]);
        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->toArray(), JSON_UNESCAPED_UNICODE));

        $lines = implode("\n", ChangeDiff::between($before, $out['blueprint'])->lines());
        $this->assertStringContainsString('改成「成员单选」', $lines);
        $this->assertStringNotContainsString('默认值', $lines);
    }

    public function test_n7_lead_check_and_fill_corrections_are_pure(): void
    {
        $bp = $this->blueprint(withLabor: true);
        $this->assertSame([], ModifyHonesty::fillCorrections('好的，这次不用改结构。', $bp));
        $this->assertNotSame([], ModifyHonesty::fillCorrections('总费用让前台填就行', $bp));
        $this->assertSame(ProposalService::STYLING_NOTE, ModifyHonesty::review($bp, $bp, ChangeDiff::between($bp, $bp), '驾驶舱颜色多样一点')['unmet'][0]);

        // 模型那句列的「这一步能填」比实际少：不用
        $diff = new ChangeDiff;
        $diff->items[] = ['kind' => 'node_fields', 'text' => 'x', 'loss' => null, 'form' => '派单与完工', 'names' => [], 'ref' => '',
            'lock' => ['scope' => 'node', 'value' => ['维修结果', '完工时间', '完工照片', '派单状态']]];
        $this->assertFalse(ModifyHonesty::leadMatches('师傅可以填维修结果、完工时间', $diff));
        $this->assertTrue(ModifyHonesty::leadMatches('师傅可以填维修结果、完工时间、完工照片、派单状态', $diff));
    }

    // ---------- 合并接入（D5 交接单第 3 节补丁 A～D） ----------

    public function test_merge_a_parser_itself_drops_filler_fields(): void
    {
        // Parser 自己就不产出虚词字段（不再靠调用方兜底）
        $parser = new RequirementParser(['派单与完工'], ['维修师傅', '总费用', '人工费']);
        foreach (['那就先手填吧', '那就先手填吧，人工费必填'] as $said) {
            $parsed = $parser->parse($said);
            $fields = array_map(static fn (array $i): string => (string) ($i['field'] ?? ''), $parsed['items']);
            $this->assertSame([], array_values(array_filter($fields, RequirementService::isFiller(...))), $said.'：'.json_encode($fields, JSON_UNESCAPED_UNICODE));
            $this->assertSame([], array_values(array_filter(array_map('strval', $parsed['last']), RequirementService::isFiller(...))), $said.' 的语境');
        }
    }

    public function test_merge_b_question_path_corrects_who_fills_against_the_system(): void
    {
        $s = $this->s36(withLabor: true);
        $this->llm->respondWith(static fn (): array => ['reply' => '总费用和人工费都在「派单与完工」里，师傅接单时自己填上就行。']);

        $answer = new \ReflectionMethod(ChatService::class, 'answerQuestion');
        $r = $answer->invoke(app(ChatService::class), $s, '那总费用谁来填', [], [], new Intent(Intent::QUESTION, 0.9, 'test', '', 'test'));

        $this->assertStringContainsString('按系统现在的样子照实说', $r['reply']);
        $this->assertStringContainsString('「总费用」是自动算的', $r['reply']);
        $this->assertStringNotContainsString('自己填上就行', $r['reply']);

        // 反问不更正
        $this->llm->respondWith(static fn (): array => ['reply' => '您是想让师傅接单时自己填上总费用吗？']);
        $q = $answer->invoke(app(ChatService::class), $s->refresh(), '总费用谁来填', [], [], new Intent(Intent::QUESTION, 0.9, 'test', '', 'test'));
        $this->assertStringNotContainsString('按系统现在的样子照实说', $q['reply']);
    }

    public function test_merge_c_redo_has_its_own_status(): void
    {
        $s = $this->s36();
        $this->llm->respondWith(static fn (): array => ['thinking' => '加人工费', 'reply' => '加了人工费。', 'ops' => [
            ['op' => 'add_field', 'formKey' => 'frm_dispatch', 'field' => ['key' => 'labor_cost', 'label' => '人工费', 'type' => 'number']],
        ]]);
        app(ModifyService::class)->modify($s, '派单那张加个人工费', [], 42);
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);

        $undo = app(ChatService::class)->chat($s->refresh(), '撤回', [], 42);
        $this->assertSame('undone', $undo['status_hint']);
        $redo = app(ChatService::class)->chat($s->refresh(), '撤错了，恢复回去', [], 42);
        $this->assertSame('redone', $redo['status_hint'], (string) $redo['reply']);
        $this->assertSame('已恢复刚才撤回的改动', TurnNarrator::chatDoneStatus('edit', 'redone'));
        $this->assertNotNull($this->field($s, 'frm_dispatch', '人工费'));
    }

    public function test_merge_d_accepting_a_proposal_also_spells_out_unasked_required_and_styling(): void
    {
        $s = $this->s36();
        $proposal = AiGenProposal::query()->create([
            'session_id' => $s->id, 'version' => 1, 'status' => AiGenProposal::STATUS_PENDING,
            'instruction' => '需要有师傅完工的内容，驾驶舱颜色多样一点',
            // 方案摘要里写了「必填」——那是模型写的，不算客户说过
            'analysis_json' => [], 'plan_json' => ['summary' => '给派单加必填的完工说明', 'items' => []],
            'ops_json' => [['op' => 'add_field', 'formKey' => 'frm_dispatch', 'field' => ['key' => 'finish_note', 'label' => '完工说明', 'type' => 'textarea', 'required' => true]]],
            'questions_json' => [], 'created_by' => 42,
        ]);

        $r = app(ProposalService::class)->accept($proposal, 42);

        $this->assertNotNull($r['record'], (string) $r['reply']);
        $this->assertStringContainsString('「完工说明」设成了必填，您没说要必填', $r['reply']);
        $this->assertStringContainsString('看板的图表类型、配色主题', $r['reply']);
        $this->assertNotEmpty(array_filter($this->audit($s)['unmet'], static fn (string $l): bool => str_contains($l, '必填')), '并进对账');
    }

    // ---------------------------------------------------------------------

    private function blueprint(bool $withLabor = false): Blueprint
    {
        $norm = static fn (array $f): array => (new FieldNormalizer)->normalize($f)['fields'];
        $repair = $norm([
            ['key' => 'repair_no', 'label' => '报修单号', 'type' => 'input_text'],
            ['key' => 'community', 'label' => '所属小区', 'type' => 'select', 'options' => ['阳光小区', '和平小区', '幸福小区']],
            ['key' => 'reporter', 'label' => '报修人', 'type' => 'input_text'],
            ['key' => 'fault', 'label' => '故障描述', 'type' => 'textarea'],
        ]);
        $dispatch = $norm([
            ['key' => 'dispatch_no', 'label' => '派单编号', 'type' => 'input_text'],
            ['key' => 'community', 'label' => '所属小区', 'type' => 'select', 'options' => ['阳光小区', '和平小区', '幸福小区']],
            ['key' => 'technician', 'label' => '维修师傅', 'type' => 'select', 'options' => ['张师傅', '李师傅', '王师傅']],
            ['key' => 'dispatch_time', 'label' => '派单时间', 'type' => 'date_time'],
            ['key' => 'finish_time', 'label' => '完工时间', 'type' => 'date_time'],
            ['key' => 'repair_duration', 'label' => '维修时长(小时)', 'type' => 'number'],
            ['key' => 'repair_result', 'label' => '维修结果', 'type' => 'textarea'],
            ['key' => 'materials', 'label' => '用料明细', 'type' => 'subform', 'children' => [
                ['key' => 'material', 'label' => '材料名称', 'type' => 'input_text'],
                ['key' => 'amount', 'label' => '金额', 'type' => 'number'],
            ]],
            ['key' => 'material_total', 'label' => $withLabor ? '总费用' : '用料总金额', 'type' => 'number'],
            ...($withLabor ? [['key' => 'labor_cost', 'label' => '人工费', 'type' => 'number']] : []),
            ['key' => 'finish_photo', 'label' => '完工照片', 'type' => 'image_upload'],
        ]);
        $formula = ['repair_duration' => 'ROUND(([完工时间] - [派单时间]) * 24, 1)', 'material_total' => 'ROUND(SUM([用料明细-金额]), 2)'];
        foreach ($dispatch as $i => $field) {
            if (isset($formula[$field['code'] ?? ''])) {
                $dispatch[$i]['readonly'] = true;
                $dispatch[$i]['specialSettings']['defaultMode'] = 'formula';
                $dispatch[$i]['specialSettings']['defaultFormulaText'] = $formula[$field['code']];
            }
        }
        $follow = $norm([
            ['key' => 'visit_no', 'label' => '回访编号', 'type' => 'input_text'],
            ['key' => 'community', 'label' => '所属小区', 'type' => 'select', 'options' => ['阳光小区', '和平小区', '幸福小区']],
            ['key' => 'satisfaction_score', 'label' => '满意度得分', 'type' => 'number'],
        ]);

        $byLabel = array_column($dispatch, null, 'label');
        $editable = array_map(static fn (string $label): array => ['fieldId' => $byLabel[$label]['id'], 'label' => $label, 'visibility' => 'editable'], ['维修结果', '完工时间', '完工照片']);
        $flow = ['__columnKey' => 'frm_dispatch', 'form_name' => '派单与完工', 'pattern_code' => 'single_approver', 'params' => [], '__frozen' => true, 'flow' => ['nodes' => [
            ['id' => 'appr_1', 'type' => 'approval', 'name' => '维修师傅接单', 'approver' => ['mode' => 'memberField', 'members' => [], 'roles' => [], 'memberFieldId' => $byLabel['维修师傅']['id'], 'memberFieldLabel' => '维修师傅', 'memberFieldMulti' => false, 'deptLeaderLevel' => 1, 'strategy' => 'all'],
                'cc' => [], 'fields' => $editable, 'buttons' => [['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true]], 'advanced' => [], 'signature' => ['enabled' => false, 'required' => false]],
        ], 'settings' => ['revokeRule' => 'before_approve']]];

        $report = static fn (string $code, string $name, array $slots): array => [
            'pattern_code' => $code, '__columnKey' => 'frm_dispatch', 'form_name' => '派单与完工', 'name' => $name, 'kind' => 'report', 'schedule' => 'daily_1',
            'params' => ['slotFieldKeys' => $slots], 'slots' => array_map(static fn (string $c): array => ['code' => $c], $slots), 'data' => ['nodes' => [], 'edges' => []],
        ];

        return Blueprint::fromArray([
            'app' => ['name' => '物业报修管理'],
            'modules' => [['key' => 'repair', 'name' => '报修']],
            'columns' => [
                ['key' => 'grp_cockpit', 'name' => '经营驾驶舱', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_cockpit', 'name' => '物业报修管理驾驶舱', 'node_type' => 'dashboard', 'parent_key' => 'grp_cockpit'],
                ['key' => 'grp_analytics', 'name' => '数据分析', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_view_generic_dispatch', 'name' => '派单与完工统计', 'node_type' => 'aggregate', 'parent_key' => 'grp_analytics'],
                ['key' => 'frm_view_rank_amount__d', 'name' => '各小区维修时长排名', 'node_type' => 'aggregate', 'parent_key' => 'grp_analytics'],
                ['key' => 'grp_repair', 'name' => '报修管理', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_repair_order', 'name' => '报修单', 'node_type' => 'form', 'parent_key' => 'grp_repair'],
                ['key' => 'frm_dispatch', 'name' => '派单与完工', 'node_type' => 'flow_form', 'parent_key' => 'grp_repair'],
                ['key' => 'frm_follow_up', 'name' => '回访记录', 'node_type' => 'form', 'parent_key' => 'grp_repair'],
            ],
            'forms' => [
                'frm_repair_order' => FormDocumentFactory::make('报修单', $repair),
                'frm_dispatch' => FormDocumentFactory::make('派单与完工', $dispatch),
                'frm_follow_up' => FormDocumentFactory::make('回访记录', $follow),
            ],
            'approval_flows' => [$flow],
            'data_flows' => [
                $report('generic_dispatch', '派单与完工统计', ['no' => 'dispatch_no', 'amount' => 'repair_duration', 'category' => 'community']),
                $report('rank_amount__d', '各小区维修时长排名', ['amount' => 'repair_duration', 'category' => 'community']),
            ],
            'dashboards' => [
                ['__columnKey' => 'frm_cockpit', 'name' => '物业报修管理驾驶舱', 'widgets' => [
                    ['kind' => 'metric', 'title' => '派单与完工·维修时长(小时)', 'metric' => ['code' => 'repair_duration', 'aggregation' => 'sum'], 'column_key' => 'frm_dispatch'],
                    ['kind' => 'bar', 'title' => '回访记录按所属小区分布', 'metric' => ['code' => 'visit_no', 'aggregation' => 'count'], 'dimension' => ['code' => 'community'], 'column_key' => 'frm_follow_up'],
                ]],
            ],
            'aggregate_pages' => [
                ['__columnKey' => 'frm_view_generic_dispatch', 'name' => '派单与完工统计', 'pattern_code' => 'generic_dispatch', 'fields' => []],
                ['__columnKey' => 'frm_view_rank_amount__d', 'name' => '各小区维修时长排名', 'pattern_code' => 'rank_amount__d', 'fields' => []],
            ],
        ]);
    }

    private function s36(bool $withLabor = false): AiGenSession
    {
        $sessions = app(SessionService::class);
        $s = $sessions->create(24, 42, '物业报修管理', SessionMode::Studio);
        $bp = $this->blueprint($withLabor);
        $outline = Blueprint::fromArray(['app' => $bp->toArray()['app'], 'modules' => $bp->toArray()['modules'], 'columns' => $bp->columns()]);

        foreach ([Stage::Clarify, Stage::Outline] as $stage) {
            $sessions->beginGeneration($s, $stage);
            $sessions->completeGeneration($s, $stage, $outline, 42);
            $sessions->confirmStage($s, 42);
        }

        $sessions->beginGeneration($s, Stage::Fields);
        $sessions->completeGeneration($s, Stage::Fields, $bp, 42);
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);

        return $s->refresh();
    }

    private function latest(AiGenSession $s): Blueprint
    {
        return app(BlueprintRepository::class)->latest($s->refresh());
    }

    private function field(AiGenSession $s, string $form, string $label): ?array
    {
        return collect($this->latest($s)->fields($form))->firstWhere('label', $label);
    }

    private function fid(AiGenSession $s, string $form, string $label): string
    {
        $field = $this->field($s, $form, $label);
        $this->assertNotNull($field, '没有字段 '.$label);

        return (string) $field['id'];
    }

    private function idIn(Blueprint $bp, string $form, string $label): string
    {
        $field = collect($bp->fields($form))->firstWhere('label', $label);
        $this->assertNotNull($field, '没有字段 '.$label);

        return (string) $field['id'];
    }

    private function audit(AiGenSession $s): array
    {
        $message = AiGenMessage::query()->where('session_id', $s->id)->whereNotNull('blueprint_id')->latest('id')->first();

        return (array) ($message?->payload_json[ExecutionReport::PAYLOAD_KEY] ?? []);
    }
}

<?php

namespace Tests\Feature;

use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\ExecutionReport;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 「说改好了其实没改」「改错了还说没问题」：小白实测（product/cube-ai-design/小白实测结果-20261217.md）
 * 里的 6 次假完成、5 次改错，逐条用假模型复现。模型在这里照实测里的样子出错，守住的是程序这一侧：
 *  - 回复按前后蓝图的真实差异说，不念方案摘要；没做的、做不到的照实说；
 *  - 冒充自动能力的手填项、占位选项、同名重复明细直接驳回；
 *  - 删步骤、整条换审批、推翻前面定下的要求，先确认再改；
 *  - 自检拿用户意图对账，不再一律「没有问题」。
 */
class ExecutionTruthTest extends TestCase
{
    use RefreshDatabase;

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

    // =====================================================================
    // 假完成（6 次）
    // =====================================================================

    /** 实测 3a：「到期提醒：已提醒 / 未提醒」手填单选冒充自动提醒，回复「已按方案执行：增加到期前一天的自动提醒」 */
    public function test_fake_1_reminder_radio_is_rejected_and_reply_admits_reminders_are_not_configured(): void
    {
        $s = $this->store();
        $fake = $this->proposalJson('到期前一天自动通知整改责任人和区域经理', [['title' => '到期前一天自动提醒', 'detail' => '通知整改责任人和区域经理']], [
            ['op' => 'add_field', 'formKey' => 'frm_fix', 'field' => ['key' => 'remind', 'label' => '到期提醒', 'type' => 'radio', 'options' => ['已提醒', '未提醒'], 'description' => '自动提醒…']],
        ]);
        $honest = $this->proposalJson('到期前一天自动通知整改责任人和区域经理', [['title' => '到期前一天自动提醒', 'detail' => '通知整改责任人和区域经理'], ['title' => '「截止日期」必填', 'detail' => '提醒要按它算']], [
            ['op' => 'update_field', 'formKey' => 'frm_fix', 'fieldId' => $this->fid($s, 'frm_fix', '截止日期'), 'set' => ['required' => true]],
        ]);
        $this->llm->pushJson($fake)->pushJson($honest);

        $proposal = app(ProposalService::class)->propose($s, '整改快到期了提前一天告诉我', [], 42);
        $this->assertStringContainsString('不会真的提醒任何人', (string) $this->llm->lastRepairInstruction());
        // 方案卡上就说清楚提醒配不了
        $this->assertStringContainsString('消息推送设置', (string) $proposal->analysis_json['analysis']);

        $r = app(ProposalService::class)->accept($proposal, 42);

        $this->assertNotNull($r['record']);
        $this->assertStringNotContainsString('已按方案执行', $r['reply']);
        $this->assertStringContainsString('「截止日期」改为必填', $r['reply']);
        $this->assertStringContainsString('到期提醒：对话里配不了', $r['reply']);
        $this->assertStringContainsString('表单日期提醒', $r['reply']);
        $this->assertNull($this->findField($s, 'frm_fix', '到期提醒'));
    }

    /** 实测 10a：新建一张要手填的「月度门店问题排名」表，回复「每月自动统计各门店问题数量并排序」 */
    public function test_fake_2_manual_ranking_form_is_rejected_and_reply_says_stats_need_a_report(): void
    {
        $s = $this->store();
        $plan = [['title' => '每月自动统计各门店问题数量并排序', 'detail' => '在数据分析下新建排名表']];
        $this->llm->pushJson($this->proposalJson('每月自动统计各门店问题数量并排序', $plan, [
            ['op' => 'add_form', 'key' => 'frm_rank', 'name' => '月度门店问题排名', 'nodeType' => 'form', 'parentKey' => 'grp_store', 'purpose' => '每月统计各门店问题数'],
        ]))->pushJson($this->proposalJson('每月自动统计各门店问题数量并排序', $plan, [
            ['op' => 'update_field', 'formKey' => 'frm_insp', 'fieldId' => $this->fid($s, 'frm_insp', '问题类别'), 'set' => ['description' => '按问题归类，月底按它统计']],
        ]));

        $proposal = app(ProposalService::class)->propose($s, '每个月自动给我出个数，哪个店问题最多', [], 42);
        $this->assertStringContainsString('做不到自动统计或排名', (string) $this->llm->lastRepairInstruction());

        $r = app(ProposalService::class)->accept($proposal, 42);

        $this->assertStringNotContainsString('已按方案执行', $r['reply']);
        $this->assertStringContainsString('定时统计：新建一张要人手填的表做不到自动出数', $r['reply']);
        $this->assertStringContainsString('「问题类别」补了填写说明', $r['reply']);
        $this->assertNull($this->latest($s)->findColumn('frm_rank'));
    }

    /** 实测 11a：只加了两个选填「店长」人员项，回复「并按店长做数据隔离，让店长只看本店数据」 */
    public function test_fake_3_store_manager_fields_are_not_reported_as_data_isolation(): void
    {
        $s = $this->store();
        $this->llm->pushJson($this->proposalJson('按店长配置数据隔离，让店长只看本店数据', [
            ['title' => '两张表加「店长」', 'detail' => '人员项'],
            ['title' => '按店长做数据隔离', 'detail' => '店长只看本店数据'],
        ], [
            ['op' => 'add_field', 'formKey' => 'frm_insp', 'field' => ['key' => 'mgr', 'label' => '店长', 'type' => 'member_picker']],
            ['op' => 'add_field', 'formKey' => 'frm_fix', 'field' => ['key' => 'mgr', 'label' => '店长', 'type' => 'member_picker']],
        ]));

        $proposal = app(ProposalService::class)->propose($s, '店长只看自己店的', [], 42);
        $r = app(ProposalService::class)->accept($proposal, 42);

        $this->assertStringContainsString('「巡检记录」加了「店长」', $r['reply']);
        $this->assertStringContainsString('谁能看到哪些单子：对话里设不了数据可见范围', $r['reply']);
        $this->assertStringContainsString('「表单权限」', $r['reply']);
        $this->assertStringNotContainsString('只看本店数据。', $this->replyHead($r['reply']));
        $this->assertNotEmpty($this->audit($s)['unmet']);
    }

    /** 实测 12b：建门店档案、门店改成从档案里选，回复却说「按登录店长自动只显示本店单据」 */
    public function test_fake_4_store_archive_plus_visibility_reports_only_what_was_built(): void
    {
        $s = $this->store();
        $this->llm->pushJson($this->proposalJson('建门店档案，两张表的门店从档案里选，并让店长只看本店', [
            ['title' => '新建「门店档案」', 'detail' => '门店名称、店长'],
            ['title' => '设置店长只看本店', 'detail' => '按登录店长自动只显示本店单据'],
        ], [
            ['op' => 'add_form', 'key' => 'frm_store', 'name' => '门店档案', 'nodeType' => 'form', 'parentKey' => 'grp_store', 'purpose' => '门店基础资料'],
            ['op' => 'add_field', 'formKey' => 'frm_store', 'field' => ['key' => 'store_name', 'label' => '门店名称', 'type' => 'input_text', 'required' => true]],
        ]));

        $proposal = app(ProposalService::class)->propose($s, '我就想店长打开只看到他自己店的单子', [], 42);
        $r = app(ProposalService::class)->accept($proposal, 42);

        $this->assertStringContainsString('新建了单据「门店档案」', $r['reply']);
        $this->assertStringContainsString('对话里设不了数据可见范围', $r['reply']);
        $this->assertSame('fields', $r['resume_stage']);
        $this->assertStringContainsString('门店名称', (string) $this->latest($s)->findColumn('frm_store')['purpose']);
    }

    /** 实测 13b：「换版式 two_level」把审批冲成部门主管两级，回复说压成了「区域经理确认 → 复查人验收」 */
    public function test_fake_5_pattern_swap_reports_the_real_chain_and_what_did_not_happen(): void
    {
        $s = $this->store();
        $this->llm->pushJson($this->proposalJson('把整改单的审批链压缩为『区域经理确认 → 复查人验收』两级，超期和重大问题保留老板审批', [
            ['title' => '压缩为『区域经理确认 → 复查人验收』', 'detail' => '两级'],
            ['title' => '超期和重大问题保留老板审批', 'detail' => '按条件走'],
        ], [
            ['op' => 'set_pattern', 'formKey' => 'frm_fix', 'patternCode' => 'two_level', 'params' => []],
        ]));

        $proposal = app(ProposalService::class)->propose($s, '批的人太多了，一张单子要过好几个人', [], 42);
        // 方案卡上就列出会丢的步骤
        $this->assertStringContainsString('同意后会丢掉', (string) $proposal->analysis_json['analysis']);
        $this->assertStringContainsString('区域经理分派', (string) $proposal->analysis_json['analysis']);

        $r = app(ProposalService::class)->accept($proposal, 42);

        $this->assertNotNull($r['record']);
        $this->assertStringContainsString('审批整条换成：直属上级审批（提交人的直属上级） → 部门负责人审批（提交人的第 2 级上级）', $r['reply']);
        $this->assertStringContainsString('方案里的「压缩为『区域经理确认 → 复查人验收』」这次没有对应的改动', $r['reply']);
        $this->assertStringContainsString('方案里的「超期和重大问题保留老板审批」这次没有对应的改动', $r['reply']);
        $this->assertStringContainsString(ExecutionReport::UNDO_HINT, $r['reply']);
        $this->assertStringContainsString('没对上', ExecutionReport::recheckText($s->refresh(), true));
    }

    /** 实测 14b：说「改成店长整改 → 区域经理审核」，实际回到「负责人确认 → 直属上级审批」 */
    public function test_fake_6_owner_then_leader_does_not_claim_region_manager_review(): void
    {
        $s = $this->store(flow: 'two_level');
        $this->llm->pushJson($this->proposalJson('改成「整改责任人整改」→「区域经理审核」，去掉部门领导审批', [
            ['title' => '改成「整改责任人整改」→「区域经理审核」', 'detail' => ''],
        ], [
            ['op' => 'set_pattern', 'formKey' => 'frm_fix', 'patternCode' => 'owner_then_leader', 'params' => ['memberFieldKey' => $this->code($s, 'frm_fix', '整改责任人')]],
        ]));

        $proposal = app(ProposalService::class)->propose($s, '审批那块，我们是区域经理管门店的，店长整改那步也没了', [], 42);
        $r = app(ProposalService::class)->accept($proposal, 42);

        $this->assertStringContainsString('负责人确认（单子上填的「整改责任人」） → 直属上级审批（提交人的直属上级）', $r['reply']);
        $this->assertStringContainsString('没做到的', $r['reply']);
        $this->assertStringContainsString('「改成「整改责任人整改」', $r['reply']);
    }

    // =====================================================================
    // 改错（5 次）
    // =====================================================================

    /** 实测 6c：说「复查放在区域经理审核之前」，ops 却接在区域经理审核之后 */
    public function test_wrong_1_review_step_placed_on_the_wrong_side_is_called_out(): void
    {
        $s = $this->store();
        $this->llm->pushJson($this->proposalJson('加复查，复查放在区域经理审核之前，没弄好打回去重弄', [
            ['title' => '加「复查」', 'detail' => '复查放在区域经理审核之前'],
        ], [
            ['op' => 'insert_node', 'formKey' => 'frm_fix', 'afterNodeId' => 'appr_3', 'name' => '复查',
                'approver' => ['mode' => 'memberField', 'memberFieldCode' => $this->code($s, 'frm_fix', '区域经理')]],
        ]));

        $proposal = app(ProposalService::class)->propose($s, '整改完了要有人去复查，没弄好打回去重弄', [], 42);
        $this->assertStringContainsString('「复查」应该在「区域经理审核」之前，实际放在了它后面', (string) $proposal->analysis_json['analysis']);

        $r = app(ProposalService::class)->accept($proposal, 42);
        $this->assertStringContainsString('「复查」应该在「区域经理审核」之前，实际放在了它后面', $r['reply']);
        $this->assertStringContainsString('现在的审批顺序：', $r['reply']);
    }

    /** 实测 7b：「给整改单减负」结果多了两个必填，复查项全局只读谁都填不了 */
    public function test_wrong_2_lighten_the_load_but_more_required_is_called_out(): void
    {
        $s = $this->store();
        $this->llm->pushJson($this->proposalJson('给整改单减负', [['title' => '给整改单减负', 'detail' => '整改措施、整改后照片必填，整改费用只读']], [
            ['op' => 'update_field', 'formKey' => 'frm_fix', 'fieldId' => $this->fid($s, 'frm_fix', '整改措施'), 'set' => ['required' => true]],
            ['op' => 'update_field', 'formKey' => 'frm_fix', 'fieldId' => $this->fid($s, 'frm_fix', '整改后照片'), 'set' => ['required' => true]],
            ['op' => 'update_field', 'formKey' => 'frm_fix', 'fieldId' => $this->fid($s, 'frm_fix', '整改费用'), 'set' => ['readonly' => true]],
        ]));

        $proposal = app(ProposalService::class)->propose($s, '店长说要填的东西太多了', [], 42);
        $r = app(ProposalService::class)->accept($proposal, 42);

        $this->assertStringContainsString('您要的是让人少填，这次反而把「整改措施」「整改后照片」改成了必填', $r['reply']);
        $this->assertStringContainsString('「整改费用」改成只读以后，在哪一步都填不了', $r['reply']);
        $this->assertStringContainsString('没对上', ExecutionReport::recheckText($s->refresh(), true));
    }

    /** 实测 9c：加填写说明时把第 5 句定下的「现场照片必填」悄悄改回选填 */
    public function test_wrong_3_earlier_requirement_is_not_silently_reverted(): void
    {
        $s = $this->store();
        $photo = $this->fid($s, 'frm_insp', '现场照片');
        $this->llm->pushJson(['reply' => '已把现场照片设为必填', 'ops' => [
            ['op' => 'update_field', 'formKey' => 'frm_insp', 'fieldId' => $photo, 'set' => ['required' => true]],
        ]]);
        $first = app(ModifyService::class)->modify($s, '拍照那个要必须拍', [], 42);
        $this->assertNotNull($first['record']);
        $this->assertTrue($this->findField($s, 'frm_insp', '现场照片')['required']);
        $this->settle($s);

        $this->llm->pushJson(['reply' => '已补填写说明', 'ops' => [
            ['op' => 'update_field', 'formKey' => 'frm_insp', 'fieldId' => $this->fid($s, 'frm_insp', '门店名称'), 'set' => ['description' => '写全称，如「人民路店」']],
            ['op' => 'update_field', 'formKey' => 'frm_insp', 'fieldId' => $photo, 'set' => ['required' => false]],
        ]]);
        $second = app(ModifyService::class)->modify($s->refresh(), '员工说看不懂，打开不知道该填啥', [], 42);

        $this->assertNull($second['record']);
        $this->assertTrue($second['needs_clarification']);
        $this->assertStringContainsString('拍照那个要必须拍', $second['reply']);
        $this->assertStringContainsString('回一句「可以」', $second['reply']);
        $this->assertTrue($this->findField($s, 'frm_insp', '现场照片')['required']);
        $this->assertSame(AiGenProposal::STATUS_PENDING, app(ProposalService::class)->pending($s->refresh())?->status);

        // 修改提示词里带着已经定下来的要求
        $this->assertStringContainsString('【用户在本会话里已经定下来的】', $this->llm->calls[1]['messages'][1]['content']);
    }

    /** 实测 13b：一句「批的人太多了」整条审批被冲掉。现在先列出会丢掉的步骤，说「可以」才改 */
    public function test_wrong_4_wiping_the_approval_chain_asks_first_and_runs_after_yes(): void
    {
        $s = $this->store();
        $this->llm->pushJson(['reply' => '已压缩为两级', 'ops' => [
            ['op' => 'set_pattern', 'formKey' => 'frm_fix', 'patternCode' => 'two_level', 'params' => []],
        ]]);

        $r = app(ModifyService::class)->modify($s, '批的人太多了，一张单子要过好几个人', [], 42);

        $this->assertNull($r['record']);
        $this->assertStringContainsString('这样改会丢掉下面这些', $r['reply']);
        $this->assertStringContainsString('「区域经理分派」「整改责任人提交整改结果」「区域经理审核」这几步会没有', $r['reply']);
        $this->assertCount(3, $this->latest($s)->approvalFlows()[0]['flow']['nodes']);

        $pending = app(ProposalService::class)->pending($s->refresh());
        $done = app(ProposalService::class)->accept($pending, 42);

        $this->assertNotNull($done['record']);
        $this->assertSame('two_level', $this->latest($s)->approvalFlows()[0]['pattern_code']);
        $this->assertStringContainsString('审批整条换成', $done['reply']);
    }

    /** 实测 15b：又建了一张同名「问题明细」，选项「选项1 / 选项2 / 选项3」 */
    public function test_wrong_5_duplicate_subform_with_placeholder_options_is_rejected(): void
    {
        $s = $this->store();
        $sub = $this->fid($s, 'frm_insp', '问题明细');
        $this->llm->pushJson(['reply' => '已把问题信息收进明细表', 'ops' => [
            ['op' => 'add_subform', 'formKey' => 'frm_insp', 'field' => ['key' => 'items2', 'label' => '问题明细', 'type' => 'subform', 'children' => [
                ['key' => 'cat', 'label' => '问题等级', 'type' => 'select'],
            ]]],
        ]])->pushJson(['reply' => '在原来的问题明细里加了问题等级', 'ops' => [
            ['op' => 'add_field', 'formKey' => 'frm_insp', 'parentFieldId' => $sub, 'field' => ['key' => 'level', 'label' => '问题等级', 'type' => 'select', 'options' => ['一般', '较重', '严重']]],
        ]]);

        $r = app(ModifyService::class)->modify($s, '督导在店里拿手机填巡检，一页太长老要往下划', [], 42);

        $this->assertStringContainsString('已经有「问题明细」了', (string) $this->llm->lastRepairInstruction());
        $subforms = array_filter($this->latest($s)->fields('frm_insp'), static fn (array $f): bool => ($f['type'] ?? '') === 'subform');
        $this->assertCount(1, $subforms);
        $level = $this->findField($s, 'frm_insp', '问题等级');
        $this->assertSame($sub, $level['parentId']);
        $this->assertStringContainsString('「问题明细」里加了「问题等级」', $r['reply']);

        // 只给类型不给选项（会落成「选项1 / 选项2 / 选项3」）也驳回
        $patched = $this->patcher()->apply($this->latest($s), [
            ['op' => 'add_field', 'formKey' => 'frm_insp', 'field' => ['key' => 'x', 'label' => '巡检类型', 'type' => 'radio']],
        ]);
        $this->assertFalse($patched['validation']->passed());
        $this->assertStringContainsString('占位', $patched['validation']->errors()[0]->message);
    }

    // =====================================================================
    // 新建表单 + 往新表单里加字段，同一批完成（实测 2a）
    // =====================================================================

    public function test_add_form_and_its_fields_in_one_batch(): void
    {
        $s = $this->store();
        $this->llm->pushJson(['reply' => '新建门店档案', 'ops' => [
            ['op' => 'add_form', 'key' => 'frm_store', 'name' => '门店档案', 'nodeType' => 'form', 'parentKey' => 'grp_store', 'purpose' => '门店清单'],
            ['op' => 'add_field', 'formKey' => 'frm_store', 'field' => ['key' => 'name', 'label' => '门店名称', 'type' => 'input_text', 'required' => true]],
            ['op' => 'add_field', 'formKey' => 'frm_store', 'field' => ['key' => 'area', 'label' => '所属区域', 'type' => 'select', 'options' => ['华东', '华南']]],
        ]]);

        $r = app(ModifyService::class)->modify($s, '就巡检那张，督导填店名写得五花八门的，弄个门店清单让他们选', [], 42);

        $this->assertCount(1, $this->llm->calls);
        $this->assertNotNull($r['record']);
        $purpose = (string) $this->latest($s)->findColumn('frm_store')['purpose'];
        $this->assertStringContainsString('门店名称', $purpose);
        $this->assertStringContainsString('华东/华南', $purpose);
        $this->assertSame('fields', $r['resume_stage']);
    }

    // =====================================================================
    // 新操作：转审批单据、插到最前、调顺序、某一步可填哪几项、退回重做
    // =====================================================================

    public function test_new_flow_ops(): void
    {
        $s = $this->store();
        $bp = $this->latest($s);
        $measure = $this->fid($s, 'frm_fix', '整改措施');
        $photo = $this->fid($s, 'frm_fix', '整改后照片');
        $cost = $this->fid($s, 'frm_fix', '整改费用');

        $out = $this->patcher()->apply($bp, [
            ['op' => 'insert_node', 'formKey' => 'frm_fix', 'position' => 'first', 'name' => '老板过目', 'approver' => ['mode' => 'initiator']],
            ['op' => 'move_node', 'formKey' => 'frm_fix', 'nodeId' => 'appr_3', 'beforeNodeId' => 'appr_2'],
            ['op' => 'set_node_fields', 'formKey' => 'frm_fix', 'nodeId' => 'appr_2', 'fields' => [
                ['fieldId' => $measure, 'visibility' => 'editable'], ['fieldId' => $photo, 'visibility' => 'editable'], ['fieldId' => $cost, 'visibility' => 'hidden'],
            ]],
            ['op' => 'set_node_rollback', 'formKey' => 'frm_fix', 'nodeId' => 'appr_3', 'enabled' => true],
            ['op' => 'convert_to_flow', 'formKey' => 'frm_insp', 'patternCode' => 'single_approver'],
        ]);

        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->errors(), JSON_UNESCAPED_UNICODE));
        $nodes = collect($out['blueprint']->approvalFlows())->firstWhere('__columnKey', 'frm_fix')['flow']['nodes'];
        $this->assertSame(['老板过目', '区域经理分派', '区域经理审核', '整改责任人提交整改结果'], array_column($nodes, 'name'));
        $this->assertSame(['editable', 'editable', 'hidden'], array_column($nodes[3]['fields'], 'visibility'));
        $this->assertContains('rollback', array_column($nodes[2]['buttons'], 'key'));
        $this->assertSame('flow_form', $out['blueprint']->findColumn('frm_insp')['node_type']);
        $this->assertNotNull(collect($out['blueprint']->approvalFlows())->firstWhere('__columnKey', 'frm_insp'));

        // 锚点写错不再悄悄放到最后
        $bad = $this->patcher()->apply($bp, [['op' => 'insert_node', 'formKey' => 'frm_fix', 'afterNodeId' => 'appr_9', 'name' => '复查']]);
        $this->assertFalse($bad['validation']->passed());

        // 已发布：普通单据改不成审批单据，照实驳回
        $published = (new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog, [], true))->apply($bp, [
            ['op' => 'convert_to_flow', 'formKey' => 'frm_insp'],
        ]);
        $this->assertFalse($published['validation']->passed());
        $this->assertStringContainsString('不能再从普通单据改成要审批的单据', $published['validation']->errors()[0]->message);
    }

    // =====================================================================
    // 改错了：先认账，再给撤回
    // =====================================================================

    public function test_complaint_after_a_change_owns_it_and_offers_undo(): void
    {
        $s = $this->store();
        $this->llm->pushJson(['reply' => '好', 'ops' => [
            ['op' => 'update_field', 'formKey' => 'frm_fix', 'fieldId' => $this->fid($s, 'frm_fix', '整改后照片'), 'set' => ['required' => true]],
        ]]);
        $first = app(ModifyService::class)->modify($s, '整改后照片要必须传', [], 42);
        $this->assertStringContainsString(ExecutionReport::UNDO_HINT, $first['reply']);
        $this->settle($s);

        $this->llm->pushJson(['reply' => '您是指哪张单据？', 'needs_clarification' => true, 'ops' => []]);
        $r = app(ModifyService::class)->modify($s->refresh(), '不对，督导开整改单的时候怎么就要他传整改后的照片', [], 42);

        $this->assertStringStartsWith('这是我上一步改的：「整改单」的「整改后照片」改为必填', $r['reply']);
        $this->assertStringContainsString('撤回这次改动', $r['reply']);

        $undo = app(ModifyService::class)->undoLastChange($s->refresh(), 42);
        $this->assertTrue($undo['reverted']);
        $this->assertFalse((bool) ($this->findField($s, 'frm_fix', '整改后照片')['required'] ?? false));
    }

    public function test_honest_change_reports_facts_and_recheck_confirms_against_intent(): void
    {
        $s = $this->store();
        $this->llm->pushJson(['reply' => '已把巡检记录「问题明细」里的现场照片设为必填', 'ops' => [
            ['op' => 'update_field', 'formKey' => 'frm_insp', 'fieldId' => $this->fid($s, 'frm_insp', '现场照片'), 'set' => ['required' => true]],
        ]]);

        $r = app(ModifyService::class)->modify($s, '拍照那个要必须拍', [], 42);

        $this->assertStringStartsWith('已把巡检记录「问题明细」里的现场照片设为必填', $r['reply']);
        $this->assertStringContainsString('「巡检记录」「问题明细」里「现场照片」改为必填', $r['reply']);
        $this->assertStringNotContainsString('没做到', $r['reply']);
        $this->assertStringContainsString('对上了', ExecutionReport::recheckText($s->refresh(), true));
    }

    // ---------- 夹具：门店巡检与整改 ----------

    /** @param  string  $flow  frozen = 实测里攒下的三步流程；two_level = 按骨架 */
    // =====================================================================
    // B 组送进修改环节的「平台暂时做不到」的话：模型空 ops 还说「已设置」，回复也得照实说
    // =====================================================================

    /** @return array<string, array{string, string}> */
    public static function platformGaps(): array
    {
        return [
            '到期提醒' => ['整改快到期了提前一天告诉我', '表单日期提醒'],
            '提前一个月' => ['合同到期提前一个月提醒一下', '表单日期提醒'],
            '只看自己店' => ['店长只能看到自己店的单子', '「表单权限」'],
            '看不到别人' => ['让他们看不到别人的整改单', '「表单权限」'],
            '每月统计' => ['每个月自动统计一下哪个店问题最多', '统计报表'],
            // D1 起排名报表对话里能加，单说「排行榜」不再是缺口；定时发给谁才是（D2）
            '定时发排行' => ['每个月底自动把门店问题排行发给我', '统计报表'],
            '重复提示' => ['同一个店同一天不能重复录巡检', '设不了「不能重复」的校验'],
            '校验' => ['手机号填错了要提示', '设不了格式校验'],
            '夜间派单' => ['晚上的单子自动分给值班的人', '单子上填的处理人'],
            '扫码填报' => ['在店里扫码填巡检', '二维码设置'],
            // W3 起对话里能设公式；模型没设上就照实说这次没设上
            '自动算' => ['整改费用自动合计', '这次没设上公式'],
        ];
    }

    #[DataProvider('platformGaps')]
    public function test_platform_gap_sayings_are_answered_honestly_even_when_the_model_claims_done(string $said, string $where): void
    {
        $s = $this->store();
        $this->llm->pushJson(['reply' => '好的，已经帮您设置好了。', 'needs_clarification' => false, 'ops' => []]);

        $r = app(ModifyService::class)->modify($s, $said, [], 42);

        $this->assertStringNotContainsString('已经帮您设置好了', $r['reply']);
        $this->assertStringContainsString('这次系统里没有改动', $r['reply']);
        $this->assertStringContainsString($where, $r['reply']);
    }

    /** 模型硬加手填项冒充提醒：驳回后它改成空 ops，回复照实说 */
    public function test_platform_gap_with_a_fake_reminder_field_is_rejected_then_answered_honestly(): void
    {
        $s = $this->store();
        $this->llm->pushJson(['reply' => '已加到期提醒', 'needs_clarification' => false, 'ops' => [
            ['op' => 'add_field', 'formKey' => 'frm_fix', 'field' => ['key' => 'remind', 'label' => '是否已提醒', 'type' => 'radio', 'options' => ['已提醒', '未提醒']]],
        ]])->pushJson(['reply' => '提醒这个对话里配不了。', 'needs_clarification' => false, 'ops' => []]);

        $r = app(ModifyService::class)->modify($s, '整改快到期了提前一天告诉我', [], 42);

        $this->assertStringContainsString('不会真的提醒任何人', (string) $this->llm->lastRepairInstruction());
        $this->assertNull($this->findField($s, 'frm_fix', '是否已提醒'));
        $this->assertStringContainsString('提醒这个对话里配不了。', $r['reply']);
        $this->assertStringContainsString('表单日期提醒', $r['reply']);
    }

    /** 模型什么都没说就反问：先猜一个、带推荐改法，不出现「哪张表单、哪个字段」 */
    public function test_empty_clarification_guesses_first_in_business_words(): void
    {
        $s = $this->store();
        $this->llm->pushJson(['reply' => '', 'needs_clarification' => true, 'ops' => []]);

        $r = app(ModifyService::class)->modify($s, '整改单那个截止日期不太对', [], 42);

        $this->assertStringContainsString('我猜您说的是「整改单」里的「截止日期」', $r['reply']);
        $this->assertStringNotContainsString('哪个字段', $r['reply']);
        $this->assertStringNotContainsString('哪张表单', $r['reply']);
    }

    /** 程序按硬要求代改成选项、却不知道有哪些选项：不落「选项1/2/3」，照实问一句 */
    public function test_program_fix_never_leaves_placeholder_options(): void
    {
        $s = $this->store();
        $this->llm->pushJson(['reply' => '', 'needs_clarification' => true, 'ops' => []])
            ->pushJson(['reply' => '', 'needs_clarification' => true, 'ops' => []]);

        $r = app(ModifyService::class)->modify($s, '整改单的整改措施改成下拉', [], 42);

        $field = $this->findField($s, 'frm_fix', '整改措施');
        $this->assertNotContains('选项1', array_map(static fn ($o) => is_array($o) ? ($o['label'] ?? '') : $o, $field['specialSettings']['options'] ?? []));
        $this->assertStringContainsString('「整改措施」要改成选项，但还不知道有哪几种', $r['reply']);
    }

    // =====================================================================
    // 已发布的系统：提示词知道发布状态、转审批被程序拦下、撤回先确认再撤，同步仍走「同步到系统」
    // =====================================================================

    public function test_published_system_tells_the_model_and_blocks_convert_to_flow(): void
    {
        $s = $this->store();
        $s->update(['phase' => SessionPhase::Published->value]);
        $this->llm->pushJson(['reply' => '已改成要审批', 'needs_clarification' => false, 'ops' => [['op' => 'convert_to_flow', 'formKey' => 'frm_insp']]])
            ->pushJson(['reply' => '已发布的系统不能把巡检记录改成要审批的单据，可以新建一张要审批的单据。', 'needs_clarification' => false, 'ops' => []]);

        $r = app(ModifyService::class)->modify($s->refresh(), '巡检记录也要审批', [], 42);

        $this->assertStringContainsString('这套系统已经发布在用', json_encode($this->llm->calls[0], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('系统已经发布', (string) $this->llm->lastRepairInstruction());
        $this->assertSame('form', $this->latest($s)->findColumn('frm_insp')['node_type']);
        $this->assertStringContainsString('新建一张要审批的单据', $r['reply']);
    }

    public function test_undo_on_a_published_system_asks_before_dropping_and_leaves_sync_to_the_usual_button(): void
    {
        $s = $this->store();
        $s->update(['phase' => SessionPhase::Published->value]);
        $this->llm->pushJson(['reply' => '加好了', 'needs_clarification' => false, 'ops' => [
            ['op' => 'add_field', 'formKey' => 'frm_fix', 'field' => ['key' => 'reviewer', 'label' => '复查人', 'type' => 'member_picker']],
        ]]);
        app(ModifyService::class)->modify($s->refresh(), '整改单加个复查人', [], 42);
        $this->assertNotNull($this->findField($s, 'frm_fix', '复查人'));
        $versions = $s->blueprints()->count();

        // 第一次说撤回：列出会丢的，不动系统
        $ask = app(ModifyService::class)->undoLastChange($s->refresh(), 42);
        $this->assertFalse($ask['reverted']);
        $this->assertTrue($ask['needs_confirm']);
        $this->assertStringContainsString('「复查人」', $ask['reply']);
        $this->assertStringContainsString('确定撤回', $ask['reply']);
        $this->assertSame($versions, $s->blueprints()->count());
        $this->assertNotNull($this->findField($s, 'frm_fix', '复查人'));

        // 再说一次：真撤，系统仍是已发布，提示去「同步到系统」
        $done = app(ModifyService::class)->undoLastChange($s->refresh(), 42);
        $this->assertTrue($done['reverted']);
        $this->assertStringContainsString('同步到系统', $done['reply']);
        $this->assertNull($this->findField($s, 'frm_fix', '复查人'));
        $this->assertSame(SessionPhase::Published->value, $s->refresh()->phase instanceof SessionPhase ? $s->phase->value : (string) $s->phase);

        // 撤过的那一步不会被再撤一次
        $again = app(ModifyService::class)->undoLastChange($s->refresh(), 42);
        $this->assertFalse($again['reverted']);
        $this->assertSame('最近没有可以撤回的改动。', $again['reply']);
    }

    public function test_undo_before_publishing_needs_no_confirmation(): void
    {
        $s = $this->store();
        $this->llm->pushJson(['reply' => '加好了', 'needs_clarification' => false, 'ops' => [
            ['op' => 'add_field', 'formKey' => 'frm_fix', 'field' => ['key' => 'reviewer', 'label' => '复查人', 'type' => 'member_picker']],
        ]]);
        app(ModifyService::class)->modify($s, '整改单加个复查人', [], 42);

        $r = app(ModifyService::class)->undoLastChange($s->refresh(), 42);

        $this->assertTrue($r['reverted']);
        $this->assertStringNotContainsString('同步到系统', $r['reply']);
        $this->assertNull($this->findField($s, 'frm_fix', '复查人'));
    }

    /** 节点原来没配按钮：加「退回」时补上默认的同意 / 拒绝 / 转交；原来有的按钮原样保留 */
    public function test_rollback_keeps_approve_and_reject_on_nodes_without_buttons(): void
    {
        $s = $this->store();
        $bp = $this->latest($s);
        $flows = $bp->approvalFlows();
        unset($flows[0]['flow']['nodes'][1]['buttons']);
        $flows[0]['flow']['nodes'][2]['buttons'] = [];
        $bp = $bp->with('approval_flows', $flows);

        $out = $this->patcher()->apply($bp, [
            ['op' => 'set_node_rollback', 'formKey' => 'frm_fix', 'nodeId' => 'appr_2'],
            ['op' => 'set_node_rollback', 'formKey' => 'frm_fix', 'nodeId' => 'appr_3'],
            ['op' => 'set_node_rollback', 'formKey' => 'frm_fix', 'nodeId' => 'appr_1'],
        ]);
        $this->assertTrue($out['validation']->passed());
        $nodes = array_column($out['blueprint']->approvalFlows()[0]['flow']['nodes'], null, 'id');

        foreach (['appr_2', 'appr_3'] as $id) {
            $keys = array_column($nodes[$id]['buttons'], 'key');
            $this->assertSame(['approve', 'reject', 'transfer', 'rollback'], $keys, $id);
        }
        // 原来就有的按钮（只有同意）不动，只追加退回；再设一次不会叠两个退回
        $this->assertSame(['approve', 'rollback'], array_column($nodes['appr_1']['buttons'], 'key'));
        $again = $this->patcher()->apply($out['blueprint'], [['op' => 'set_node_rollback', 'formKey' => 'frm_fix', 'nodeId' => 'appr_1']]);
        $this->assertSame(['approve', 'rollback'], array_column(array_column($again['blueprint']->approvalFlows()[0]['flow']['nodes'], null, 'id')['appr_1']['buttons'], 'key'));
    }

    /** 设某一步的可填项：只动 fields 里点到的那几项，按钮、审批人、高级设置、别的字段权限都不动 */
    public function test_node_fields_only_touch_the_listed_fields(): void
    {
        $s = $this->store();
        $bp = $this->latest($s);
        $flows = $bp->approvalFlows();
        $cost = $this->fid($s, 'frm_fix', '整改费用');
        $measure = $this->fid($s, 'frm_fix', '整改措施');
        $flows[0]['flow']['nodes'][1]['fields'] = [['fieldId' => $cost, 'label' => '整改费用', 'visibility' => 'hidden']];
        $flows[0]['flow']['nodes'][1]['advanced'] = ['autoApprove' => ['initiator']];
        $bp = $bp->with('approval_flows', $flows);
        $before = $flows[0]['flow']['nodes'][1];

        $out = $this->patcher()->apply($bp, [['op' => 'set_node_fields', 'formKey' => 'frm_fix', 'nodeId' => 'appr_2', 'fields' => [['fieldId' => $measure, 'visibility' => 'editable']]]]);
        $this->assertTrue($out['validation']->passed());
        $after = array_column($out['blueprint']->approvalFlows()[0]['flow']['nodes'], null, 'id')['appr_2'];

        foreach (['buttons', 'approver', 'advanced', 'cc', 'signature', 'name'] as $key) {
            $this->assertSame($before[$key], $after[$key], $key);
        }
        $perms = array_column($after['fields'], 'visibility', 'fieldId');
        $this->assertSame(['hidden', 'editable'], [$perms[$cost], $perms[$measure]]);
        $this->assertCount(2, $perms);
    }

    // =====================================================================
    // 开发服复测（修复后复测-20261217.md）R9、R1
    // =====================================================================

    /** R9：连着设平台没有的属性。第一次驳回带上能用的做法，第二次就停下来用业务话给办法，不再空转到「试了几次都没做对」 */
    public function test_r9_unsupported_layout_attribute_stops_after_the_second_try(): void
    {
        $s = $this->store();
        $sub = $this->fid($s, 'frm_insp', '问题明细');
        $bad = ['reply' => '已设置手机上折叠显示', 'needs_clarification' => false, 'ops' => [
            ['op' => 'update_field', 'formKey' => 'frm_insp', 'fieldId' => $sub, 'set' => ['mobileLayout' => 'collapse']],
        ]];
        $this->llm->pushJson($bad)->pushJson($bad)->pushJson($bad);

        $r = app(ModifyService::class)->modify($s, '督导在店里拿手机填巡检，一页太长老要往下划', [], 42);

        $this->assertCount(2, $this->llm->calls, '第二次还设不存在的属性就停下');
        $repair = (string) $this->llm->lastRepairInstruction();
        $this->assertStringContainsString('没有「mobileLayout」这种设置', $repair);
        $this->assertStringContainsString('reorder_fields', $repair);
        $this->assertStringContainsString('divider', $repair);
        $this->assertStringNotContainsString('试了几次都没做对', $r['reply']);
        $this->assertStringNotContainsString('已设置', $r['reply']);
        $this->assertStringContainsString('没有「折叠」「分页」这种开关', $r['reply']);
        $this->assertStringContainsString('分割线', $r['reply']);
        $this->assertSame($s->blueprints()->count(), $s->blueprints()->count());
        $this->assertNull($this->findField($s, 'frm_insp', '问题明细')['mobileLayout'] ?? null);
    }

    /** R9：第一次驳回后模型改用真能做的（挪顺序 + 分割线），一轮就改好 */
    public function test_r9_after_the_hint_the_model_uses_real_layout_ops(): void
    {
        $s = $this->store();
        $sub = $this->fid($s, 'frm_insp', '问题明细');
        $this->llm->pushJson(['reply' => '已折叠', 'needs_clarification' => false, 'ops' => [
            ['op' => 'update_field', 'formKey' => 'frm_insp', 'fieldId' => $sub, 'set' => ['collapsed' => true]],
        ]])->pushJson(['reply' => '平台没有折叠开关，我把备注改成了选填，并加了一条分割线分段。', 'needs_clarification' => false, 'ops' => [
            ['op' => 'add_field', 'formKey' => 'frm_insp', 'field' => ['key' => 'sec', 'label' => '问题记录', 'type' => 'divider']],
            ['op' => 'update_field', 'formKey' => 'frm_insp', 'fieldId' => $this->fid($s, 'frm_insp', '备注'), 'set' => ['description' => '没有就不填']],
        ]]);

        $r = app(ModifyService::class)->modify($s, '督导在店里拿手机填巡检，一页太长老要往下划', [], 42);

        $this->assertCount(2, $this->llm->calls);
        $this->assertNotNull($this->findField($s, 'frm_insp', '问题记录'));
        $this->assertStringContainsString('「问题记录」', $r['reply']);
    }

    /** R1：「先分派后整改」插到最前面的同时，分派、整改两步都要能填东西，回复里照实列出 */
    public function test_r1_assign_then_fix_gives_each_step_its_fields(): void
    {
        $s = $this->store('frozen');
        // 复测里的样子：原流程是 负责人确认 → 直属上级审批，步骤都没配可填项
        $bp = $this->latest($s);
        $flows = $bp->approvalFlows();
        $flows[0]['flow']['nodes'] = [
            array_replace($flows[0]['flow']['nodes'][1], ['id' => 'appr_2', 'name' => '负责人确认整改']),
            array_replace($flows[0]['flow']['nodes'][2], ['id' => 'appr_3', 'name' => '直属上级审批']),
        ];
        app(BlueprintRepository::class)->save($s, Stage::Fields, $bp->with('approval_flows', $flows), 'human', 42);

        $this->llm->pushJson(['reply' => '已在整改单审批最前面加了「区域经理分派」一步', 'needs_clarification' => false, 'ops' => [
            ['op' => 'insert_node', 'formKey' => 'frm_fix', 'position' => 'first', 'name' => '区域经理分派',
                'approver' => ['mode' => 'memberField', 'memberFieldCode' => $this->code($s, 'frm_fix', '区域经理')]],
        ]]);

        $r = app(ModifyService::class)->modify($s->refresh(), '改一下流程，我要的是先分派后整改', [], 42);

        $nodes = array_values($this->latest($s)->approvalFlows()[0]['flow']['nodes']);
        $this->assertSame(['区域经理分派', '负责人确认整改', '直属上级审批'], array_column($nodes, 'name'));
        $perms = static fn (array $node): array => array_column(array_filter($node['fields'], static fn ($p) => $p['visibility'] === 'editable'), 'label');
        $this->assertSame(['整改责任人', '截止日期'], $perms($nodes[0]));
        $this->assertSame(['整改措施', '整改后照片'], $perms($nodes[1]));
        $this->assertSame([], $perms($nodes[2]), '纯审批那一步不动');

        $this->assertStringContainsString('加了一步「区域经理分派」', $r['reply']);
        $this->assertStringContainsString('这一步可以填：整改责任人、截止日期', $r['reply']);
        $this->assertStringContainsString('「负责人确认整改」这一步可以填：整改措施、整改后照片', $r['reply']);
    }

    /** 复查那一步单据里没有对得上的项：不偷偷新建，照实说这一步暂时什么都填不了 */
    public function test_review_step_without_a_matching_field_is_reported(): void
    {
        $s = $this->store();
        $this->llm->pushJson(['reply' => '加好了复查', 'needs_clarification' => false, 'ops' => [
            ['op' => 'insert_node', 'formKey' => 'frm_fix', 'afterNodeId' => 'appr_2', 'name' => '复查',
                'approver' => ['mode' => 'memberField', 'memberFieldCode' => $this->code($s, 'frm_fix', '区域经理')]],
        ]]);

        $r = app(ModifyService::class)->modify($s, '整改完了要有人去复查', [], 42);

        $this->assertStringContainsString('「复查」这一步该填复查结论，单据里还没有这样的填写项', $r['reply']);
    }

    /** 状态行、思考过程不进修改提示词里的对话历史；真正的对话照常带上 */
    public function test_history_leaves_out_status_and_thinking_lines(): void
    {
        $s = $this->store();
        $base = ['session_id' => $s->id, 'stage' => $s->stage->value, 'is_conversation' => true];
        AiGenMessage::query()->create($base + ['role' => 'user', 'content' => '整改单要加个复查']);
        AiGenMessage::query()->create($base + ['role' => 'system', 'kind' => 'status', 'content' => '正在分析您的修改意见']);
        AiGenMessage::query()->create($base + ['role' => 'system', 'kind' => 'thinking', 'content' => '用户想在整改后加一步复查，我先看看流程']);
        AiGenMessage::query()->create($base + ['role' => 'system', 'content' => '好的，复查放在区域经理审核之后可以吗？']);
        $this->llm->pushJson(['reply' => '好', 'needs_clarification' => true, 'ops' => []]);

        app(ModifyService::class)->modify($s, '可以', [], 42);

        $prompt = json_encode($this->llm->calls[0], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('整改单要加个复查', $prompt);
        $this->assertStringContainsString('复查放在区域经理审核之后可以吗', $prompt);
        $this->assertStringNotContainsString('正在分析您的修改意见', $prompt);
        $this->assertStringNotContainsString('我先看看流程', $prompt);
    }

    /** 方案一次最多问 2 个问题 */
    public function test_proposal_asks_at_most_two_questions(): void
    {
        $s = $this->store();
        $json = $this->proposalJson('加复查', [['title' => '加复查', 'detail' => '整改后复查']], [
            ['op' => 'update_field', 'formKey' => 'frm_fix', 'fieldId' => $this->fid($s, 'frm_fix', '整改措施'), 'set' => ['description' => '写清楚怎么改的']],
        ]);
        $json['questions'] = [
            ['id' => 'q1', 'text' => '谁复查？', 'options' => ['区域经理', '店长']],
            ['id' => 'q2', 'text' => '复查要拍照吗？', 'options' => ['要', '不要']],
            ['id' => 'q3', 'text' => '复查不过怎么办？', 'options' => ['打回', '记一笔']],
        ];
        $this->llm->pushJson($json);

        $proposal = app(ProposalService::class)->propose($s, '整改完了要有人复查', [], 42);

        $this->assertCount(2, $proposal->questions_json);
    }

    private function store(string $flow = 'frozen'): AiGenSession
    {
        $sessions = app(SessionService::class);
        $s = $sessions->create(7, 42, '门店巡检与整改管理', SessionMode::Studio);
        $outline = ['app' => ['name' => '门店巡检与整改管理'], 'modules' => [['key' => 'store', 'name' => '门店巡检']], 'columns' => [
            ['key' => 'grp_store', 'name' => '门店巡检', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'frm_insp', 'name' => '巡检记录', 'node_type' => 'form', 'parent_key' => 'grp_store'],
            ['key' => 'frm_fix', 'name' => '整改单', 'node_type' => 'flow_form', 'parent_key' => 'grp_store'],
        ]];

        foreach ([Stage::Clarify, Stage::Outline] as $stage) {
            $sessions->beginGeneration($s, $stage);
            $sessions->completeGeneration($s, $stage, Blueprint::fromArray($outline), 42);
            $sessions->confirmStage($s, 42);
        }

        $norm = static fn (array $f): array => (new FieldNormalizer)->normalize($f)['fields'];
        $insp = $norm([
            ['key' => 'store', 'label' => '门店名称', 'type' => 'input_text', 'required' => true],
            ['key' => 'day', 'label' => '巡检日期', 'type' => 'date_time'],
            ['key' => 'sup', 'label' => '督导', 'type' => 'member_picker'],
            ['key' => 'items', 'label' => '问题明细', 'type' => 'subform', 'children' => [
                ['key' => 'desc', 'label' => '问题描述', 'type' => 'textarea'],
                ['key' => 'photo', 'label' => '现场照片', 'type' => 'image_upload'],
                ['key' => 'cat', 'label' => '问题类别', 'type' => 'select', 'options' => ['卫生', '陈列', '安全']],
            ]],
            ['key' => 'memo', 'label' => '备注', 'type' => 'textarea'],
        ]);
        $fix = $norm([
            ['key' => 'no', 'label' => '整改单号', 'type' => 'input_text'],
            ['key' => 'problem', 'label' => '问题描述', 'type' => 'textarea', 'required' => true],
            ['key' => 'owner', 'label' => '整改责任人', 'type' => 'member_picker', 'required' => true],
            ['key' => 'region', 'label' => '区域经理', 'type' => 'member_picker'],
            ['key' => 'due', 'label' => '截止日期', 'type' => 'date_time'],
            ['key' => 'measure', 'label' => '整改措施', 'type' => 'textarea'],
            ['key' => 'after', 'label' => '整改后照片', 'type' => 'image_upload'],
            ['key' => 'cost', 'label' => '整改费用', 'type' => 'number'],
        ]);

        $byLabel = array_column($fix, null, 'label');
        $member = static fn (string $label): array => ['mode' => 'memberField', 'members' => [], 'roles' => [], 'memberFieldId' => $byLabel[$label]['id'], 'memberFieldLabel' => $label, 'memberFieldMulti' => false, 'deptLeaderLevel' => 1, 'strategy' => 'all'];
        $node = static fn (string $id, string $name, array $approver): array => ['id' => $id, 'type' => 'approval', 'name' => $name, 'approver' => $approver, 'cc' => [], 'fields' => [],
            'buttons' => [['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true]], 'advanced' => [], 'signature' => ['enabled' => false, 'required' => false]];

        $approval = $flow === 'frozen'
            ? ['__columnKey' => 'frm_fix', 'form_name' => '整改单', 'pattern_code' => 'owner_then_leader', 'params' => [], '__frozen' => true, 'flow' => ['nodes' => [
                $node('appr_1', '区域经理分派', $member('区域经理')),
                $node('appr_2', '整改责任人提交整改结果', $member('整改责任人')),
                $node('appr_3', '区域经理审核', $member('区域经理')),
            ], 'settings' => ['revokeRule' => 'before_approve']]]
            : ['__columnKey' => 'frm_fix', 'form_name' => '整改单', 'pattern_code' => 'two_level', 'params' => [], 'flow' => ['nodes' => [], 'settings' => []]];

        $blueprint = Blueprint::fromArray($outline)->with('forms', [
            'frm_insp' => FormDocumentFactory::make('巡检记录', $insp),
            'frm_fix' => FormDocumentFactory::make('整改单', $fix),
        ])->with('approval_flows', [$approval]);

        $sessions->beginGeneration($s, Stage::Fields);
        $sessions->completeGeneration($s, Stage::Fields, $blueprint, 42);
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);

        return $s->refresh();
    }

    /** 流水线跑完（测试里不跑），相位回到「就绪」 */
    private function settle(AiGenSession $s): void
    {
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);
    }

    private function proposalJson(string $summary, array $items, array $ops): array
    {
        return [
            'analysis' => '我理解您的意思是：'.$summary.'。',
            'assumptions' => [],
            'questions' => [],
            'plan' => ['summary' => $summary, 'items' => $items],
            'ops' => $ops,
        ];
    }

    private function patcher(): BlueprintPatcher
    {
        return new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog);
    }

    private function latest(AiGenSession $s): Blueprint
    {
        return app(BlueprintRepository::class)->latest($s->refresh());
    }

    private function findField(AiGenSession $s, string $form, string $label): ?array
    {
        return collect($this->latest($s)->fields($form))->firstWhere('label', $label);
    }

    private function fid(AiGenSession $s, string $form, string $label): string
    {
        $field = $this->findField($s, $form, $label);
        $this->assertNotNull($field, '没有字段 '.$label);

        return (string) $field['id'];
    }

    private function code(AiGenSession $s, string $form, string $label): string
    {
        return (string) $this->findField($s, $form, $label)['code'];
    }

    private function audit(AiGenSession $s): array
    {
        $message = AiGenMessage::query()->where('session_id', $s->id)->whereNotNull('blueprint_id')->latest('id')->first();

        return (array) ($message?->payload_json[ExecutionReport::PAYLOAD_KEY] ?? []);
    }

    /** 回复里「没做到的」之前那一段 */
    private function replyHead(string $reply): string
    {
        return explode('没做到的', $reply)[0];
    }
}

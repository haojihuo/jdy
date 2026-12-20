<?php

namespace Tests\Feature;

use App\Domain\Context\UntrustedData;
use App\Domain\Expert\AgentPool;
use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\KnowledgePack;
use App\Domain\Expert\SessionContextBridge;
use App\Domain\Expert\SessionExpert;
use App\Domain\Expert\TeamPackComposer;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Prompt\ClarifyPrompt;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ArtifactsService;
use App\Domain\Generation\Stages\ClarifyService;
use App\Domain\Generation\Stages\OutlineService;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Generation\Turn\TurnStream;
use App\Domain\Memory\Memory;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\Llm\ModelScope;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use App\Models\AiGenTurnEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 多专家主从协作（契约 30 · 2.8、需求 14）。
 *
 * 守四件事：一次路由定主次；几份蓝本合成一套而不是拼在一起；每张表单找得到负责的专家；
 * 没有子专家的会话（老会话、老向导）和以前一模一样。
 */
class ExpertTeamTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    // ---------- 路由 ----------

    public function test_one_routing_call_decides_lead_and_members(): void
    {
        [$erp, $safety] = $this->experts();
        $this->deepseek->pushJson($this->route('erp', [['safety_production', 0.9, '安全生产']]) + ['uncovered' => ['门店收银']]);

        $response = $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', ['intent_text' => '把 ERP 和安全生产整合成一套', 'mode' => 'studio'])
            ->assertCreated();

        $this->assertCount(1, $this->deepseek->calls);

        $session = AiGenSession::query()->findOrFail($response->json('data.id'));
        $this->assertSame($erp->id, $session->expert_id);
        $this->assertSame($erp->id, $session->routing_json['expert_id']);
        $this->assertSame('ERP 专家', $session->routing_json['expert_name']);
        $this->assertSame(['expert_id' => $erp->id, 'name' => 'ERP 专家', 'version' => 1], $session->routing_json['team']['lead']);
        $this->assertSame([
            ['expert_id' => $safety->id, 'name' => '安全生产专家', 'version' => 1, 'scope' => '安全生产', 'reason' => '客户点名'],
        ], $session->routing_json['team']['members']);
        $this->assertSame(['门店收银'], $session->routing_json['uncovered']);
    }

    public function test_weak_unknown_duplicate_and_foreign_members_are_dropped(): void
    {
        [, $safety] = $this->experts();
        $this->expert('foreign', '别家的专家', $this->safetyPack(), 99);
        $this->expert('empty', '空专家', []);
        $this->deepseek->pushJson($this->route('erp', [
            ['foreign', 0.95, '别家'], ['nobody', 0.95, '编的'], ['safety_production', 0.9, '安全生产'],
            ['safety_production', 0.9, '重复'], ['erp', 0.9, '自己'], ['empty', 0.9, '没有蓝本'],
        ]));

        $session = $this->app->make(SessionExpert::class)->autoRoute($this->studio());

        $this->assertSame([$safety->id], array_column(ExpertTeam::members($session), 'expert_id'));

        $this->deepseek->pushJson($this->route('erp', [['safety_production', 0.5, '安全生产']]));
        $session = $this->app->make(SessionExpert::class)->autoRoute($this->studio());
        $this->assertSame([], ExpertTeam::members($session));
    }

    public function test_at_most_four_members(): void
    {
        $this->experts();
        $members = [];

        foreach (range(1, 6) as $i) {
            $this->expert('x'.$i, '专家'.$i, $this->safetyPack());
            $members[] = ['x'.$i, 0.9, '领域'.$i];
        }

        $this->deepseek->pushJson($this->route('erp', $members));
        $session = $this->app->make(SessionExpert::class)->autoRoute($this->studio());

        $this->assertCount(4, ExpertTeam::members($session));
    }

    public function test_a_confident_member_is_promoted_when_the_lead_is_weak(): void
    {
        [, $safety] = $this->experts();
        $payload = $this->route(null, [['safety_production', 0.9, '安全生产']]);
        $payload['confidence'] = 0.2;
        $this->deepseek->pushJson($payload);

        $session = $this->app->make(SessionExpert::class)->autoRoute($this->studio());

        $this->assertSame($safety->id, $session->expert_id);
        $this->assertSame([], ExpertTeam::members($session));
    }

    public function test_ensure_routed_waits_for_a_requirement_and_runs_once(): void
    {
        $this->experts();
        $service = $this->app->make(SessionExpert::class);
        $blank = $this->studio('');

        $service->ensureRouted($blank);
        $this->assertCount(0, $this->deepseek->calls);
        $this->assertNull($blank->refresh()->routing_json);

        $blank->update(['intent_text' => '做一套进销存']);
        $this->deepseek->pushJson($this->route('erp'));
        $blank = $service->ensureRouted($blank);
        $blank = $service->ensureRouted($blank);
        $this->assertCount(1, $this->deepseek->calls);
        $this->assertNotNull($blank->expert_id);
    }

    public function test_attachments_take_part_in_routing(): void
    {
        $this->experts();
        $this->fakeContext([['filename' => '现场.docx', 'summary' => '动火作业票与隐患排查制度']]);
        $this->deepseek->pushJson($this->route('safety_production'));

        $session = $this->app->make(SessionExpert::class)->ensureRouted($this->studio('按附件搭建系统'));

        $this->assertStringContainsString('动火作业票', $this->deepseek->calls[0]['messages'][1]['content']);
        $this->assertSame('安全生产专家', $session->routing_json['expert_name']);
        $this->assertTrue($session->routing_json['with_attachments']);
    }

    // ---------- 老会话与老向导 ----------

    public function test_a_session_without_team_reads_as_lead_only(): void
    {
        [$erp] = $this->experts();
        $session = $this->studio();
        $session->update(['expert_id' => $erp->id, 'expert_pack_version' => 1, 'routing_json' => ['expert_id' => $erp->id, 'expert_name' => 'ERP 专家']]);

        $this->assertSame(['lead' => ['expert_id' => $erp->id, 'name' => 'ERP 专家', 'version' => 1], 'members' => []], ExpertTeam::present($session));
        $this->assertFalse(ExpertTeam::hasMembers($session));
        // 还是原来那一份知识包，没有经过合并
        $this->assertSame($this->erpPack()['modules'], $session->knowledgePack()->modules());
    }

    public function test_wizard_prompt_and_question_limit_are_unchanged(): void
    {
        $wizard = (new ClarifyPrompt)->system([]);
        $this->assertStringContainsString('- 数量 3~6 个。每个问题都必须满足：', $wizard);
        $this->assertStringContainsString('3~6 个，不要问模块清单本身', $wizard);
        $this->assertStringNotContainsString('尽量少问', $wizard);

        $session = $this->app->make(SessionService::class)->create(7, 42, '做一套请假系统', SessionMode::Wizard);
        $this->deepseek->pushJson($this->clarifyJson([['key' => 'a', 'name' => '请假'], ['key' => 'b', 'name' => '销假'], ['key' => 'c', 'name' => '统计']], 7, false));
        $this->app->make(ClarifyService::class)->generate($session);

        $blueprint = $this->blueprint($session);
        $this->assertCount(7, $blueprint->questions());
        $this->assertFalse($blueprint->questions()[0]['options'][0]['recommended']);
        $this->assertArrayNotHasKey('expert_id', $blueprint->modules()[0]);
        $this->assertStringStartsWith($wizard, $this->deepseek->calls[0]['messages'][0]['content']);
    }

    // ---------- 合并蓝本 ----------

    public function test_the_same_master_data_is_kept_once_and_linked(): void
    {
        $pack = $this->composed();

        // 「客户档案」和「客户信息」是同一张，留主专家的，字段取并集
        $customers = array_values(array_filter($pack->forms(), static fn (array $f): bool => str_contains($f['name'], '客户')));
        $this->assertSame(['客户档案'], array_column($customers, 'name'));
        $this->assertSame(['name', 'phone', 'risk_level'], array_column($customers[0]['fields'], 'code'));
        $this->assertSame(1, $customers[0]['expert_id']);

        // 两边用同一个 key 装不同的东西：不互相覆盖
        $this->assertSame('销售记录', $pack->form('frm_record')['name']);
        $this->assertSame('隐患记录', $pack->form('frm_record_e2')['name']);

        // 别的表单里手填的「客户名称」改成关联过去
        $order = $pack->form('frm_order')['fields'][0];
        $this->assertSame(['select_data', 'frm_customer'], [$order['type'], $order['target_form_key']]);

        $shared = $pack->sharedForms()[0];
        $this->assertSame('frm_customer', $shared['key']);
        $this->assertContains('客户信息', $shared['aliases']);
    }

    public function test_a_shared_form_stays_in_a_selected_module(): void
    {
        $pack = $this->composed(['safety_base', 'hazard']);

        $this->assertSame(2, $pack->formByKeyOrName('', '客户信息')['expert_id']);
        $this->assertNull($pack->formByKeyOrName('', '客户档案'));
    }

    public function test_member_rules_only_apply_to_selected_modules(): void
    {
        $rules = fn (array $selected): array => array_column($this->composed($selected)->completenessRules(), 'module');

        $this->assertSame(['sales'], $rules(['sales']));
        $this->assertSame(['sales', 'hazard'], $rules(['sales', 'hazard']));
    }

    public function test_every_builtin_pack_can_be_combined(): void
    {
        $experts = [];

        foreach (['erp', 'safety_production', 'safety_assessment'] as $i => $code) {
            $data = json_decode((string) file_get_contents(resource_path("experts/{$code}.json")), true);
            $experts[] = ['expert_id' => $i + 1, 'name' => $code, 'role' => $i === 0 ? 'lead' : 'member', 'pack' => KnowledgePack::fromArray($data['pack'] ?? $data)];
        }

        $pack = TeamPackComposer::compose($experts);
        $keys = array_column($pack->forms(), 'key');
        $this->assertSame(count($keys), count(array_unique($keys)));
        $modules = array_column($pack->modules(), 'key');
        $this->assertSame(count($modules), count(array_unique($modules)));
        $this->assertNotEmpty($pack->sharedForms());

        // 报表轮流排，子专家不会一张都没有
        $top = array_slice($pack->dataFlows(), 0, 6);
        $this->assertGreaterThan(1, count(array_unique(array_column($top, 'expert_id'))));

        foreach ($pack->sharedForms() as $shared) {
            $this->assertNotNull($pack->form($shared['key']), $shared['name']);
        }
    }

    // ---------- 需求理解 ----------

    public function test_clarify_tags_modules_fills_missing_members_and_limits_questions(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->team($erp, [$safety]);
        // 模型把安全生产整个漏了
        $this->deepseek->pushJson($this->clarifyJson([
            ['key' => 'sales', 'name' => '销售管理'], ['key' => 'base', 'name' => '基础资料'], ['key' => 'pos', 'name' => '门店收银'],
        ], 8, false));

        $this->app->make(ClarifyService::class)->generate($session);
        $blueprint = $this->blueprint($session);
        $owners = array_column($blueprint->modules(), 'expert_id', 'key');

        $this->assertSame($erp->id, $owners['sales']);
        $this->assertSame($erp->id, $owners['pos']);
        $this->assertSame($safety->id, $owners['hazard']);
        $this->assertContains('hazard', $blueprint->selectedModuleKeys());

        $this->assertCount(5, $blueprint->questions());

        foreach ($blueprint->questions() as $question) {
            $this->assertContains(true, array_column($question['options'], 'recommended'));
        }

        $system = $this->deepseek->calls[0]['messages'][0]['content'];
        $this->assertStringContainsString('子专家「安全生产专家」的蓝本，负责：安全生产', $system);
        $this->assertStringContainsString('最多 5 个', $system);
        $this->assertStringNotContainsString('3~6 个', $system);
    }

    public function test_clarify_falls_back_to_the_lead_when_the_team_answer_is_unusable(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->team($erp, [$safety]);

        for ($i = 0; $i <= (int) config('deepseek.max_repair_rounds'); $i++) {
            $this->deepseek->pushJson(['modules' => [], 'questions' => []]);
        }

        $this->deepseek->pushJson($this->clarifyJson([
            ['key' => 'sales', 'name' => '销售管理'], ['key' => 'base', 'name' => '基础资料'], ['key' => 'stock', 'name' => '库存'],
        ]));

        $this->app->make(ClarifyService::class)->generate($session);

        $last = end($this->deepseek->calls)['messages'][0]['content'];
        $this->assertStringNotContainsString('子专家', $last);
        // 退回主专家之后，子专家那一块仍然从蓝本补上
        $this->assertContains($safety->id, array_column($this->blueprint($session)->modules(), 'expert_id'));
    }

    public function test_research_notes_and_attachments_reach_clarify_and_outline_with_an_expert(): void
    {
        [$erp, $safety] = $this->experts();
        $this->fakeContext([['filename' => '表.xlsx', 'summary' => '附件里的报价单']], [['title' => '行业做法', 'findings' => [['point' => '先询价后下单']]]]);
        $session = $this->team($erp, [$safety]);
        $this->deepseek->pushJson($this->clarifyJson([
            ['key' => 'sales', 'name' => '销售管理'], ['key' => 'base', 'name' => '基础资料'], ['key' => 'hazard', 'name' => '隐患排查'],
        ]));
        $this->app->make(ClarifyService::class)->generate($session);
        $this->confirmClarify($session);
        $this->pushOutline();
        $this->app->make(OutlineService::class)->generate($session->refresh());

        foreach ($this->deepseek->calls as $call) {
            $user = $call['messages'][1]['content'];
            $this->assertStringContainsString('附件里的报价单', $user);
            $this->assertStringContainsString('先询价后下单', $user);
            $this->assertStringContainsString(UntrustedData::NOTICE, $user);
        }
    }

    public function test_memory_goes_into_studio_prompts_but_not_the_wizard(): void
    {
        Memory::query()->create(['company_id' => 7, 'user_id' => 42, 'scope' => Memory::SCOPE_COMPANY, 'content' => '客户一律叫甲方', 'enabled' => true]);
        $modules = [['key' => 'a', 'name' => '请假'], ['key' => 'b', 'name' => '销假'], ['key' => 'c', 'name' => '统计']];

        foreach ([SessionMode::Studio, SessionMode::Wizard] as $i => $mode) {
            $session = $this->app->make(SessionService::class)->create(7, 42, '做一套请假系统', $mode);
            $this->deepseek->pushJson($this->clarifyJson($modules));
            $this->app->make(ClarifyService::class)->generate($session);
            $this->assertSame($mode === SessionMode::Studio, str_contains($this->deepseek->calls[$i]['messages'][1]['content'], '客户一律叫甲方'));
        }
    }

    public function test_members_without_a_lead_still_work(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->team($erp, []);
        $session = $this->app->make(SessionExpert::class)->setTeam($session, null, [$safety->id]);
        $this->deepseek->pushJson($this->clarifyJson([
            ['key' => 'pos', 'name' => '门店收银'], ['key' => 'hazard', 'name' => '隐患排查'], ['key' => 'vip', 'name' => '会员'],
        ]));
        $this->app->make(ClarifyService::class)->generate($session);

        $owners = array_column($this->blueprint($session)->modules(), 'expert_id', 'key');
        $this->assertNull($owners['pos']);
        $this->assertNull(ExpertTeam::forModule($session, 'pos'));
        $this->assertSame($safety->id, ExpertTeam::forModule($session, 'hazard')['expert_id']);
        $this->assertSame($safety->id, $owners['hazard']);
    }

    // ---------- 目录 ----------

    public function test_outline_merges_duplicates_and_records_owners(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->readyForOutline($erp, $safety);
        $this->pushOutline();

        $this->app->make(OutlineService::class)->generate($session);

        $blueprint = $this->blueprint($session);
        $columns = array_column($blueprint->formColumns(), null, 'name');

        // 两位专家各建了一张客户表，只留主专家那张；隐患模块自己的表还在
        $this->assertArrayHasKey('客户档案', $columns);
        $this->assertArrayNotHasKey('客户信息', $columns);
        $this->assertSame($erp->id, $columns['客户档案']['expert_id']);
        $this->assertSame($safety->id, $columns['隐患记录']['expert_id']);
        // 两个模块用了同一个 key，没有互相覆盖
        $this->assertNotSame($columns['销售记录']['key'], $columns['隐患记录']['key']);
        $this->assertSame('客户档案', $blueprint->get('shared_forms')[0]['name']);
        $this->assertContains('客户信息', $blueprint->get('shared_forms')[0]['aliases']);

        // 各自的专家各自铺：人设跟着模块走
        $bySystem = [];

        foreach ($this->deepseek->calls as $call) {
            $bySystem[str_contains($call['messages'][1]['content'], 'key=hazard') ? 'hazard' : 'other'] = $call['messages'][0]['content'];
        }

        $this->assertStringContainsString('我是安全专家', $bySystem['hazard']);
        $this->assertStringContainsString('我是ERP专家', $bySystem['other']);
    }

    public function test_a_failed_member_module_falls_back_to_its_baseline(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->readyForOutline($erp, $safety);
        $this->deepseek->respondWith(function (array $messages): array {
            if (str_contains($messages[1]['content'], 'key=hazard')) {
                throw DeepSeekException::transport('断了');
            }

            return $this->outlineFor($messages[1]['content']);
        });

        $this->app->make(OutlineService::class)->generate($session);

        $blueprint = $this->blueprint($session);
        $names = array_column($blueprint->formColumns(), 'name');
        $this->assertContains('隐患记录', $names);
        $this->assertContains('销售记录', $names);
        $this->assertContains('outline.module_from_baseline', array_column($blueprint->get('outline_notes'), 'code'));
    }

    public function test_a_member_added_after_the_questionnaire_gets_his_modules_in_the_outline(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->saveAt($this->team($erp, []), Stage::Outline, [
            'modules' => [['key' => 'base', 'name' => '基础资料', 'selected' => true, 'expert_id' => $erp->id], ['key' => 'sales', 'name' => '销售管理', 'selected' => true, 'expert_id' => $erp->id]],
        ]);
        $session = $this->app->make(SessionExpert::class)->setTeam($session, $erp->id, [$safety->id]);
        $this->pushOutline();

        $this->app->make(OutlineService::class)->generate($session);

        $this->assertContains('hazard', $this->blueprint($session)->selectedModuleKeys());
        $this->assertContains('隐患记录', array_column($this->blueprint($session)->formColumns(), 'name'));
    }

    public function test_editing_the_outline_keeps_owners(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->readyForOutline($erp, $safety);
        $this->pushOutline();
        $service = $this->app->make(OutlineService::class);
        $service->generate($session);
        $columns = array_map(static function (array $c): array {
            unset($c['expert_id']);

            return $c;
        }, $this->blueprint($session)->columns());

        $service->updateColumns($session->refresh(), $columns);

        $owners = array_column($this->blueprint($session)->formColumns(), 'expert_id', 'name');
        $this->assertSame($safety->id, $owners['隐患记录']);
        $this->assertSame($erp->id, $owners['销售记录']);
    }

    // ---------- forForm ----------

    public function test_for_form_returns_the_owner_and_its_baseline(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->readyForOutline($erp, $safety);
        $this->pushOutline();
        $this->app->make(OutlineService::class)->generate($session);
        $columns = array_column($this->blueprint($session)->formColumns(), null, 'name');

        $hazard = ExpertTeam::forForm($session->refresh(), $columns['隐患记录']['key']);
        $this->assertSame([$safety->id, '安全生产专家', 'member'], [$hazard['expert_id'], $hazard['name'], $hazard['role']]);
        $this->assertSame(['所属客户', '隐患等级'], array_column($hazard['baseline_fields'], 'label'));
        $this->assertSame('select_data', $hazard['baseline_fields'][0]['type']);
        $this->assertSame($columns['客户档案']['key'], $hazard['baseline_fields'][0]['target_form_key']);
        $this->assertSame([['key' => $columns['客户档案']['key'], 'name' => '客户档案']], $hazard['shared_forms']);
        $this->assertStringContainsString('我是安全专家', $hazard['prompt']);
        $this->assertStringContainsString('select_data', $hazard['prompt']);
        $this->assertLessThan(1800, mb_strlen($hazard['prompt']));

        $customer = ExpertTeam::forForm($session, $columns['客户档案']['key']);
        $this->assertSame([$erp->id, 'lead'], [$customer['expert_id'], $customer['role']]);
        $this->assertSame([], $customer['shared_forms']);

        $this->assertNull(ExpertTeam::forForm($this->studio(), 'frm_any'));
    }

    // ---------- 审批与打印 ----------

    public function test_artifact_batches_never_mix_experts(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->team($erp, [$safety]);
        $columns = [];
        $forms = [];

        foreach ([['sales', $erp->id, 6], ['hazard', $safety->id, 5]] as [$module, $owner, $count]) {
            foreach (range(1, $count) as $i) {
                $columns[] = ['key' => "frm_{$module}_{$i}", 'name' => $module.$i, 'node_type' => 'form', 'module' => $module, 'expert_id' => $owner];
                $forms["frm_{$module}_{$i}"] = ['fieldSchema' => [['id' => 'f1', 'code' => 'name', 'label' => '名称', 'type' => 'input_text']]];
            }
        }

        $session = $this->saveAt($session, Stage::Artifacts, ['columns' => $columns, 'forms' => $forms]);
        $this->deepseek->respondWith(static fn (): array => ['approval_flows' => [], 'print_templates' => [], 'data_flows' => []]);

        $events = $this->withinTurn($session, fn () => $this->app->make(ArtifactsService::class)->generate($session));

        $this->assertCount(2, $this->deepseek->calls);

        foreach ($this->deepseek->calls as $call) {
            $user = $call['messages'][1]['content'];
            $this->assertNotSame(str_contains($user, 'frm_sales_1'), str_contains($user, 'frm_hazard_1'));
            $this->assertStringContainsString(str_contains($user, 'frm_hazard_1') ? '我是安全专家' : '我是ERP专家', $user);
        }

        $this->assertSame(['ERP 专家', '安全生产专家'], array_values(array_unique(array_column($events, 'name'))));
    }

    // ---------- 过程事件 ----------

    public function test_agents_are_announced_only_when_their_request_starts(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->team($erp, [$safety]);

        $events = $this->withinTurn($session, function () use ($session, $erp, $safety): void {
            $pool = AgentPool::start($session, [
                'a' => ['expert_id' => $erp->id, 'scope' => '销售管理'],
                'b' => ['expert_id' => null, 'scope' => '其他'],
                'c' => ['expert_id' => $safety->id, 'scope' => '隐患排查'],
                'd' => ['expert_id' => $safety->id, 'scope' => '没轮到'],
            ], 2);
            $pool->settled('a');
            $pool->finish();
        });

        $this->assertSame([
            ['ERP 专家', 'lead', '销售管理', 'working'],
            ['ERP 专家', 'lead', '销售管理', 'done'],
            ['安全生产专家', 'member', '隐患排查', 'working'],
            ['安全生产专家', 'member', '隐患排查', 'done'],
        ], array_map(static fn (array $e): array => [$e['name'], $e['role'], $e['scope'], $e['state']], $events));
    }

    public function test_outline_reports_each_expert_working_and_done(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->readyForOutline($erp, $safety);
        $this->pushOutline();

        $events = $this->withinTurn($session, fn () => $this->app->make(OutlineService::class)->generate($session));

        foreach ([$erp->id => '销售管理', $safety->id => '隐患排查'] as $id => $scope) {
            $states = array_column(array_filter($events, static fn (array $e): bool => $e['expert_id'] === $id && $e['scope'] === $scope), 'state');
            $this->assertSame(['working', 'done'], $states);
        }
    }

    // ---------- 接口 ----------

    public function test_get_and_put_the_team(): void
    {
        [$erp, $safety] = $this->experts();
        $foreign = $this->expert('foreign', '别家的专家', $this->safetyPack(), 99);
        $own = $this->expert('own', '自建专家', $this->safetyPack(), 7);
        $session = $this->team($erp, []);
        $url = "/api/v1/ai/sessions/{$session->id}/experts";

        $get = $this->withHeaders($this->headers())->getJson($url)->assertOk();
        $this->assertSame('ERP 专家', $get->json('data.team.lead.name'));
        $this->assertEqualsCanonicalizing([$erp->id, $safety->id, $own->id], array_column($get->json('data.available'), 'id'));

        $put = $this->withHeaders($this->headers())->putJson($url, ['lead_id' => $safety->id, 'member_ids' => [$erp->id, $own->id]])->assertOk();
        $this->assertSame($safety->id, $put->json('data.team.lead.expert_id'));
        $this->assertSame([$erp->id, $own->id], array_column($put->json('data.team.members'), 'expert_id'));
        $this->assertSame($safety->id, $session->refresh()->expert_id);

        // 别家的专家：当不存在，团队不动
        $this->withHeaders($this->headers())->putJson($url, ['lead_id' => $erp->id, 'member_ids' => [$foreign->id]])->assertNotFound();
        $this->assertSame($safety->id, $session->refresh()->expert_id);

        $this->withHeaders($this->headers())->putJson($url, ['lead_id' => null, 'member_ids' => []])->assertOk()
            ->assertJsonPath('data.team.lead', null);
        $this->withHeaders($this->headers())->putJson($url, ['lead_id' => null, 'member_ids' => [1, 2, 3, 4, 5]])->assertUnprocessable();

        // 别的企业看不到这个会话
        $this->withHeaders(['X-Company-Id' => '8', 'X-User-Id' => '42'])->getJson($url)->assertNotFound();
        $this->withHeaders(['X-Company-Id' => '8', 'X-User-Id' => '42'])->putJson($url, ['lead_id' => null, 'member_ids' => []])->assertNotFound();
    }

    public function test_after_the_outline_is_confirmed_only_adding_is_allowed(): void
    {
        [$erp, $safety] = $this->experts();
        $own = $this->expert('own', '自建专家', $this->safetyPack(), 7);
        $session = $this->saveAt($this->team($erp, [$safety]), Stage::Fields, ['columns' => []]);
        $url = "/api/v1/ai/sessions/{$session->id}/experts";
        $put = fn (?int $lead, array $members) => $this->withHeaders($this->headers())->putJson($url, ['lead_id' => $lead, 'member_ids' => $members]);

        $put($safety->id, [$erp->id])->assertConflict();
        $put($erp->id, [])->assertConflict();
        $put($erp->id, [$safety->id, $own->id])->assertOk()->assertJsonPath('data.locked', true);
        $this->assertCount(2, ExpertTeam::members($session->refresh()));
        // 加人不该顺手换掉主专家锁定的蓝本版本
        $this->assertSame(1, $session->expert_pack_version);
    }

    public function test_a_member_hidden_later_is_no_longer_used(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->team($erp, [$safety]);
        $safety->forceFill(['company_id' => 99])->save();

        $this->assertSame([], ExpertTeam::members($session->fresh()));
    }

    // ---------- 对话里加人 ----------

    public function test_a_new_domain_in_chat_adds_a_member_without_touching_the_lead(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->saveAt($this->team($erp, []), Stage::Fields, ['columns' => []]);
        $service = $this->app->make(SessionExpert::class);

        // 没提到任何专家管的事：一次模型都不调
        $this->assertSame([], $service->expandFor($session, '把订单表的备注改成必填'));
        $this->assertCount(0, $this->deepseek->calls);

        $this->deepseek->pushJson(['members' => [['expert_code' => 'safety_production', 'confidence' => 0.9, 'scope' => '安全生产', 'reason' => '要求加入']]]);
        $added = $service->expandFor($session, '再把隐患排查也加进来');

        $this->assertSame([['expert_id' => $safety->id, 'name' => '安全生产专家', 'scope' => '安全生产']], $added);
        $this->assertSame($erp->id, $session->expert_id);
        $this->assertSame([$safety->id], array_column(ExpertTeam::members($session), 'expert_id'));
        $this->assertStringContainsString('隐患记录', ExpertTeam::chatKnowledge($session, '把隐患排查加进来'));
        $this->assertSame('', ExpertTeam::teamKnowledge($session, '订单表改名'));

        // 已经在团队里了，不再问
        $this->assertSame([], $service->expandFor($session, '隐患排查再加一个字段'));
        $this->assertCount(1, $this->deepseek->calls);
    }

    public function test_a_supplement_during_clarify_brings_in_the_expert(): void
    {
        [$erp, $safety] = $this->experts();
        $session = $this->team($erp, []);
        $this->deepseek->pushJson(['members' => [['expert_code' => 'safety_production', 'confidence' => 0.9, 'scope' => '安全生产', 'reason' => '要求加入']]]);
        $this->deepseek->pushJson($this->clarifyJson([
            ['key' => 'sales', 'name' => '销售管理'], ['key' => 'base', 'name' => '基础资料'], ['key' => 'stock', 'name' => '库存'],
        ]));

        $this->app->make(ClarifyService::class)->generate($session, '还要管隐患排查');

        $this->assertSame([$safety->id], array_column(ExpertTeam::members($session->refresh()), 'expert_id'));
        $this->assertContains('hazard', $this->blueprint($session)->selectedModuleKeys());
    }

    public function test_matching_experts_never_uses_deep_thinking(): void
    {
        $this->experts();
        $service = $this->app->make(SessionExpert::class);
        $this->deepseek->pushJson($this->route('erp'));
        $this->deepseek->pushJson(['members' => []]);

        ModelScope::run(['model' => ModelScope::AUTO, 'deep_think' => true], function () use ($service): void {
            $session = $service->autoRoute($this->studio());
            $service->expandFor($session, '再把隐患排查也加进来');
            // 匹配完要还原，后面真正的生成仍按用户选的来
            $this->deepseek->pushJson([]);
            $this->app->make(ModelGateway::class)->chatJson([['role' => 'user', 'content' => '生成']]);
        });

        $this->assertSame([false, false, true], array_map(
            static fn (array $call): bool => $call['options']['deep'] ?? false,
            $this->deepseek->calls,
        ));
    }

    public function test_expanding_never_breaks_the_conversation(): void
    {
        [$erp] = $this->experts();
        $session = $this->team($erp, []);
        $this->deepseek->pushError(DeepSeekException::transport('断了'));

        $this->assertSame([], $this->app->make(SessionExpert::class)->expandFor($session, '把隐患排查加进来'));
        $this->assertSame([], ExpertTeam::members($session->refresh()));
    }

    // ---------- 准备 ----------

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => '42'];
    }

    /** @return array{0: AiExpert, 1: AiExpert} */
    private function experts(): array
    {
        return [
            $this->expert('erp', 'ERP 专家', $this->erpPack(), null, '我是ERP专家', ['进销存', 'ERP']),
            $this->expert('safety_production', '安全生产专家', $this->safetyPack(), null, '我是安全专家', ['安全生产', '隐患排查']),
        ];
    }

    private function expert(string $code, string $name, array $pack, ?int $company = null, string $persona = '', array $keywords = []): AiExpert
    {
        $expert = AiExpert::query()->create([
            'company_id' => $company, 'code' => $code, 'name' => $name, 'persona' => $persona,
            'routing_hints_json' => ['keywords' => $keywords], 'status' => 'active',
        ]);

        if ($pack !== []) {
            $expert->packs()->create(['version' => 1, 'is_current' => true, 'pack_json' => $pack]);
        }

        return $expert;
    }

    private function erpPack(): array
    {
        return [
            'modules' => [
                ['key' => 'base', 'name' => '基础资料', 'priority' => 'core', 'purpose' => '档案', 'forms' => [
                    ['key' => 'frm_customer', 'name' => '客户档案', 'node_type' => 'form', 'fields' => [
                        ['code' => 'name', 'label' => '客户名称', 'type' => 'input_text', 'required' => true],
                        ['code' => 'phone', 'label' => '电话', 'type' => 'input_text'],
                    ]],
                ]],
                ['key' => 'sales', 'name' => '销售管理', 'priority' => 'core', 'purpose' => '订单', 'forms' => [
                    ['key' => 'frm_order', 'name' => '销售订单', 'node_type' => 'flow_form', 'fields' => [
                        ['code' => 'customer', 'label' => '客户名称', 'type' => 'input_text'],
                    ]],
                    ['key' => 'frm_record', 'name' => '销售记录', 'node_type' => 'form', 'fields' => []],
                ]],
            ],
            'completeness_rules' => [['kind' => 'module_required', 'module' => 'sales']],
        ];
    }

    private function safetyPack(): array
    {
        return [
            'modules' => [
                ['key' => 'safety_base', 'name' => '服务对象', 'priority' => 'recommended', 'purpose' => '档案', 'forms' => [
                    ['key' => 'frm_client', 'name' => '客户信息', 'node_type' => 'form', 'fields' => [
                        ['code' => 'name', 'label' => '客户名称', 'type' => 'input_text'],
                        ['code' => 'risk_level', 'label' => '风险等级', 'type' => 'select', 'required' => true],
                    ]],
                ]],
                ['key' => 'hazard', 'name' => '隐患排查', 'priority' => 'core', 'purpose' => '隐患', 'forms' => [
                    ['key' => 'frm_record', 'name' => '隐患记录', 'node_type' => 'form', 'fields' => [
                        ['code' => 'client', 'label' => '所属客户', 'type' => 'input_text'],
                        ['code' => 'level', 'label' => '隐患等级', 'type' => 'select'],
                    ]],
                ]],
            ],
            'glossary' => [['term' => '隐患', 'explain' => '可能导致事故的状态']],
            'completeness_rules' => [['kind' => 'module_required', 'module' => 'hazard']],
        ];
    }

    private function composed(array $selected = []): KnowledgePack
    {
        return TeamPackComposer::compose([
            ['expert_id' => 1, 'name' => 'ERP 专家', 'role' => 'lead', 'pack' => KnowledgePack::fromArray($this->erpPack())],
            ['expert_id' => 2, 'name' => '安全生产专家', 'role' => 'member', 'pack' => KnowledgePack::fromArray($this->safetyPack())],
        ], $selected);
    }

    private function studio(string $intent = '把 ERP 和安全生产整合成一套'): AiGenSession
    {
        return $this->app->make(SessionService::class)->create(7, 42, $intent, SessionMode::Studio);
    }

    /** @param array<int, AiExpert> $members */
    private function team(AiExpert $lead, array $members): AiGenSession
    {
        $session = $this->studio();
        $session->update(['expert_id' => $lead->id, 'expert_pack_version' => 1, 'routing_json' => [
            'expert_id' => $lead->id, 'expert_name' => $lead->name,
            'team' => [
                'lead' => ['expert_id' => $lead->id, 'name' => $lead->name, 'version' => 1],
                'members' => array_map(static fn (AiExpert $m): array => [
                    'expert_id' => $m->id, 'name' => $m->name, 'version' => 1, 'scope' => '安全生产', 'reason' => '',
                ], $members),
            ],
        ]]);

        return $session->refresh();
    }

    private function readyForOutline(AiExpert $lead, AiExpert $member): AiGenSession
    {
        $session = $this->team($lead, [$member]);

        return $this->saveAt($session, Stage::Outline, [
            'app' => ['name' => '一体化管理'],
            'modules' => [
                ['key' => 'base', 'name' => '基础资料', 'selected' => true, 'expert_id' => $lead->id],
                ['key' => 'sales', 'name' => '销售管理', 'selected' => true, 'expert_id' => $lead->id],
                ['key' => 'hazard', 'name' => '隐患排查', 'selected' => true, 'expert_id' => $member->id],
            ],
        ]);
    }

    private function saveAt(AiGenSession $session, Stage $stage, array $data): AiGenSession
    {
        $repo = $this->app->make(BlueprintRepository::class);
        $previous = Stage::Clarify;

        foreach (Stage::cases() as $case) {
            if ($case->index() === $stage->index() - 1) {
                $previous = $case;
            }
        }

        $repo->confirm($repo->save($session, $previous, $repo->latest($session)->withMerge($data), 'human', 42));
        $session->forceFill(['stage' => $stage->value])->save();

        return $session->refresh();
    }

    private function confirmClarify(AiGenSession $session): void
    {
        $session->refresh();
        $modules = $this->blueprint($session)->selectedModuleKeys();
        $this->app->make(ClarifyService::class)->submitAnswers($session, $modules, [], true, 42);
    }

    private function blueprint(AiGenSession $session): Blueprint
    {
        return $this->app->make(BlueprintRepository::class)->latest($session);
    }

    /** @param array<int, array{0: string, 1: float, 2: string}> $members */
    private function route(?string $lead, array $members = []): array
    {
        return [
            'expert_code' => $lead, 'confidence' => 0.9, 'system_type' => '一体化', 'reason' => '客户要求',
            'members' => array_map(static fn (array $m): array => [
                'expert_code' => $m[0], 'confidence' => $m[1], 'scope' => $m[2], 'reason' => '客户点名',
            ], $members),
        ];
    }

    private function clarifyJson(array $modules, int $questions = 0, bool $recommended = true): array
    {
        return [
            'domain' => 'erp', 'app' => ['name' => '一体化管理'], 'summary' => '一套系统',
            'modules' => array_map(static fn (array $m): array => $m + ['recommended' => true, 'description' => ''], $modules),
            'questions' => $questions === 0 ? [] : array_map(static fn (int $i): array => [
                'key' => 'q'.$i, 'title' => '问题'.$i, 'type' => 'single', 'options' => [
                    ['key' => 'a', 'label' => '甲', 'recommended' => $recommended], ['key' => 'b', 'label' => '乙'],
                ],
            ], range(1, $questions)),
        ];
    }

    private function pushOutline(): void
    {
        $this->deepseek->respondWith(fn (array $messages): array => $this->outlineFor($messages[1]['content']));
    }

    private function outlineFor(string $user): array
    {
        preg_match('/key=([a-z_]+)/', $user, $m);
        $forms = [
            'base' => [['frm_customer', '客户档案', 'form']],
            'sales' => [['frm_order', '销售订单', 'flow_form'], ['frm_record', '销售记录', 'form']],
            'hazard' => [['frm_record', '隐患记录', 'form'], ['frm_client', '客户信息', 'form']],
        ][$m[1]];
        $columns = [['key' => 'grp_main', 'name' => $m[1], 'node_type' => 'group', 'parent_key' => null]];

        foreach ($forms as [$key, $name, $type]) {
            $columns[] = ['key' => $key, 'name' => $name, 'node_type' => $type, 'parent_key' => 'grp_main', 'module' => $m[1]];
        }

        return ['columns' => $columns];
    }

    private function fakeContext(array $attachments, array $notes = []): void
    {
        $this->app->instance(SessionContextBridge::CONTEXT, new class($attachments, $notes)
        {
            public function __construct(private array $attachments, private array $notes) {}

            public function attachmentsDigest(int $sessionId): array
            {
                return $this->attachments;
            }

            public function researchNotes(int $sessionId): array
            {
                return $this->notes;
            }

            public function autoResearch(int $sessionId, string $requirement): array
            {
                return ['searched' => false, 'reason' => 'not_needed'];
            }
        });
    }

    /** @return array<int, array<string, mixed>> 这期间发出的 agent 事件 */
    private function withinTurn(AiGenSession $session, callable $work): array
    {
        $stream = TurnStream::begin($session, 'pipeline');
        $events = [];
        TurnContext::run($stream, function () use ($work, $stream, &$events): void {
            $work();
            $events = AiGenTurnEvent::query()->where('turn_id', $stream->id)->where('event', TurnStream::EV_AGENT)->orderBy('seq')->get()
                ->map(static fn (AiGenTurnEvent $e): array => $e->payload_json ?? [])->all();
        });

        return $events;
    }
}

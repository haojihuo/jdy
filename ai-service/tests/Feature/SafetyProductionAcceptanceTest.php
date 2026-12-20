<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenSession;
use Database\Seeders\AiExpertSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 验收：一句话生成一套安全生产管理系统。
 *
 * 用户给的目标是「我是一家化工厂，要一套安全生产管理系统」这一句话下去，
 * 出来的东西完整度和专业度要到 90% 以上。这条测试就钉这个目标。
 *
 * 模型这里是假的，但它不是随便编的：它照着提示词里的行业蓝本作答 —— 蓝本
 * 给了哪几张表单它就铺哪几张，蓝本给了哪些字段基线它就带上哪些。真实模型
 * 会做得更多（补客户特有的表单和字段），但不会做得更少，因为提示词把「一张
 * 都不能少」写死了。所以这条测试量的是管道：蓝本有没有真的送到每一个阶段，
 * 送到之后有没有被兑现，最后完整度算出来对不对。
 *
 * 换句话说，这里跑绿不代表接上真模型一定 90 分；这里跑红则一定到不了。
 */
class SafetyProductionAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AiExpertSeeder::class);

        $this->deepseek = new FakeDeepSeekClient;
        $this->deepseek->respondWith(fn (array $messages): ?array => $this->answer($messages));
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Accept' => 'application/json', 'X-Company-Id' => '7', 'X-User-Id' => '42'];
    }

    // ---------- 假模型 ----------

    /**
     * 照着提示词作答。
     *
     * 判断在问哪一步，靠的是输出格式规范里的那几个键名 —— 它们是每个阶段
     * 的契约，比去匹配提示词里的散文可靠得多。
     *
     * @param  array<int, array<string, string>>  $messages
     * @return array<string, mixed>|null
     */
    private function answer(array $messages): ?array
    {
        $system = (string) ($messages[0]['content'] ?? '');
        $user = (string) ($messages[1]['content'] ?? '');

        if (str_contains($system, '"expert_code"')) {
            return $this->answerRoute();
        }

        // 需求复核：答完推荐答案就该放行去规划目录
        if (str_contains($system, '【本轮任务：需求复核】')) {
            return [
                'thinking' => '客户是化工厂，模块与问卷都按推荐选了，可以开始规划目录。',
                'clear' => true,
                'unclear_points' => [],
                'follow_up_questions' => [],
            ];
        }

        if (str_contains($system, '"modules": [')) {
            return $this->answerClarify();
        }

        if (str_contains($system, '"columns": [')) {
            return $this->answerOutline($user);
        }

        if (str_contains($system, '"fields": [')) {
            return $this->answerFields($user);
        }

        if (str_contains($system, '"relations": [')) {
            return ['relations' => []];
        }

        if (str_contains($system, '"approval_flows": [')) {
            return $this->answerArtifacts($user);
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function answerRoute(): array
    {
        return [
            'expert_code' => 'safety_production',
            'confidence' => 0.92,
            'system_type' => '安全生产管理系统',
            'reason' => '客户是化工厂并直接点名安全生产，命中该专家的化工与双重预防场景。',
        ];
    }

    /**
     * 追问：把蓝本里的模块原样端出来，问题也照问题库来。
     *
     * @return array<string, mixed>
     */
    private function answerClarify(): array
    {
        $pack = $this->pack();

        $modules = array_map(static fn (array $m): array => [
            'key' => $m['key'],
            'name' => $m['name'],
            'description' => (string) ($m['purpose'] ?? ''),
            // 可选模块不默认勾：化工厂未必有相关方作业
            'recommended' => ($m['priority'] ?? 'core') !== 'optional',
        ], $pack['modules']);

        return [
            'domain' => 'other',
            'app' => ['name' => '安全生产管理'],
            'summary' => '一套覆盖双重预防、特殊作业与应急管理的安全生产管理系统。',
            'modules' => $modules,
            'questions' => array_map(
                fn (array $q): array => $this->askAsQuestionnaire($q),
                array_slice($pack['questions'], 0, 6),
            ),
        ];
    }

    /**
     * 问题库里的一道题，翻成澄清阶段的输出格式。
     *
     * 两边形状不一样是有道理的：库里 `options` 是一串人话、`recommended` 是其中
     * 一条，写起来顺手；输出要的是带 key 的选项对象，前端才好回传。这一步翻译
     * 本来就是模型该干的活，所以假模型也得干。
     *
     * @param  array<string, mixed>  $question
     * @return array<string, mixed>
     */
    private function askAsQuestionnaire(array $question): array
    {
        $recommended = (array) ($question['recommended'] ?? []);

        $options = [];

        foreach ($question['options'] as $index => $label) {
            $options[] = [
                'key' => 'opt_'.$index,
                'label' => $label,
                'recommended' => in_array($label, $recommended, true),
            ];
        }

        return [
            'key' => $question['key'],
            'title' => $question['title'],
            'type' => $question['type'] ?? 'single',
            'required' => true,
            'why' => (string) ($question['why'] ?? ''),
            'options' => $options,
        ];
    }

    /**
     * 目录：本轮只铺一个模块，照蓝本给的表单清单一张不落地铺出来。
     *
     * @return array<string, mixed>
     */
    private function answerOutline(string $user): array
    {
        preg_match('/本轮要铺的模块：(.+?)（key=([a-z0-9_]+)）/u', $user, $m);

        $moduleKey = $m[2] ?? 'misc';
        $moduleName = $m[1] ?? '其他';
        $groupKey = 'grp_'.$moduleKey;

        $columns = [[
            'key' => $groupKey,
            'name' => $moduleName,
            'node_type' => 'group',
            'parent_key' => null,
        ]];

        foreach ($this->baselineForms($user) as $index => $form) {
            $columns[] = [
                'key' => 'frm_'.$moduleKey.'_'.$index,
                'name' => $form['name'],
                'node_type' => $form['flow'] ? 'flow_form' : 'form',
                'parent_key' => $groupKey,
                'module' => $moduleKey,
                'purpose' => $form['purpose'],
                'needsPrint' => false,
            ];
        }

        return ['columns' => $columns];
    }

    /**
     * 蓝本给的表单清单，格式是 `- 名称（form|flow_form（带审批））：用途`。
     *
     * @return array<int, array{name: string, flow: bool, purpose: string}>
     */
    private function baselineForms(string $user): array
    {
        // 标准档（「一套系统」）给的是完整蓝本；精简档给的是第一期那几张
        $section = explode('行业蓝本给出的表单清单', $user)[1] ?? explode('第一期这个模块要建的表单', $user)[1] ?? '';
        $section = explode('同一套系统里的其他模块', $section)[0];

        // flow_form 那一行写的是「（flow_form（带审批））」，括号是嵌套的，别用 [^）]
        preg_match_all('/^- (.+?)（(flow_form|form)(?:（[^）]*）)?）(?:：(.*))?$/mu', $section, $matches, PREG_SET_ORDER);

        return array_map(static fn (array $row): array => [
            'name' => trim($row[1]),
            'flow' => $row[2] === 'flow_form',
            'purpose' => trim($row[3] ?? ''),
        ], $matches);
    }

    /**
     * 字段：把蓝本基线原样带上，再补三个任何表单都少不了的。
     *
     * @return array<string, mixed>
     */
    private function answerFields(string $user): array
    {
        preg_match('/本次要设计的表单：(.+)/u', $user, $m);

        $fields = [];

        // `- 标签（code=xxx，type=yyy，必填），选项：甲/乙`
        preg_match_all(
            '/^- (.+?)（code=([a-z0-9_]+)，type=([a-z0-9_]+)(?:，必填)?）(?:，选项：(.*))?$/mu',
            $user,
            $matches,
            PREG_SET_ORDER,
        );

        foreach ($matches as $row) {
            $field = ['key' => $row[2], 'label' => trim($row[1]), 'type' => $row[3], 'required' => true];

            if (trim($row[4] ?? '') !== '') {
                $field['options'] = array_map(
                    static fn (string $label): array => ['label' => $label, 'value' => $label],
                    array_filter(array_map('trim', explode('/', $row[4]))),
                );
            }

            $fields[] = $field;
        }

        foreach ([
            ['key' => 'recorder', 'label' => '记录人', 'type' => 'member_picker'],
            ['key' => 'record_dept', 'label' => '所属部门', 'type' => 'dept_picker'],
            ['key' => 'remark', 'label' => '备注', 'type' => 'textarea'],
        ] as $extra) {
            if (! in_array($extra['key'], array_column($fields, 'key'), true)) {
                $fields[] = $extra + ['required' => false];
            }
        }

        return ['title' => trim($m[1] ?? '表单'), 'fields' => $fields];
    }

    /**
     * 产物：每张流程表单配一条最简单的负责人审批。
     *
     * @return array<string, mixed>
     */
    private function answerArtifacts(string $user): array
    {
        preg_match_all('/^- ([a-z0-9_]+)（/mu', $user, $matches);

        $flows = [];

        foreach (array_unique($matches[1] ?? []) as $columnKey) {
            $flows[] = [
                'columnKey' => $columnKey,
                'patternCode' => 'owner_then_safety',
                'params' => ['memberFieldKey' => 'recorder', 'secondMemberFieldKey' => 'recorder'],
            ];
        }

        return ['approval_flows' => $flows, 'print_templates' => []];
    }

    /** @return array{modules: array<int, array<string, mixed>>, questions: array<int, array<string, mixed>>} */
    private function pack(): array
    {
        return json_decode(
            file_get_contents(base_path('resources/experts/safety_production.json')),
            true,
        );
    }

    // ---------- 验收 ----------

    private function blueprint(AiGenSession $session): Blueprint
    {
        return $this->app->make(BlueprintRepository::class)->latest($session->refresh());
    }

    public function test_one_sentence_produces_a_complete_safety_production_system(): void
    {
        // ① 一句话建会话，路由当场就把它交给了安全生产专家
        $created = $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', [
                // 改造前的原句（product/45）：没说「完整」，要的是一套系统，就按行业完整体系建
                'intent_text' => '我是一家化工厂，要一套安全生产管理系统',
                'mode' => 'studio',
            ])
            ->assertCreated()
            ->assertJsonPath('data.expert.code', 'safety_production')
            ->json('data');

        $this->assertGreaterThanOrEqual(0.8, $created['expert']['routing']['confidence']);
        $this->assertSame('安全生产管理系统', $created['expert']['routing']['system_type']);

        $id = $created['id'];

        // ② 专家追问一轮（工作台走后台回合：202 + turn；测试里队列是同步的，回合已经跑完）
        $clarifyResponse = $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$id}/clarify")
            ->assertStatus(202)
            ->assertJsonPath('data.turn.kind', 'clarify')
            ->assertJsonPath('data.turn.status', 'done');
        $clarify = $clarifyResponse->json('data.clarify');

        $this->assertNotEmpty($clarify['questions']);
        foreach ($clarify['questions'] as $question) {
            $this->assertNotEmpty(
                array_filter($question['options'], static fn (array $o): bool => $o['recommended']),
                "问题「{$question['title']}」没有推荐答案，一键采用就会漏掉它",
            );
        }

        // 回合里应当有「正在理解您的需求 → 调用专家 → 完成」的状态行与模型的深度思考
        $events = $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$id}/events?after=0")
            ->assertOk()
            ->json('data.events');
        $kinds = array_column($events, 'event');
        $this->assertContains('status', $kinds);
        $this->assertContains('card', $kinds);
        $this->assertSame('done', end($kinds));

        // ③ 一键采用推荐并确认 —— 需求复核明确，直接接着把目录也规划了
        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$id}/clarify/adopt-recommended", ['confirm' => true])
            ->assertStatus(202)
            ->assertJsonPath('data.turn.kind', 'review')
            ->assertJsonPath('data.turn.status', 'done');

        $session = AiGenSession::query()->findOrFail($id);
        $this->assertSame(Stage::Outline, $session->stage, '复核明确后应已规划完目录、停在目录阶段等确认');

        // ④ 目录完成的那句话已经在对话流里
        $messages = $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$id}/messages?conversation=1")
            ->assertOk()
            ->json('data');
        $this->assertContains('say', array_column($messages, 'kind'));
        $this->assertContains('thinking', array_column($messages, 'kind'));
        $this->assertNotEmpty(array_filter($messages, static fn (array $m): bool => str_contains((string) $m['content'], '目录排好了')));

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$id}/confirm")
            ->assertOk();

        $session = AiGenSession::query()->findOrFail($id);
        $blueprint = $this->blueprint($session);

        $moduleCount = count(array_unique(array_filter(
            array_column($blueprint->formColumns(), 'module'),
        )));

        $this->assertGreaterThanOrEqual(12, $moduleCount, '模块数没到 12 个，这不像一套完整的安全生产系统');
        $this->assertGreaterThanOrEqual(45, count($blueprint->formColumns()), '表单数没到 45 张');

        // ⑤ 剩下的字段、关联、产物、自检在后台回合里一路自己跑完
        //    （测试里队列是同步的：start 返回时任务已经跑完）
        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$id}/pipeline/start")
            ->assertStatus(202);

        $status = $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$id}/pipeline/status")
            ->assertOk()
            ->json('data');

        $this->assertSame('done', $status['progress']['status'], $status['progress']['message'] ?? '');
        $this->assertSame(100, $status['progress']['percent']);
        $this->assertSame('done', $status['session']['turn']['status']);
        $this->assertSame('pipeline', $status['session']['turn']['kind']);

        // 每张表单做完都有一条 item_done；用户看到的是目录树一张张打勾，不是整批一起出现
        $pipelineEvents = \App\Models\AiGenTurnEvent::query()
            ->where('session_id', $id)
            ->where('turn_id', $status['session']['turn']['id'])
            ->orderBy('id')
            ->get();
        $formItems = $pipelineEvents->filter(
            static fn ($e): bool => $e->event === 'item_done' && ($e->payload_json['kind'] ?? '') === 'form',
        );
        $this->assertGreaterThanOrEqual(45, $formItems->count(), '每张表单都该报一声 item_done');
        $this->assertTrue($pipelineEvents->contains(static fn ($e): bool => $e->event === 'progress'));
        $this->assertTrue($pipelineEvents->contains(
            static fn ($e): bool => $e->event === 'item_done' && ($e->payload_json['kind'] ?? '') === 'flow',
        ), '审批流也该逐条报完成');
        $this->assertSame('done', $pipelineEvents->last()->event);

        // 进度快照里也有同一份清单（刷新页面时据此把打勾画回来）
        $this->assertGreaterThanOrEqual(45, count(array_filter(
            $status['progress']['items'],
            static fn (array $item): bool => $item['kind'] === 'form',
        )));

        $session = AiGenSession::query()->findOrFail($id);
        $this->assertNull($session->working_json, '正式版本落库后工作蓝图应已清空');
        $blueprint = $this->blueprint($session);

        // 对话里有阶段叙述和收尾那句话
        $messages = $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$id}/messages?conversation=1")
            ->assertOk()
            ->json('data');
        $this->assertNotEmpty(array_filter($messages, static fn (array $m): bool => str_starts_with((string) $m['content'], '已生成')));

        // 一张表单都不许没有字段：空表单是用户最先看见也最不能忍的缺陷
        $this->assertSame([], $blueprint->get('field_failures', []));

        foreach ($blueprint->formColumns() as $column) {
            $this->assertNotEmpty(
                $blueprint->fields((string) $column['key']),
                "表单「{$column['name']}」一个字段都没生成出来",
            );
        }

        // ⑥ 完整度 —— 用户给的及格线
        $completeness = $session->completeness_json;

        $this->assertGreaterThanOrEqual(
            90,
            $completeness['score'],
            '完整度没到 90%，缺：'.implode('、', array_column($completeness['missing'], 'label')),
        );

        // ⑦ 自检没有拦路的硬错误，可以发布
        $this->assertTrue(
            $blueprint->precheckPassed(),
            '自检没过：'.json_encode($blueprint->get('precheck')['issues'] ?? [], JSON_UNESCAPED_UNICODE),
        );

        $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$id}/studio")
            ->assertOk()
            ->assertJsonPath('data.session.completeness.score', $completeness['score'])
            ->assertJsonPath('data.session.expert.name', '安全生产管理专家');
    }
}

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
 * 验收：「我们是做软件研发的，要一套类似禅道的项目管理系统」一句话下去，
 * 交给项目管理专家，按标准档铺出 40~60 张表单，字段基线（含公式、子表列、关联指向）
 * 一路送到字段阶段并被兑现，最后完整度 ≥ 90、自检通过。
 *
 * 假模型照提示词作答（同 SafetyProductionAcceptanceTest）：蓝本给什么就铺什么，
 * 所以这里量的是管道有没有把项目管理蓝本送到每一个阶段，不量真模型的发挥。
 */
class ProjectManagementAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    /** 字段阶段收到的「公式：」行数，证明公式真的进了提示词 */
    private int $formulaLines = 0;

    /** 字段阶段收到的「默认：」行数（手册第 2 章的默认列） */
    private int $defaultLines = 0;

    /** 字段阶段收到的「指向表单：」并解析成功的数量 */
    private int $resolvedRefs = 0;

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

    /** @param  array<int, array<string, string>>  $messages */
    private function answer(array $messages): ?array
    {
        $system = (string) ($messages[0]['content'] ?? '');
        $user = (string) ($messages[1]['content'] ?? '');

        if (str_contains($system, '"expert_code"')) {
            return [
                'expert_code' => 'project_management',
                'confidence' => 0.91,
                'system_type' => '研发项目管理系统',
                'reason' => '客户做软件研发并点名禅道，命中项目管理专家的研发场景。',
            ];
        }

        if (str_contains($system, '【本轮任务：需求复核】')) {
            return ['thinking' => '研发团队，按推荐答案即可规划目录。', 'clear' => true, 'unclear_points' => [], 'follow_up_questions' => []];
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

    private function answerClarify(): array
    {
        $pack = $this->pack();

        return [
            'domain' => 'other',
            'app' => ['name' => '研发项目管理'],
            'summary' => '一套覆盖需求、迭代、任务、测试缺陷、发布与客户验收的研发项目管理系统。',
            'modules' => array_map(static fn (array $m): array => [
                'key' => $m['key'],
                'name' => $m['name'],
                'description' => (string) $m['purpose'],
                'recommended' => $m['priority'] !== 'optional',
            ], $pack['modules']),
            'questions' => array_map(static function (array $q): array {
                $recommended = (array) $q['recommended'];
                $options = [];
                foreach ($q['options'] as $i => $label) {
                    $options[] = ['key' => 'opt_'.$i, 'label' => $label, 'recommended' => in_array($label, $recommended, true)];
                }

                return ['key' => $q['key'], 'title' => $q['title'], 'type' => $q['type'], 'required' => true, 'why' => $q['why'], 'options' => $options];
            }, array_slice($pack['questions'], 0, 6)),
        ];
    }

    private function answerOutline(string $user): array
    {
        preg_match('/本轮要铺的模块：(.+?)（key=([a-z0-9_]+)）/u', $user, $m);

        $moduleKey = $m[2] ?? 'misc';
        $groupKey = 'grp_'.$moduleKey;
        $columns = [['key' => $groupKey, 'name' => $m[1] ?? '其他', 'node_type' => 'group', 'parent_key' => null]];

        $section = explode('行业蓝本给出的表单清单', $user)[1] ?? '';
        $section = explode('同一套系统里的其他模块', $section)[0];
        preg_match_all('/^- (.+?)（(flow_form|form)(?:（[^）]*）)?）(?:：(.*))?$/mu', $section, $rows, PREG_SET_ORDER);

        foreach ($rows as $i => $row) {
            $columns[] = [
                'key' => 'frm_'.$moduleKey.'_'.$i,
                'name' => trim($row[1]),
                'node_type' => $row[2],
                'parent_key' => $groupKey,
                'module' => $moduleKey,
                'purpose' => trim($row[3] ?? ''),
                'needsPrint' => false,
            ];
        }

        return ['columns' => $columns];
    }

    /**
     * 字段：照基线带上，包括公式、子表的列和关联指向。
     *
     * 基线一行：`- 标签（code=x，type=y，必填），选项：甲/乙，默认：甲，公式：…，指向表单：…`，
     * 子表的列缩进两格写在下面。指向表单按同系统表单清单（`- key：名称`）翻成目标 key。
     */
    private function answerFields(string $user): array
    {
        preg_match('/本次要设计的表单：(.+)/u', $user, $m);

        $siblings = [];
        preg_match_all('/^- ([a-z][a-z0-9_]*)：(.+)$/mu', $user, $rows, PREG_SET_ORDER);
        foreach ($rows as $row) {
            $siblings[trim($row[2])] = $row[1];
        }

        $fields = [];
        $parent = null;

        preg_match_all(
            '/^( *)- (.+?)（code=([a-z0-9_]+)，type=([a-z0-9_]+)(，必填)?）(?:，选项：(.*?))?(?:，默认：(.*?))?(?:，公式：(.*?))?(?:，指向表单：(.*))?$/mu',
            $user,
            $matches,
            PREG_SET_ORDER,
        );

        foreach ($matches as $row) {
            $field = ['key' => $row[3], 'label' => trim($row[2]), 'type' => $row[4], 'required' => ($row[5] ?? '') !== ''];

            if (trim($row[6] ?? '') !== '') {
                $field['options'] = array_map(
                    static fn (string $label): array => ['label' => $label, 'value' => $label],
                    array_values(array_filter(array_map('trim', explode('/', $row[6])))),
                );
            }

            if (trim($row[7] ?? '') !== '') {
                $field['default'] = trim($row[7]);
                $this->defaultLines++;
            }

            if (trim($row[8] ?? '') !== '') {
                $field['formula'] = trim($row[8]);
                $this->formulaLines++;
            }

            $target = trim($row[9] ?? '');
            if ($target !== '' && isset($siblings[$target])) {
                $field['relation'] = ['targetFormKey' => $siblings[$target]];
                $this->resolvedRefs++;
            }

            if ($row[1] !== '' && $parent !== null) {
                $fields[$parent]['children'][] = $field;

                continue;
            }

            $fields[] = $field;
            $parent = $field['type'] === 'subform' ? array_key_last($fields) : null;
        }

        foreach ([
            ['key' => 'recorder', 'label' => '记录人', 'type' => 'member_picker'],
            ['key' => 'remark', 'label' => '备注', 'type' => 'textarea'],
        ] as $extra) {
            if (! in_array($extra['key'], array_column($fields, 'key'), true)) {
                $fields[] = $extra + ['required' => false];
            }
        }

        return ['title' => trim($m[1] ?? '表单'), 'fields' => array_values($fields)];
    }

    private function answerArtifacts(string $user): array
    {
        preg_match_all('/^- ([a-z0-9_]+)（/mu', $user, $matches);

        $flows = [];
        foreach (array_unique($matches[1] ?? []) as $columnKey) {
            $flows[] = ['columnKey' => $columnKey, 'patternCode' => 'owner_then_leader', 'params' => ['memberFieldKey' => 'recorder']];
        }

        return ['approval_flows' => $flows, 'print_templates' => []];
    }

    private function pack(): array
    {
        return json_decode((string) file_get_contents(base_path('resources/experts/project_management.json')), true);
    }

    private function blueprint(AiGenSession $session): Blueprint
    {
        return $this->app->make(BlueprintRepository::class)->latest($session->refresh());
    }

    // ---------- 验收 ----------

    public function test_one_sentence_produces_a_complete_project_management_system(): void
    {
        $created = $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', ['intent_text' => '我们是做软件研发的，要一套类似禅道的项目管理系统', 'mode' => 'studio'])
            ->assertCreated()
            ->assertJsonPath('data.expert.code', 'project_management')
            ->json('data');

        $id = $created['id'];

        $clarify = $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$id}/clarify")
            ->assertStatus(202)
            ->assertJsonPath('data.turn.status', 'done')
            ->json('data.clarify');

        $this->assertNotEmpty($clarify['questions']);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$id}/clarify/adopt-recommended", ['confirm' => true])
            ->assertStatus(202)
            ->assertJsonPath('data.turn.status', 'done');

        $session = AiGenSession::query()->findOrFail($id);
        $this->assertSame(Stage::Outline, $session->stage);

        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$id}/confirm")->assertOk();

        $blueprint = $this->blueprint(AiGenSession::query()->findOrFail($id));
        $columns = $blueprint->formColumns();
        $names = array_column($columns, 'name');
        $moduleCount = count(array_unique(array_filter(array_column($columns, 'module'))));

        // 标准档：核心 + 推荐 14 个模块、43 张表单；可选模块（实施与服务、项目集、代码登记）没问不出现
        $this->assertGreaterThanOrEqual(10, $moduleCount);
        $this->assertGreaterThanOrEqual(40, count($columns));
        $this->assertLessThanOrEqual(60, count($columns));
        foreach (['项目', '需求', '任务', '缺陷', '测试用例', '用例执行', '工时', '里程碑', '变更单', '发布单', '验收单', '整改单', '周报', '迭代', '反馈'] as $name) {
            $this->assertContains($name, $names, "一套研发项目管理系统不能没有「{$name}」");
        }
        foreach (['项目集', '合并请求登记', '服务工单', '培训记录'] as $name) {
            $this->assertNotContains($name, $names, "没问过就冒出了可选模块的「{$name}」");
        }

        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$id}/pipeline/start")->assertStatus(202);

        $status = $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$id}/pipeline/status")
            ->assertOk()
            ->json('data');
        $this->assertSame('done', $status['progress']['status'], $status['progress']['message'] ?? '');

        $session = AiGenSession::query()->findOrFail($id);
        $blueprint = $this->blueprint($session);
        $this->assertSame([], $blueprint->get('field_failures', []));

        // 基线里的公式与关联指向确实送到了字段阶段
        $this->assertGreaterThanOrEqual(30, $this->formulaLines, '字段阶段的提示词里没带上知识包的公式');
        $this->assertGreaterThanOrEqual(30, $this->resolvedRefs, '「指向表单」没能对上同系统里的表单');
        $this->assertGreaterThanOrEqual(80, $this->defaultLines, '字段阶段的提示词里没带上手册的默认值');

        $taskKey = null;
        foreach ($blueprint->formColumns() as $column) {
            $this->assertNotEmpty($blueprint->fields((string) $column['key']), "表单「{$column['name']}」没有字段");
            if ($column['name'] === '任务') {
                $taskKey = (string) $column['key'];
            }
        }

        // 任务上的进度与预计总工时带着公式落地
        $this->assertNotNull($taskKey);
        $withFormula = array_filter(
            $blueprint->fields($taskKey),
            static fn (array $f): bool => trim((string) ($f['specialSettings']['defaultFormulaText'] ?? '')) !== '',
        );
        $this->assertContains('任务进度（%）', array_column($withFormula, 'label'));
        $this->assertContains('预计总工时', array_column($withFormula, 'label'));
        $this->assertContains('逾期天数', array_column($withFormula, 'label'));

        $completeness = $session->completeness_json;
        $this->assertGreaterThanOrEqual(90, $completeness['score'], '完整度没到 90%，缺：'.implode('、', array_column($completeness['missing'], 'label')));

        $this->assertTrue($blueprint->precheckPassed(), '自检没过：'.json_encode($blueprint->get('precheck')['issues'] ?? [], JSON_UNESCAPED_UNICODE));

        $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$id}/studio")
            ->assertOk()
            ->assertJsonPath('data.session.expert.name', '项目管理专家（研发与交付）');
    }
}

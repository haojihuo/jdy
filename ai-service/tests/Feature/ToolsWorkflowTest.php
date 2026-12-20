<?php

namespace Tests\Feature;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Models\AiToolRun;
use App\Models\AiToolRunStep;
use App\Models\AiUsageLedger;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use App\Tools\Templates\TemplateRegistry;
use App\Tools\Workflow\RuleEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * AI 小工具的工作流处理方式：定义校验 → 模板 → 异步运行与轮询 → 条件分支 / 跳过 → 规则计算与依据 →
 * 证照识别节点 → 授权并集 → 单节点试运行 → 失败 → 估算区间。
 *
 * 测试环境队列是 sync：接口照常回 202，但任务在返回前已经跑完，轮询一次就能拿到结果。
 */
class ToolsWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    private const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private const IMAGE = 'data:image/png;base64,'.self::PNG_1PX;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-11 10:00:00');
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
        config([
            'atomic.company_url' => 'http://company.stub',
            'tools.vision_model' => 'glm-4.6v',
            'tools.vision.provider' => 'zhipu',
            'tools.vision.main_provider' => 'deepseek',
            'tools.image.allow_hosts' => ['img.stub'],
            'tools.max_repair_rounds' => 0,
            'tools.ocr.secret_id' => 'id',
            'tools.ocr.secret_key' => 'key',
            'tools.ocr.points' => 0.5,
        ]);
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, '/publish/effective-access')) {
                return Http::response(['data' => ['can_create' => true, 'can_mutate' => true, 'is_super_admin' => false, 'data_scope' => 'manage_own', 'can_read' => true]], 200);
            }
            if (str_contains($url, 'ocr.tencentcloudapi.com')) {
                return Http::response(['Response' => [
                    'Name' => '王五', 'CardCode' => '120101199001011234', 'Sex' => '男', 'Class' => 'A2',
                    'StartDate' => '2020-12-01', 'EndDate' => '2026-12-01', 'DateOfFirstIssue' => '2014-12-01', 'Address' => '天津市',
                ]], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    private function createFromTemplate(string $key, bool $publish = true): int
    {
        $res = $this->postJson('/api/v1/ai/tools', ['name' => '测试·'.$key, 'template_key' => $key, 'publish' => $publish], $this->headers())
            ->assertCreated();
        $this->assertSame([], $res->json('definition_errors'));

        return (int) $res->json('data.id');
    }

    /** 发起运行（202）→ 轮询一次 → 返回运行记录 */
    private function runAndPoll(int $toolId, array $body, string $action = 'run'): array
    {
        $accepted = $this->postJson("/api/v1/ai/tools/{$toolId}/{$action}", $body, $this->headers())->assertStatus(202);
        $this->assertTrue($accepted->json('data.async'));
        $runId = (int) $accepted->json('data.run_id');
        $this->assertGreaterThan(0, $runId);

        return $this->getJson("/api/v1/ai/tools/runs/{$runId}", $this->headers())->assertOk()->json('data');
    }

    private function judgeAnswer(string $level): array
    {
        return [
            'outputs' => [
                'description' => '配电箱门敞开，箱内线路裸露', 'category' => '用电安全', 'risk_level' => $level,
                'position' => '3 号配电箱', 'suggestion' => "1. 关闭箱门并上锁\n2. 更换破损线路",
            ],
            'confidence' => ['description' => 0.9, 'category' => 0.8, 'risk_level' => 0.7],
            'evidence' => ['risk_level' => '箱内线路裸露'],
            'notes' => '',
        ];
    }

    /** 最小的两节点工作流定义，测试里在它上面改坏 */
    private function minimal(array $nodes = [], array $edges = [], array $end = ['result' => ['calc.result']]): array
    {
        return [
            'inputs' => [['key' => 'amount', 'label' => '金额', 'type' => 'number', 'required' => true]],
            'outputs' => [['key' => 'result', 'label' => '结果', 'type' => 'number']],
            'logic' => ['mode' => 'workflow', 'workflow' => [
                'nodes' => [
                    ['id' => 'start', 'type' => 'start'],
                    ['id' => 'calc', 'type' => 'transform', 'name' => '翻倍', 'assigns' => [
                        ['key' => 'result', 'label' => '结果', 'op' => 'math', 'left' => 'start.amount', 'operator' => '*', 'right' => ['const' => 2]],
                    ]],
                    ...$nodes,
                    ['id' => 'end', 'type' => 'end', 'outputs' => $end],
                ],
                'edges' => $edges !== [] ? $edges : [['from' => 'start', 'to' => 'calc'], ['from' => 'calc', 'to' => 'end']],
            ]],
        ];
    }

    private function errorsOf(array $definition): string
    {
        try {
            ToolDefinition::fromArray($definition);
        } catch (ToolDefinitionException $e) {
            return implode("\n", $e->errors);
        }

        return '';
    }

    // ---------- 定义 ----------

    public function test_workflow_definition_round_trips_and_templates_are_listed(): void
    {
        $res = $this->getJson('/api/v1/ai/tools/templates', $this->headers())->assertOk();
        $byKey = collect($res->json('data'))->keyBy('key');
        foreach (['wf_hazard_triage', 'wf_cert_expiry', 'wf_driver_license_expiry'] as $key) {
            $this->assertTrue($byKey->has($key), "模板 {$key} 没加载（定义校验失败会被跳过）");
            $this->assertSame('workflow', $byKey[$key]['mode']);
        }
        $this->assertFalse($byKey['wf_cert_expiry']['needs_ocr']);
        $this->assertTrue($byKey['wf_driver_license_expiry']['needs_ocr']);
        $this->assertSame(8, $res->json('meta.workflow.limits.llm'));
        $this->assertTrue($res->json('meta.workflow.async'));

        // 存一遍再读出来，定义不变（发布快照、「有未发布的修改」都靠这个）
        foreach (['wf_hazard_triage', 'wf_cert_expiry', 'wf_driver_license_expiry'] as $key) {
            $once = ToolDefinition::fromArray(app(TemplateRegistry::class)->get($key)['definition'])->toArray();
            $twice = ToolDefinition::fromArray(json_decode(json_encode($once), true))->toArray();
            $this->assertSame(json_encode($once), json_encode($twice), $key);
            $this->assertSame('workflow', $once['logic']['mode']);
        }

        // 从模板建完就发布：草稿（模板原样）和发布快照（规整过的）比较不算「有未发布的修改」
        $this->postJson('/api/v1/ai/tools', ['name' => '分级处置', 'template_key' => 'wf_hazard_triage', 'publish' => true], $this->headers())
            ->assertCreated()->assertJsonPath('data.mode', 'workflow')->assertJsonPath('data.draft_dirty', false)
            ->assertJsonPath('data.has_judgement', true);

        // 没配证照识别：用到证照识别节点的工作流模板不展示、也不能创建
        config(['tools.ocr.secret_id' => '', 'tools.ocr.secret_key' => '']);
        $keys = array_column($this->getJson('/api/v1/ai/tools/templates', $this->headers())->assertOk()->json('data'), 'key');
        $this->assertNotContains('wf_driver_license_expiry', $keys);
        $this->assertContains('wf_cert_expiry', $keys);
        $this->postJson('/api/v1/ai/tools', ['name' => 'x', 'template_key' => 'wf_driver_license_expiry'], $this->headers())
            ->assertStatus(422)->assertJsonPath('code', 'TOOL_OCR_UNAVAILABLE');
    }

    public function test_workflow_validation_reports_graph_and_reference_errors(): void
    {
        $this->assertSame('', $this->errorsOf($this->minimal()));

        // 成环
        $loop = $this->errorsOf($this->minimal(
            [['id' => 'again', 'type' => 'transform', 'name' => '再算', 'assigns' => [['key' => 'x', 'label' => 'X', 'op' => 'value', 'value' => 'calc.result']]]],
            [['from' => 'start', 'to' => 'calc'], ['from' => 'calc', 'to' => 'again'], ['from' => 'again', 'to' => 'calc'], ['from' => 'calc', 'to' => 'end']],
        ));
        $this->assertStringContainsString('连线成了环', $loop);

        // 没接进流程的节点 / 走不到结束的节点
        $orphan = $this->errorsOf($this->minimal(
            [['id' => 'lonely', 'type' => 'transform', 'name' => '落单', 'assigns' => [['key' => 'x', 'label' => 'X', 'op' => 'value', 'value' => ['const' => 1]]]]],
        ));
        $this->assertStringContainsString('节点「落单」没有接到流程里', $orphan);

        // 引用了不在上游的节点、不存在的变量；结束节点漏了来源
        $refs = $this->errorsOf($this->minimal(
            [['id' => 'side', 'type' => 'transform', 'name' => '旁路', 'assigns' => [
                ['key' => 'a', 'label' => 'A', 'op' => 'value', 'value' => 'calc.result'],
                ['key' => 'b', 'label' => 'B', 'op' => 'value', 'value' => 'start.nothing'],
                ['key' => 'c', 'label' => 'C', 'op' => 'value', 'value' => 'side.d'],
            ]]],
            [['from' => 'start', 'to' => 'calc'], ['from' => 'calc', 'to' => 'end'], ['from' => 'start', 'to' => 'side'], ['from' => 'side', 'to' => 'end']],
            [],
        ));
        $this->assertStringContainsString('引用了「翻倍」的变量，但它不在这个节点的上游', $refs);
        $this->assertStringContainsString('引用的变量「开始 · nothing」不存在', $refs);
        $this->assertStringContainsString('本节点里还没算出来的变量「d」', $refs);
        $this->assertStringContainsString('结束节点：输出「结果」还没有指定来源', $refs);

        // 条件判断：分支和「否则」都要连线；大模型节点：输入、输出、模板里的变量
        $cond = $this->errorsOf($this->minimal(
            [
                ['id' => 'gate', 'type' => 'condition', 'name' => '金额大吗', 'branches' => [
                    ['id' => 'big', 'name' => '大额', 'conditions' => [['left' => 'calc.result', 'op' => 'gt', 'right' => ['const' => 100]]]],
                    ['id' => 'odd', 'name' => '没条件', 'conditions' => []],
                ]],
                ['id' => 'ask', 'type' => 'llm', 'name' => '问模型', 'inputs' => [], 'config' => ['template' => '看 {{missing}}'], 'outputs' => []],
            ],
            [
                ['from' => 'start', 'to' => 'calc'], ['from' => 'calc', 'to' => 'gate'],
                ['from' => 'gate', 'to' => 'ask', 'port' => 'big'], ['from' => 'ask', 'to' => 'end'],
            ],
        ));
        $this->assertStringContainsString('节点「金额大吗」的「没条件」：至少要有一个条件', $cond);
        $this->assertStringContainsString('节点「金额大吗」：分支「没条件」后面没有连线', $cond);
        $this->assertStringContainsString('节点「金额大吗」：「否则」后面没有连线', $cond);
        $this->assertStringContainsString('节点「问模型」：至少要选一个输入变量', $cond);
        $this->assertStringContainsString('节点「问模型」：至少要有一个输出项', $cond);
        $this->assertStringContainsString('没有选进来的变量 {{missing}}', $cond);

        // 工作流不能配「出参由挂载时决定」；身份证识别节点不开放
        $this->assertStringContainsString('工作流方式要在结束节点里给每个输出指定来源', $this->errorsOf($this->minimal() + ['dynamic_outputs' => true]));
        $idCard = $this->errorsOf([
            'inputs' => [['key' => 'photo', 'label' => '照片', 'type' => 'image']],
            'outputs' => [['key' => 'who', 'label' => '姓名', 'type' => 'text']],
            'logic' => ['mode' => 'workflow', 'workflow' => [
                'nodes' => [
                    ['id' => 'start', 'type' => 'start'],
                    ['id' => 'ocr', 'type' => 'ocr', 'name' => '识别', 'config' => ['ocr_template' => 'id_card', 'image' => 'start.photo']],
                    ['id' => 'end', 'type' => 'end', 'outputs' => ['who' => ['ocr.name']]],
                ],
                'edges' => [['from' => 'start', 'to' => 'ocr'], ['from' => 'ocr', 'to' => 'end']],
            ]],
        ]);
        $this->assertStringContainsString('证照类型「id_card」不支持', $idCard);
    }

    // ---------- 规则 ----------

    public function test_rule_evaluator_compares_numbers_dates_and_empties(): void
    {
        $r = new RuleEvaluator;
        $this->assertTrue($r->compare('lt', '2026-10-31', '2026-11-11'));
        $this->assertTrue($r->compare('gte', '10', 9.5));
        $this->assertFalse($r->compare('lt', null, '2026-11-11'), '空值不参与大小比较');
        $this->assertFalse($r->compare('gt', '', 0));
        $this->assertTrue($r->compare('empty', []));
        $this->assertTrue($r->compare('eq', true, '是'));
        $this->assertTrue($r->compare('in', '较大', ['重大', '较大']));
        $this->assertTrue($r->compare('in', '较大', '重大、较大'));
        $this->assertTrue($r->compare('not_in', '一般', ['重大', '较大']));
        $this->assertTrue($r->compare('contains', ['高处坠落', '触电'], '触电'));
        $this->assertTrue($r->compare('contains', '配电箱门敞开', '配电箱'));
        $this->assertFalse($r->compare('contains', null, '配电箱'));
        $this->assertSame(3.0, RuleEvaluator::coerce('number', '3.0'));
        $this->assertSame('2026-11-12', RuleEvaluator::coerce('date', '2026-11-12 08:00:00'));
        $this->assertNull(RuleEvaluator::coerce('date', '下周'));
    }

    // ---------- 运行 ----------

    public function test_async_run_takes_the_high_risk_branch_and_explains_rule_results(): void
    {
        $id = $this->createFromTemplate('wf_hazard_triage');
        $this->deepseek->pushJson($this->judgeAnswer('重大'));
        $this->deepseek->pushJson(['outputs' => ['measures' => "1. 立即断电\n2. 拉警戒线"], 'confidence' => ['measures' => 0.8]]);

        $accepted = $this->postJson("/api/v1/ai/tools/{$id}/run", [
            'inputs' => ['photo' => [self::IMAGE], 'note' => '门没关', 'location' => '二车间'],
            'context' => ['system_key' => 'safety', 'column_key' => 'hazard', 'column_name' => '隐患上报'],
        ], $this->headers())->assertStatus(202);
        $this->assertSame(4, $accepted->json('data.steps_total'));
        $this->assertTrue($accepted->json('data.must_confirm'));
        $this->assertTrue($accepted->json('data.judgement.risk_level'));
        $this->assertSame(1, $accepted->json('data.tool_version'));

        $run = $this->getJson('/api/v1/ai/tools/runs/'.$accepted->json('data.run_id'), $this->headers())->assertOk()->json('data');
        $this->assertSame('succeeded', $run['status']);
        $this->assertSame('workflow', $run['mode']);
        $this->assertSame(['judge', 'level', 'control', 'plan'], array_column($run['steps'], 'node_id'));
        $this->assertSame(['succeeded', 'succeeded', 'succeeded', 'succeeded'], array_column($run['steps'], 'status'));
        $this->assertSame('high', $run['steps'][1]['outputs']['branch']);
        $this->assertStringContainsString('风险等级（重大） 属于', $run['steps'][1]['outputs']['explain'][0]['why']);

        // result 的结构和同步运行接口返回的一样
        $result = $run['result'];
        $this->assertSame($run['id'], $result['run_id']);
        $this->assertSame('重大', $result['outputs']['risk_level']);
        $this->assertSame('2026-11-12', $result['outputs']['deadline']);
        $this->assertSame("1. 立即断电\n2. 拉警戒线", $result['outputs']['control_measures']);
        $this->assertTrue($result['must_confirm']);
        $this->assertTrue($result['judgement']['risk_level']);
        $this->assertFalse($result['judgement']['deadline']);
        // 把握和依据跟着变量走：模型给的照搬，规则算的是 1 且依据写的是规则
        $this->assertSame(0.7, $result['confidence']['risk_level']);
        $this->assertSame('箱内线路裸露', $result['evidence']['risk_level']);
        $this->assertEquals(1, $result['confidence']['deadline']);
        $this->assertStringContainsString('加 1 天 = 2026-11-12', $result['evidence']['deadline']);
        $this->assertSame(0.8, $result['confidence']['control_measures']);
        $this->assertSame(['node' => 'judge', 'name' => '看图判断隐患', 'kind' => 'llm'], $result['origins']['risk_level']);
        $this->assertSame('rule', $result['origins']['deadline']['kind']);
        $this->assertSame('control', $result['origins']['control_measures']['node'], '原样带过来的值记最初产出它的节点');

        // 两次模型调用：第一次带图，第二次只有上游节点的文字
        $this->assertCount(2, $this->deepseek->calls);
        $this->assertIsArray($this->deepseek->calls[0]['messages'][1]['content']);
        $this->assertStringContainsString('位置：二车间', $this->deepseek->calls[0]['messages'][1]['content'][0]['text']);
        $second = $this->deepseek->calls[1]['messages'][1]['content'];
        $this->assertIsString($second);
        $this->assertStringContainsString('隐患描述：配电箱门敞开，箱内线路裸露', $second);
        $this->assertStringContainsString('风险等级：重大', $second);
        $this->assertStringContainsString('"measures"', $this->deepseek->calls[1]['messages'][0]['content']);

        // 反馈照旧：判断类没经确认不能写入
        $this->postJson("/api/v1/ai/tools/runs/{$run['id']}/feedback", ['accepted' => true, 'applied_keys' => ['risk_level'], 'confirmed' => false], $this->headers())
            ->assertStatus(422)->assertJsonPath('code', 'TOOL_JUDGEMENT_UNCONFIRMED');
    }

    public function test_low_risk_skips_the_branch_and_falls_back_to_the_constant(): void
    {
        $id = $this->createFromTemplate('wf_hazard_triage');
        $this->deepseek->pushJson($this->judgeAnswer('低'));

        $run = $this->runAndPoll($id, ['inputs' => ['photo' => [self::IMAGE]]]);
        $this->assertSame('succeeded', $run['status']);
        $this->assertCount(1, $this->deepseek->calls, '走「否则」时不该调第二个模型节点');

        $steps = collect($run['steps'])->keyBy('node_id');
        $this->assertSame('else', $steps['level']['outputs']['branch']);
        $this->assertSame('skipped', $steps['control']['status']);
        $this->assertSame('succeeded', $steps['plan']['status']);
        $this->assertEquals(15, $steps['plan']['outputs']['values']['days']);

        $result = $run['result'];
        $this->assertSame('2026-11-26', $result['outputs']['deadline']);
        $this->assertStringContainsString('无需临时管控', $result['outputs']['control_measures']);
        $this->assertSame('rule', $result['origins']['control_measures']['kind']);
        $this->assertStringContainsString('前面的来源都没有值', $result['evidence']['control_measures']);
    }

    public function test_cert_expiry_is_computed_by_rules_not_by_the_model(): void
    {
        $id = $this->createFromTemplate('wf_cert_expiry');
        $this->deepseek->pushJson([
            'outputs' => ['holder_name' => '李四', 'cert_no' => 'T120101', 'work_category' => '电工作业', 'valid_until' => '2026年10月31日'],
            'confidence' => ['valid_until' => 0.92],
        ]);
        $result = $this->runAndPoll($id, ['inputs' => ['photo' => [self::IMAGE]]])['result'];
        $this->assertSame('2026-10-31', $result['outputs']['valid_until']);
        $this->assertEquals(-11, $result['outputs']['days_left']);
        $this->assertSame('已过期', $result['outputs']['cert_status']);
        $this->assertSame('证书已过期，不得安排上岗，请先换证或复审。', $result['outputs']['advice']);
        $this->assertTrue($result['judgement']['cert_status']);
        $this->assertStringContainsString('距到期天数（-11） 小于 「0」', $result['evidence']['cert_status']);
        $this->assertStringContainsString('相差 -11 天', $result['evidence']['days_left']);

        // 没读到有效期：不让规则把空当成 0 去比
        $this->deepseek->pushJson(['outputs' => ['holder_name' => '李四', 'cert_no' => null, 'work_category' => null, 'valid_until' => null]]);
        $result = $this->runAndPoll($id, ['inputs' => ['photo' => [self::IMAGE]]])['result'];
        $this->assertNull($result['outputs']['days_left']);
        $this->assertSame('无法判断', $result['outputs']['cert_status']);
        $this->assertSame('没有读到有效期，请人工核对证书原件。', $result['outputs']['advice']);

        // 60 天内到期
        $this->deepseek->pushJson(['outputs' => ['holder_name' => '李四', 'cert_no' => 'T1', 'work_category' => '电工作业', 'valid_until' => '2026-12-31']]);
        $result = $this->runAndPoll($id, ['inputs' => ['photo' => [self::IMAGE]]])['result'];
        $this->assertEquals(50, $result['outputs']['days_left']);
        $this->assertSame('即将到期', $result['outputs']['cert_status']);
    }

    public function test_ocr_node_feeds_rules_without_calling_the_model(): void
    {
        $id = $this->createFromTemplate('wf_driver_license_expiry');
        $run = $this->runAndPoll($id, ['inputs' => ['photo' => self::IMAGE]]);
        $result = $run['result'];
        $this->assertSame('王五', $result['outputs']['driver_name']);
        $this->assertSame('A2', $result['outputs']['license_class']);
        $this->assertSame('2026-12-01', $result['outputs']['end_date']);
        $this->assertEquals(20, $result['outputs']['days_left']);
        $this->assertSame('即将到期', $result['outputs']['license_status']);
        $this->assertSame(0.95, $result['confidence']['driver_name']);
        $this->assertSame('ocr', $result['origins']['driver_name']['kind']);
        $this->assertSame(0.5, $result['points']);
        $this->assertSame('tencent-ocr:driver_license', $result['model']);
        $this->assertSame(0.5, $run['steps'][0]['points']);
        $this->assertSame('tencent-ocr:driver_license', $run['steps'][0]['model']);
        $this->assertCount(0, $this->deepseek->calls);
        $this->assertSame(1, AiUsageLedger::query()->where('ref_type', 'tool_run')->where('ref_id', $run['id'])->count());
    }

    public function test_step_failure_fails_the_run_and_names_the_node(): void
    {
        $id = $this->createFromTemplate('wf_hazard_triage');
        $this->deepseek->pushJson($this->judgeAnswer('较大'));
        $this->deepseek->pushError(new DeepSeekException('上游超时', 504, null, true));

        $run = $this->runAndPoll($id, ['inputs' => ['photo' => [self::IMAGE]]]);
        $this->assertSame('failed', $run['status']);
        $this->assertSame('TOOL_UPSTREAM', $run['error_code']);
        $this->assertStringContainsString('「出临时管控措施」这一步失败', $run['error']);
        $this->assertArrayNotHasKey('result', $run);
        $this->assertSame(['succeeded', 'succeeded', 'failed'], array_column($run['steps'], 'status'));
        $this->assertStringContainsString('上游超时', $run['steps'][2]['error']);
    }

    public function test_missing_required_input_is_rejected_before_queueing(): void
    {
        $id = $this->createFromTemplate('wf_hazard_triage');
        $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['note' => '没传照片']], $this->headers())
            ->assertStatus(400)->assertJsonPath('code', 'TOOL_BAD_INPUT');
        $this->assertSame(0, AiToolRun::query()->count());
    }

    public function test_sync_fallback_returns_the_result_directly(): void
    {
        config(['tools.workflow.async' => false]);
        $id = $this->createFromTemplate('wf_cert_expiry');
        $this->deepseek->pushJson(['outputs' => ['holder_name' => '李四', 'cert_no' => 'T1', 'work_category' => '电工作业', 'valid_until' => '2027-11-11']]);
        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['photo' => [self::IMAGE]]], $this->headers())->assertOk();
        $this->assertSame('有效', $res->json('data.outputs.cert_status'));
        $this->assertCount(2, $res->json('data.steps'));
        $this->assertSame('rule', $res->json('data.origins.cert_status.kind'));
    }

    // ---------- 授权、估算、试运行 ----------

    public function test_consent_checks_the_union_of_providers_across_nodes(): void
    {
        config(['tools.consent.default_allow' => false]);
        $id = $this->createFromTemplate('wf_hazard_triage');
        $this->putJson('/api/v1/ai/tools/consent', [
            'allow_external_ai' => true, 'allow_images' => true, 'providers' => ['deepseek'], 'terms_acknowledged' => true,
        ], $this->headers())->assertOk();

        // 第二个节点走 DeepSeek（已授权），但第一个节点要看图（智谱，没授权）：整条都不能跑
        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['photo' => [self::IMAGE]]], $this->headers())
            ->assertStatus(403)->assertJsonPath('code', 'TOOL_CONSENT_REQUIRED')->assertJsonPath('provider', 'zhipu');
        $this->assertSame(['provider'], $res->json('missing'));
        $this->assertStringContainsString('节点「看图判断隐患」要用', $res->json('message'));
        $this->assertSame(0, AiToolRun::query()->count());
        $this->assertCount(0, $this->deepseek->calls);

        // 整条只按规则算、什么都不外发的工作流不需要授权
        config(['tools.consent.default_allow' => false]);
        $ruleOnly = $this->postJson('/api/v1/ai/tools', ['name' => '翻倍', 'definition' => $this->minimal(), 'publish' => true], $this->headers())->assertCreated()->json('data.id');
        $this->putJson('/api/v1/ai/tools/consent', ['allow_external_ai' => false], $this->headers())->assertOk();
        $run = $this->runAndPoll($ruleOnly, ['inputs' => ['amount' => 21]]);
        $this->assertEquals(42, $run['result']['outputs']['result']);
        $this->assertSame('规则', $run['result']['model']);
    }

    public function test_estimate_gives_a_range_over_condition_paths(): void
    {
        $id = $this->createFromTemplate('wf_hazard_triage');
        $est = $this->postJson("/api/v1/ai/tools/{$id}/estimate", ['inputs' => ['photo' => [self::IMAGE]]], $this->headers())->assertOk()->json('data');
        $this->assertSame('workflow', $est['tier']);
        $this->assertSame(4, $est['steps']);
        $this->assertGreaterThan(0, $est['points_min']);
        $this->assertGreaterThan($est['points_min'], $est['points_max']);
        $this->assertSame($est['points_max'], $est['points']);
        $this->assertCount(0, $this->deepseek->calls);
    }

    public function test_single_node_trial_run_uses_seed_values(): void
    {
        $id = $this->createFromTemplate('wf_hazard_triage', false);

        // 规则节点：给上游变量一个值就能试，不用传照片，也不调模型
        $run = $this->runAndPoll($id, ['inputs' => [], 'node_id' => 'plan', 'vars' => ['judge' => ['risk_level' => '较大']]], 'test');
        $this->assertSame('succeeded', $run['status']);
        $this->assertSame('test', $run['kind']);
        $this->assertSame(1, $run['steps_total']);
        $this->assertCount(1, $run['steps']);
        $this->assertSame('plan', $run['steps'][0]['node_id']);
        $this->assertEquals(3, $run['steps'][0]['outputs']['values']['days']);
        $this->assertSame('2026-11-14', $run['steps'][0]['outputs']['values']['deadline']);
        $this->assertCount(0, $this->deepseek->calls);

        // 大模型节点：只调这一个节点
        $this->deepseek->pushJson(['outputs' => ['measures' => '立即断电'], 'confidence' => ['measures' => 0.9]]);
        $run = $this->runAndPoll($id, [
            'inputs' => ['location' => '二车间'], 'node_id' => 'control',
            'vars' => ['judge' => ['description' => '线路裸露', 'category' => '用电安全', 'risk_level' => '重大', 'position' => '配电箱']],
        ], 'test');
        $this->assertSame('立即断电', $run['steps'][0]['outputs']['values']['measures']);
        $this->assertSame('线路裸露', $run['steps'][0]['inputs']['隐患描述']);
        $this->assertCount(1, $this->deepseek->calls);
        $this->assertStringContainsString('位置：二车间', $this->deepseek->calls[0]['messages'][1]['content']);

        // 开始 / 结束、不存在的节点不能试
        $this->postJson("/api/v1/ai/tools/{$id}/test", ['inputs' => [], 'node_id' => 'end'], $this->headers())
            ->assertStatus(400)->assertJsonPath('code', 'TOOL_BAD_INPUT');
        // 单步处理的工具没有节点
        $single = $this->createFromTemplate('classify', false);
        $this->postJson("/api/v1/ai/tools/{$single}/test", ['inputs' => ['content' => 'x'], 'node_id' => 'plan'], $this->headers())
            ->assertStatus(400)->assertJsonPath('code', 'TOOL_BAD_INPUT');
    }

    public function test_refine_is_refused_and_stale_runs_are_closed(): void
    {
        $id = $this->createFromTemplate('wf_cert_expiry');
        $this->postJson("/api/v1/ai/tools/{$id}/refine", ['instruction' => '加一个输出'], $this->headers())
            ->assertStatus(422)->assertJsonPath('code', 'TOOL_REFINE_UNSUPPORTED');
        $this->assertCount(0, $this->deepseek->calls);

        // worker 没接手的运行：查询时按超时收尾，不让前端一直等
        $run = AiToolRun::query()->create([
            'company_id' => 7, 'user_id' => 42, 'tool_id' => $id, 'tool_version' => 1, 'kind' => 'run',
            'status' => AiToolRun::STATUS_QUEUED, 'mode' => 'workflow', 'steps_total' => 2,
        ]);
        $this->getJson("/api/v1/ai/tools/runs/{$run->id}", $this->headers())->assertOk()->assertJsonPath('data.status', 'queued');
        Carbon::setTestNow('2026-11-11 10:11:00');
        $this->getJson("/api/v1/ai/tools/runs/{$run->id}", $this->headers())->assertOk()
            ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error_code', 'TOOL_TIMEOUT');
    }

    public function test_batch_runs_workflow_tools_inline(): void
    {
        $id = $this->createFromTemplate('wf_cert_expiry');
        $this->deepseek->pushJson(['outputs' => ['holder_name' => '甲', 'cert_no' => 'A', 'work_category' => '电工作业', 'valid_until' => '2026-01-01']]);
        $this->deepseek->pushJson(['outputs' => ['holder_name' => '乙', 'cert_no' => 'B', 'work_category' => '焊工', 'valid_until' => '2028-01-01']]);
        $batch = $this->postJson("/api/v1/ai/tools/{$id}/batch", ['items' => [
            ['record_id' => 'r1', 'inputs' => ['photo' => [self::IMAGE]]],
            ['record_id' => 'r2', 'inputs' => ['photo' => [self::IMAGE]]],
        ]], $this->headers())->assertStatus(202)->json('data');
        $done = $this->getJson("/api/v1/ai/tools/batches/{$batch['id']}", $this->headers())->assertOk()->json('data');
        $this->assertSame('succeeded', $done['status']);
        $this->assertSame(['已过期', '有效'], array_map(static fn (array $i): string => $i['outputs']['cert_status'], $done['items']));
        $this->assertSame(4, AiToolRunStep::query()->count());
        $this->assertSame(2, AiToolRun::query()->where('tool_id', $id)->where('kind', 'batch')->where('mode', 'workflow')->count());
    }
}

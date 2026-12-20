<?php

namespace Tests\Feature;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiExpert;
use App\Models\AiExpertKnowledge;
use App\Models\AiToolRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * AI 小工具第三批：外部 AI 五项授权、判断类后端拦截、出参依据 evidence、专家库引用（企业隔离 + 来源）、
 * 绑定补充规则、从表单反推（draft + form_fields 对齐）。
 */
class ToolsBatch3Test extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    private const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
        config([
            'atomic.company_url' => 'http://company.stub',
            'tools.vision_model' => 'glm-4.6v',
            'tools.vision.provider' => 'zhipu',
            'tools.vision.main_provider' => 'deepseek',
            'tools.image.allow_hosts' => ['img.stub'],
            'tools.max_repair_rounds' => 0,
        ]);
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, '/publish/effective-access')) {
                return Http::response(['data' => ['can_create' => true, 'can_mutate' => true, 'is_super_admin' => false, 'data_scope' => 'manage_own', 'can_read' => true]], 200);
            }
            if (str_contains($url, 'img.stub')) {
                return Http::response(base64_decode(self::PNG_1PX), 200, ['Content-Type' => 'image/png']);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    private function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    /** 文本工具：一个 long_text 入参、一个文本出参 + 一个判断类（enum）出参 */
    private function publishTextTool(array $logicExtra = []): int
    {
        $id = $this->postJson('/api/v1/ai/tools', [
            'name' => '事故等级判断',
            'definition' => [
                'inputs' => [['key' => 'content', 'label' => '原文', 'type' => 'long_text', 'required' => true]],
                'outputs' => [
                    ['key' => 'place', 'label' => '地点', 'type' => 'text'],
                    ['key' => 'level', 'label' => '等级', 'type' => 'enum', 'enum' => ['一般', '较大', '重大']],
                ],
                'logic' => ['mode' => 'prompt', 'model_tier' => 'fast', 'template' => "从下文提取：\n{{content}}"] + $logicExtra,
            ],
        ], $this->headers())->assertCreated()->json('data.id');
        $this->postJson("/api/v1/ai/tools/{$id}/publish", [], $this->headers())->assertOk();

        return $id;
    }

    // ---------- 外部 AI 授权 ----------

    public function test_run_is_blocked_until_company_grants_consent_and_each_flag_is_checked(): void
    {
        config(['tools.consent.default_allow' => false]);
        $textId = $this->publishTextTool();
        $imageId = $this->postJson('/api/v1/ai/tools', ['name' => '铭牌', 'template_key' => 'nameplate_extract', 'publish' => true], $this->headers())->assertCreated()->json('data.id');
        $certId = $this->postJson('/api/v1/ai/tools', ['name' => '证书', 'template_key' => 'cert_recognize', 'publish' => true], $this->headers())->assertCreated()->json('data.id');

        // 没有授权行：一项都不允许
        $this->getJson('/api/v1/ai/tools/consent', $this->headers())->assertOk()
            ->assertJsonPath('data.exists', false)->assertJsonPath('data.allow_external_ai', false)->assertJsonPath('meta.can_grant', true);
        $res = $this->postJson("/api/v1/ai/tools/{$imageId}/run", ['inputs' => ['photo' => ['https://img.stub/a.png']]], $this->headers());
        $res->assertStatus(403)->assertJsonPath('code', 'TOOL_CONSENT_REQUIRED');
        $this->assertSame(['allow_external_ai', 'allow_images'], $res->json('missing'));
        $this->assertSame('zhipu', $res->json('provider'));
        $this->assertCount(0, $this->deepseek->calls, '没授权不能调模型');
        $this->assertSame(0, AiToolRun::query()->count(), '没授权不留运行记录');

        // 开外部 AI 必须先确认第三方说明
        $this->putJson('/api/v1/ai/tools/consent', ['allow_external_ai' => true], $this->headers())
            ->assertStatus(422)->assertJsonPath('code', 'TOOL_CONSENT_TERMS');

        // 只开总开关：文本工具能跑，带图工具仍被拦
        $this->putJson('/api/v1/ai/tools/consent', ['allow_external_ai' => true, 'terms_acknowledged' => true], $this->headers())
            ->assertOk()->assertJsonPath('data.allow_external_ai', true)->assertJsonPath('data.granted_by', 42);
        $this->deepseek->pushJson(['outputs' => ['place' => '三车间', 'level' => '一般'], 'confidence' => ['place' => 0.9, 'level' => 0.7]]);
        $this->postJson("/api/v1/ai/tools/{$textId}/run", ['inputs' => ['content' => '三车间发生一般事故']], $this->headers())->assertOk();
        $this->postJson("/api/v1/ai/tools/{$imageId}/run", ['inputs' => ['photo' => ['https://img.stub/a.png']]], $this->headers())
            ->assertStatus(403)->assertJsonPath('missing.0', 'allow_images');

        // 开图片外发：铭牌能跑，证书（个人信息）仍被拦
        $this->putJson('/api/v1/ai/tools/consent', ['allow_external_ai' => true, 'allow_images' => true, 'terms_acknowledged' => true], $this->headers())->assertOk();
        $this->deepseek->pushJson(['outputs' => ['device_name' => '泵'], 'confidence' => []]);
        $this->postJson("/api/v1/ai/tools/{$imageId}/run", ['inputs' => ['photo' => ['https://img.stub/a.png']]], $this->headers())->assertOk();
        $this->postJson("/api/v1/ai/tools/{$certId}/run", ['inputs' => ['photo' => ['https://img.stub/a.png']]], $this->headers())
            ->assertStatus(403)->assertJsonPath('missing.0', 'allow_personal_data');

        // 限定服务商：只允许 deepseek 时，看图（智谱）被拦
        $this->putJson('/api/v1/ai/tools/consent', ['allow_external_ai' => true, 'allow_images' => true, 'allow_personal_data' => true, 'providers' => ['deepseek'], 'terms_acknowledged' => true], $this->headers())
            ->assertOk()->assertJsonPath('data.providers.0', 'deepseek');
        $this->postJson("/api/v1/ai/tools/{$certId}/run", ['inputs' => ['photo' => ['https://img.stub/a.png']]], $this->headers())
            ->assertStatus(403)->assertJsonPath('missing.0', 'provider');

        // 关总开关 → 子项一起关；AI 生成定义也被拦
        $this->putJson('/api/v1/ai/tools/consent', ['allow_external_ai' => false], $this->headers())
            ->assertOk()->assertJsonPath('data.allow_images', false)->assertJsonPath('data.allow_personal_data', false);
        $this->postJson('/api/v1/ai/tools/draft', ['brief' => '拍铭牌读型号'], $this->headers())
            ->assertStatus(403)->assertJsonPath('code', 'TOOL_CONSENT_REQUIRED');
    }

    public function test_consent_is_per_company(): void
    {
        config(['tools.consent.default_allow' => false]);
        $this->putJson('/api/v1/ai/tools/consent', ['allow_external_ai' => true, 'terms_acknowledged' => true], $this->headers(7))->assertOk();
        $this->getJson('/api/v1/ai/tools/consent', $this->headers(8))->assertOk()->assertJsonPath('data.allow_external_ai', false);
        $this->getJson('/api/v1/ai/tools/consent', $this->headers(7))->assertOk()->assertJsonPath('data.allow_external_ai', true);
    }

    // ---------- 判断类后端拦截 + evidence ----------

    public function test_run_returns_must_confirm_and_evidence_and_feedback_rejects_unconfirmed_judgement_writes(): void
    {
        $id = $this->publishTextTool();
        $this->deepseek->pushJson([
            'outputs' => ['place' => '三车间东侧', 'level' => '较大'],
            'confidence' => ['place' => 0.9, 'level' => 0.6],
            'evidence' => ['place' => '原文「三车间东侧发生」', 'level' => '2 人受伤 → 较大', 'nothing' => '不存在的键'],
        ]);
        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['content' => '三车间东侧发生高处坠落，2 人受伤']], $this->headers())->assertOk();
        $this->assertTrue($res->json('data.must_confirm'));
        $this->assertSame(['place' => false, 'level' => true], $res->json('data.judgement'));
        $this->assertSame(['place' => '原文「三车间东侧发生」', 'level' => '2 人受伤 → 较大'], $res->json('data.evidence'));
        $this->assertSame([], $res->json('data.sources'));
        $this->assertStringContainsString('"evidence"', $this->deepseek->calls[0]['messages'][0]['content']);

        $run = AiToolRun::query()->firstOrFail();
        $this->assertSame(['level'], $run->outputs['judgement']);
        $this->assertSame('原文「三车间东侧发生」', $run->outputs['evidence']['place']);

        // 没经对照卡确认就写了判断类 → 422，记录不更新
        $this->postJson("/api/v1/ai/tools/runs/{$run->id}/feedback", ['accepted' => true, 'applied_keys' => ['place', 'level'], 'confirmed' => false], $this->headers())
            ->assertStatus(422)->assertJsonPath('code', 'TOOL_JUDGEMENT_UNCONFIRMED')->assertJsonPath('blocked_keys.0', 'level');
        $this->assertNull($run->refresh()->accepted);

        // 只写非判断类可以直接写
        $this->postJson("/api/v1/ai/tools/runs/{$run->id}/feedback", ['accepted' => true, 'applied_keys' => ['place'], 'confirmed' => false], $this->headers())->assertOk();
        // 确认过的判断类可以写，并记下改过的键
        $this->postJson("/api/v1/ai/tools/runs/{$run->id}/feedback", ['accepted' => true, 'applied_keys' => ['place', 'level'], 'edited_keys' => ['level'], 'confirmed' => true], $this->headers())->assertOk();
        $fb = $run->refresh()->outputs['feedback'];
        $this->assertTrue($fb['confirmed']);
        $this->assertSame(['level'], $fb['edited_keys']);
    }

    // ---------- 专家库引用 + 补充规则 ----------

    public function test_knowledge_refs_are_company_isolated_and_traced_in_sources(): void
    {
        $mine = AiExpert::query()->create(['company_id' => 7, 'code' => 'safety', 'name' => '安全专家', 'status' => 'active']);
        AiExpertKnowledge::query()->create(['expert_id' => $mine->id, 'title' => '事故等级划分', 'raw_text' => '死亡 3 人以下或重伤 10 人以下为一般事故。', 'status' => 'ready']);
        AiExpertKnowledge::query()->create(['expert_id' => $mine->id, 'title' => '未编译', 'raw_text' => '不该出现', 'status' => 'pending']);
        $theirs = AiExpert::query()->create(['company_id' => 8, 'code' => 'other', 'name' => '别家专家', 'status' => 'active']);
        AiExpertKnowledge::query()->create(['expert_id' => $theirs->id, 'title' => '别家资料', 'raw_text' => '别家的秘密', 'status' => 'ready']);

        $id = $this->publishTextTool(['knowledge_refs' => [$mine->id, $theirs->id]]);
        $this->deepseek->pushJson(['outputs' => ['place' => '三车间', 'level' => '一般'], 'confidence' => [], 'evidence' => ['level' => '安全专家 · 事故等级划分']]);
        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", [
            'inputs' => ['content' => '三车间 1 人轻伤'],
            'context' => ['column_key' => 'accident', 'extra_rules' => '地点统一写到车间一级，不写具体位置'],
        ], $this->headers())->assertOk();

        $system = $this->deepseek->calls[0]['messages'][0]['content'];
        $user = $this->deepseek->calls[0]['messages'][1]['content'];
        $this->assertStringContainsString('### 安全专家 · 事故等级划分', $system);
        $this->assertStringContainsString('重伤 10 人以下', $system);
        $this->assertStringNotContainsString('别家的秘密', $system);
        $this->assertStringNotContainsString('不该出现', $system);
        $this->assertStringContainsString('本表单的补充要求', $user);
        $this->assertStringContainsString('车间一级', $user);

        $this->assertSame([['name' => '安全专家 · 事故等级划分', 'source' => "expert:{$mine->id}/knowledge:".AiExpertKnowledge::query()->where('title', '事故等级划分')->value('id')]], $res->json('data.sources'));
        $this->assertStringContainsString('1 个引用的专家库不可用', implode(' ', $res->json('data.warnings')));
        $this->assertSame('安全专家 · 事故等级划分', $res->json('data.evidence.level'));
    }

    public function test_knowledge_refs_validation_limits_to_five(): void
    {
        $res = $this->postJson('/api/v1/ai/tools', [
            'name' => 'x',
            'definition' => [
                'inputs' => [['key' => 'c', 'label' => 'c', 'type' => 'text']],
                'outputs' => [['key' => 'o', 'label' => 'o', 'type' => 'text']],
                'logic' => ['mode' => 'prompt', 'template' => '{{c}}', 'knowledge_refs' => [1, 2, 3, 4, 5, 6]],
            ],
        ], $this->headers())->assertCreated();
        $this->assertStringContainsString('最多引用 5 个专家库', implode(' ', $res->json('definition_errors')));
    }

    // ---------- 从表单反推 ----------

    public function test_draft_with_form_fields_aligns_outputs_to_the_form_and_marks_source(): void
    {
        // 模型「自由发挥」：改了名字、漏了一个、多了一个、类型也不对
        $this->deepseek->pushJson([
            'tool' => ['name' => '设备台账识别', 'description' => '拍铭牌填台账', 'category' => 'recognize', 'icon' => 'Cpu'],
            'definition' => [
                'inputs' => [['key' => 'hint', 'label' => '补充说明', 'type' => 'text']],
                'outputs' => [
                    ['key' => 'device_name', 'label' => '设备名称', 'type' => 'text', 'description' => '铭牌上的产品名称'],
                    ['key' => 'model_no', 'label' => '规格型号', 'type' => 'long_text', 'description' => '型号'],
                    ['key' => 'extra', 'label' => '多余的', 'type' => 'text'],
                ],
                'logic' => ['mode' => 'prompt', 'system' => '你是设备管理员助手。', 'template' => '按 {{hint}} 识别 {{photo}}', 'model_tier' => 'auto'],
            ],
            'summary' => '已按台账字段设计',
        ]);
        $res = $this->postJson('/api/v1/ai/tools/draft', [
            'brief' => '拍设备铭牌，填设备台账',
            'input_kind' => 'image',
            'form_name' => '设备台账',
            'form_fields' => [
                ['key' => 'device_name', 'label' => '设备名称', 'type' => 'text', 'target_field_id' => 'fld_1'],
                ['key' => 'model_no', 'label' => '规格型号', 'type' => 'text', 'target_field_id' => 'fld_2'],
                ['key' => 'status', 'label' => '设备状态', 'type' => 'enum', 'enum' => ['在用', '停用', '报废'], 'target_field_id' => 'fld_3'],
            ],
        ], $this->headers())->assertOk();

        $def = $res->json('data.definition');
        $this->assertSame(['device_name', 'model_no', 'status'], array_column($def['outputs'], 'key'), '出参 = 表单字段，不增不减、顺序照旧');
        $this->assertSame('text', $def['outputs'][1]['type'], '类型以字段为准');
        $this->assertSame('铭牌上的产品名称', $def['outputs'][0]['description'], '对上的字段沿用模型写的说明');
        $this->assertSame(['在用', '停用', '报废'], $def['outputs'][2]['enum']);
        $this->assertTrue($def['outputs'][2]['judgement']);
        $this->assertSame('photo', $def['inputs'][0]['key'], 'input_kind=image 兜底补图片入参');
        $this->assertSame('images', $def['inputs'][0]['type']);
        $this->assertSame('fld_3', $res->json('data.form_fields.2.target_field_id'), '原样回传给前端做绑定');
        $this->assertStringContainsString('从表单反推', $this->deepseek->calls[0]['messages'][1]['content']);
        $this->assertStringContainsString('status：设备状态（单选），选项：在用 / 停用 / 报废', $this->deepseek->calls[0]['messages'][1]['content']);

        // 存成工具并标来源；列表 meta 按来源给采纳率
        $tool = $this->postJson('/api/v1/ai/tools', ['name' => '设备台账识别', 'definition' => $def, 'source' => 'form'], $this->headers())
            ->assertCreated()->assertJsonPath('data.source', 'form');
        $this->assertSame([], $tool->json('definition_errors'));
        $stats = $this->getJson('/api/v1/ai/tools?include_drafts=1', $this->headers())->assertOk()->json('meta.source_stats');
        $this->assertSame(1, $stats['form']['tools']);
        $this->assertNull($stats['form']['accept_rate']);
    }

    public function test_personal_data_flag_round_trips_through_definition_and_presentation(): void
    {
        $id = $this->postJson('/api/v1/ai/tools', ['name' => '证书', 'template_key' => 'cert_recognize', 'publish' => true], $this->headers())->assertCreated()->json('data.id');
        $this->getJson("/api/v1/ai/tools/{$id}", $this->headers())->assertOk()
            ->assertJsonPath('data.personal_data', true)->assertJsonPath('data.definition.personal_data', true);
        $this->getJson('/api/v1/ai/tools/templates', $this->headers())->assertOk();
    }

    public function test_extract_json_tolerates_raw_newlines_inside_strings(): void
    {
        $raw = "```json\n{\"outputs\": {\"level\": \"重大隐患\", \"measure\": \"1. 清理纸箱；\n2. 电缆穿管；\t3. 更换灭火器\"}}\n```";
        $parsed = \App\Tools\Runtime\OutputNormalizer::extractJson($raw);
        $this->assertIsArray($parsed);
        $this->assertSame("1. 清理纸箱；\n2. 电缆穿管；\t3. 更换灭火器", $parsed['outputs']['measure']);
        $this->assertNull(\App\Tools\Runtime\OutputNormalizer::extractJson('不是 JSON'));
    }

    public function test_extract_json_closes_missing_brace_and_hoists_misnested_meta(): void
    {
        // 5174 实测 deepseek 返回：outputs 没闭合就接着写 confidence / evidence / notes（少一个「}」）
        $raw = '{"outputs":{"level":"重大隐患","measure":"1. 清理货架\n2. 修灯","confidence":{"level":0.9,"measure":0.85},"evidence":{"level":"应急出口被堵死"},"notes":"按保守原则处理"}';
        $parsed = \App\Tools\Runtime\OutputNormalizer::extractJson($raw);
        $this->assertIsArray($parsed);
        $this->assertSame(['level' => '重大隐患', 'measure' => "1. 清理货架\n2. 修灯"], $parsed['outputs']);
        $this->assertSame(0.9, $parsed['confidence']['level']);
        $this->assertSame('应急出口被堵死', $parsed['evidence']['level']);
        $this->assertSame('按保守原则处理', $parsed['notes']);
    }
}

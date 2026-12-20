<?php

namespace Tests\Feature;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiTool;
use App\Models\AiToolRun;
use App\Models\AiUsageLedger;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use App\Tools\Runtime\OutputNormalizer;
use App\Tools\Runtime\OutputSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * AI 小工具：定义校验 → 模板建工具 → 发布 → 运行（文本 / 图片 / OCR）→ 收口 → 运行记录与反馈 → 栏目权限。
 */
class ToolsRunTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    /** @var array{can_create: bool, can_mutate: bool, is_super_admin: bool} */
    private array $access = ['can_create' => true, 'can_mutate' => true, 'is_super_admin' => false];

    private const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
        config([
            'atomic.company_url' => 'http://company.stub',
            'tools.vision_model' => 'glm-4.6v',
            'tools.image.allow_hosts' => ['img.stub'],
            'tools.ocr.secret_id' => 'id',
            'tools.ocr.secret_key' => 'key',
            'tools.ocr.points' => 0.5,
        ]);

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, '/publish/effective-access')) {
                return Http::response(['data' => $this->access + ['data_scope' => 'manage_own', 'can_read' => true]], 200);
            }
            if (str_contains($url, 'img.stub')) {
                return Http::response(base64_decode(self::PNG_1PX), 200, ['Content-Type' => 'image/png']);
            }
            if (str_contains($url, 'ocr.tencentcloudapi.com')) {
                return Http::response(['Response' => [
                    'Name' => '天津某某科技有限公司', 'RegNum' => '91120116MA06ABCDEF', 'Person' => '张三',
                    'Address' => '天津市滨海新区', 'Business' => '技术开发', 'SetDate' => '2019年03月05日', 'Capital' => '500万', 'Type' => '有限责任公司',
                ]], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    private function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    // ---------- 定义校验 ----------

    public function test_definition_validation_reports_all_errors_at_once(): void
    {
        try {
            ToolDefinition::fromArray([
                'inputs' => [['key' => 'Bad Key', 'label' => '', 'type' => 'text']],
                'outputs' => [['key' => 'img', 'label' => '图', 'type' => 'image'], ['key' => 'lvl', 'label' => '等级', 'type' => 'enum', 'enum' => []]],
                'logic' => ['mode' => 'prompt', 'template' => '看 {{nothing}}'],
            ]);
            $this->fail('应抛 ToolDefinitionException');
        } catch (ToolDefinitionException $e) {
            $joined = implode("\n", $e->errors);
            $this->assertStringContainsString('参数标识「Bad Key」', $joined);
            $this->assertStringContainsString('缺少名称', $joined);
            $this->assertStringContainsString('不能是「图片」类型', $joined);
            $this->assertStringContainsString('至少要有一个选项', $joined);
            $this->assertStringContainsString('不存在的入参 {{nothing}}', $joined);
        }
    }

    public function test_ocr_definition_requires_image_input_and_known_outputs(): void
    {
        try {
            ToolDefinition::fromArray([
                'inputs' => [['key' => 'txt', 'label' => '文字', 'type' => 'text']],
                'outputs' => [['key' => 'foo', 'label' => 'Foo', 'type' => 'text']],
                'logic' => ['mode' => 'ocr', 'ocr_template' => 'biz_license'],
            ]);
            $this->fail();
        } catch (ToolDefinitionException $e) {
            $joined = implode("\n", $e->errors);
            $this->assertStringContainsString('需要一个图片类入参', $joined);
            $this->assertStringContainsString('没有「foo」这个输出项', $joined);
        }
    }

    public function test_builtin_templates_are_all_valid(): void
    {
        $res = $this->getJson('/api/v1/ai/tools/templates', $this->headers())->assertOk();
        $keys = array_column($res->json('data'), 'key');
        foreach (['nameplate_extract', 'cert_recognize', 'hazard_photo', 'rectify_measures', 'biz_license', 'image_extract', 'text_extract', 'classify', 'write_copy', 'table_photo', 'fill_check'] as $k) {
            $this->assertContains($k, $keys, "模板 {$k} 没加载（定义校验失败会被跳过）");
        }
        $this->assertNotContains('id_card', $keys);
        $this->assertTrue($res->json('meta.ocr_available'));
    }

    // ---------- 建 / 发布 / 运行 ----------

    private function createFromTemplate(string $key, bool $publish = true): int
    {
        $res = $this->postJson('/api/v1/ai/tools', ['name' => '测试·'.$key, 'template_key' => $key, 'publish' => $publish], $this->headers())
            ->assertCreated();
        $this->assertSame([], $res->json('definition_errors'));

        return (int) $res->json('data.id');
    }

    public function test_create_publish_and_run_text_tool_with_normalization(): void
    {
        // 这条测收口，不测修正轮（枚举外值会触发回灌，见 test_repair_round_*）
        config(['tools.max_repair_rounds' => 0]);
        $id = $this->postJson('/api/v1/ai/tools', [
            'name' => '事故快报提取',
            'definition' => [
                'inputs' => [['key' => 'content', 'label' => '原文', 'type' => 'long_text', 'required' => true]],
                'outputs' => [
                    ['key' => 'happened_at', 'label' => '发生日期', 'type' => 'date'],
                    ['key' => 'injured', 'label' => '受伤人数', 'type' => 'number'],
                    ['key' => 'level', 'label' => '等级', 'type' => 'enum', 'enum' => ['一般', '较大', '重大']],
                    ['key' => 'tags', 'label' => '标签', 'type' => 'multi_enum', 'enum' => ['高处坠落', '机械伤害', '触电']],
                    ['key' => 'place', 'label' => '地点', 'type' => 'text'],
                    ['key' => 'rows', 'label' => '伤员', 'type' => 'table', 'item' => [
                        ['key' => 'name', 'label' => '姓名', 'type' => 'text'], ['key' => 'age', 'label' => '年龄', 'type' => 'number'],
                    ]],
                ],
                'logic' => ['mode' => 'prompt', 'model_tier' => 'fast', 'template' => "从下文提取：\n{{content}}"],
            ],
        ], $this->headers())->assertCreated()->json('data.id');

        // 没发布不能运行
        $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['content' => 'x']], $this->headers())
            ->assertStatus(409)->assertJsonPath('code', 'TOOL_NOT_AVAILABLE');

        $this->postJson("/api/v1/ai/tools/{$id}/publish", ['note' => 'v1'], $this->headers())
            ->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.version', 1);

        $this->deepseek->pushJson([
            'outputs' => [
                'happened_at' => '2026年3月5日', 'injured' => '2 人', 'level' => '较大事故', 'tags' => ['高处坠落', '不存在的'],
                'place' => ['三车间', '东侧'], 'rows' => [['name' => '李四', 'age' => '35岁'], ['name' => null, 'age' => null]],
            ],
            'confidence' => ['happened_at' => 0.9, 'injured' => 0.7],
            'notes' => '',
        ]);

        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", [
            'inputs' => ['content' => '3月5日三车间东侧发生高处坠落，2人受伤……'],
            'context' => ['system_key' => 'safety', 'column_key' => 'accident', 'column_name' => '事故快报'],
        ], $this->headers())->assertOk();

        $out = $res->json('data.outputs');
        $this->assertSame('2026-03-05', $out['happened_at']);
        $this->assertEquals(2, $out['injured']);
        $this->assertSame('较大', $out['level']);
        $this->assertSame(['高处坠落'], $out['tags']);
        $this->assertSame('三车间、东侧', $out['place']);
        $this->assertCount(1, $out['rows']);
        $this->assertEquals(35, $out['rows'][0]['age']);
        $this->assertStringContainsString('不存在的', implode(' ', $res->json('data.warnings')));
        $this->assertSame(0.9, $res->json('data.confidence.happened_at'));
        $this->assertStringContainsString('已按规则收口', implode(' ', $res->json('data.warnings')));

        // 提示词里带了模板替换与栏目上下文
        $sent = $this->deepseek->calls[0]['messages'];
        $this->assertStringContainsString('三车间东侧', $sent[1]['content']);
        $this->assertStringContainsString('栏目：事故快报', $sent[1]['content']);
        $this->assertStringContainsString('"level": "一般" | "较大" | "重大" | null', $sent[0]['content']);
        $this->assertSame('deepseek-chat', $this->deepseek->calls[0]['options']['model']);
        $this->assertSame('deepseek-chat', $res->json('data.model'));

        $run = AiToolRun::query()->first();
        $this->assertSame(AiToolRun::STATUS_SUCCEEDED, $run->status);
        $this->assertSame('run', $run->kind);
        $this->assertSame('accident', $run->context['column_key']);
        $this->assertStringContainsString('content=', $run->inputs_digest);

        // 反馈：采用并改了 2 个字段
        $this->postJson("/api/v1/ai/tools/runs/{$run->id}/feedback", ['accepted' => true, 'edited_keys' => ['place', 'level']], $this->headers())
            ->assertOk()->assertJsonPath('data.accepted', true);
        $this->getJson("/api/v1/ai/tools/{$id}/runs", $this->headers())->assertOk()
            ->assertJsonPath('meta.stats.runs', 1)->assertJsonPath('meta.stats.accept_rate', 100);
    }

    public function test_repair_round_when_model_returns_out_of_enum_value(): void
    {
        config(['tools.max_repair_rounds' => 1]);
        $id = $this->createFromTemplate('text_extract');

        $this->deepseek->pushRaw('不是 JSON');
        $this->deepseek->pushJson(['outputs' => ['kind' => '设备'], 'confidence' => ['kind' => 0.8]]);

        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", [
            'inputs' => ['content' => '空压机皮带断裂'],
            'dynamic_outputs' => [['key' => 'kind', 'label' => '类型', 'type' => 'enum', 'enum' => ['设备', '人员', '环境']]],
        ], $this->headers())->assertOk();

        $this->assertSame('设备', $res->json('data.outputs.kind'));
        $this->assertSame(1, $res->json('data.repair_rounds'));
        $this->assertStringContainsString('不是合法 JSON', (string) $this->deepseek->lastRepairInstruction());
    }

    public function test_dynamic_outputs_tool_requires_targets(): void
    {
        $id = $this->createFromTemplate('image_extract');
        $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['photo' => ['http://img.stub/a.png']]], $this->headers())
            ->assertStatus(400)->assertJsonPath('code', 'TOOL_BAD_INPUT');
    }

    public function test_image_tool_sends_multimodal_content_to_vision_model(): void
    {
        $id = $this->createFromTemplate('nameplate_extract');
        $this->deepseek->pushRaw("```json\n".json_encode(['outputs' => [
            'device_name' => '螺杆式空气压缩机', 'model' => 'LG-7.5/8', 'manufacturer' => null, 'serial_no' => 'SN0012',
            'made_date' => '2021-06', 'rated_params' => "功率 7.5kW\n压力 0.8MPa", 'device_type' => '通用机械',
        ], 'confidence' => ['device_name' => 0.95]], JSON_UNESCAPED_UNICODE)."\n```");

        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", [
            'inputs' => ['photo' => [['url' => 'http://img.stub/plate.png', 'name' => 'plate.png']], 'hint' => '空压机'],
        ], $this->headers())->assertOk();

        $this->assertSame('螺杆式空气压缩机', $res->json('data.outputs.device_name'));
        $this->assertSame('2021-06-01', $res->json('data.outputs.made_date'));
        $this->assertNull($res->json('data.outputs.manufacturer'));
        $this->assertSame('glm-4.6v', $res->json('data.model'));

        $call = $this->deepseek->calls[0];
        $this->assertSame('glm-4.6v', $call['options']['model']);
        $this->assertArrayNotHasKey('json', $call['options']);
        $content = $call['messages'][1]['content'];
        $this->assertIsArray($content);
        $types = array_column($content, 'type');
        $this->assertContains('image_url', $types);
        $this->assertStringStartsWith('data:image/png;base64,', $content[array_search('image_url', $types, true)]['image_url']['url']);
    }

    public function test_image_tool_fails_when_vision_model_missing(): void
    {
        config(['tools.vision_model' => '']);
        $id = $this->createFromTemplate('nameplate_extract');
        $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['photo' => ['http://img.stub/a.png']]], $this->headers())
            ->assertStatus(503)->assertJsonPath('code', 'TOOL_UPSTREAM');
        $this->assertSame(AiToolRun::STATUS_FAILED, AiToolRun::query()->first()->status);
        $this->assertSame(0, $this->deepseek->remaining());
    }

    public function test_vision_provider_reuses_main_client_unless_separately_configured(): void
    {
        // 与主供应商相同 → 复用主客户端（测试里就是 Fake）
        config(['tools.vision' => ['provider' => 'deepseek', 'main_provider' => 'deepseek', 'api_key' => 'k', 'base_url' => 'https://api.deepseek.com', 'api_prefix' => 'v1', 'label' => 'DeepSeek']]);
        $vp = new \App\Tools\Runtime\VisionProvider($this->app);
        $this->assertSame($this->deepseek, $vp->client());

        // 主供应商 DeepSeek、看图借智谱 → 单独的客户端，provider 为 zhipu
        config(['tools.vision' => ['provider' => 'zhipu', 'main_provider' => 'deepseek', 'api_key' => 'zk', 'base_url' => 'https://open.bigmodel.cn/api/paas/v4', 'api_prefix' => '', 'label' => '智谱']]);
        $vp2 = new \App\Tools\Runtime\VisionProvider($this->app);
        $client = $vp2->client();
        $this->assertNotSame($this->deepseek, $client);
        $this->assertSame('zhipu', $client->provider());
        $this->assertSame('glm-4.6v', $client->defaultModel());
        $this->assertTrue($client->isConfigured());

        // 借智谱但没给 key → 退回主客户端（跑起来会由主供应商报错，而不是静默）
        config(['tools.vision' => ['provider' => 'zhipu', 'main_provider' => 'deepseek', 'api_key' => '', 'base_url' => '', 'api_prefix' => '', 'label' => '智谱']]);
        $this->assertSame($this->deepseek, (new \App\Tools\Runtime\VisionProvider($this->app))->client());
    }

    public function test_private_host_image_is_rejected(): void
    {
        $id = $this->createFromTemplate('nameplate_extract');
        $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['photo' => ['http://127.0.0.1/secret.png']]], $this->headers())
            ->assertStatus(403)->assertJsonPath('code', 'TOOL_FORBIDDEN');
    }

    public function test_ocr_tool_maps_fields_and_charges_fixed_points(): void
    {
        $id = $this->createFromTemplate('biz_license');

        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", [
            'inputs' => ['photo' => 'data:image/png;base64,'.self::PNG_1PX],
        ], $this->headers())->assertOk();

        $this->assertSame('天津某某科技有限公司', $res->json('data.outputs.company_name'));
        $this->assertSame('91120116MA06ABCDEF', $res->json('data.outputs.credit_code'));
        $this->assertSame('2019-03-05', $res->json('data.outputs.register_date'));
        $this->assertSame(0.5, $res->json('data.points'));
        $this->assertSame('tencent-ocr:biz_license', $res->json('data.model'));

        $ledger = AiUsageLedger::query()->first();
        $this->assertSame('tool', $ledger->scene);
        $this->assertSame('tool_run', $ledger->ref_type);
        $this->assertSame(0.5, (float) $ledger->points);
        $this->assertSame(0, $this->deepseek->remaining());
        $this->assertCount(0, $this->deepseek->calls);
    }

    public function test_missing_required_input_is_400_and_not_charged(): void
    {
        $id = $this->createFromTemplate('text_extract');
        $this->postJson("/api/v1/ai/tools/{$id}/run", [
            'inputs' => ['content' => '  '],
            'dynamic_outputs' => [['key' => 'a', 'label' => 'A', 'type' => 'text']],
        ], $this->headers())->assertStatus(400)->assertJsonPath('code', 'TOOL_BAD_INPUT');
        $this->assertSame(0, AiUsageLedger::query()->count());
        // 入参校验在建运行记录之前，不留失败记录、不计点
        $this->assertSame(0, AiToolRun::query()->count());
    }

    public function test_run_denied_when_member_cannot_write_column(): void
    {
        $this->access = ['can_create' => false, 'can_mutate' => false, 'is_super_admin' => false];
        $id = $this->createFromTemplate('text_extract');
        $this->postJson("/api/v1/ai/tools/{$id}/run", [
            'inputs' => ['content' => 'x'],
            'dynamic_outputs' => [['key' => 'a', 'label' => 'A', 'type' => 'text']],
            'context' => ['system_key' => 'safety', 'column_key' => 'accident'],
        ], $this->headers())->assertStatus(403)->assertJsonPath('code', 'TOOL_FORBIDDEN');
        $this->assertSame(0, AiToolRun::query()->count());
    }

    public function test_version_pinning_and_restore(): void
    {
        $id = $this->createFromTemplate('text_extract');
        // 改草稿并再发一版：入参多一个
        $tool = AiTool::query()->findOrFail($id);
        $draft = $tool->draft;
        $draft['inputs'][] = ['key' => 'extra', 'label' => '补充', 'type' => 'text'];
        $this->putJson("/api/v1/ai/tools/{$id}", ['definition' => $draft], $this->headers())->assertOk()->assertJsonPath('data.draft_dirty', true);
        // 发布后草稿与已发布一致；键序打乱（MySQL JSON 列会重排）也不算脏
        $this->postJson("/api/v1/ai/tools/{$id}/publish", [], $this->headers())->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.draft_dirty', false);
        $shuffled = json_decode(json_encode(array_reverse(AiTool::query()->findOrFail($id)->draft, true)), true);
        $shuffled['inputs'] = array_map(static fn (array $p): array => array_reverse($p, true), $shuffled['inputs']);
        $this->putJson("/api/v1/ai/tools/{$id}", ['definition' => $shuffled], $this->headers())->assertOk()->assertJsonPath('data.draft_dirty', false);

        $resolved = $this->postJson('/api/v1/ai/tools/resolve', ['refs' => [['tool_id' => $id, 'version' => 1], ['tool_id' => 999]]], $this->headers())->assertOk()->json('data');
        $this->assertTrue($resolved[0]['available']);
        $this->assertSame(1, $resolved[0]['version']);
        $this->assertSame(2, $resolved[0]['current_version']);
        $this->assertCount(1, $resolved[0]['definition']['inputs']);
        $this->assertFalse($resolved[1]['available']);
        $this->assertSame('not_found', $resolved[1]['reason']);

        $this->postJson("/api/v1/ai/tools/{$id}/versions/1/restore", [], $this->headers())->assertOk();
        $this->assertCount(1, AiTool::query()->findOrFail($id)->draft['inputs']);

        // 停用后使用面拿不到
        $this->postJson("/api/v1/ai/tools/{$id}/status", ['status' => 'disabled'], $this->headers())->assertOk();
        $this->assertSame('disabled', $this->postJson('/api/v1/ai/tools/resolve', ['refs' => [['tool_id' => $id]]], $this->headers())->json('data.0.reason'));
        $this->getJson('/api/v1/ai/tools', $this->headers())->assertOk()->assertJsonCount(0, 'data');
        // 搭建面的列表带草稿、是否有未发布的修改、正式运行次数；完整统计只在详情里
        $this->getJson('/api/v1/ai/tools?include_drafts=1', $this->headers())->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonCount(1, 'data.0.draft.inputs')
            ->assertJsonPath('data.0.draft_dirty', true)
            ->assertJsonPath('data.0.run_count', 0)
            ->assertJsonMissingPath('data.0.stats');
    }

    public function test_list_for_users_has_no_draft(): void
    {
        $id = $this->createFromTemplate('text_extract');
        // 使用面（不带 include_drafts）只给已发布的定义，不带草稿和运行次数
        $this->getJson('/api/v1/ai/tools', $this->headers())->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonMissingPath('data.0.draft')
            ->assertJsonMissingPath('data.0.run_count');
        // 没发布过的草稿：搭建面列表能拿到草稿里的输入 / 输出
        $draftId = $this->postJson('/api/v1/ai/tools', ['name' => '只存草稿', 'template_key' => 'text_extract', 'publish' => false], $this->headers())->assertCreated()->json('data.id');
        $rows = collect($this->getJson('/api/v1/ai/tools?include_drafts=1', $this->headers())->assertOk()->json('data'))->keyBy('id');
        $this->assertNull($rows[$draftId]['definition']);
        $this->assertNotEmpty($rows[$draftId]['draft']['inputs']);
        $this->assertFalse($rows[$draftId]['draft_dirty']);
    }

    public function test_estimate_does_not_call_model(): void
    {
        $id = $this->createFromTemplate('nameplate_extract');
        $res = $this->postJson("/api/v1/ai/tools/{$id}/estimate", ['inputs' => ['photo' => ['http://img.stub/a.png', 'http://img.stub/b.png']]], $this->headers())->assertOk();
        $this->assertGreaterThan(0, $res->json('data.points'));
        $this->assertSame('vision', $res->json('data.tier'));
        $this->assertCount(0, $this->deepseek->calls);
        Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), 'img.stub'));
    }

    // ---------- 收口器单测 ----------

    public function test_normalizer_edge_cases(): void
    {
        $n = new OutputNormalizer(new OutputSchema);
        $w = [];
        $spec = fn (string $type, array $extra = []) => \App\Tools\Definition\ParamSpec::fromArray(['key' => 'k', 'label' => 'K', 'type' => $type] + $extra, 't', $w, true);

        $this->assertSame(12500.0, $n->one($spec('number'), '1.25万元', $w));
        $this->assertSame(1234.5, $n->one($spec('number'), '1,234.5 kg', $w));
        $this->assertNull($n->one($spec('number'), '未知', $w));
        $this->assertSame('2024-12-01', $n->one($spec('date'), '2024.12.01', $w));
        $this->assertSame('2024-12-01', $n->one($spec('date'), '20241201', $w));
        $this->assertNull($n->one($spec('date'), '长期', $w));
        $this->assertSame('2024-12-01 08:30:00', $n->one($spec('datetime'), '2024/12/1 8:30', $w));
        $this->assertTrue($n->one($spec('boolean'), '合格', $w));
        $this->assertFalse($n->one($spec('boolean'), '否', $w));
        $this->assertSame('较大', $n->one($spec('enum', ['enum' => ['一般', '较大', '重大']]), '较大风险', $w));
        $this->assertNull($n->one($spec('enum', ['enum' => ['一般', '较大', '重大']]), '特别严重', $w));
        $this->assertSame(['高处坠落'], $n->one($spec('multi_enum', ['enum' => ['高处坠落', '触电']]), '高处坠落、火灾', $w));
        $this->assertNotEmpty($w);
    }
}

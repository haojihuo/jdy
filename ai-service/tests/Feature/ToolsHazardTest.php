<?php

namespace Tests\Feature;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiCompanyConsent;
use App\Models\AiToolRun;
use App\Models\AiUsageLedger;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 隐患识别处理方式（logic.mode = hazard）：定义只能用固定的入参出参 → 模板随配置开放 → 走队列运行 →
 * 请求里带什么 → 回答怎么整理成出参 → 记点 → 对方报错时怎么说 → 外部 AI 授权。
 */
class ToolsHazardTest extends TestCase
{
    use RefreshDatabase;

    private const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private const KEY = 'rk_test_key_for_unit_tests';

    /** @var list<array{status: int, body: array<string, mixed>}> 隐患识别服务依次回什么 */
    private array $answers = [];

    /** @var list<ClientRequest> 发给隐患识别服务的请求 */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(DeepSeekClient::class, new FakeDeepSeekClient);
        config([
            'atomic.company_url' => 'http://company.stub',
            'tools.image.allow_hosts' => ['img.stub'],
            'tools.hazard.base_url' => 'http://hazard.stub:5174',
            'tools.hazard.key' => self::KEY,
            'tools.hazard.points' => 5,
            'tools.hazard.busy_retries' => 2,
            'tools.hazard.busy_wait' => 1,
        ]);

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, '/publish/effective-access')) {
                return Http::response(['data' => ['can_create' => true, 'can_mutate' => true, 'is_super_admin' => false, 'data_scope' => 'manage_own', 'can_read' => true]], 200);
            }
            if (str_contains($url, 'img.stub')) {
                return Http::response(base64_decode(self::PNG_1PX), 200, ['Content-Type' => 'image/png']);
            }
            if (str_contains($url, 'hazard.stub')) {
                $this->asked[] = $request;
                $next = array_shift($this->answers) ?? ['status' => 500, 'body' => ['error' => '测试没有安排这次回答']];

                return Http::response($next['body'], $next['status']);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    private function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    private function createTool(): int
    {
        $res = $this->postJson('/api/v1/ai/tools', ['name' => '隐患识别', 'template_key' => 'hazard_recognize', 'publish' => true], $this->headers())
            ->assertCreated();
        $this->assertSame([], $res->json('definition_errors'));

        return (int) $res->json('data.id');
    }

    /** 接口文档里那样的一份回答：两条隐患，一条依据充分，一条依据待核实 */
    private function answer(): array
    {
        return ['status' => 200, 'body' => [
            'markdown' => "# 隐患识别报告\n共 2 条",
            'result' => [
                'industry' => '机械制造', 'region' => '天津市', 'images' => 1,
                'analysis' => '气瓶暂存点，氧气瓶和乙炔瓶混放。',
                'hazards' => [
                    [
                        'id' => 'h1', 'description' => '气瓶没有防倾倒措施。', 'scene' => ['仓库'], 'domain' => ['特种设备安全', '压力容器'],
                        'category' => '物的因素', 'risk_level' => '一般事故隐患', 'basis_status' => 'sufficient', 'basis_status_text' => '依据充分',
                        'legal_basis' => [
                            ['cite' => '《中华人民共和国安全生产法》第四十一条', 'kind' => 'law', 'state' => '有效', 'nature' => '', 'verdict' => '适用', 'text' => '第四十一条全文', 'quote' => '及时发现并消除事故隐患', 'withheld' => false],
                        ],
                        'standard_basis' => [
                            ['cite' => '《焊接与切割安全》GB 9448-2025 第 11.5.5 条', 'kind' => 'standard', 'state' => '现行', 'nature' => '强制性', 'verdict' => '适用', 'text' => '全文', 'quote' => '气瓶在使用时应稳固竖立', 'withheld' => false],
                            ['cite' => '《气瓶搬运、装卸、储存和使用安全规定》GB/T 34525-2017 第 8.2.4 条', 'kind' => 'standard', 'state' => '现行', 'nature' => '推荐性', 'verdict' => '适用', 'text' => null, 'quote' => null, 'withheld' => true],
                        ],
                        'unsure' => [], 'rectification' => '用链条或支架固定。', 'notes' => [],
                    ],
                    [
                        'id' => 'h2', 'description' => '氧气瓶和乙炔瓶混放。', 'scene' => ['仓库'], 'domain' => ['危险化学品储存'],
                        'category' => '物的因素', 'risk_level' => '疑似重大事故隐患', 'basis_status' => 'partial', 'basis_status_text' => '依据待核实',
                        'legal_basis' => [],
                        'standard_basis' => [
                            ['cite' => '《危险化学品企业特殊作业安全规范》GB 30871-2022 第 5.2.13 条', 'kind' => 'standard', 'state' => '已废止', 'nature' => '强制性', 'verdict' => '参照', 'text' => '氧气瓶与乙炔瓶的间距不应小于5m', 'quote' => '', 'withheld' => false],
                        ],
                        'unsure' => [['cite' => '《某地方标准》第 3 条']], 'rectification' => '分库存放。', 'notes' => [],
                    ],
                ],
                'summary' => ['total' => 2, 'sufficient' => 1, 'partial' => 1, 'insufficient' => 0, 'risk_stats' => [['name' => '一般事故隐患', 'count' => 1], ['name' => '疑似重大事故隐患', 'count' => 1]]],
                'overall_analysis' => '整体分析', 'overall_rectification' => '固定气瓶，分库存放。', 'took_ms' => 28000,
            ],
        ]];
    }

    // ---------- 定义 ----------

    public function test_definition_only_accepts_the_fixed_inputs_and_outputs(): void
    {
        try {
            ToolDefinition::fromArray([
                'inputs' => [['key' => 'note', 'label' => '备注', 'type' => 'text'], ['key' => 'industry', 'label' => '行业', 'type' => 'number']],
                'outputs' => [
                    ['key' => 'level', 'label' => '等级', 'type' => 'text'],
                    ['key' => 'summary', 'label' => '小结', 'type' => 'number'],
                    ['key' => 'hazards', 'label' => '隐患明细', 'type' => 'table', 'item' => [['key' => 'photo', 'label' => '照片', 'type' => 'text'], ['key' => 'category', 'label' => '类别', 'type' => 'number']]],
                ],
                'logic' => ['mode' => 'hazard'],
                'dynamic_outputs' => true,
            ]);
            $this->fail('应抛 ToolDefinitionException');
        } catch (ToolDefinitionException $e) {
            $joined = implode("\n", $e->errors);
            $this->assertStringContainsString('不能设为动态出参', $joined);
            $this->assertStringContainsString('没有「note」这个输入项', $joined);
            $this->assertStringContainsString('输入项「行业」类型只能是', $joined);
            $this->assertStringContainsString('至少要有「现场照片」或「现场说明」', $joined);
            $this->assertStringContainsString('没有「level」这个输出项', $joined);
            $this->assertStringContainsString('输出项「识别小结」类型只能是「短文本」', $joined);
            $this->assertStringContainsString('隐患明细里没有「photo」这一列', $joined);
            $this->assertStringContainsString('「隐患类别」一列类型只能是「短文本」', $joined);
        }

        // 改名称、只留一部分是可以的；存下来的处理方式里不带提示词这些
        $def = ToolDefinition::fromArray([
            'inputs' => [['key' => 'photos', 'label' => '照片', 'type' => 'image']],
            'outputs' => [['key' => 'hazards', 'label' => '问题清单', 'type' => 'table', 'item' => [['key' => 'description', 'label' => '问题', 'type' => 'long_text']]]],
            'logic' => ['mode' => 'hazard', 'system' => '不该留下', 'template' => '也不该留下'],
        ]);
        $this->assertSame(['mode' => 'hazard'], $def->toArray()['logic']);
    }

    public function test_template_is_offered_only_when_the_service_is_configured(): void
    {
        $res = $this->getJson('/api/v1/ai/tools/templates', $this->headers())->assertOk();
        $this->assertContains('hazard_recognize', array_column($res->json('data'), 'key'));
        $this->assertTrue($res->json('meta.hazard_available'));
        // 地址和密钥不回给前端
        $this->assertStringNotContainsString(self::KEY, $res->getContent());
        $this->assertStringNotContainsString('hazard.stub', $res->getContent());

        config(['tools.hazard.key' => '']);
        $res = $this->getJson('/api/v1/ai/tools/templates', $this->headers())->assertOk();
        $this->assertNotContains('hazard_recognize', array_column($res->json('data'), 'key'));
        $this->assertFalse($res->json('meta.hazard_available'));
        $this->postJson('/api/v1/ai/tools', ['name' => '隐患识别', 'template_key' => 'hazard_recognize'], $this->headers())
            ->assertStatus(422)->assertJsonPath('code', 'TOOL_HAZARD_UNAVAILABLE');
    }

    // ---------- 运行 ----------

    public function test_run_is_queued_and_maps_the_answer_into_outputs(): void
    {
        $id = $this->createTool();
        $this->answers[] = $this->answer();

        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", [
            'inputs' => [
                'photos' => [['url' => 'http://img.stub/a.png', 'name' => 'a.png']],
                'description' => '气瓶暂存点',
                'industry' => '机械制造',
                'region' => '天津市',
            ],
        ], $this->headers())->assertStatus(202);
        $this->assertTrue($res->json('data.async'));
        // 隐患明细是判断类：结果必须过对照卡
        $this->assertTrue($res->json('data.must_confirm'));
        $runId = (int) $res->json('data.run_id');

        // 请求：密钥在请求头，图片是 data URL，四项内容都带上，不要流式
        $this->assertCount(1, $this->asked);
        $req = $this->asked[0];
        $this->assertSame('http://hazard.stub:5174/v1/hazard/ask', $req->url());
        $this->assertSame('Bearer '.self::KEY, $req->header('Authorization')[0]);
        $body = $req->data();
        $this->assertSame('机械制造', $body['industry']);
        $this->assertSame('天津市', $body['region']);
        $this->assertSame('气瓶暂存点', $body['description']);
        $this->assertFalse($body['stream']);
        $this->assertSame(['data:image/png;base64,'.self::PNG_1PX], $body['images']);

        // 测试里队列是同步的，这时已经跑完
        $run = $this->getJson("/api/v1/ai/tools/runs/{$runId}", $this->headers())->assertOk();
        $this->assertSame('succeeded', $run->json('data.status'));
        $this->assertSame('hazard', $run->json('data.mode'));
        $out = $run->json('data.result.outputs');
        $this->assertCount(2, $out['hazards']);
        $this->assertEquals(2, $out['hazard_count']);
        $this->assertSame('共识别出 2 条隐患：一般事故隐患 1 条，疑似重大事故隐患 1 条；依据充分 1 条，依据待核实 1 条', $out['summary']);
        $this->assertSame('气瓶暂存点，氧气瓶和乙炔瓶混放。', $out['analysis']);
        $this->assertSame('固定气瓶，分库存放。', $out['overall_rectification']);
        $this->assertStringContainsString('隐患识别报告', $out['report']);

        $first = $out['hazards'][0];
        $this->assertSame('气瓶没有防倾倒措施。', $first['description']);
        $this->assertSame('物的因素', $first['category']);
        $this->assertSame('一般事故隐患', $first['risk_level']);
        $this->assertSame('依据充分', $first['basis_status']);
        $this->assertSame('仓库', $first['scene']);
        $this->assertSame('特种设备安全、压力容器', $first['domain']);
        $this->assertSame('AI 识别', $first['source']);
        $this->assertSame('用链条或支架固定。', $first['rectification']);
        // 依据：法律带摘录；强制性标准带摘录；推荐性标准没有原文，只写条号并注明
        $this->assertSame(implode("\n", [
            '1. 《中华人民共和国安全生产法》第四十一条：及时发现并消除事故隐患',
            '2. 《焊接与切割安全》GB 9448-2025 第 11.5.5 条（强制性）：气瓶在使用时应稳固竖立',
            '3. 《气瓶搬运、装卸、储存和使用安全规定》GB/T 34525-2017 第 8.2.4 条（推荐性，原文未提供）',
        ]), $first['legal_basis']);
        // 第二条：参照、已废止要写出来；没有摘录时用条文；拿不准的单列
        $this->assertSame(implode("\n", [
            '1. 《危险化学品企业特殊作业安全规范》GB 30871-2022 第 5.2.13 条（强制性，参照，已废止）：氧气瓶与乙炔瓶的间距不应小于5m',
            '待核实：《某地方标准》第 3 条',
        ]), $out['hazards'][1]['legal_basis']);

        $this->assertTrue($run->json('data.result.must_confirm'));
        $this->assertTrue($run->json('data.result.judgement.hazards'));
        $this->assertStringContainsString('第 2 条隐患的依据不充分', implode('；', $run->json('data.result.warnings')));
        $this->assertEquals(5, $run->json('data.result.points'));

        // 记账：一行，5 点，挂在这次运行上
        $ledger = AiUsageLedger::query()->get();
        $this->assertCount(1, $ledger);
        $this->assertSame('hazard-api', $ledger[0]->model);
        $this->assertEquals(5, (float) $ledger[0]->points);
        $this->assertSame($runId, (int) $ledger[0]->ref_id);

        // 运行记录里不留密钥
        $this->assertStringNotContainsString(self::KEY, (string) json_encode(AiToolRun::query()->find($runId)->toArray()));
    }

    public function test_description_alone_is_enough_and_nothing_at_all_is_rejected(): void
    {
        $id = $this->createTool();
        $this->answers[] = ['status' => 200, 'body' => ['markdown' => '', 'result' => ['hazards' => [], 'summary' => ['total' => 0]]]];

        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['description' => '配电箱门没关']], $this->headers())->assertStatus(202);
        $this->assertArrayNotHasKey('images', $this->asked[0]->data());
        $run = $this->getJson('/api/v1/ai/tools/runs/'.$res->json('data.run_id'), $this->headers())->assertOk();
        $this->assertSame('succeeded', $run->json('data.status'));
        $this->assertSame('没有识别出隐患', $run->json('data.result.outputs.summary'));
        $this->assertSame([], $run->json('data.result.outputs.hazards'));

        // 照片、说明都没有：不问对方、不记点
        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['industry' => '机械制造']], $this->headers())->assertStatus(202);
        $run = $this->getJson('/api/v1/ai/tools/runs/'.$res->json('data.run_id'), $this->headers())->assertOk();
        $this->assertSame('failed', $run->json('data.status'));
        $this->assertStringContainsString('请先上传现场照片，或者填写现场说明', (string) $run->json('data.error'));
        $this->assertCount(1, $this->asked);
        $this->assertCount(1, AiUsageLedger::query()->get());
    }

    public function test_service_errors_are_reported_in_plain_words_and_not_charged(): void
    {
        $id = $this->createTool();
        $cases = [
            [[['status' => 401, 'body' => ['error' => 'bad key']]], '不认平台的密钥'],
            [[['status' => 502, 'body' => ['error' => '模型账户欠费']]], '暂时不能用：模型账户欠费'],
            [[['status' => 422, 'body' => ['detail' => [['msg' => 'images 太多']]]]], '不接受这次的内容'],
            // 正忙：等一会儿再问，问到规定次数还是忙才报
            [[['status' => 429, 'body' => ['error' => 'busy']], ['status' => 429, 'body' => ['error' => 'busy']]], '正忙'],
        ];
        foreach ($cases as [$answers, $expect]) {
            $this->answers = $answers;
            $res = $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['description' => '配电箱门没关']], $this->headers())->assertStatus(202);
            $run = $this->getJson('/api/v1/ai/tools/runs/'.$res->json('data.run_id'), $this->headers())->assertOk();
            $this->assertSame('failed', $run->json('data.status'));
            $this->assertStringContainsString($expect, (string) $run->json('data.error'));
            $this->assertStringNotContainsString(self::KEY, $run->getContent());
            $this->assertStringNotContainsString('hazard.stub', $run->getContent());
            $this->assertSame([], $this->answers, '安排的回答应该都用掉');
        }
        $this->assertCount(0, AiUsageLedger::query()->get());

        // 正忙一次、第二次通了：算成功，只记一次点
        $this->answers = [['status' => 429, 'body' => ['error' => 'busy']], $this->answer()];
        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['description' => '气瓶']], $this->headers())->assertStatus(202);
        $run = $this->getJson('/api/v1/ai/tools/runs/'.$res->json('data.run_id'), $this->headers())->assertOk();
        $this->assertSame('succeeded', $run->json('data.status'));
        $this->assertCount(1, AiUsageLedger::query()->get());
    }

    public function test_consent_must_cover_the_hazard_service_before_anything_is_sent(): void
    {
        $id = $this->createTool();
        // 企业只授权了 DeepSeek：隐患识别服务不在名单里 → 不受理、不外发
        AiCompanyConsent::query()->create([
            'company_id' => 7, 'allow_external_ai' => true, 'allow_images' => true, 'allow_files' => false, 'allow_personal_data' => false,
            'providers' => ['deepseek'], 'terms_acknowledged' => true,
        ]);
        $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['description' => '气瓶']], $this->headers())
            ->assertStatus(403)->assertJsonPath('code', 'TOOL_CONSENT_REQUIRED');
        $this->assertCount(0, $this->asked);
        $this->assertSame(0, AiToolRun::query()->count());

        AiCompanyConsent::query()->where('company_id', 7)->update(['providers' => json_encode(['deepseek', 'hazard-api'])]);
        $this->answers[] = $this->answer();
        $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['description' => '气瓶']], $this->headers())->assertStatus(202);
        $this->assertCount(1, $this->asked);
    }

    public function test_estimate_reports_the_fixed_points(): void
    {
        $id = $this->createTool();
        $res = $this->postJson("/api/v1/ai/tools/{$id}/estimate", ['inputs' => ['description' => '气瓶']], $this->headers())->assertOk();
        $this->assertEquals(5, $res->json('data.points'));
    }
}

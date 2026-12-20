<?php

namespace Tests\Feature;

use App\Domain\Expert\ExpertService;
use App\Domain\Expert\KnowledgeCompiler;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Models\AiExpert;
use App\Models\AiExpertKnowledge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 知识编译：把投喂的资料变成结构化知识包。
 *
 * 重点不在「能跑通」，而在几件容易悄悄坏掉的事：长资料要真的分段（不分段就会
 * 被 max_tokens 截断，一个字都用不上）、段间重复要收敛成一个模块、部分段失败
 * 时剩下的成果不能跟着丢掉、一段都没抽到时不能假装成功。
 */
class KnowledgeCompileTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function expert(): AiExpert
    {
        return AiExpert::query()->create([
            'company_id' => 7,
            'code' => 'safety',
            'name' => '安全生产专家',
        ]);
    }

    private function knowledge(AiExpert $expert, string $text): AiExpertKnowledge
    {
        return AiExpertKnowledge::query()->create([
            'expert_id' => $expert->id,
            'title' => '安全生产标准化基本规范',
            'raw_text' => $text,
            'status' => AiExpertKnowledge::STATUS_PENDING,
        ]);
    }

    /** @param array<int, array<string, mixed>> $forms */
    private function fragment(string $moduleKey, array $forms, array $extra = [], string $name = '模块'): array
    {
        return [
            'modules' => [[
                'key' => $moduleKey,
                'name' => $name,
                'priority' => 'core',
                'forms' => $forms,
            ]],
        ] + $extra;
    }

    public function test_compiling_turns_text_into_a_knowledge_pack(): void
    {
        $expert = $this->expert();

        $this->deepseek->pushJson($this->fragment('risk_control', [[
            'key' => 'frm_risk_point',
            'name' => '风险点台账',
            'node_type' => 'form',
            'fields' => [
                ['code' => 'risk_name', 'label' => '风险点名称', 'type' => 'input_text', 'required' => true],
                // date 不是合法类型，词表别名应当把它纠成 date_time 而不是丢掉
                ['code' => 'found_at', 'label' => '识别日期', 'type' => 'date'],
            ],
        ]], [
            'questions' => [[
                'key' => 'industry',
                'title' => '贵公司属于哪类行业？',
                'recommended' => '化工',
                'why' => '涉化企业覆盖面最全',
            ]],
            'completeness_rules' => [['kind' => 'module_required', 'module' => 'risk_control']],
        ]));

        $knowledge = $this->knowledge($expert, str_repeat('企业应建立风险分级管控台账。', 10));

        app(KnowledgeCompiler::class)->compile($knowledge);

        $this->assertSame(AiExpertKnowledge::STATUS_READY, $knowledge->refresh()->status);
        $this->assertNull($knowledge->compile_error);

        // 编译成功要顺带出一版知识包，否则用户以为喂进去了但生成时用不上
        $pack = $expert->refresh()->knowledgePack();

        $this->assertSame(['risk_control'], array_column($pack->modules(), 'key'));
        $this->assertSame('date_time', $pack->baselineFields('frm_risk_point')[1]['type']);
        $this->assertSame(['化工'], $pack->recommendedAnswers()['industry']);
        $this->assertCount(1, $pack->completenessRules());
        $this->assertSame(1, $expert->currentPack()->stats_json['forms']);
    }

    /**
     * 长资料必须分段，而且段与段讲到同一个模块时要合成一个。
     *
     * 分段是这套设计的地基：一份十几万字的规范一次喂进去只会被截断。合并则决定
     * 多喂资料是「越喂越厚」还是「互相覆盖」。
     */
    public function test_long_text_is_chunked_and_duplicate_modules_merge(): void
    {
        $expert = $this->expert();

        // 两段都讲风险分级管控，一段给了 purpose 与额外字段，一段只给了名字
        $this->deepseek
            ->pushJson($this->fragment('risk_control', [[
                'key' => 'frm_risk_point',
                'name' => '风险点台账',
                'fields' => [['code' => 'risk_name', 'label' => '风险点名称', 'type' => 'input_text']],
            ]]))
            ->pushJson([
                'modules' => [[
                    'key' => 'risk_control',
                    'name' => '风险分级管控',
                    'priority' => 'optional',
                    'purpose' => '识别风险点、评价等级、落实管控措施',
                    'forms' => [[
                        'key' => 'frm_risk_point',
                        'name' => '风险点台账',
                        'node_type' => 'flow_form',
                        'fields' => [
                            ['code' => 'risk_level', 'label' => '风险等级', 'type' => 'select',
                                'required' => true, 'options' => ['重大', '低']],
                        ],
                    ], [
                        'key' => 'frm_control_measure',
                        'name' => '管控措施清单',
                        'fields' => [['code' => 'measure', 'label' => '措施', 'type' => 'textarea']],
                    ]],
                ]],
            ]);

        // 两个 6000 字以上的自然段，逼出两段
        $long = str_repeat('风', 5000)."。\n\n".str_repeat('险', 5000).'。';

        app(KnowledgeCompiler::class)->compile($this->knowledge($expert, $long));

        $this->assertCount(2, $this->deepseek->calls);

        $pack = $expert->refresh()->knowledgePack();
        $modules = $pack->modules();

        $this->assertCount(1, $modules, '同 key 的模块应当合并成一个');
        $this->assertSame('识别风险点、评价等级、落实管控措施', $modules[0]['purpose']);
        // 一边说 core 一边说 optional，取更重要的那档
        $this->assertSame('core', $modules[0]['priority']);

        $forms = $pack->forms();
        $this->assertCount(2, $forms);
        // 一边说要审批就按要审批算
        $this->assertSame('flow_form', $pack->form('frm_risk_point')['node_type']);
        $this->assertSame(
            ['risk_name', 'risk_level'],
            array_column($pack->baselineFields('frm_risk_point'), 'code'),
        );
    }

    /** 部分段失败时，成功的那些成果不能跟着一起丢 */
    public function test_partial_chunk_failure_still_produces_a_pack(): void
    {
        $expert = $this->expert();

        $this->deepseek
            ->pushJson($this->fragment('risk_control', [[
                'key' => 'frm_risk_point', 'name' => '风险点台账', 'fields' => [],
            ]]))
            ->pushError(DeepSeekException::transport('连接超时'));

        $long = str_repeat('风', 5000)."。\n\n".str_repeat('险', 5000).'。';
        $knowledge = $this->knowledge($expert, $long);

        app(KnowledgeCompiler::class)->compile($knowledge);

        $this->assertSame(AiExpertKnowledge::STATUS_READY, $knowledge->refresh()->status);
        // 失败照实说，用户才知道值不值得重编一次
        $this->assertStringContainsString('部分分段提炼失败', (string) $knowledge->compile_error);
        $this->assertCount(1, $expert->refresh()->knowledgePack()->modules());
    }

    /** 一无所获时必须标失败：标成 ready 会让人以为喂进去了 */
    public function test_empty_extraction_is_recorded_as_failed(): void
    {
        $expert = $this->expert();
        $this->deepseek->pushJson(['modules' => [], 'questions' => []]);

        $knowledge = $this->knowledge($expert, str_repeat('这是一段跟系统建设无关的文字。', 5));

        app(KnowledgeCompiler::class)->compile($knowledge);

        $this->assertSame(AiExpertKnowledge::STATUS_FAILED, $knowledge->refresh()->status);
        $this->assertStringContainsString('没能从这份资料里提炼出', (string) $knowledge->compile_error);
        $this->assertNull($expert->refresh()->currentPack());
    }

    public function test_empty_text_fails_without_calling_the_model(): void
    {
        $knowledge = $this->knowledge($this->expert(), '   ');

        app(KnowledgeCompiler::class)->compile($knowledge);

        $this->assertSame(AiExpertKnowledge::STATUS_FAILED, $knowledge->refresh()->status);
        $this->assertCount(0, $this->deepseek->calls);
    }

    /**
     * 删掉一篇资料，它带进来的模块要跟着从知识包里消失。
     *
     * 所以重建是整体重合而不是增量追加 —— 增量做不到「减」。
     */
    public function test_rebuilding_the_pack_drops_knowledge_that_was_removed(): void
    {
        $expert = $this->expert();

        foreach (['risk_control', 'hazard_investigation'] as $key) {
            AiExpertKnowledge::query()->create([
                'expert_id' => $expert->id,
                'title' => $key,
                'raw_text' => 'x',
                'status' => AiExpertKnowledge::STATUS_READY,
                'compiled_json' => $this->fragment($key, [[
                    'key' => 'frm_'.$key, 'name' => $key, 'fields' => [],
                ]]),
            ]);
        }

        $compiler = app(KnowledgeCompiler::class);
        $compiler->rebuildPack($expert);

        $this->assertCount(2, $expert->refresh()->knowledgePack()->modules());

        $expert->knowledge()->where('title', 'hazard_investigation')->delete();
        $compiler->rebuildPack($expert);

        $this->assertSame(
            ['risk_control'],
            array_column($expert->refresh()->knowledgePack()->modules(), 'key'),
        );
        // 每次重建都是新版本，旧版本留着可对比
        $this->assertSame(2, $expert->currentPack()->version);
    }

    /** 名字取更长的那一版：抽取结果的差别几乎总是「一句 vs 一个词」 */
    public function test_merge_keeps_the_richer_module_name(): void
    {
        $expert = $this->expert();

        $this->deepseek
            ->pushJson($this->fragment('risk_control', [], name: '风险管控'))
            ->pushJson($this->fragment('risk_control', [], name: '风险分级管控'));

        $long = str_repeat('风', 5000)."。\n\n".str_repeat('险', 5000).'。';

        app(KnowledgeCompiler::class)->compile($this->knowledge($expert, $long));

        $this->assertSame('风险分级管控', $expert->refresh()->knowledgePack()->modules()[0]['name']);
    }

    /**
     * 名下一篇资料都没有时不要动知识包。
     *
     * 内置专家的知识包是手写 seed 进来的，没有任何 knowledge 行；要是这里照常
     * 重建，一次编译失败就能把内置知识包清空。
     */
    public function test_rebuilding_with_no_ready_knowledge_leaves_the_pack_alone(): void
    {
        $expert = $this->expert();

        app(ExpertService::class)->publishPack($expert, [
            'modules' => [['key' => 'seeded', 'name' => '手写模块', 'forms' => []]],
        ]);

        app(KnowledgeCompiler::class)->rebuildPack($expert);

        $this->assertSame(1, $expert->refresh()->currentPack()->version);
        $this->assertSame('seeded', $expert->knowledgePack()->modules()[0]['key']);
    }

    /** 提交即编译：分两步会让人以为投喂完了，其实知识包没变 */
    public function test_posting_knowledge_compiles_it(): void
    {
        $expert = $this->expert();
        $this->deepseek->pushJson($this->fragment('risk_control', [[
            'key' => 'frm_risk_point', 'name' => '风险点台账', 'fields' => [],
        ]]));

        $headers = ['Accept' => 'application/json', 'X-Company-Id' => '7', 'X-User-Id' => '42'];

        $this->postJson("/api/v1/ai/experts/{$expert->id}/knowledge", [
            'title' => '安全生产标准化基本规范',
            'raw_text' => str_repeat('企业应建立风险分级管控台账。', 5),
        ], $headers)
            ->assertCreated()
            // 响应里就该是 compiling，否则前端首次轮询看到 pending 会以为没派出去
            ->assertJsonPath('data.status', AiExpertKnowledge::STATUS_COMPILING);

        // 编译挂在 afterResponse 上，响应发出之后才跑（测试里由 kernel->terminate 触发）
        $this->getJson("/api/v1/ai/experts/{$expert->id}/knowledge", $headers)
            ->assertOk()
            ->assertJsonPath('data.0.status', AiExpertKnowledge::STATUS_READY)
            // 列表刻意不下发正文：一篇规范几十万字，全量回传没意义
            ->assertJsonMissingPath('data.0.raw_text');

        $this->assertSame(1, $expert->refresh()->currentPack()->version);
    }

    public function test_tenant_cannot_feed_knowledge_to_a_builtin_expert(): void
    {
        $builtin = AiExpert::query()->create(['company_id' => null, 'code' => 'builtin', 'name' => '内置专家']);

        $this->postJson("/api/v1/ai/experts/{$builtin->id}/knowledge", [
            'title' => '我的补充材料',
            'raw_text' => str_repeat('补充内容。', 10),
        ], ['Accept' => 'application/json', 'X-Company-Id' => '7', 'X-User-Id' => '42'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'EXPERT_READONLY');

        $this->assertSame(0, AiExpertKnowledge::query()->count());
    }
}

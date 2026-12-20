<?php

namespace Tests\Feature;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Tools\Definition\ToolDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * AI 小工具第二批：AI 生成定义（draft）、对话修改（refine）、判断类出参标记（judgement）。
 */
class ToolsDraftTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
        config([
            'atomic.company_url' => 'http://company.stub',
            'tools.vision_model' => 'glm-4.6v',
            'tools.image.allow_hosts' => ['img.stub'],
        ]);
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), 'img.stub')) {
                return Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='), 200, ['Content-Type' => 'image/png']);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });
    }

    private function headers(): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => '42'];
    }

    /** 模型会给的一份「像样」定义 */
    private function goodDraft(): array
    {
        return [
            'tool' => ['name' => '灭火器检查', 'description' => '拍灭火器铭牌和压力表，读出规格并判断是否合格', 'category' => 'check', 'icon' => 'Warning'],
            'definition' => [
                'inputs' => [
                    ['key' => 'photo', 'label' => '照片', 'type' => 'images', 'required' => true],
                    ['key' => 'hint', 'label' => '补充说明', 'type' => 'text'],
                ],
                'outputs' => [
                    ['key' => 'spec', 'label' => '规格型号', 'type' => 'text'],
                    ['key' => 'expire_at', 'label' => '有效期至', 'type' => 'date'],
                    ['key' => 'pressure_ok', 'label' => '压力正常', 'type' => 'boolean'],
                    ['key' => 'grade', 'label' => '状态', 'type' => 'enum', 'enum' => ['合格', '待复查', '不合格']],
                    ['key' => 'advice', 'label' => '处理建议', 'type' => 'long_text', 'judgement' => true],
                ],
                'logic' => ['mode' => 'prompt', 'system' => '你是消防检查员的助手。', 'template' => '请检查图中灭火器。{{hint}}', 'model_tier' => 'auto'],
            ],
            'summary' => '已按灭火器检查设计 2 个入参、5 个出参',
        ];
    }

    // ---------- judgement ----------

    public function test_enum_and_boolean_outputs_are_forced_judgement_and_text_can_opt_in(): void
    {
        $def = ToolDefinition::fromArray($this->goodDraft()['definition']);
        $map = $def->judgementMap();
        $this->assertFalse($map['spec']);
        $this->assertFalse($map['expire_at']);
        $this->assertTrue($map['pressure_ok'], 'boolean 强制判断类');
        $this->assertTrue($map['grade'], 'enum 强制判断类');
        $this->assertTrue($map['advice'], '文本出参可手动标判断类');
        $this->assertTrue($def->hasJudgementOutput());
        // 落盘形态只对判断类写 judgement:true
        $arr = $def->toArray();
        $this->assertArrayNotHasKey('judgement', $arr['outputs'][0]);
        $this->assertTrue($arr['outputs'][2]['judgement']);
        // 入参不算判断类
        $this->assertArrayNotHasKey('judgement', $arr['inputs'][0]);
    }

    public function test_run_response_and_tool_presentation_carry_judgement(): void
    {
        config(['tools.max_repair_rounds' => 0]);
        $res = $this->postJson('/api/v1/ai/tools', [
            'name' => '分级',
            'publish' => true,
            'definition' => [
                'inputs' => [['key' => 'content', 'label' => '描述', 'type' => 'long_text', 'required' => true]],
                'outputs' => [
                    ['key' => 'title', 'label' => '标题', 'type' => 'text'],
                    ['key' => 'level', 'label' => '等级', 'type' => 'enum', 'enum' => ['高', '中', '低']],
                ],
                'logic' => ['mode' => 'prompt', 'template' => '{{content}}'],
            ],
        ], $this->headers())->assertCreated();
        $id = (int) $res->json('data.id');
        $this->assertTrue($res->json('data.has_judgement'));

        $this->deepseek->pushJson(['outputs' => ['title' => '配电箱未上锁', 'level' => '中'], 'confidence' => ['title' => 0.9, 'level' => 0.6]]);
        $run = $this->postJson("/api/v1/ai/tools/{$id}/run", ['inputs' => ['content' => '配电箱门敞开'], 'context' => ['trigger' => 'button']], $this->headers())
            ->assertOk();
        $this->assertSame(['title' => false, 'level' => true], $run->json('data.judgement'));
    }

    // ---------- draft ----------

    public function test_draft_returns_validated_definition_without_persisting(): void
    {
        $this->deepseek->pushJson($this->goodDraft());

        $res = $this->postJson('/api/v1/ai/tools/draft', ['brief' => '拍灭火器，读规格和有效期，判断压力是否正常'], $this->headers())->assertOk();

        $this->assertSame('灭火器检查', $res->json('data.tool.name'));
        $this->assertSame('check', $res->json('data.tool.category'));
        $this->assertCount(2, $res->json('data.definition.inputs'));
        $this->assertCount(5, $res->json('data.definition.outputs'));
        $this->assertTrue($res->json('data.definition.outputs.3.judgement'));
        $this->assertFalse($res->json('data.repaired'));
        $this->assertSame(0, \App\Models\AiTool::query()->count(), 'draft 不落库');

        // 走的是文字模型 + JSON 模式，提示词里带了类型菜单和用户描述
        $call = $this->deepseek->calls[0];
        $this->assertSame('deepseek-chat', $call['options']['model']);
        $this->assertStringContainsString('images=多张图片', $call['messages'][0]['content']);
        $this->assertStringContainsString('拍灭火器', $call['messages'][1]['content']);
    }

    public function test_draft_repairs_once_when_model_output_invalid(): void
    {
        $bad = $this->goodDraft();
        $bad['definition']['logic']['template'] = '看 {{nothing}}';   // 引用不存在的入参
        $bad['definition']['outputs'][3]['enum'] = [];                 // 选项为空
        $this->deepseek->pushJson($bad)->pushJson($this->goodDraft());

        $res = $this->postJson('/api/v1/ai/tools/draft', ['brief' => '拍灭火器读规格'], $this->headers())->assertOk();

        $this->assertTrue($res->json('data.repaired'));
        $this->assertCount(2, $this->deepseek->calls);
        $repair = $this->deepseek->lastRepairInstruction();
        $this->assertStringContainsString('不存在的入参 {{nothing}}', $repair);
        $this->assertStringContainsString('至少要有一个选项', $repair);
    }

    public function test_draft_fails_cleanly_after_two_invalid_rounds(): void
    {
        $bad = $this->goodDraft();
        $bad['definition']['outputs'] = [];
        $bad['definition']['dynamic_outputs'] = false;
        $this->deepseek->pushJson($bad)->pushJson($bad);

        $res = $this->postJson('/api/v1/ai/tools/draft', ['brief' => '拍灭火器读规格'], $this->headers())->assertStatus(422);
        $this->assertSame('TOOL_DRAFT_INVALID', $res->json('code'));
        $this->assertNotEmpty($res->json('errors'));
    }

    public function test_draft_with_sample_image_uses_vision_model_and_attaches_image(): void
    {
        $this->deepseek->pushJson($this->goodDraft());

        $this->postJson('/api/v1/ai/tools/draft', ['brief' => '照着这张图设计一个铭牌识别', 'sample_images' => ['https://img.stub/a.png']], $this->headers())->assertOk();

        $call = $this->deepseek->calls[0];
        $this->assertSame('glm-4.6v', $call['options']['model']);
        $user = $call['messages'][1]['content'];
        $this->assertIsArray($user);
        $this->assertSame('image_url', $user[2]['type']);
        $this->assertStringStartsWith('data:image/png;base64,', $user[2]['image_url']['url']);
    }

    public function test_draft_normalizes_camel_case_keys(): void
    {
        $d = $this->goodDraft();
        $d['definition']['inputs'][0]['key'] = 'Photo';
        $d['definition']['outputs'][0]['key'] = 'specModel';
        $d['definition']['logic']['template'] = '请检查图中灭火器。{{hint}}';
        $this->deepseek->pushJson($d);

        $res = $this->postJson('/api/v1/ai/tools/draft', ['brief' => '拍灭火器读规格'], $this->headers())->assertOk();
        $this->assertSame('photo', $res->json('data.definition.inputs.0.key'));
        $this->assertSame('spec_model', $res->json('data.definition.outputs.0.key'));
    }

    public function test_draft_requires_build_permission(): void
    {
        // 使用面成员（AI 权限只读）不能生成工具
        config(['atomic.acl_enabled' => true]);
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), '/internal/admin-perm/effective')) {
                return Http::response(['permission_level' => 'employee']);
            }
            if (str_contains($request->url(), '/companies/me/subscription')) {
                return Http::response(['status' => 'active', 'is_platform' => false]);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });
        \App\Models\AiAclGrant::query()->create(['company_id' => 7, 'user_id' => 42, 'role' => 'viewer']);

        $this->postJson('/api/v1/ai/tools/draft', ['brief' => '拍灭火器读规格'], $this->headers())->assertStatus(403);
        $this->assertCount(0, $this->deepseek->calls);
    }

    // ---------- refine ----------

    public function test_refine_returns_new_definition_with_change_list_and_keeps_examples(): void
    {
        $create = $this->postJson('/api/v1/ai/tools', [
            'name' => '灭火器检查',
            'definition' => $this->goodDraft()['definition'] + [],
        ], $this->headers())->assertCreated();
        $id = (int) $create->json('data.id');
        // 用户在草稿里填过示例，模型不该动它
        $withExample = $this->goodDraft()['definition'];
        $withExample['logic']['examples'] = [['inputs' => ['hint' => '干粉'], 'outputs' => ['spec' => 'MFZ/ABC4']]];
        $this->putJson("/api/v1/ai/tools/{$id}", ['definition' => $withExample], $this->headers())->assertOk();

        $next = $this->goodDraft();
        $next['definition']['outputs'][] = ['key' => 'location', 'label' => '放置位置', 'type' => 'text'];
        $next['definition']['outputs'][3]['enum'] = ['合格', '不合格'];
        unset($next['definition']['outputs'][1]); // 删掉有效期
        $next['definition']['outputs'] = array_values($next['definition']['outputs']);
        $next['summary'] = '加了放置位置，去掉有效期，状态只留合格/不合格';
        $this->deepseek->pushJson($next);

        $res = $this->postJson("/api/v1/ai/tools/{$id}/refine", ['instruction' => '加一个放置位置，去掉有效期，状态只要合格和不合格'], $this->headers())->assertOk();

        $changes = $res->json('data.changes');
        $this->assertContains('新增出参「放置位置」（短文本）', $changes);
        $this->assertContains('删除出参「有效期至」', $changes);
        $this->assertContains('出参「状态」选项改为 合格 / 不合格', $changes);
        $this->assertSame([['inputs' => ['hint' => '干粉'], 'outputs' => ['spec' => 'MFZ/ABC4']]], $res->json('data.definition.logic.examples'));

        // 不落库：草稿仍是旧的
        $this->assertCount(5, $this->getJson("/api/v1/ai/tools/{$id}", $this->headers())->json('data.draft.outputs'));
        // 提示词带了当前定义与修改要求，但不带示例
        $user = $this->deepseek->calls[0]['messages'][1]['content'];
        $this->assertStringContainsString('"key":"spec"', $user);
        $this->assertStringContainsString('加一个放置位置', $user);
        $this->assertStringNotContainsString('MFZ/ABC4', $user);
    }

    public function test_refine_accepts_unsaved_definition_from_client(): void
    {
        $id = (int) $this->postJson('/api/v1/ai/tools', ['name' => 'x', 'definition' => $this->goodDraft()['definition']], $this->headers())->assertCreated()->json('data.id');
        $client = $this->goodDraft()['definition'];
        $client['outputs'][0]['label'] = '型号（未保存）';
        $this->deepseek->pushJson($this->goodDraft());

        $res = $this->postJson("/api/v1/ai/tools/{$id}/refine", ['instruction' => '随便改改', 'definition' => $client], $this->headers())->assertOk();
        // 变更清单是相对前端带来的那份算的
        $this->assertContains('出参「型号（未保存）」改名为「规格型号」', $res->json('data.changes'));
    }
}

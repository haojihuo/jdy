<?php

namespace Tests\Feature;

use App\Models\AiTool;
use App\Models\AiToolBindRule;
use App\Models\AiToolTemplate;
use App\Tools\Binding\ToolAutoBinder;
use App\Tools\Templates\TemplateRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 平台后台 Y4（契约 24；A4 C8）：小工具模板入库（种子、新增 / 改版 / 下架 / 恢复内置、企业「从模板创建」读库）
 * 与自动绑定规则入库（种子、增删改、命中预览、ToolAutoBinder 读库 / 回落常量）。
 */
class PlatformAiToolsTest extends TestCase
{
    use RefreshDatabase;

    private const TPL = '/api/v1/ai/platform-content/tool-templates';

    private const RULES = '/api/v1/ai/platform-content/bind-rules';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jdy_log.token' => '',
            'atomic.company_url' => 'http://company.stub',
            'tools.ocr.secret_id' => '',
            'tools.ocr.secret_key' => '',
        ]);
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), '/publish/effective-access')) {
                return Http::response(['data' => ['can_create' => true, 'can_mutate' => true, 'is_super_admin' => false, 'data_scope' => 'manage_own', 'can_read' => true]], 200);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });
    }

    private function admin(bool $platform = true): array
    {
        return ['Accept' => 'application/json', 'X-Company-Id' => '1', 'X-User-Id' => '900'] + ($platform ? ['X-Platform-Company' => '1'] : []);
    }

    private function tenant(): array
    {
        return ['Accept' => 'application/json', 'X-Company-Id' => '7', 'X-User-Id' => '42'];
    }

    private function l2(array $body = []): array
    {
        return $body + ['reason' => '运营调整', 'confirm' => true];
    }

    private function definition(string $label = '描述'): array
    {
        return [
            'inputs' => [['key' => 'text', 'label' => $label, 'type' => 'text', 'required' => true]],
            'outputs' => [['key' => 'summary', 'label' => '摘要', 'type' => 'text']],
            'logic' => ['mode' => 'prompt', 'model_tier' => 'fast', 'template' => '请概括：{{text}}'],
        ];
    }

    public function test_seeded_rows_match_builtin_json_and_registry_is_unchanged(): void
    {
        $registry = new TemplateRegistry;
        $builtin = $registry->builtin();
        $this->assertCount(19, $builtin);
        $this->assertSame(19, AiToolTemplate::query()->count());
        $this->assertSame(19, AiToolTemplate::query()->where('follow_builtin', true)->where('origin', 'builtin')->count());
        // 读库后的生效模板与纯 JSON 完全一致（企业侧行为兼容）
        $this->assertSame($builtin, $registry->all());
        foreach ($builtin as $key => $t) {
            $this->assertEquals($t['definition'], AiToolTemplate::query()->where('key', $key)->first()->definition);
        }

        $this->assertSame(count(ToolAutoBinder::RULES), AiToolBindRule::query()->count());
        $binder = new ToolAutoBinder;
        foreach (ToolAutoBinder::RULES as $i => $rule) {
            $this->assertSame($rule['keywords'], $binder->rules()[$i]['keywords']);
            $this->assertSame($rule['template'], $binder->rules()[$i]['template']);
            $this->assertSame(ToolAutoBinder::DEFAULT_FIELD_TYPES, $binder->rules()[$i]['field_types']);
        }
    }

    public function test_registry_falls_back_to_json_without_table(): void
    {
        \Illuminate\Support\Facades\Schema::drop('ai_tool_templates');
        \Illuminate\Support\Facades\Schema::drop('ai_tool_bind_rules');
        $registry = new TemplateRegistry;
        $this->assertSame($registry->builtin(), $registry->all());
        $this->assertSame('vat_invoice', (new ToolAutoBinder)->matchRule('费用报销单')['template']);
        $this->getJson('/api/v1/ai/tools/templates', $this->tenant())->assertOk();
    }

    public function test_only_platform_admin_and_l2(): void
    {
        $this->getJson(self::TPL, $this->admin(false))->assertStatus(403);
        $this->getJson(self::RULES, $this->admin(false))->assertStatus(403);
        $this->postJson(self::RULES.'/preview', ['form_name' => '隐患'], $this->admin(false))->assertStatus(403);

        $body = ['key' => 'meeting_summary', 'name' => '会议纪要', 'category' => 'generate', 'definition' => $this->definition()];
        $this->postJson(self::TPL, $body + ['confirm' => true], $this->admin())->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->postJson(self::TPL, $body + ['reason' => 'x'], $this->admin())->assertStatus(422)->assertJsonPath('code', 'CONFIRM_REQUIRED');
        $this->postJson(self::RULES, ['keywords' => ['会议'], 'template_key' => 'text_extract', 'reason' => 'x'], $this->admin())->assertStatus(422)->assertJsonPath('code', 'CONFIRM_REQUIRED');
        $this->assertFalse(AiToolTemplate::query()->where('key', 'meeting_summary')->exists());
    }

    public function test_platform_creates_template_and_tenant_can_create_from_it(): void
    {
        $this->postJson(self::TPL.'/validate', ['definition' => ['inputs' => []]], $this->admin())->assertOk()->assertJsonPath('data.ok', false);

        // 保存时校验
        $this->postJson(self::TPL, $this->l2(['key' => 'bad_one', 'name' => '坏模板', 'definition' => ['inputs' => []]]), $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'TEMPLATE_INVALID');
        $this->postJson(self::TPL, $this->l2(['key' => 'Bad-Key', 'name' => 'x', 'definition' => $this->definition()]), $this->admin())->assertStatus(422);
        $this->postJson(self::TPL, $this->l2(['key' => 'id_card', 'name' => 'x', 'definition' => $this->definition()]), $this->admin())->assertStatus(422);
        $this->postJson(self::TPL, $this->l2(['key' => 'text_extract', 'name' => 'x', 'definition' => $this->definition()]), $this->admin())->assertStatus(409);

        $res = $this->postJson(self::TPL, $this->l2(['key' => 'meeting_summary', 'name' => '会议纪要', 'category' => 'generate', 'scenes' => ['会议'], 'sort_order' => 5, 'definition' => $this->definition()]), $this->admin())
            ->assertCreated();
        $this->assertSame('platform', $res->json('data.origin'));
        $this->assertSame(1, $res->json('data.version'));
        $this->assertSame('create', $res->json('data.versions.0.action'));

        $list = $this->getJson('/api/v1/ai/tools/templates', $this->tenant())->assertOk()->json('data');
        $this->assertSame('meeting_summary', $list[0]['key']);
        $this->assertSame('会议纪要', $list[0]['name']);

        $tool = $this->postJson('/api/v1/ai/tools', ['name' => '我的纪要', 'template_key' => 'meeting_summary', 'publish' => true], $this->tenant())->assertCreated();
        $this->assertSame([], $tool->json('definition_errors'));
        $row = AiTool::query()->find($tool->json('data.id'));
        $this->assertSame('meeting_summary', $row->source_key);
        $this->assertSame(AiTool::SOURCE_BUILTIN, $row->source);

        $item = collect($this->getJson(self::TPL, $this->admin())->assertOk()->json('data.items'))->firstWhere('key', 'meeting_summary');
        $this->assertSame(['tools' => 1, 'companies' => 1], $item['usage']);
    }

    public function test_revise_retire_restore_and_reset_builtin(): void
    {
        $def = $this->definition('原文');
        $this->putJson(self::TPL.'/text_extract', $this->l2(['name' => '文字提取（新版）', 'definition' => $def]), $this->admin())->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.follow_builtin', false)
            ->assertJsonPath('data.name', '文字提取（新版）');
        $this->putJson(self::TPL.'/text_extract', $this->l2(['definition' => ['inputs' => []]]), $this->admin())->assertStatus(422);
        $this->putJson(self::TPL.'/no_such_tpl', $this->l2(['name' => 'x']), $this->admin())->assertStatus(404);

        $registry = new TemplateRegistry;
        $this->assertSame('文字提取（新版）', $registry->get('text_extract')['name']);
        $this->assertSame($def, $registry->get('text_extract')['definition']);
        $tenantList = collect($this->getJson('/api/v1/ai/tools/templates', $this->tenant())->json('data'));
        $this->assertSame('文字提取（新版）', $tenantList->firstWhere('key', 'text_extract')['name']);

        // 下架：企业列表看不到、不能再从它创建；已建的工具不受影响
        $existing = $this->postJson('/api/v1/ai/tools', ['name' => '早建的', 'template_key' => 'text_extract', 'publish' => true], $this->tenant())->assertCreated()->json('data.id');
        $this->postJson(self::TPL.'/text_extract/retire', $this->l2(), $this->admin())->assertOk()->assertJsonPath('data.status', 'retired');
        $this->postJson(self::TPL.'/text_extract/retire', $this->l2(), $this->admin())->assertStatus(409);
        $this->assertNull(collect($this->getJson('/api/v1/ai/tools/templates', $this->tenant())->json('data'))->firstWhere('key', 'text_extract'));
        $this->postJson('/api/v1/ai/tools', ['name' => 'x', 'template_key' => 'text_extract'], $this->tenant())->assertStatus(404)->assertJsonPath('code', 'TOOL_TEMPLATE_NOT_FOUND');
        $this->getJson('/api/v1/ai/tools/'.$existing, $this->tenant())->assertOk();
        $this->assertSame('retired', collect($this->getJson(self::TPL, $this->admin())->json('data.items'))->firstWhere('key', 'text_extract')['status']);

        $this->postJson(self::TPL.'/text_extract/restore', $this->l2(), $this->admin())->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson(self::TPL.'/text_extract/reset-builtin', $this->l2(), $this->admin())->assertOk()
            ->assertJsonPath('data.follow_builtin', true)
            ->assertJsonPath('data.version', 3);
        $this->assertSame((new TemplateRegistry)->builtin()['text_extract'], (new TemplateRegistry)->get('text_extract'));
        $this->postJson(self::TPL.'/text_extract/reset-builtin', $this->l2(), $this->admin())->assertStatus(409);

        $versions = $this->getJson(self::TPL.'/text_extract', $this->admin())->assertOk()->json('data.versions');
        $this->assertSame(['reset_builtin', 'restore', 'retire', 'revise', 'seed'], array_column($versions, 'action'));

        // 平台模板不能「恢复内置」
        $this->postJson(self::TPL, $this->l2(['key' => 'meeting_summary', 'name' => '会议纪要', 'definition' => $this->definition()]), $this->admin())->assertCreated();
        $this->postJson(self::TPL.'/meeting_summary/reset-builtin', $this->l2(), $this->admin())->assertStatus(422)->assertJsonPath('code', 'NOT_BUILTIN');

        $actions = DB::table('jdy_log_outbox')->pluck('payload')->map(fn ($p) => json_decode((string) $p, true)['action'] ?? null)->all();
        foreach (['ai.tool_template.revise', 'ai.tool_template.retire', 'ai.tool_template.restore', 'ai.tool_template.reset_builtin', 'ai.tool_template.create'] as $a) {
            $this->assertContains($a, $actions);
        }
    }

    public function test_bind_rules_crud_preview_and_binder_reads_db(): void
    {
        $list = $this->getJson(self::RULES, $this->admin())->assertOk()->json('data');
        $this->assertSame('db', $list['source']);
        $this->assertCount(8, $list['items']);

        // 命中预览：报销 → 发票识别（OCR 未配置，会跳过）；隐患随手拍 → hazard_photo（可绑）；考勤 → 不命中
        $p = $this->postJson(self::RULES.'/preview', ['form_name' => '费用报销单'], $this->admin())->assertOk()->json('data');
        $this->assertSame('vat_invoice', $p['matched']['template_key']);
        $this->assertSame('报销', $p['matched']['keyword']);
        $this->assertFalse($p['tool']['will_bind']);
        $this->assertStringContainsString('OCR', $p['tool']['skip_reason']);
        $p = $this->postJson(self::RULES.'/preview', ['form_name' => '隐患随手拍'], $this->admin())->assertOk()->json('data');
        $this->assertSame('hazard_photo', $p['tool']['template_key']);
        $this->assertTrue($p['tool']['will_bind']);
        $this->assertNull($this->postJson(self::RULES.'/preview', ['form_name' => '月度考勤表'], $this->admin())->json('data.matched'));
        $this->postJson(self::RULES.'/preview', ['form_name' => ''], $this->admin())->assertStatus(422);

        // 新规则：优先级更高，抢在发票之前；被挡住的规则在 shadowed 里
        $this->postJson(self::RULES, $this->l2(['keywords' => '报销, 费用', 'template_key' => 'no_such']), $this->admin())->assertStatus(422)->assertJsonPath('code', 'RULE_INVALID');
        $rule = $this->postJson(self::RULES, $this->l2(['keywords' => '报销, 费用', 'template_key' => 'text_extract', 'priority' => 1, 'field_types' => ['textarea']]), $this->admin())
            ->assertCreated()->json('data');
        $this->assertSame(['报销', '费用'], $rule['keywords']);
        $p = $this->postJson(self::RULES.'/preview', ['form_name' => '费用报销单'], $this->admin())->json('data');
        $this->assertSame('text_extract', $p['matched']['template_key']);
        $this->assertSame('vat_invoice', $p['shadowed'][0]['template_key']);
        $this->assertSame(['textarea'], (new ToolAutoBinder)->matchRule('费用报销单')['field_types']);

        // 停用 → 回到原规则
        $this->putJson(self::RULES.'/'.$rule['id'], $this->l2(['is_active' => false]), $this->admin())->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertSame('vat_invoice', (new ToolAutoBinder)->matchRule('费用报销单')['template']);

        // 模板下架：规则还在，但预览提示会跳过
        $this->postJson(self::TPL.'/hazard_photo/retire', $this->l2(), $this->admin())->assertOk();
        $p = $this->postJson(self::RULES.'/preview', ['form_name' => '隐患随手拍'], $this->admin())->json('data');
        $this->assertFalse($p['tool']['will_bind']);
        $this->assertStringContainsString('下架', $p['tool']['skip_reason']);

        // 全部删掉 → ToolAutoBinder 回落常量
        foreach (AiToolBindRule::query()->pluck('id') as $id) {
            $this->deleteJson(self::RULES.'/'.$id, $this->l2(), $this->admin())->assertOk();
        }
        $this->assertSame('constant', $this->getJson(self::RULES, $this->admin())->json('data.source'));
        $this->assertSame('vat_invoice', (new ToolAutoBinder)->matchRule('费用报销单')['template']);

        // 常量模式下新增一条：先把内置规则落库，其余内置规则继续生效
        $this->postJson(self::RULES, $this->l2(['keywords' => '巡检', 'template_key' => 'text_extract']), $this->admin())->assertCreated();
        $this->assertSame(count(ToolAutoBinder::RULES) + 1, AiToolBindRule::query()->count());
        $this->assertSame('vat_invoice', (new ToolAutoBinder)->matchRule('费用报销单')['template']);
        $this->assertSame('text_extract', (new ToolAutoBinder)->matchRule('设备巡检表')['template']);

        $actions = DB::table('jdy_log_outbox')->pluck('payload')->map(fn ($p) => json_decode((string) $p, true)['action'] ?? null)->all();
        foreach (['ai.tool_bind_rule.create', 'ai.tool_bind_rule.update', 'ai.tool_bind_rule.delete'] as $a) {
            $this->assertContains($a, $actions);
        }
    }
}

<?php

namespace Tests\Market;

use App\Models\AiTool;
use App\Models\AiToolVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ai-service 市场内部口（契约 15 §6.2 E1）：口令四种情况、反代头、跨企业、导出去企业信息、导入幂等、停用 / 启用精确还原。
 */
class MarketInternalApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'mkt-test-token';

    protected function setUp(): void
    {
        parent::setUp();
        config(['market.ai_market_token' => self::TOKEN]);
    }

    private function h(int $company = 7, ?string $token = self::TOKEN): array
    {
        $h = ['X-Company-Id' => (string) $company, 'X-User-Id' => '42', 'X-Service-Name' => 'installer-service'];
        if ($token !== null) {
            $h['X-Market-Internal-Token'] = $token;
        }

        return $h;
    }

    private function definition(array $extraLogic = []): array
    {
        return [
            'inputs' => [['key' => 'content', 'label' => '原文', 'type' => 'long_text', 'required' => true]],
            'outputs' => [['key' => 'level', 'label' => '等级', 'type' => 'enum', 'enum' => ['一般', '较大']]],
            'logic' => ['mode' => 'prompt', 'model_tier' => 'fast', 'template' => "判断等级：\n{{content}}"] + $extraLogic,
        ];
    }

    private function makeTool(int $company, string $source = AiTool::SOURCE_CUSTOM, string $status = AiTool::STATUS_PUBLISHED, array $def = []): AiTool
    {
        $def = $def ?: $this->definition();
        $tool = AiTool::query()->create([
            'company_id' => $company, 'key' => 'k'.random_int(1, 1_000_000), 'name' => '事故分级', 'description' => '说明',
            'category' => 'classify', 'visibility' => 'company', 'status' => $status, 'version' => 1, 'draft' => $def,
            'source' => $source, 'created_by' => 99, 'updated_by' => 99,
        ]);
        AiToolVersion::query()->create(['tool_id' => $tool->id, 'version' => 1, 'definition' => $def, 'published_by' => 99, 'published_at' => now()]);

        return $tool;
    }

    // ---------- 口令 / 企业头 ----------

    public function test_missing_token_is_forbidden(): void
    {
        $t = $this->makeTool(7);
        $this->getJson("/api/v1/internal/tools/{$t->id}/export", $this->h(7, null))->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
    }

    public function test_wrong_token_is_forbidden(): void
    {
        $t = $this->makeTool(7);
        $this->getJson("/api/v1/internal/tools/{$t->id}/export", $this->h(7, 'nope'))->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
    }

    public function test_unconfigured_server_token_rejects_everything(): void
    {
        config(['market.ai_market_token' => '']);
        $t = $this->makeTool(7);
        $this->getJson("/api/v1/internal/tools/{$t->id}/export", $this->h(7, ''))->assertStatus(403)->assertJsonPath('code', 'MARKET_TOKEN_NOT_CONFIGURED');
        $this->getJson("/api/v1/internal/tools/{$t->id}/export", $this->h(7, 'anything'))->assertStatus(403)->assertJsonPath('code', 'MARKET_TOKEN_NOT_CONFIGURED');
    }

    public function test_missing_company_header_is_422(): void
    {
        $t = $this->makeTool(7);
        $h = $this->h(7);
        unset($h['X-Company-Id']);
        $this->getJson("/api/v1/internal/tools/{$t->id}/export", $h)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson("/api/v1/internal/tools/{$t->id}/export", ['X-Company-Id' => '0'] + $h)->assertStatus(422);
        // 查询串里的 company_id 不算数
        $this->getJson("/api/v1/internal/tools/{$t->id}/export?company_id=7", $h)->assertStatus(422);
    }

    public function test_reverse_proxied_requests_look_like_404(): void
    {
        $t = $this->makeTool(7);
        $this->getJson("/api/v1/internal/tools/{$t->id}/export", $this->h(7) + ['X-Forwarded-For' => '1.2.3.4'])->assertStatus(404);
        $this->getJson("/api/v1/internal/tools/{$t->id}/export", $this->h(7) + ['X-Real-IP' => '1.2.3.4'])->assertStatus(404);
    }

    // ---------- 导出 ----------

    public function test_export_strips_company_refs_and_is_company_scoped(): void
    {
        $t = $this->makeTool(7, def: $this->definition(['knowledge_refs' => [3, 5]]));
        $res = $this->getJson("/api/v1/internal/tools/{$t->id}/export", $this->h(7))->assertOk()->assertJsonPath('code', 'OK');
        $d = $res->json('data');
        $this->assertSame('jdy2.ai_tool.v1', $d['format']);
        $this->assertSame([], $d['definition']['logic']['knowledge_refs']);
        $this->assertContains('logic.knowledge_refs', $d['stripped']);
        $this->assertSame('content', $d['reads'][0]['key']);
        $this->assertSame('level', $d['writes'][0]['key']);
        $this->assertSame('事故分级', $d['tool']['name']);
        $json = json_encode($d);
        $this->assertStringNotContainsString('company_id', $json);
        $this->assertStringNotContainsString('created_by', $json);

        // B 企业的口令请求看不到 A 企业的工具
        $this->getJson("/api/v1/internal/tools/{$t->id}/export", $this->h(8))->assertStatus(404)->assertJsonPath('code', 'TOOL_NOT_FOUND');
    }

    public function test_market_sourced_tool_cannot_be_exported_again(): void
    {
        $t = $this->makeTool(7, AiTool::SOURCE_MARKET);
        $this->getJson("/api/v1/internal/tools/{$t->id}/export", $this->h(7))->assertStatus(403)->assertJsonPath('code', 'MARKET_TOOL_COPY_FORBIDDEN');
    }

    // ---------- 导入 ----------

    private function importBody(array $over = []): array
    {
        return $over + [
            'definition' => [
                'format' => 'jdy2.ai_tool.v1',
                'tool' => ['key' => 'accident_level', 'name' => '事故分级', 'category' => 'classify'],
                'definition' => $this->definition(['knowledge_refs' => [11]]),
                'reads' => [['key' => 'content', '$field' => 'f.content']],
                'writes' => [['key' => 'level']],
            ],
            'source' => 'market',
            'license_id' => 501,
            'product_id' => 77,
        ];
    }

    public function test_import_creates_market_tool_with_source_info(): void
    {
        $res = $this->postJson('/api/v1/internal/tools/import', $this->importBody(), $this->h(7))->assertCreated()->assertJsonPath('code', 'OK');
        $id = $res->json('data.tool_id');
        $this->assertSame(['accident_level' => $id], $res->json('data.map'));
        $tool = AiTool::query()->find($id);
        $this->assertSame(7, $tool->company_id);
        $this->assertSame('market', $tool->source);
        $this->assertSame('published', $tool->status);
        $this->assertSame(1, $tool->version);
        $this->assertSame(501, $tool->listing['market']['license_id']);
        $this->assertSame(77, $tool->listing['market']['product_id']);
        // 伙伴企业的专家库引用不能带进买家企业
        $this->assertEmpty(AiToolVersion::definitionOf($id, 1)['logic']['knowledge_refs'] ?? []);
        $this->assertContains('logic.knowledge_refs', $res->json('data.stripped'));
        $this->assertSame(42, $tool->created_by);
    }

    public function test_import_is_idempotent_by_key(): void
    {
        $body = $this->importBody(['idempotency_key' => 'inst-1:tool-a']);
        $first = $this->postJson('/api/v1/internal/tools/import', $body, $this->h(7))->assertCreated()->json('data');
        $again = $this->postJson('/api/v1/internal/tools/import', $body, $this->h(7))->assertOk()->json('data');
        $this->assertSame($first['tool_id'], $again['tool_id']);
        $this->assertTrue($again['replayed']);
        $this->assertSame(1, AiTool::query()->count());
        $this->assertSame(1, AiToolVersion::query()->count());

        // 同一个键换了内容 → 409
        $other = $body;
        $other['license_id'] = 999;
        $this->postJson('/api/v1/internal/tools/import', $other, $this->h(7))->assertStatus(409)->assertJsonPath('code', 'DUPLICATE');

        // 另一家企业用同一个键是各自独立的
        $this->postJson('/api/v1/internal/tools/import', $body, $this->h(8))->assertCreated();
        $this->assertSame(2, AiTool::query()->count());
    }

    public function test_import_as_new_version_of_existing_market_tool(): void
    {
        $id = $this->postJson('/api/v1/internal/tools/import', $this->importBody(), $this->h(7))->json('data.tool_id');
        $res = $this->postJson('/api/v1/internal/tools/import', $this->importBody(['target_tool_id' => $id, 'license_id' => 502]), $this->h(7))
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.created', false);
        $this->assertSame($id, $res->json('data.tool_id'));
        $tool = AiTool::query()->find($id);
        $this->assertSame(2, $tool->version);
        $this->assertSame(502, $tool->listing['market']['license_id']);

        // 跨企业的目标工具：查不到
        $this->postJson('/api/v1/internal/tools/import', $this->importBody(['target_tool_id' => $id]), $this->h(8))->assertStatus(404);
        // 客户自建工具不能被导入覆盖
        $own = $this->makeTool(7);
        $this->postJson('/api/v1/internal/tools/import', $this->importBody(['target_tool_id' => $own->id]), $this->h(7))
            ->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
    }

    public function test_import_validation_and_network_forbidden(): void
    {
        $this->postJson('/api/v1/internal/tools/import', ['source' => 'market'], $this->h(7))->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->postJson('/api/v1/internal/tools/import', $this->importBody(['source' => 'custom']), $this->h(7))->assertStatus(422);

        $bad = $this->importBody();
        $bad['definition']['definition']['logic']['tools'] = [['type' => 'web_search']];
        $this->postJson('/api/v1/internal/tools/import', $bad, $this->h(7))->assertStatus(422)->assertJsonPath('code', 'MARKET_TOOL_NETWORK_FORBIDDEN');

        $broken = $this->importBody();
        $broken['definition']['definition']['inputs'] = [];
        $this->postJson('/api/v1/internal/tools/import', $broken, $this->h(7))->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertSame(0, AiTool::query()->count());
    }

    // ---------- 停用 / 启用 ----------

    public function test_suspend_and_resume_restore_exactly(): void
    {
        $pub = $this->makeTool(7, AiTool::SOURCE_MARKET, AiTool::STATUS_PUBLISHED);
        $draft = $this->makeTool(7, AiTool::SOURCE_MARKET, AiTool::STATUS_DRAFT);
        $off = $this->makeTool(7, AiTool::SOURCE_MARKET, AiTool::STATUS_DISABLED);

        $this->postJson("/api/v1/internal/tools/{$pub->id}/suspend", [], $this->h(7))->assertOk()
            ->assertJsonPath('data.suspended', [['id' => $pub->id, 'prev_state' => 'published']]);
        $this->postJson("/api/v1/internal/tools/{$draft->id}/suspend", [], $this->h(7))->assertOk()
            ->assertJsonPath('data.suspended', [['id' => $draft->id, 'prev_state' => 'draft']]);
        // 本来就停用的：不记、不出现在清单里
        $this->postJson("/api/v1/internal/tools/{$off->id}/suspend", [], $this->h(7))->assertOk()->assertJsonPath('data.suspended', []);
        $this->assertSame('disabled', $pub->refresh()->status);
        $this->assertSame('disabled', $draft->refresh()->status);

        // 重复停用：幂等，仍报第一次的原状态
        $this->postJson("/api/v1/internal/tools/{$pub->id}/suspend", [], $this->h(7))->assertOk()
            ->assertJsonPath('data.suspended', [['id' => $pub->id, 'prev_state' => 'published']]);

        // 跨企业停不了
        $this->postJson("/api/v1/internal/tools/{$pub->id}/resume", [], $this->h(8))->assertStatus(404);

        $this->postJson("/api/v1/internal/tools/{$pub->id}/resume", ['items' => [['id' => $pub->id, 'prev_state' => 'published']]], $this->h(7))->assertOk()
            ->assertJsonPath('data.resumed', [['id' => $pub->id, 'state' => 'published']]);
        $this->postJson("/api/v1/internal/tools/{$draft->id}/resume", [], $this->h(7))->assertOk();
        // 请求里谎报 prev_state 也打不开客户自己停用的
        $this->postJson("/api/v1/internal/tools/{$off->id}/resume", ['items' => [['id' => $off->id, 'prev_state' => 'published']]], $this->h(7))->assertOk()
            ->assertJsonPath('data.resumed', []);

        $this->assertSame('published', $pub->refresh()->status);
        $this->assertSame('draft', $draft->refresh()->status);
        $this->assertSame('disabled', $off->refresh()->status);

        // 重复启用：幂等
        $this->postJson("/api/v1/internal/tools/{$pub->id}/resume", [], $this->h(7))->assertOk()->assertJsonPath('data.resumed', []);
        $this->assertSame('published', $pub->refresh()->status);
    }

    public function test_upgrade_while_suspended_stays_suspended(): void
    {
        $id = $this->postJson('/api/v1/internal/tools/import', $this->importBody(), $this->h(7))->json('data.tool_id');
        $this->postJson("/api/v1/internal/tools/{$id}/suspend", [], $this->h(7))->assertOk();
        $this->postJson('/api/v1/internal/tools/import', $this->importBody(['target_tool_id' => $id]), $this->h(7))->assertOk();
        $this->assertSame('disabled', AiTool::query()->find($id)->status);
        $this->postJson("/api/v1/internal/tools/{$id}/resume", [], $this->h(7))->assertOk();
        $this->assertSame('published', AiTool::query()->find($id)->status);
    }

    // ---------- 与 kit AiToolPort 对齐 ----------

    /** kit AiTool 适配器导出后会去掉的键（packages/jdy-tenant-kit/src/Adapters/AiTool.php DROP） */
    private const KIT_DROP = ['id', 'company_id', 'created_by', 'created_at', 'updated_at', 'deleted_at', 'version', 'current_version', 'published_version', 'published_at', 'status', 'source', 'license_id', 'run_count', 'usage', 'stats', 'last_run_at'];

    public function test_kit_port_round_trip_export_then_import_tool_shape(): void
    {
        $src = $this->makeTool(7);
        $exported = $this->getJson("/api/v1/internal/tools/{$src->id}/export", $this->h(7))->assertOk()->json('data');
        // Port 约定顶层就有 name / description
        $this->assertSame('事故分级', $exported['name']);
        $this->assertSame('说明', $exported['description']);
        $kitTool = array_diff_key($exported, array_flip(self::KIT_DROP));

        // MI 原样转发 kit 的 importTool(tool, {source, license_id, product_code, sandbox}) 
        $res = $this->postJson('/api/v1/internal/tools/import', [
            'tool' => $kitTool, 'source' => 'market', 'license_id' => 9, 'product_code' => 'pkg.accident', 'sandbox' => false,
        ], $this->h(8))->assertCreated();
        $id = $res->json('data.tool_id');
        $tool = AiTool::query()->find($id);
        $this->assertSame(8, $tool->company_id);
        $this->assertSame('事故分级', $tool->name);
        $this->assertSame('说明', $tool->description);
        $this->assertSame('classify', $tool->category);
        $this->assertSame('pkg.accident', $tool->listing['market']['product_code']);
        $this->assertSame(array_column($exported['definition']['inputs'], 'key'), array_column(AiToolVersion::definitionOf($id, 1)['inputs'], 'key'));
        $this->assertSame($exported['definition']['logic']['template'], AiToolVersion::definitionOf($id, 1)['logic']['template']);

        // existing_tool_id ≡ target_tool_id：出新版本
        $this->postJson('/api/v1/internal/tools/import', [
            'tool' => $kitTool, 'source' => 'market', 'license_id' => 9, 'existing_tool_id' => $id,
        ], $this->h(8))->assertOk()->assertJsonPath('data.tool_id', $id)->assertJsonPath('data.version', 2);
    }

    public function test_sandbox_import_may_omit_license(): void
    {
        $body = $this->importBody();
        unset($body['license_id']);
        $this->postJson('/api/v1/internal/tools/import', $body, $this->h(7))->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $id = $this->postJson('/api/v1/internal/tools/import', $body + ['sandbox' => true], $this->h(7))->assertCreated()->json('data.tool_id');
        $tool = AiTool::query()->find($id);
        $this->assertNull($tool->listing['market']['license_id']);
        $this->assertTrue($tool->listing['market']['sandbox']);
    }

    public function test_mirror_export_allows_own_market_tool_only(): void
    {
        $t = $this->makeTool(7, AiTool::SOURCE_MARKET);
        $this->getJson("/api/v1/internal/tools/{$t->id}/export", $this->h(7))->assertStatus(403);
        $this->getJson("/api/v1/internal/tools/{$t->id}/export?purpose=mirror", $this->h(7))->assertOk()->assertJsonPath('data.name', '事故分级');
        $this->getJson("/api/v1/internal/tools/{$t->id}/export?purpose=mirror", $this->h(8))->assertStatus(404);
    }

    public function test_delete_only_own_market_tools_and_is_idempotent(): void
    {
        $id = $this->postJson('/api/v1/internal/tools/import', $this->importBody(), $this->h(7))->json('data.tool_id');
        $own = $this->makeTool(7);

        // 别家企业删不掉（看起来像不存在）
        $this->postJson("/api/v1/internal/tools/{$id}/delete", [], $this->h(8))->assertOk()->assertJsonPath('data.deleted', false);
        $this->assertNotNull(AiTool::query()->find($id));
        // 客户自建工具不能被市场口删
        $this->postJson("/api/v1/internal/tools/{$own->id}/delete", [], $this->h(7))->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
        $this->assertNotNull(AiTool::query()->find($own->id));

        $this->postJson("/api/v1/internal/tools/{$id}/delete", [], $this->h(7))->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertNull(AiTool::query()->find($id));
        $this->assertSame(0, AiToolVersion::query()->where('tool_id', $id)->count());
        // 重复删：幂等
        $this->postJson("/api/v1/internal/tools/{$id}/delete", [], $this->h(7))->assertOk()->assertJsonPath('data.already_absent', true);
        // 口令照样要
        $this->postJson("/api/v1/internal/tools/{$own->id}/delete", [], $this->h(7, 'bad'))->assertStatus(403);
    }
}

<?php

namespace Tests\Market;

use App\Models\AiTool;
use App\Models\AiToolVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * MS2 安全项：ToolsController show / version / restore（MKI 补）对市场来源工具隐藏提示词（logic 只留 mode，不返回 draft）；自建工具不受影响。
 */
class ToolsPromptHiddenTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = '卖家的独家提示词XYZ';

    private function tool(string $source): AiTool
    {
        $def = [
            'inputs' => [['key' => 'photo', 'label' => '照片', 'type' => 'images', 'required' => true]],
            'outputs' => [['key' => 'grade', 'label' => '状态', 'type' => 'enum', 'enum' => ['合格', '不合格']]],
            'logic' => ['mode' => 'prompt', 'system' => self::SECRET, 'template' => self::SECRET.'{{photo}}', 'examples' => [['in' => self::SECRET]]],
        ];
        $tool = AiTool::query()->create([
            'company_id' => 7, 'key' => 'k'.random_int(1, 1_000_000), 'name' => '灭火器检查', 'status' => 'published', 'version' => 1,
            'draft' => $def, 'source' => $source, 'created_by' => 42,
        ]);
        AiToolVersion::query()->create(['tool_id' => $tool->id, 'version' => 1, 'definition' => $def, 'published_by' => 42, 'published_at' => now()]);

        return $tool;
    }

    /** 响应体按 UTF-8 还原（Laravel 默认把中文转成 \uXXXX，直接搜原文会恒为「不包含」） */
    private function body($res): string
    {
        return json_encode($res->json(), JSON_UNESCAPED_UNICODE);
    }

    private function headers(): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => '42'];
    }

    public function test_market_tool_show_and_version_hide_prompt(): void
    {
        $t = $this->tool(AiTool::SOURCE_MARKET);

        $show = $this->getJson("/api/v1/ai/tools/{$t->id}", $this->headers())->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $this->body($show));
        $show->assertJsonPath('data.prompt_hidden', true)
            ->assertJsonPath('data.definition.logic', ['mode' => 'prompt'])
            ->assertJsonPath('data.inputs.0.key', 'photo')
            ->assertJsonPath('data.outputs.0.key', 'grade');
        $this->assertArrayNotHasKey('draft', $show->json('data'));

        $ver = $this->getJson("/api/v1/ai/tools/{$t->id}/versions/1", $this->headers())->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $this->body($ver));
        $ver->assertJsonPath('data.prompt_hidden', true)->assertJsonPath('data.definition.logic', ['mode' => 'prompt']);

        // 版本列表本来就只有元数据
        $this->assertStringNotContainsString(self::SECRET, $this->body($this->getJson("/api/v1/ai/tools/{$t->id}/versions", $this->headers())->assertOk()));
    }

    /** MKI：restore 把历史版本写回草稿后，回包同样不能带提示词（之前直接 present($model, true) 会带出 draft） */
    public function test_market_tool_restore_hides_prompt(): void
    {
        $t = $this->tool(AiTool::SOURCE_MARKET);

        $res = $this->postJson("/api/v1/ai/tools/{$t->id}/versions/1/restore", [], $this->headers())->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $this->body($res));
        $res->assertJsonPath('data.prompt_hidden', true);
        $this->assertArrayNotHasKey('draft', $res->json('data'));
    }

    public function test_own_tool_restore_still_returns_draft(): void
    {
        $t = $this->tool(AiTool::SOURCE_CUSTOM);

        $res = $this->postJson("/api/v1/ai/tools/{$t->id}/versions/1/restore", [], $this->headers())->assertOk();
        $this->assertStringContainsString(self::SECRET, $this->body($res));
        $this->assertArrayNotHasKey('prompt_hidden', $res->json('data'));
    }

    public function test_own_tool_still_shows_prompt(): void
    {
        $t = $this->tool(AiTool::SOURCE_CUSTOM);

        $show = $this->getJson("/api/v1/ai/tools/{$t->id}", $this->headers())->assertOk();
        $this->assertStringContainsString(self::SECRET, $this->body($show));
        $this->assertArrayNotHasKey('prompt_hidden', $show->json('data'));
        $this->assertStringContainsString(self::SECRET, $this->body($this->getJson("/api/v1/ai/tools/{$t->id}/versions/1", $this->headers())->assertOk()));
    }
}

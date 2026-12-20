<?php

namespace Tests\Feature;

use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Domain\Generation\SystemCardSummary;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 「AI 系统设置」卡片：名字取蓝图里的系统名而不是用户那句需求；overview 够前端画原型缩略；产品编辑可改名 / 简介 / 封面。
 */
class SystemsCardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['atomic.acl_enabled' => false]);
    }

    public function test_card_name_prefers_blueprint_app_name_over_intent_title(): void
    {
        $session = $this->publishedSession();

        $data = $this->getJson('/api/v1/ai/systems', $this->headers())->assertOk()->json('data');

        $this->assertCount(1, $data['managed']);
        $this->assertSame([], $data['generating']);
        $card = $data['managed'][0];
        $this->assertSame($session->id, $card['session_id']);
        $this->assertSame('安全生产管理系统', $card['name']);
        $this->assertSame('请帮我创建一套安全管理系统，针对GBT47911-2026标准规范', $card['title']);
        $this->assertSame(['summary' => null, 'cover' => null], $card['product']);
        $this->assertSame(2, $card['overview']['counts']['forms']);
        $this->assertSame(1, $card['overview']['counts']['dashboards']);
        $this->assertSame(['经营驾驶舱', '基础资料'], $card['overview']['groups']);
        $this->assertSame('安全生产驾驶舱', $card['overview']['dashboard']['name']);
        $this->assertSame(
            [['kind' => 'metric', 'x' => 0, 'y' => 0, 'w' => 15, 'h' => 12], ['kind' => 'bar', 'x' => 16, 'y' => 0, 'w' => 30, 'h' => 20]],
            $card['overview']['dashboard']['widgets'],
        );
    }

    public function test_product_edit_renames_and_sets_summary_and_cover(): void
    {
        $session = $this->publishedSession();
        $cover = 'data:image/png;base64,'.base64_encode('png-bytes');

        $this->putJson("/api/v1/ai/sessions/{$session->id}/product", [
            'name' => '安全生产管理平台',
            'summary' => '覆盖隐患、作业票、培训与应急的一体化安全管理。',
            'cover' => $cover,
        ], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.name', '安全生产管理平台')
            ->assertJsonPath('data.product.cover', $cover);

        $card = $this->getJson('/api/v1/ai/systems', $this->headers())->json('data.managed.0');
        $this->assertSame('安全生产管理平台', $card['name']);
        $this->assertSame('覆盖隐患、作业票、培训与应急的一体化安全管理。', $card['product']['summary']);
        $this->assertSame($cover, $card['product']['cover']);

        // 不带 cover 键：封面不动；cover=null：删掉
        $this->putJson("/api/v1/ai/sessions/{$session->id}/product", ['name' => '安全生产管理平台', 'summary' => null], $this->headers())->assertOk();
        $this->assertSame($cover, $this->getJson('/api/v1/ai/systems', $this->headers())->json('data.managed.0.product.cover'));
        $this->putJson("/api/v1/ai/sessions/{$session->id}/product", ['name' => '安全生产管理平台', 'summary' => null, 'cover' => null], $this->headers())->assertOk();
        $this->assertNull($this->getJson('/api/v1/ai/systems', $this->headers())->json('data.managed.0.product.cover'));

        // 非图片 data URL 拒绝
        $this->putJson("/api/v1/ai/sessions/{$session->id}/product", ['name' => 'x', 'summary' => null, 'cover' => 'data:text/html;base64,AAAA'], $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('code', 'COVER_INVALID');

        // 别家企业的会话碰不到
        $this->putJson("/api/v1/ai/sessions/{$session->id}/product", ['name' => 'x', 'summary' => null], ['X-Company-Id' => '2', 'X-User-Id' => '1'])
            ->assertStatus(404);
    }

    public function test_summary_tolerates_an_empty_blueprint(): void
    {
        $this->assertSame(
            ['app_name' => null, 'counts' => ['forms' => 0, 'dashboards' => 0, 'aggregate_pages' => 0, 'data_flows' => 0, 'approval_flows' => 0, 'print_templates' => 0], 'groups' => [], 'dashboard' => null],
            SystemCardSummary::summarize([]),
        );
    }

    private function publishedSession(): AiGenSession
    {
        $session = AiGenSession::query()->create([
            'company_id' => 1,
            'user_id' => 1,
            'mode' => SessionMode::Studio->value,
            'stage' => Stage::Precheck->value,
            'status' => SessionStatus::Active->value,
            'title' => '请帮我创建一套安全管理系统，针对GBT47911-2026标准规范',
            'intent_text' => '请帮我创建一套安全管理系统，针对GBT47911-2026标准规范',
            'target_system_app_id' => 2,
        ]);

        $bp = AiGenBlueprint::query()->create([
            'session_id' => $session->id,
            'stage' => Stage::Precheck->value,
            'version' => 1,
            'source' => 'test',
            'confirmed' => true,
            'blueprint_json' => [
                'app' => ['name' => '安全生产管理系统'],
                'forms' => [['key' => 'a'], ['key' => 'b']],
                'columns' => [
                    ['key' => 'grp_cockpit', 'name' => '经营驾驶舱', 'depth' => 0, 'node_type' => 'group', 'parent_key' => null],
                    ['key' => 'frm_cockpit', 'name' => '安全生产驾驶舱', 'depth' => 1, 'node_type' => 'dashboard', 'parent_key' => 'grp_cockpit'],
                    ['key' => 'grp_base', 'name' => '基础资料', 'depth' => 0, 'node_type' => 'group', 'parent_key' => null],
                ],
                'dashboards' => [[
                    'name' => '安全生产驾驶舱',
                    'widgets' => [
                        ['kind' => 'metric', 'position' => ['x' => 0, 'y' => 0, 'w' => 15, 'h' => 12]],
                        ['kind' => 'bar', 'position' => ['x' => 16, 'y' => 0, 'w' => 30, 'h' => 20]],
                    ],
                ]],
            ],
        ]);

        $session->published_blueprint_id = $bp->id;
        $session->save();

        return $session->fresh();
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['X-Company-Id' => '1', 'X-User-Id' => '1'];
    }
}

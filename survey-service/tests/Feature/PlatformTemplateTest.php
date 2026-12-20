<?php

namespace Tests\Feature;

use App\Models\Survey;
use App\Models\SurveyTemplate;
use Database\Seeders\TemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 平台后台 X5：问卷平台模板。平台企业 1 里「另存为模板」→ 平台后台「发布为平台模板」（is_platform）→ 别的企业能看能用、不能删改；
 * 下架后看不到。平台接口只给平台企业管理员，且网关口令强制。
 */
class PlatformTemplateTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'gw-test-token';

    private const PLATFORM_ADMIN = ['X-Company-Id' => '1', 'X-User-Id' => '10', 'X-User-Name' => 'padmin', 'X-Gateway-Internal-Token' => self::TOKEN];

    private const PLATFORM_MEMBER = ['X-Company-Id' => '1', 'X-User-Id' => '11', 'X-User-Name' => 'pm', 'X-Gateway-Internal-Token' => self::TOKEN];

    private const TENANT_ADMIN = ['X-Company-Id' => '2', 'X-User-Id' => '10', 'X-User-Name' => 'tadmin', 'X-Gateway-Internal-Token' => self::TOKEN];

    protected function setUp(): void
    {
        parent::setUp();
        config(['survey.gateway_token' => self::TOKEN]);
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/internal/admin-perm/effective')) {
                $uid = (int) ($request->data()['user_id'] ?? 0);

                return Http::response($uid === 10 ? ['permission_level' => 'admin', 'perm_keys' => ['survey']] : ['permission_level' => 'employee']);
            }

            return Http::response([], 404);
        });
        (new TemplateSeeder)->run();
    }

    private function platformTemplate(): int
    {
        $survey = $this->postJson('/api/v1/survey/surveys', ['title' => '入职满意度'], self::PLATFORM_ADMIN)->assertStatus(201)->json('data.id');

        return $this->postJson("/api/v1/survey/surveys/{$survey}/save-as-template", ['name' => '入职满意度模板', 'category' => 'hr'], self::PLATFORM_ADMIN)
            ->assertStatus(201)->json('data.id');
    }

    private function outboxActions(): array
    {
        if (! Schema::hasTable('jdy_log_outbox')) {
            return [];
        }

        return DB::table('jdy_log_outbox')->pluck('payload')->map(fn ($p) => json_decode((string) $p, true)['action'] ?? null)->filter()->values()->all();
    }

    public function test_admin_routes_require_platform_admin_and_gateway_token(): void
    {
        $this->getJson('/api/v1/survey/admin/templates', self::TENANT_ADMIN)->assertStatus(403);
        $this->getJson('/api/v1/survey/admin/templates', self::PLATFORM_MEMBER)->assertStatus(403);
        $noToken = self::PLATFORM_ADMIN;
        unset($noToken['X-Gateway-Internal-Token']);
        $this->getJson('/api/v1/survey/admin/templates', $noToken)->assertStatus(401);
        $this->getJson('/api/v1/survey/admin/templates', ['X-Gateway-Internal-Token' => 'wrong'] + self::PLATFORM_ADMIN)->assertStatus(401);
        config(['survey.gateway_token' => '']);
        $this->getJson('/api/v1/survey/admin/templates', self::PLATFORM_ADMIN)->assertStatus(401);
        config(['survey.gateway_token' => self::TOKEN]);
        $this->getJson('/api/v1/survey/admin/templates', self::PLATFORM_ADMIN)->assertOk();
    }

    public function test_publish_flow_makes_template_visible_to_all_companies(): void
    {
        $tid = $this->platformTemplate();
        $builtinCount = SurveyTemplate::query()->where('company_id', 0)->count();

        // 发布前：企业 2 看不到
        $this->assertNotContains($tid, array_column($this->getJson('/api/v1/survey/templates', self::TENANT_ADMIN)->json('data'), 'id'));
        $this->getJson("/api/v1/survey/templates/{$tid}", self::TENANT_ADMIN)->assertStatus(404);

        $admin = $this->getJson('/api/v1/survey/admin/templates', self::PLATFORM_ADMIN)->assertOk()->json('data');
        $this->assertCount($builtinCount + 1, $admin);
        $this->assertFalse(collect($admin)->firstWhere('id', $tid)['is_platform']);

        // L2：要二次确认和原因
        $this->postJson("/api/v1/survey/admin/templates/{$tid}/publish", [], self::PLATFORM_ADMIN)->assertStatus(422)->assertJson(['code' => 'CONFIRM_REQUIRED']);
        $this->postJson("/api/v1/survey/admin/templates/{$tid}/publish", ['confirm' => true, 'reason' => 'x'], self::PLATFORM_ADMIN)->assertStatus(422);
        $this->postJson("/api/v1/survey/admin/templates/{$tid}/publish", ['confirm' => true, 'reason' => '给所有企业用'], self::PLATFORM_ADMIN)
            ->assertOk()->assertJson(['data' => ['is_platform' => true, 'published_by' => 10]]);
        $this->postJson("/api/v1/survey/admin/templates/{$tid}/publish", ['confirm' => true, 'reason' => '再发'], self::PLATFORM_ADMIN)->assertStatus(409);

        // 企业 2：能看到（只读），能用它建问卷，不能删
        $list = collect($this->getJson('/api/v1/survey/templates', self::TENANT_ADMIN)->json('data'));
        $mine = $list->firstWhere('id', $tid);
        $this->assertNotNull($mine);
        $this->assertTrue($mine['builtin']);
        $this->assertTrue($mine['platform']);
        $this->assertFalse($mine['can_delete']);
        $this->getJson("/api/v1/survey/templates/{$tid}", self::TENANT_ADMIN)->assertOk();
        $sid = $this->postJson("/api/v1/survey/templates/{$tid}/use", ['title' => '我们的满意度'], self::TENANT_ADMIN)->assertStatus(201)->json('data.id');
        $this->assertSame(2, Survey::query()->find($sid)->company_id);
        $this->assertSame(1, SurveyTemplate::query()->find($tid)->use_count);
        $this->deleteJson("/api/v1/survey/templates/{$tid}", [], self::TENANT_ADMIN)->assertStatus(403);
        // 企业 2 的管理员也改不了、发不了
        $this->patchJson("/api/v1/survey/admin/templates/{$tid}", ['name' => 'x'], self::TENANT_ADMIN)->assertStatus(403);

        // 平台企业自己：发布中不能删（先下架）
        $own = collect($this->getJson('/api/v1/survey/templates', self::PLATFORM_ADMIN)->json('data'))->firstWhere('id', $tid);
        $this->assertFalse($own['builtin']);
        $this->assertFalse($own['can_delete']);
        $this->deleteJson("/api/v1/survey/templates/{$tid}", [], self::PLATFORM_ADMIN)->assertStatus(409);

        // 改名（L1）
        $this->patchJson("/api/v1/survey/admin/templates/{$tid}", ['name' => '入职满意度（平台）', 'category' => ''], self::PLATFORM_ADMIN)
            ->assertOk()->assertJson(['data' => ['name' => '入职满意度（平台）', 'category' => 'custom']]);

        // 下架：企业 2 看不到了，已建的问卷不受影响
        $this->postJson("/api/v1/survey/admin/templates/{$tid}/unpublish", ['confirm' => true, 'reason' => '内容过时'], self::PLATFORM_ADMIN)->assertOk()->assertJson(['data' => ['is_platform' => false]]);
        $this->assertNotContains($tid, array_column($this->getJson('/api/v1/survey/templates', self::TENANT_ADMIN)->json('data'), 'id'));
        $this->postJson("/api/v1/survey/templates/{$tid}/use", [], self::TENANT_ADMIN)->assertStatus(404);
        $this->assertNotNull(Survey::query()->find($sid));
        $this->deleteJson("/api/v1/survey/templates/{$tid}", [], self::PLATFORM_ADMIN)->assertOk();

        foreach (['survey.template.publish', 'survey.template.update', 'survey.template.unpublish'] as $a) {
            $this->assertContains($a, $this->outboxActions());
        }
    }

    public function test_builtin_and_foreign_templates_cannot_be_published_here(): void
    {
        $builtin = SurveyTemplate::query()->where('company_id', 0)->value('id');
        $this->getJson("/api/v1/survey/admin/templates/{$builtin}", self::PLATFORM_ADMIN)->assertOk()->assertJson(['data' => ['builtin' => true]]);
        $this->postJson("/api/v1/survey/admin/templates/{$builtin}/publish", ['confirm' => true, 'reason' => '发布内置'], self::PLATFORM_ADMIN)->assertStatus(404);
        $this->patchJson("/api/v1/survey/admin/templates/{$builtin}", ['name' => 'x'], self::PLATFORM_ADMIN)->assertStatus(404);

        // 企业 2 自己的模板：平台不能替它发布
        $sid = $this->postJson('/api/v1/survey/surveys', ['title' => '企业问卷'], self::TENANT_ADMIN)->json('data.id');
        $tid = $this->postJson("/api/v1/survey/surveys/{$sid}/save-as-template", ['name' => '企业模板'], self::TENANT_ADMIN)->json('data.id');
        $this->postJson("/api/v1/survey/admin/templates/{$tid}/publish", ['confirm' => true, 'reason' => '越权'], self::PLATFORM_ADMIN)->assertStatus(404);
        $this->assertFalse(SurveyTemplate::query()->find($tid)->is_platform);
    }
}

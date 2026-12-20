<?php

namespace Tests\Feature;

use App\Docgen\Tenancy\CompanyContext;
use App\Models\DgLink;
use App\Models\DgRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\FakePlatform;
use Tests\TestCase;

/**
 * S06-6：改生成规则、作废关联，要有表单设计维护权限，而且牵涉到的每个系统都在搭建范围里。
 * 企业 1 的人：1 超级管理员；5 管理员，有维护权限，只管系统 4；6 管理员，管系统 4 但没有维护权限；7 管理员，有维护权限，管 4 和 5；2 普通成员。
 */
class BuildScopeTest extends TestCase
{
    use RefreshDatabase;

    private FakePlatform $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platform = new FakePlatform;
        $this->platform->systems = [4, 5];
        $this->platform->levels[1] += [5 => 'admin', 6 => 'admin', 7 => 'admin'];
        $this->platform->maintain[1] = [5 => 'edit', 6 => 'none', 7 => 'edit'];
        $this->platform->designable[1] = [5 => [4], 6 => [4], 7 => [4, 5]];
        $this->platform->install();
    }

    private function api(string $method, string $uri, array $data = [], int $user = 1): TestResponse
    {
        return $this->json($method, '/api/v1/docgen'.$uri, $data, [
            'X-Docgen-Gateway-Token' => FakePlatform::TOKEN, 'X-Company-Id' => '1', 'X-User-Id' => (string) $user,
        ]);
    }

    /** 超级管理员建一条规则；$cross = 目标在系统 5 */
    private function rule(bool $cross): int
    {
        return (int) $this->api('POST', '/rules', FakePlatform::ruleInput($cross ? ['target_system_id' => 5] : []))->assertCreated()->json('rule.id');
    }

    private function ruleStatus(int $id): string
    {
        app(CompanyContext::class)->set(1);

        return (string) DgRule::withTrashed()->find($id)?->status.(DgRule::query()->find($id) === null ? ':deleted' : '');
    }

    private function link(int $dstSystem, int $rule = 1): int
    {
        app(CompanyContext::class)->set(1);

        return (int) DgLink::query()->create([
            'rule_id' => $rule, 'link_key' => uniqid('k', true), 'job_id' => 1, 'item_id' => 1, 'created_by' => 1, 'src_system_id' => 4, 'src_column_id' => 188, 'src_record_id' => str_repeat('a', 24), 'src_row_hash' => 'h',
            'dst_system_id' => $dstSystem, 'dst_column_id' => 185, 'dst_definition_id' => 200, 'dst_record_id' => str_repeat('b', 24), 'status' => DgLink::STATUS_ACTIVE,
        ])->id;
    }

    /** 旧代码会失败：没有维护权限也能全部操作 */
    public function test_admin_without_maintain_cannot_touch_rules(): void
    {
        $id = $this->rule(false);
        $this->api('POST', '/rules', FakePlatform::ruleInput(), 6)->assertStatus(403)->assertJsonPath('code', 'DOCGEN_NO_MAINTAIN');
        $this->api('PUT', "/rules/{$id}", FakePlatform::ruleInput(['name' => '改名']), 6)->assertStatus(403);
        $this->api('POST', "/rules/{$id}/enable", [], 6)->assertStatus(403);
        $this->assertSame('draft', $this->ruleStatus($id));
        $this->api('POST', "/rules/{$id}/enable")->assertOk();
        $this->api('POST', "/rules/{$id}/disable", [], 6)->assertStatus(403);
        $this->api('DELETE', "/rules/{$id}", [], 6)->assertStatus(403);
        $this->assertSame('enabled', $this->ruleStatus($id));
        $this->assertSame(1, DgRule::acrossCompanies()->count());
    }

    /** 旧代码会失败：只管系统 4 的人停掉、删掉牵涉系统 5 的规则 */
    public function test_every_system_must_be_in_scope(): void
    {
        $id = $this->rule(true);
        $cross = FakePlatform::ruleInput(['target_system_id' => 5]);
        $this->api('POST', '/rules', $cross, 5)->assertStatus(403)->assertJsonPath('code', 'DOCGEN_OUT_OF_SCOPE');
        $this->api('PUT', "/rules/{$id}", $cross, 5)->assertStatus(403);
        // 想把牵涉系统 5 的规则改成只牵涉系统 4：改之前那份也要核对
        $this->api('PUT', "/rules/{$id}", FakePlatform::ruleInput(), 5)->assertStatus(403);
        $this->api('POST', "/rules/{$id}/enable", [], 5)->assertStatus(403);
        $this->api('POST', "/rules/{$id}/enable", [], 7)->assertOk();
        $this->api('POST', "/rules/{$id}/disable", [], 5)->assertStatus(403);
        $this->api('DELETE', "/rules/{$id}", [], 5)->assertStatus(403);
        $this->assertSame('enabled', $this->ruleStatus($id));
        $this->api('POST', "/rules/{$id}/disable", [], 7)->assertOk();
        $this->api('DELETE', "/rules/{$id}", [], 7)->assertOk();
    }

    /** 旧代码会失败：匹配用的表、回写到的上游单据也算牵涉到的系统 */
    public function test_systems_inside_the_config_count(): void
    {
        $lookup = FakePlatform::reportToDispatch();
        $lookup['config']['lookups'][0]['system_id'] = 5;
        $id = (int) $this->api('POST', '/rules', $lookup)->assertCreated()->json('rule.id');
        $this->api('DELETE', "/rules/{$id}", [], 5)->assertStatus(403)->assertJsonPath('code', 'DOCGEN_OUT_OF_SCOPE');
        $this->api('POST', '/rules', $lookup, 5)->assertStatus(403);

        $back = FakePlatform::ruleInput();
        $back['config']['writebacks'] = [['on' => 'generated', 'to' => ['kind' => 'ancestor', 'system_id' => 5, 'column_id' => 190], 'sets' => []]];
        $this->api('POST', '/rules', $back, 5)->assertStatus(403)->assertJsonPath('code', 'DOCGEN_OUT_OF_SCOPE');
    }

    public function test_admin_with_scope_and_maintain_works_as_before(): void
    {
        $id = (int) $this->api('POST', '/rules', FakePlatform::ruleInput(), 5)->assertCreated()->json('rule.id');
        $this->api('PUT', "/rules/{$id}", FakePlatform::ruleInput(['name' => '改名']), 5)->assertOk();
        $this->api('POST', "/rules/{$id}/enable", [], 5)->assertOk();
        $this->api('POST', "/rules/{$id}/disable", [], 5)->assertOk();
        $this->api('DELETE', "/rules/{$id}", [], 5)->assertOk();
        $this->assertSame('disabled:deleted', $this->ruleStatus($id));
        // 普通成员照旧进不来；少填了来源目标的，照旧由校验去说缺什么
        $this->api('POST', '/rules', FakePlatform::ruleInput(), 2)->assertStatus(403)->assertJsonPath('code', 'DOCGEN_ADMIN_ONLY');
        $this->api('POST', '/rules', ['name' => 'x'], 5)->assertStatus(422);
        $this->api('POST', '/rules', ['config' => ['lookups' => 'x', 'writebacks' => [['to' => 'y']]], 'source_system_id' => ['a']], 5)->assertStatus(422);
    }

    /** 系统被删掉以后，留下的规则超级管理员还能停、能删 */
    public function test_super_admin_can_clean_up_rules_of_a_deleted_system(): void
    {
        $id = $this->rule(true);
        $this->platform->designable[1][1] = [4];
        $this->api('POST', "/rules/{$id}/disable")->assertOk();
        $this->api('DELETE', "/rules/{$id}")->assertOk();
    }

    /** 旧代码会失败：作废关联两头都要管得着 */
    public function test_void_link_needs_both_systems(): void
    {
        $same = $this->link(4);
        $cross = $this->link(5);
        $this->api('POST', "/links/{$same}/void", [], 6)->assertStatus(403)->assertJsonPath('code', 'DOCGEN_NO_MAINTAIN');
        $this->api('POST', "/links/{$cross}/void", [], 5)->assertStatus(403)->assertJsonPath('code', 'DOCGEN_OUT_OF_SCOPE');
        $this->assertSame(2, DgLink::acrossCompanies()->where('status', 'active')->count());
        $this->api('POST', "/links/{$same}/void", [], 5)->assertOk();
        $this->api('POST', "/links/{$cross}/void", [], 7)->assertOk();
        $this->api('POST', '/links/99999/void', [], 5)->assertStatus(404);
    }

    /** 平台问不到：不放行，也不说成没权限 */
    public function test_platform_down_is_not_a_pass(): void
    {
        $id = $this->rule(false);
        $this->platform->maintain[1][5] = 'down';
        $this->api('DELETE', "/rules/{$id}", [], 5)->assertStatus(503)->assertJsonPath('code', 'DOCGEN_UNAVAILABLE');
        $this->platform->maintain[1][5] = 'edit';
        $this->platform->designable[1][5] = 'down';
        $this->api('DELETE', "/rules/{$id}", [], 5)->assertStatus(503);
        $this->platform->designable[1][5] = null;   // 平台回 403：一个系统都不管
        $this->api('DELETE', "/rules/{$id}", [], 5)->assertStatus(403);
        $this->assertSame('draft', $this->ruleStatus($id));
    }

    public function test_void_button_is_only_offered_when_allowed(): void
    {
        $this->platform->addSnap(1, str_repeat('a', 24), 1, []);
        app(CompanyContext::class)->set(1);
        $rule = DgRule::query()->create(['name' => 'r', 'status' => 'disabled', 'version' => 1, 'source_system_id' => 4, 'source_column_id' => 188, 'source_definition_id' => 201,
            'target_system_id' => 4, 'target_column_id' => 185, 'target_definition_id' => 200, 'split_mode' => 'record', 'config' => [], 'created_by' => 1, 'updated_by' => 1]);
        $this->link(4, (int) $rule->id);
        $uri = '/links?system_id=4&column_id=188&record_id='.str_repeat('a', 24);
        $this->platform->access[1][6] = $this->platform->access[1][5] = $this->platform->access[1][1];
        $this->api('GET', $uri)->assertOk()->assertJsonPath('can_void', true);
        $this->api('GET', $uri, [], 5)->assertOk()->assertJsonPath('can_void', true);
        $this->api('GET', $uri, [], 6)->assertOk()->assertJsonPath('can_void', false);
    }
}

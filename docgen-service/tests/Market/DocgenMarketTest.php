<?php

namespace Tests\Market;

use App\Docgen\Tenancy\CompanyContext;
use App\Models\DgRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\FakePlatform;
use Tests\TestCase;

/**
 * 应用市场内部口（jdy2-market: MG）：口令、企业头、跨企业、导出占位、导入幂等、启用校验、停用→启用精确还原、删除、rule→系统解析。
 * 口令都是只在测试里用的假值。跑法：vendor/bin/phpunit tests/Market
 */
class DocgenMarketTest extends TestCase
{
    use RefreshDatabase;

    private const MK = 'test-market-token';

    private const GW = 'test-gateway-token';

    private FakePlatform $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platform = new FakePlatform;
        $this->platform->install();
        config(['docgen.market_token' => self::MK, 'docgen.gateway_token' => self::GW]);
    }

    private function m(string $method, string $uri, array $data = [], int $company = 1, int $user = 1, array $headers = []): TestResponse
    {
        return $this->json($method, '/api/v1/internal/market/docgen'.$uri, $data, $headers + [
            'X-Market-Internal-Token' => self::MK, 'X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user,
            'X-Service-Name' => 'installer-service',
        ]);
    }

    /** 直接写一条规则（不经平台校验），用来造各种状态 */
    private function rule(int $company, string $status, array $config = [], int $src = 188, int $dst = 185): int
    {
        return app(CompanyContext::class)->run($company, fn () => (int) DgRule::query()->create([
            'name' => "规则-$status", 'status' => $status, 'version' => 1,
            'source_system_id' => 4, 'source_column_id' => $src, 'source_definition_id' => 201,
            'target_system_id' => 4, 'target_column_id' => $dst, 'target_definition_id' => 200,
            'split_mode' => 'row', 'source_subform_id' => 'hazards',
            'config' => $config + ['actor' => ['mode' => 'trigger', 'user_id' => 0, 'field' => null]],
            'created_by' => 1, 'updated_by' => 1,
        ])->id);
    }

    private function ruleStatus(int $company, int $id): ?string
    {
        return app(CompanyContext::class)->run($company, fn () => DgRule::query()->find($id)?->status);
    }

    private function pkgRule(string $key, array $over = []): array
    {
        $in = FakePlatform::ruleInput();

        return array_replace_recursive($in, ['key' => $key, 'source_definition_id' => 201, 'target_definition_id' => 200], $over);
    }

    public function test_token_and_company_header_rules(): void
    {
        $this->json('GET', '/api/v1/internal/market/docgen/rules?ids=1', [], ['X-Company-Id' => '1'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->m('GET', '/rules?ids=1', [], 1, 1, ['X-Market-Internal-Token' => 'wrong'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        // 浏览器那把入站口令进不了写口
        $this->json('POST', '/api/v1/internal/market/docgen/rules/suspend', ['ids' => [1]], ['X-Docgen-Gateway-Token' => self::GW, 'X-Company-Id' => '1'])
            ->assertStatus(403);
        $this->m('GET', '/rules?ids=1', [], 0)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->json('GET', '/api/v1/internal/market/docgen/rules?ids=1', [], ['X-Market-Internal-Token' => self::MK])->assertStatus(422);
        // 经反代进来的当不存在
        $this->m('GET', '/rules?ids=1', [], 1, 1, ['X-Forwarded-For' => '1.2.3.4'])->assertStatus(404);
        $this->m('GET', '/rules?ids=1', [], 1, 1, ['X-Real-IP' => '1.2.3.4'])->assertStatus(404);
        // 服务端没配口令：带什么都 403
        config(['docgen.market_token' => '']);
        $this->m('GET', '/rules?ids=1')->assertStatus(403)->assertJsonPath('code', 'MARKET_TOKEN_NOT_CONFIGURED');
        $this->m('GET', '/rules?ids=1', [], 1, 1, ['X-Market-Internal-Token' => ''])->assertStatus(403);
    }

    public function test_export_replaces_members_and_lists_refs_without_company_info(): void
    {
        $id = $this->rule(1, 'enabled', [
            'actor' => ['mode' => 'member', 'user_id' => 7, 'field' => null],
            'writebacks' => [['key' => 'w1', 'on' => 'approved', 'to' => ['kind' => 'ancestor', 'system_id' => 4, 'column_id' => 188, 'reach' => 'nearest'], 'sets' => []]],
            '_market' => ['pkg_key' => 'x', 'idem' => 'y'],
        ]);
        $other = $this->rule(1, 'draft', ['actor' => ['mode' => 'member', 'user_id' => 7, 'field' => null]], 190, 191);
        $b = $this->rule(2, 'enabled');

        $r = $this->m('GET', "/rules?ids=$id,$other,$b")->assertOk()->assertJsonPath('code', 'OK');
        $rules = $r->json('data.rules');
        $this->assertCount(2, $rules);   // 企业 2 的那条当不存在
        $this->assertSame([$b], $r->json('data.missing'));
        $this->assertSame('role:docgen_m1', $rules[0]['config']['actor']['user_id']);
        $this->assertSame('role:docgen_m1', $rules[1]['config']['actor']['user_id']);   // 同一个人同一个占位
        $this->assertArrayNotHasKey('_market', $rules[0]['config']);
        $this->assertSame(4, $rules[0]['source_system_id']);   // 系统 / 栏目号原样，kit 改写
        $this->assertContains(['path' => 'config.writebacks.0.to.system_id', 'kind' => 'sys'], $rules[0]['refs']);
        $ph = $r->json('data.placeholders');
        $this->assertSame('role:docgen_m1', $ph[0]['ref']);
        $this->assertCount(2, $ph[0]['used_in']);
        $json = json_encode($r->json('data'));
        foreach (['company_id', 'created_by', 'updated_by', '"user_id":7'] as $leak) {
            $this->assertStringNotContainsString($leak, $json);
        }
        // 按系统导出
        $this->assertCount(2, $this->m('GET', '/rules?system_id=4')->assertOk()->json('data.rules'));
        $this->m('GET', '/rules')->assertStatus(422);
    }

    public function test_import_is_draft_idempotent_and_needs_bindings(): void
    {
        $body = ['rules' => [
            $this->pkgRule('rule:a', ['config' => ['actor' => ['mode' => 'member', 'user_id' => 'role:docgen_m1']]]),
            $this->pkgRule('rule:b', ['source_column_id' => 190, 'target_column_id' => 191]),
        ], 'idempotency_key' => 'ins-1'];

        $this->m('POST', '/rules/import', $body)->assertStatus(422)
            ->assertJsonPath('data.missing_bindings', ['role:docgen_m1']);
        // 包里出现真实成员号：拒绝
        $bad = $body;
        $bad['rules'][0]['config']['actor']['user_id'] = 5;
        $this->m('POST', '/rules/import', $bad + ['bindings' => []])->assertStatus(422);

        $body['bindings'] = ['role:docgen_m1' => 3];
        $r = $this->m('POST', '/rules/import', $body)->assertStatus(201);
        $map = $r->json('data.map');
        $this->assertSame(['rule:a', 'rule:b'], array_keys($map));
        $this->assertSame('draft', $this->ruleStatus(1, $map['rule:a']));
        $rule = app(CompanyContext::class)->run(1, fn () => DgRule::query()->find($map['rule:a']));
        $this->assertSame(3, $rule->config['actor']['user_id']);
        $this->assertSame(1, (int) $rule->company_id);

        // 同一个幂等键：同一个 map，不多建
        $again = $this->m('POST', '/rules/import', $body)->assertOk();
        $this->assertSame($map, $again->json('data.map'));
        $this->assertTrue($again->json('data.duplicate'));
        $this->assertSame(2, app(CompanyContext::class)->run(1, fn () => DgRule::query()->count()));
        // 别的企业用同一个键：各算各的，规则落在自己企业
        $r2 = $this->m('POST', '/rules/import', $body, 2, 9)->assertStatus(201);
        $this->assertNotSame($map, $r2->json('data.map'));
        $this->assertSame(2, app(CompanyContext::class)->run(2, fn () => DgRule::query()->count()));
    }

    public function test_enable_runs_full_validation_and_keeps_market_marker(): void
    {
        $map = $this->m('POST', '/rules/import', ['rules' => [$this->pkgRule('rule:a')], 'idempotency_key' => 'k'])->assertStatus(201)->json('data.map');
        $id = $map['rule:a'];
        $this->m('POST', '/rules/enable', ['ids' => [$id]], 1, 0)->assertStatus(422);   // 没有操作人不能校验
        $r = $this->m('POST', '/rules/enable', ['ids' => [$id, 99999]])->assertOk();
        $this->assertSame($id, $r->json('data.enabled.0.id'));
        $this->assertSame(99999, $r->json('data.failed.0.id'));
        $this->assertSame('enabled', $this->ruleStatus(1, $id));
        $rule = app(CompanyContext::class)->run(1, fn () => DgRule::query()->find($id));
        $this->assertSame('rule:a', $rule->config['_market']['pkg_key']);
        // 启用以后再重试导入：还是同一个 map
        $this->assertSame($map, $this->m('POST', '/rules/import', ['rules' => [$this->pkgRule('rule:a')], 'idempotency_key' => 'k'])->json('data.map'));
    }

    public function test_suspend_then_resume_restores_exactly(): void
    {
        $on = $this->rule(1, 'enabled', ['auto' => ['enabled' => true, 'on' => 'approved'], 'actor' => ['mode' => 'member', 'user_id' => 1, 'field' => null]]);
        $off = $this->rule(1, 'disabled', [], 190, 191);
        $draft = $this->rule(1, 'draft', [], 191, 192);

        $s = $this->m('POST', '/rules/suspend', ['ids' => [$on, $off, $draft, 424242]])->assertOk();
        $prev = collect($s->json('data.suspended'))->pluck('prev_state', 'id')->all();
        $this->assertSame([$on => 'enabled', $off => 'disabled', $draft => 'draft'], $prev);
        $this->assertSame([424242], $s->json('data.missing'));
        $this->assertSame('disabled', $this->ruleStatus(1, $on));
        $this->assertNull(app(CompanyContext::class)->run(1, fn () => DgRule::query()->find($on)->auto_since));

        // 重复停用：回第一次的原状态
        $again = $this->m('POST', '/rules/suspend', ['ids' => [$on]])->assertOk();
        $this->assertSame('enabled', $again->json('data.suspended.0.prev_state'));

        $items = array_map(fn ($id) => ['id' => $id, 'prev_state' => $prev[$id]], [$on, $off, $draft]);
        $r = $this->m('POST', '/rules/resume', ['items' => $items])->assertOk();
        $this->assertSame([$on], $r->json('data.resumed'));
        $this->assertSame('enabled', $this->ruleStatus(1, $on));
        $this->assertSame('disabled', $this->ruleStatus(1, $off));   // 原来就停着的不被打开
        $this->assertSame('draft', $this->ruleStatus(1, $draft));
        $rule = app(CompanyContext::class)->run(1, fn () => DgRule::query()->find($on));
        $this->assertNotNull($rule->auto_since);
        $this->assertArrayNotHasKey('_market_suspend', $rule->config);
        // 幂等
        $this->assertSame([$on], $this->m('POST', '/rules/resume', ['items' => $items])->json('data.resumed'));
    }

    public function test_resume_does_not_reopen_rule_admin_touched_or_without_market_marker(): void
    {
        $id = $this->rule(1, 'disabled');
        // 不是市场停的（没有记号）：即使调用方说原来是 enabled 也不动
        $r = $this->m('POST', '/rules/resume', ['items' => [['id' => $id, 'prev_state' => 'enabled']]])->assertOk();
        $this->assertSame('not_suspended_by_market', $r->json('data.skipped.0.reason'));
        $this->assertSame('disabled', $this->ruleStatus(1, $id));
        // 只给 ids：按记号里的 prev_state
        $on = $this->rule(1, 'enabled', [], 190, 191);
        $this->m('POST', '/rules/suspend', ['ids' => [$on]])->assertOk();
        $this->assertSame([$on], $this->m('POST', '/rules/resume', ['ids' => [$on]])->json('data.resumed'));
    }

    public function test_cross_company_cannot_touch_other_rules(): void
    {
        $a = $this->rule(1, 'enabled');
        $s = $this->m('POST', '/rules/suspend', ['ids' => [$a]], 2, 9)->assertOk();
        $this->assertSame([], $s->json('data.suspended'));
        $this->assertSame('enabled', $this->ruleStatus(1, $a));
        $this->m('POST', '/rules/delete', ['ids' => [$a]], 2, 9)->assertOk()->assertJsonPath('data.deleted', []);
        $this->assertSame('enabled', $this->ruleStatus(1, $a));
        $this->m('GET', "/rules/$a/system", [], 2)->assertStatus(404);
        $this->m('POST', '/rules/enable', ['ids' => [$a]], 2, 9)->assertOk()->assertJsonPath('data.enabled', []);
        // 请求体里的企业号不起作用
        $this->m('POST', '/rules/suspend', ['ids' => [$a], 'company_id' => 1], 2, 9)->assertOk();
        $this->assertSame('enabled', $this->ruleStatus(1, $a));
    }

    public function test_delete_only_given_ids_and_is_repeatable(): void
    {
        $a = $this->rule(1, 'enabled');
        $b = $this->rule(1, 'enabled', [], 190, 191);
        $this->m('POST', '/rules/delete', ['ids' => [$a]])->assertOk()->assertJsonPath('data.deleted', [$a]);
        $this->assertNull($this->ruleStatus(1, $a));
        $this->assertSame('enabled', $this->ruleStatus(1, $b));
        $this->m('POST', '/rules/delete', ['ids' => [$a]])->assertOk()->assertJsonPath('data.missing', [$a]);
    }

    public function test_rule_system_resolver_accepts_gateway_token(): void
    {
        $a = $this->rule(1, 'enabled', [], 188, 185);
        $this->m('GET', "/rules/$a/system")->assertOk()
            ->assertJsonPath('data.source_system_id', 4)->assertJsonPath('data.target_system_id', 4)->assertJsonPath('data.rule_id', $a);
        $this->json('GET', "/api/v1/internal/market/docgen/rules/$a/system", [], ['X-Docgen-Gateway-Token' => self::GW, 'X-Company-Id' => '1'])->assertOk();
        $this->json('GET', "/api/v1/internal/market/docgen/rules/$a/system", [], ['X-Docgen-Gateway-Token' => 'bad', 'X-Company-Id' => '1'])->assertStatus(403);
        // 删掉的规则也解析（已有任务 / 关系还会引用它）
        $this->m('POST', '/rules/delete', ['ids' => [$a]])->assertOk();
        $this->m('GET', "/resolve?kind=rule&id=$a")->assertOk()->assertJsonPath('data.source_system_id', 4);
        $this->m('GET', '/resolve?kind=link&id=1')->assertStatus(404);
        $this->m('GET', '/resolve?kind=bogus&id=1')->assertStatus(422);
    }

    /** kit DocgenPort 对齐：listRules(raw) → createRule → setEnabled(true/false) → deleteRule，回环后原始数据一致 */
    public function test_raw_mode_matches_kit_docgen_port(): void
    {
        $src = $this->rule(1, 'enabled', ['actor' => ['mode' => 'member', 'user_id' => 3, 'field' => null], '_market_suspend' => ['prev_state' => 'enabled']]);
        $this->rule(2, 'enabled');
        $r = $this->m('GET', '/rules?system_id=4&raw=1')->assertOk();
        $rows = $r->json('data.rules');
        $this->assertCount(1, $rows);   // 只有本企业
        $row = $rows[0];
        $this->assertSame($src, $row['id']);
        $this->assertSame('enabled', $row['status']);
        $this->assertSame(3, $row['config']['actor']['user_id']);   // 原始模式不换占位
        $this->assertSame(201, $row['source_definition_id']);
        $this->assertArrayNotHasKey('_market_suspend', $row['config']);
        $this->assertArrayNotHasKey('company_id', $row);

        // kit 的 createRule 传「原始行去掉 id/status/version 等」
        $rule = array_diff_key($row, array_flip(['id', 'status', 'version']));
        $rule['config']['actor']['user_id'] = 2;   // 已映射成目标企业的真实成员号
        $c = $this->m('POST', '/rules/create', ['rule' => $rule, 'idempotency_key' => 'k1'], 2, 9)->assertStatus(201);
        $id = $c->json('data.id');
        $this->assertSame('draft', $this->ruleStatus(2, $id));
        $this->assertSame($id, $this->m('POST', '/rules/create', ['rule' => $rule, 'idempotency_key' => 'k1'], 2, 9)->assertOk()->json('data.id'));
        $bad = $rule;
        $bad['config']['actor']['user_id'] = 'role:x';
        $this->m('POST', '/rules/create', ['rule' => $bad], 2, 9)->assertStatus(422);

        // setEnabled(true) 走完整校验；setEnabled(false) 和管理员停用一样，并清掉市场停用记号
        $mine = $this->m('POST', '/rules/import', ['rules' => [$this->pkgRule('rule:a')], 'raw' => true])->assertStatus(201)->json('data.map.rule:a');
        $this->m('POST', '/rules/set-enabled', ['id' => $mine, 'enabled' => true], 1, 0)->assertStatus(422);
        $this->m('POST', '/rules/set-enabled', ['id' => $mine, 'enabled' => true])->assertOk()->assertJsonPath('data.status', 'enabled');
        $this->m('POST', '/rules/suspend', ['ids' => [$mine]])->assertOk();
        $this->m('POST', '/rules/set-enabled', ['id' => $mine, 'enabled' => false])->assertOk()->assertJsonPath('data.status', 'disabled');
        $r = $this->m('POST', '/rules/resume', ['items' => [['id' => $mine, 'prev_state' => 'enabled']]])->assertOk();
        $this->assertSame('not_suspended_by_market', $r->json('data.skipped.0.reason'));
        $this->m('POST', '/rules/set-enabled', ['id' => 99999, 'enabled' => false])->assertStatus(404);
        $this->m('POST', '/rules/set-enabled', ['id' => $mine, 'enabled' => false], 2, 9)->assertStatus(404);   // 跨企业
        // deleteRule
        $this->m('POST', '/rules/delete', ['ids' => [$id]], 2, 9)->assertOk()->assertJsonPath('data.deleted', [$id]);
    }
}

<?php

namespace Tests\Feature;

use App\Support\Billing\BillingClient;
use App\Support\Billing\BillingDenied;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * R2：首次发布（BlueprintImporter::importDocRules）把单据生成规则写进 docgen-service。
 * 成功 = 建草稿再启用、记进地址簿；docgen 没配 / 套餐不够 / 不是企业管理员 / 连不上 / 规则还没配上 → 跳过这一步并说明，系统照常建好；
 * 放弃发布（回滚）时规则在删应用之前删掉（docgen 不跟着应用一起删）。平台全部 Http::fake，桩的写法同 PublishAiImportEngineTest。
 */
class DocRuleImportTest extends TestCase
{
    private const RULE = 'dr_import_test';

    /** @var array<int, array{method: string, url: string, body: array}> */
    private array $calls = [];

    private int $nextColumn = 200;

    private int $nextDefinition = 300;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.self_url' => 'http://ai.stub', 'atomic.internal_token' => 'test-internal-token',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.print_url' => 'http://print.stub',
            'atomic.workflow_url' => 'http://workflow.stub',
            'atomic.data_factory_url' => 'http://datafactory.stub',
            'atomic.data_factory_app_id' => 1,
            'atomic.docgen_url' => 'http://docgen.stub',
            'atomic.docgen_token' => 'test-docgen-token',
            'billing.enabled' => false,
        ]);
    }

    public function test_a_rule_is_created_then_enabled_and_lands_in_the_id_map(): void
    {
        $this->fakePlatform();

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();
        $this->assertSame('succeeded', $finish['status'], json_encode($finish, JSON_UNESCAPED_UNICODE));

        $create = $this->bodiesFor('POST', 'http://docgen.stub/api/v1/docgen/rules');
        $this->assertCount(1, $create);
        $this->assertSame(100, $create[0]['source_system_id']);
        $this->assertSame([201, 202], [$create[0]['source_column_id'], $create[0]['target_column_id']], '用本趟刚建的两个栏目');
        $this->assertSame([['target' => 'fld_rec_no', 'source' => ['kind' => 'root', 'field' => 'fld_ins_no']]], $create[0]['config']['mappings']);

        $writes = $this->writeSequence();
        $this->assertContains('POST http://docgen.stub/api/v1/docgen/rules/900/enable', $writes);
        // 规则在两张表单的定义都存好之后才写
        $this->assertGreaterThan(
            max(array_keys($writes, 'POST http://forms.stub/api/v1/forms/designer/definitions', true)),
            array_search('POST http://docgen.stub/api/v1/docgen/rules', $writes, true),
        );
        $this->assertSame(['id' => 900, 'enabled' => true], $finish['id_map']['doc_rules'][self::RULE]);
        $this->assertContains('doc_rules', array_column($finish['progress']['steps'], 'key'));
    }

    public function test_enable_failure_is_reported_and_the_draft_is_remembered_for_resume(): void
    {
        $this->fakePlatform(overrides: static fn (ClientRequest $r): mixed => str_ends_with($r->url(), '/rules/900/enable')
            ? Http::response(['code' => 'DOCGEN_INVALID', 'message' => '必填字段还没有配来源'], 422)
            : null);

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();
        $this->assertSame('doc_rules', $finish['errors'][0]['step'] ?? null, json_encode($finish, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('必填字段还没有配来源', $finish['errors'][0]['message']);
        $this->assertSame(['id' => 900, 'enabled' => false], $finish['id_map']['doc_rules'][self::RULE], '建好的草稿记下来，续传时只启用、不再建一条');
        $this->assertNotSame('failed', $finish['status'], '规则没写上不拦整套系统');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function unavailableCases(): array
    {
        return [
            '没配 docgen' => ['unconfigured', '没接上'],
            '套餐不够' => ['plan', '套餐'],
            '不是企业管理员' => ['not_admin', '企业管理员'],
            '连不上' => ['down', '连不上'],
        ];
    }

    /** @dataProvider unavailableCases */
    #[\PHPUnit\Framework\Attributes\DataProvider('unavailableCases')]
    public function test_when_rules_cannot_be_written_the_step_is_skipped_and_explained(string $case, string $says): void
    {
        $overrides = null;
        match ($case) {
            'unconfigured' => config(['atomic.docgen_token' => '']),
            'plan' => $this->partialMock(BillingClient::class, function ($mock): void {
                $mock->shouldReceive('feature')->with(\Mockery::any(), 'f_docgen', \Mockery::any())->andThrow(BillingDenied::featureOff('f_docgen'));
            }),
            'not_admin' => $overrides = static fn (ClientRequest $r): mixed => str_contains($r->url(), 'docgen.stub')
                ? Http::response(['code' => 'DOCGEN_ADMIN_ONLY', 'message' => '只有企业管理员可以配置'], 403)
                : null,
            'down' => $overrides = static function (ClientRequest $r): mixed {
                if (str_contains($r->url(), 'docgen.stub')) {
                    throw new ConnectionException('connection refused');
                }

                return null;
            },
        };
        $this->fakePlatform(overrides: $overrides);

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();
        $this->assertSame('succeeded', $finish['status'], json_encode($finish, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->bodiesFor('POST', 'http://docgen.stub/api/v1/docgen/rules'), '一条也不写');
        $this->assertStringContainsString($says, implode("\n", $finish['progress']['notes'] ?? []));
        $this->assertArrayNotHasKey(self::RULE, $finish['id_map']['doc_rules'] ?? []);
    }

    public function test_a_rule_that_is_not_fully_set_is_not_written_and_says_what_is_missing(): void
    {
        $bp = $this->blueprint();
        $bp['doc_rules'][0]['missing'] = ['复查人'];
        $this->fakePlatform($bp);

        $this->postJson('/api/v1/ai/sessions/7/import', [], $this->authHeader())->assertOk();

        $finish = $this->lastFinishPayload();
        $this->assertSame('succeeded', $finish['status']);
        $this->assertSame([], $this->bodiesFor('POST', 'http://docgen.stub/api/v1/docgen/rules'));
        $this->assertStringContainsString('还没配上：复查单的「复查人」是必填', implode("\n", $finish['progress']['notes'] ?? []));
    }

    public function test_abandon_deletes_the_rules_before_the_app(): void
    {
        $this->fakePlatform(idMap: [
            'app' => ['id' => 100],
            'columns' => ['frm_inspect' => 201, 'frm_recheck' => 202],
            'doc_rules' => [self::RULE => ['id' => 900, 'enabled' => true]],
        ]);

        $this->postJson('/api/v1/ai/sessions/7/import/abandon', [], $this->authHeader())->assertOk();

        $writes = $this->writeSequence();
        $this->assertContains('DELETE http://docgen.stub/api/v1/docgen/rules/900', $writes);
        $this->assertLessThan(
            array_search('DELETE http://company.stub/api/v1/system-apps/100', $writes, true),
            array_search('DELETE http://docgen.stub/api/v1/docgen/rules/900', $writes, true),
        );
        $this->assertSame('rolled_back', $this->lastFinishPayload()['status']);
    }

    // ---------- 桩 ----------

    /** @param (callable(ClientRequest): mixed)|null $overrides */
    private function fakePlatform(?array $blueprint = null, array $idMap = [], ?callable $overrides = null): void
    {
        $blueprint ??= $this->blueprint();

        Http::fake(function (ClientRequest $request) use ($blueprint, $idMap, $overrides) {
            $url = $request->url();
            $method = $request->method();
            $body = json_decode($request->body() ?: '[]', true);
            $body = is_array($body) ? $body : [];

            if (str_contains($url, 'users.stub')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['status' => 'active', 'readonly' => false], 200);
            }
            if (str_contains($url, 'ai.stub')) {
                $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $body];
                if (str_ends_with($url, '/import-runs')) {
                    return Http::response(['data' => ['run' => ['id' => 9, 'status' => 'running', 'id_map' => $idMap], 'blueprint' => $blueprint]], 200);
                }
                if (str_ends_with($url, '/latest')) {
                    return Http::response(['data' => ['run' => ['id' => 9, 'status' => 'failed', 'id_map' => $idMap]]], 200);
                }

                return Http::response(['data' => ['run' => ['id' => 9]]], 200);
            }

            $this->calls[] = ['method' => $method, 'url' => preg_replace('/\?.*$/', '', $url), 'body' => $body];

            if ($overrides !== null && ($override = $overrides($request)) !== null) {
                return $override;
            }
            if (str_contains($url, 'docgen.stub')) {
                if ($method === 'GET') {
                    return Http::response(['items' => []], 200);
                }
                if ($method === 'POST' && str_ends_with(parse_url($url, PHP_URL_PATH), '/rules')) {
                    return Http::response(['rule' => ['id' => 900, 'status' => 'draft'], 'warnings' => []], 201);
                }

                return Http::response(['rule' => ['id' => 900]], 200);
            }
            if (str_ends_with($url, '/publish') && str_contains($url, '/columns/')) {
                return $method === 'GET'
                    ? Http::response(['id' => null, 'definition_id' => null, 'status' => 0, 'scopes' => []], 200)
                    : Http::response(['id' => 1, 'status' => 1], 200);
            }
            if ($method === 'DELETE') {
                return Http::response(['message' => 'ok'], 200);
            }

            $id = match (true) {
                str_contains($url, '/columns') => ++$this->nextColumn,
                str_contains($url, '/forms/designer/definitions') => $this->nextDefinition++,
                default => 100,
            };

            return Http::response(['id' => $id, 'version' => 1], 201);
        });
    }

    /** @return array<string, mixed> 巡检单 → 复查单，单号带过去 */
    private function blueprint(): array
    {
        $field = static fn (string $id, string $code, string $label): array => ['id' => $id, 'code' => $code, 'label' => $label, 'type' => 'input_text', 'parentId' => null];

        return [
            'app' => ['name' => '门店巡检', 'description' => ''],
            'columns' => [
                ['key' => 'frm_inspect', 'name' => '巡检单', 'node_type' => 'form', 'parent_key' => null],
                ['key' => 'frm_recheck', 'name' => '复查单', 'node_type' => 'form', 'parent_key' => null],
            ],
            'forms' => [
                'frm_inspect' => ['formSchema' => [], 'fieldSchema' => [$field('fld_ins_no', 'inspect_no', '巡检编号')], 'runtimeState' => []],
                'frm_recheck' => ['formSchema' => [], 'fieldSchema' => [$field('fld_rec_no', 'source_no', '来源巡检编号')], 'runtimeState' => []],
            ],
            'print_templates' => [],
            'approval_flows' => [],
            'data_flows' => [],
            'doc_rules' => [[
                'key' => self::RULE, 'name' => '巡检单 → 复查单', 'source' => 'frm_inspect', 'target' => 'frm_recheck',
                'trigger' => 'manual', 'split' => 'record', 'conditions' => [], 'subforms' => [], 'writebacks' => [],
                'mappings' => [['target' => 'fld_rec_no', 'source' => ['kind' => 'root', 'field' => 'fld_ins_no'], 'by' => 'chat']],
                'submit_mode' => 'draft', 'auto_map' => false, 'origin' => 'chat',
            ]],
            'precheck' => ['passed' => true],
        ];
    }

    /** @return array<string, string> */
    private function authHeader(): array
    {
        return ['X-Company-Id' => '1', 'X-User-Id' => '5'];
    }

    /** @return list<string> */
    private function writeSequence(): array
    {
        return array_values(array_map(
            static fn (array $c): string => $c['method'].' '.$c['url'],
            array_filter($this->calls, static fn (array $c): bool => ! str_contains($c['url'], 'ai.stub')),
        ));
    }

    /** @return list<array<string, mixed>> */
    private function bodiesFor(string $method, string $url): array
    {
        return array_values(array_map(
            static fn (array $c): array => $c['body'],
            array_filter($this->calls, static fn (array $c): bool => $c['method'] === $method && $c['url'] === $url),
        ));
    }

    /** @return array<string, mixed> */
    private function lastFinishPayload(): array
    {
        foreach (array_reverse($this->calls) as $call) {
            if (str_ends_with($call['url'], '/finish')) {
                return $call['body'];
            }
        }

        $this->fail('没有把结果报回 ai-service');
    }
}

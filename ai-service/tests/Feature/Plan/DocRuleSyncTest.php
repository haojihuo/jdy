<?php

namespace Tests\Feature\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Import\ImportRunService;
use App\Domain\Generation\ImportRunStatus;
use App\Domain\Generation\Stage;
use App\Jobs\ImportBlueprintJob;
use App\Models\AiGenBlueprint;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use App\Models\AiGenSyncStep;
use App\Publish\BlueprintImporter;
use App\Publish\BlueprintSyncer;
use App\Publish\Sync\SyncIncompleteException;
use App\Publish\Sync\SyncSteps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * R2 单据生成规则跟着「同步到系统」一起写进平台（docgen-service），在「要么全改，要么不改」的步骤里：
 * 新建 = 建草稿再启用；改 = 存一版再启用；删 = 删；任何一步失败，已经写的规则跟其他改动一起退回。
 * 平台桩沿用 AtomicSyncTest（契约 43 · C 块）的写法，另加 docgen 的地址。
 *
 * 平台全部用 Http::fake 打桩（TenantWriter 走的就是这些地址），按「第几次调用某个地址」注入失败；
 * 运行记录、同步日志走真库（sqlite 内存库）。任务的收尾回报（AiRunClient → ai-service 自己）在桩里
 * 直接转给 ImportRunService::finishSync，等于走了一遍真实收尾。
 */
class DocRuleSyncTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 1;

    private const USER = 5;

    private const APP = 100;

    /** @var array<int, array{method: string, url: string, body: array<string, mixed>}> */
    private array $calls = [];

    /** @var array<string, int> 「方法 地址」出现过几次 */
    private array $seen = [];

    /** @var array<string, array<int, int>> 「方法 地址片段」=> 第几次调用时失败（从 1 数） */
    private array $failAt = [];

    private int $nextId = 700;

    private ?AiGenSession $session = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.self_url' => 'http://ai.stub',
            'atomic.internal_token' => 'test-internal-token',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.print_url' => 'http://print.stub',
            'atomic.workflow_url' => 'http://workflow.stub',
            'atomic.data_factory_url' => 'http://datafactory.stub',
            'atomic.data_factory_app_id' => 1,
            'ai_models.plan.atomic_sync' => true,
            'ai_models.plan.atomic_sync_delete_rollback' => true,
            'atomic.docgen_url' => 'http://docgen.stub',
            'atomic.docgen_token' => 'test-docgen-token',
            'billing.enabled' => false,
        ]);

        $this->fakePlatform();
    }


    private const RULE = 'dr_test_pay';

    public function test_new_rule_is_created_then_enabled_after_the_forms_and_lands_in_the_id_map(): void
    {
        $plan = SyncSteps::plan($this->current(), $this->published(), $this->idMap());
        $order = array_map(static fn (array $s): string => $s['phase'].':'.$s['kind'].':'.$s['action'].':'.$s['object_key'], $plan['steps']);
        $this->assertContains('update:doc_rule:create:'.self::RULE, $order);
        $this->assertGreaterThan(array_search('update:definition:save_version:frm_contract', $order, true), array_search('update:doc_rule:create:'.self::RULE, $order, true), '两张表单的新定义发布后才写规则');

        $finish = $this->runSync();
        $this->assertSame('succeeded', $finish['status'], json_encode($finish, JSON_UNESCAPED_UNICODE));

        $create = $this->bodiesFor('POST', 'http://docgen.stub/api/v1/docgen/rules');
        $this->assertCount(1, $create);
        $this->assertSame(self::APP, $create[0]['source_system_id']);
        $this->assertSame(202, $create[0]['source_column_id'], '来源是在用的合同栏目');
        $this->assertSame(700, $create[0]['target_column_id'], '目标是本趟新建的付款栏目（建好后回填）');
        $this->assertSame(['enabled' => true, 'on' => 'approved'], $create[0]['config']['auto']);
        $this->assertSame([['target' => 'pay_contract_no', 'source' => ['kind' => 'root', 'field' => 'contract_no']]], $create[0]['config']['mappings']);
        $this->assertContains('POST http://docgen.stub/api/v1/docgen/rules/900/enable', $this->writes());

        $run = $this->lastRun();
        $this->assertSame(['id' => 900, 'enabled' => true], $run->id_map_json['doc_rules'][self::RULE]);

        // 请求带的是 docgen 的网关口令和操作人
        $sent = $this->docgenHeaders[0] ?? [];
        $this->assertSame('test-docgen-token', $sent['X-Docgen-Gateway-Token'][0] ?? null);
        $this->assertSame('1', $sent['X-Company-Id'][0] ?? null);
    }

    public function test_enable_failure_rolls_the_new_rule_back_with_everything_else(): void
    {
        $this->failAt['POST http://docgen.stub/api/v1/docgen/rules/900/enable'] = [1];

        $finish = $this->runSync();

        $this->assertSame('rolled_back', $finish['status'], json_encode($finish, JSON_UNESCAPED_UNICODE));
        $this->assertContains('DELETE http://docgen.stub/api/v1/docgen/rules/900', $this->writes(), '建好的草稿删掉');
        $this->assertContains('DELETE http://company.stub/api/v1/system-apps/100/columns/700', $this->writes(), '新栏目也撤掉');
        $this->assertNotSame($this->currentId(), (int) $this->session->refresh()->published_blueprint_id);
    }

    public function test_changed_rule_is_saved_and_enabled_and_removed_rule_is_deleted(): void
    {
        $published = $this->published();
        $published['doc_rules'] = [$this->rule('frm_contract', 'frm_contract', 'contract_no', 'amount', 'dr_old')];
        $current = $this->current();
        $current['doc_rules'][0]['submit_mode'] = 'submit';
        $idMap = $this->idMap() + ['doc_rules' => [self::RULE => ['id' => 900, 'enabled' => true], 'dr_old' => ['id' => 901, 'enabled' => true]]];
        $published['doc_rules'][] = $this->current()['doc_rules'][0];

        $plan = SyncSteps::plan($current, $published, $idMap);
        $order = array_map(static fn (array $s): string => $s['phase'].':'.$s['kind'].':'.$s['action'].':'.$s['object_key'], $plan['steps']);
        $this->assertContains('update:doc_rule:update:'.self::RULE, $order);
        $this->assertContains('delete:doc_rule:delete:dr_old', $order);

        $this->publishedOverride = $published;
        $finish = $this->runSync($current, $idMap);
        $this->assertSame('succeeded', $finish['status'], json_encode($finish, JSON_UNESCAPED_UNICODE));

        $this->assertSame('submit', $this->bodiesFor('PUT', 'http://docgen.stub/api/v1/docgen/rules/900')[0]['config']['submit_mode'] ?? null);
        $this->assertContains('POST http://docgen.stub/api/v1/docgen/rules/900/enable', $this->writes());
        $this->assertContains('DELETE http://docgen.stub/api/v1/docgen/rules/901', $this->writes());
        $this->assertArrayNotHasKey('dr_old', $this->lastRun()->id_map_json['doc_rules']);
    }

    public function test_a_rule_that_is_not_fully_set_is_neither_written_nor_deleted(): void
    {
        $current = $this->current();
        $current['doc_rules'][0]['missing'] = ['付款金额'];
        $published = $this->published();
        $published['doc_rules'] = [$this->current()['doc_rules'][0]];
        $idMap = $this->idMap() + ['doc_rules' => [self::RULE => ['id' => 900, 'enabled' => true]]];

        $plan = SyncSteps::plan($current, $published, $idMap);
        $this->assertSame([], array_values(array_filter($plan['steps'], static fn (array $s): bool => $s['kind'] === 'doc_rule')), '平台上原来那条先不动，等配全了再更新');

        $this->publishedOverride = $published;
        $finish = $this->runSync($current, $idMap);
        $this->assertSame('succeeded', $finish['status'], json_encode($finish, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], array_values(array_filter($this->writes(), static fn (string $w): bool => str_contains($w, 'docgen.stub'))));
    }

    public function test_not_admin_skips_the_rules_and_says_why_without_failing_the_sync(): void
    {
        $this->docgenForbidden = true;

        $finish = $this->runSync();

        $this->assertSame('succeeded', $finish['status'], json_encode($finish, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->bodiesFor('POST', 'http://docgen.stub/api/v1/docgen/rules'));
        $this->assertStringContainsString('企业管理员', json_encode($finish, JSON_UNESCAPED_UNICODE));
    }

    private bool $docgenForbidden = false;

    /** @var array<int, array<string, array<int, string>>> */
    private array $docgenHeaders = [];

    private ?array $publishedOverride = null;

    private ?array $claimOverride = null;

    /** @return array<string, mixed> */
    private function rule(string $source, string $target, string $from, string $to, string $key = self::RULE): array
    {
        return [
            'key' => $key, 'name' => $key, 'source' => $source, 'target' => $target, 'trigger' => 'approved',
            'split' => 'record', 'row_subform' => null, 'conditions' => [],
            'mappings' => [['target' => $to, 'source' => ['kind' => 'root', 'field' => $from], 'by' => 'chat']],
            'subforms' => [], 'writebacks' => [], 'submit_mode' => 'draft', 'auto_map' => false, 'origin' => 'chat',
        ];
    }

    /**
     * 领一趟 + 跑任务，返回收尾时报给 ai-service 的内容。
     *
     * @param  array<string, mixed>|null  $current
     * @param  array<string, mixed>|null  $idMap
     * @return array<string, mixed>
     */
    private function runSync(?array $current = null, ?array $idMap = null): array
    {
        $this->seedSession($current ?? $this->current(), $idMap ?? $this->idMap());

        return $this->runJob($this->claim());
    }

    /**
     * @param  array<string, mixed>  $claim
     * @return array<string, mixed>
     */
    private function runJob(array $claim): array
    {
        $job = new ImportBlueprintJob((int) $this->session->id, self::COMPANY, self::USER, 'sync', $claim);
        $job->handle(app(BlueprintImporter::class), app(BlueprintSyncer::class));

        return $this->lastFinish();
    }

    /** @return array<string, mixed> 和网关拿到的一样：走真的 sync-runs 领取接口 */
    private function claim(): array
    {
        if ($this->session === null) {
            $this->seedSession($this->current(), $this->idMap());
        }

        return $this->postJson('/api/v1/ai/sessions/'.$this->session->id.'/sync-runs', [], $this->internalHeaders())
            ->assertOk()
            ->json('data');
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $idMap
     */
    private function seedSession(array $current, array $idMap): void
    {
        $this->session = AiGenSession::query()->forceCreate([
            'company_id' => self::COMPANY,
            'user_id' => self::USER,
            'title' => '合同管理',
            'intent_text' => '合同管理',
            'mode' => 'studio',
            'stage' => 'done',
            'phase' => 'published',
            'status' => 'active',
            'target_system_app_id' => self::APP,
        ]);

        $published = AiGenBlueprint::query()->create([
            'session_id' => $this->session->id, 'stage' => 'done', 'version' => 1, 'source' => 'ai',
            'blueprint_json' => $this->publishedOverride ?? $this->published(), 'diff_json' => [], 'confirmed' => true,
        ]);
        AiGenBlueprint::query()->create([
            'session_id' => $this->session->id, 'stage' => 'done', 'version' => 2, 'source' => 'human',
            'blueprint_json' => $current, 'diff_json' => [], 'confirmed' => true,
        ]);
        $this->session->forceFill(['published_blueprint_id' => $published->id])->save();

        AiGenImportRun::query()->forceCreate([
            'session_id' => $this->session->id,
            'company_id' => self::COMPANY,
            'kind' => 'import',
            'blueprint_id' => $published->id,
            'status' => 'succeeded',
            'target_system_app_id' => self::APP,
            'id_map_json' => $idMap,
            'attempt' => 1,
        ]);
    }

    private function publishedId(): int
    {
        return (int) AiGenBlueprint::query()->where('session_id', $this->session->id)->where('version', 1)->value('id');
    }

    private function currentId(): int
    {
        return (int) AiGenBlueprint::query()->where('session_id', $this->session->id)->where('version', 2)->value('id');
    }

    private function lastRun(): AiGenImportRun
    {
        return AiGenImportRun::query()->where('kind', 'sync')->orderByDesc('id')->firstOrFail();
    }

    /** @return array{done: int, failed: int, compensated: int} */
    private function steps(): array
    {
        return app(ImportRunService::class)->syncState($this->lastRun())['steps_summary'];
    }

    /** @return array<string, string> */
    private function internalHeaders(): array
    {
        return ['X-Company-Id' => '1', 'X-User-Id' => '5', 'X-Ai-Internal-Token' => 'test-internal-token'];
    }

    private function fakePlatform(): void
    {
        Http::fake(function (ClientRequest $request) {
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
                return $this->selfCall($method, $url, $body);
            }

            $path = parse_url($url, PHP_URL_PATH);
            $base = $method.' '.preg_replace('/\?.*$/', '', $url);
            $this->calls[] = ['method' => $method, 'url' => preg_replace('/\?.*$/', '', $url), 'body' => $body];
            $this->seen[$base] = ($this->seen[$base] ?? 0) + 1;

            foreach ($this->failAt as $target => $times) {
                if ($base === $target && in_array($this->seen[$base], $times, true)) {
                    return Http::response(['message' => '平台拒绝：'.$path], 500);
                }
            }

            if (str_contains($url, 'docgen.stub')) {
                $this->docgenHeaders[] = $request->headers();
                if ($this->docgenForbidden) {
                    return Http::response(['code' => 'DOCGEN_ADMIN_ONLY', 'message' => '只有企业管理员可以配置'], 403);
                }
                if ($method === 'GET') {
                    return Http::response(['items' => []], 200);
                }
                if ($method === 'POST' && str_ends_with($path, '/rules')) {
                    return Http::response(['rule' => ['id' => 900, 'status' => 'draft'], 'warnings' => []], 201);
                }

                return Http::response(['rule' => ['id' => (int) preg_replace('#^.*/rules/(\d+).*$#', '$1', $path)]], 200);
            }

            if (str_ends_with($url, '/publish') && str_contains($url, '/columns/')) {
                return $method === 'GET'
                    ? Http::response(['id' => null, 'definition_id' => null, 'status' => 0, 'scopes' => []], 200)
                    : Http::response(['id' => 1, 'status' => 1], 200);
            }

            if (str_contains($url, '/datasets/cube-menu')) {
                return Http::response(['ok' => true, 'data' => ['source_code' => 'cube_100_'.($body['column_id'] ?? 0)]], 201);
            }

            if (str_ends_with($url, '/flows/save')) {
                return Http::response(['ok' => true, 'data' => ['flow_id' => (int) ($body['flow_id'] ?? 0) ?: $this->nextId++]], 200);
            }

            if ($method === 'POST' && preg_match('#/(columns|designer/definitions|print-templates|approval-flows|approval-flows/versions|definition)$#', $path) === 1) {
                return Http::response(['id' => $this->nextId++, 'version' => 2], 201);
            }

            return Http::response(['ok' => true, 'id' => self::APP], 200);
        });
    }

    /**
     * 任务回报 ai-service（AiRunClient）：sync-runs 领取 / 收尾直接交给真的服务。
     *
     * @param  array<string, mixed>  $body
     */
    private function selfCall(string $method, string $url, array $body): mixed
    {
        if ($this->claimOverride !== null && str_ends_with($url, '/sync-runs')) {
            return Http::response(['data' => [
                'run' => ['id' => 9, 'system_app_id' => self::APP, 'id_map' => $this->idMap()],
                'blueprint' => $this->current(),
                'published_blueprint' => $this->publishedOverride ?? $this->published(),
            ] + $this->claimOverride], 200);
        }

        if (preg_match('#/sync-runs/(\d+)/finish$#', $url, $m) === 1) {
            $this->finishes[] = $body;
            $run = AiGenImportRun::query()->findOrFail((int) $m[1]);
            app(ImportRunService::class)->finishSync(
                $run,
                ImportRunStatus::from((string) $body['status']),
                $body['changes'] ?? [],
                $body['id_map'] ?? [],
                $body['errors'] ?? [],
                $body['phase_reached'] ?? null,
            );

            return Http::response(['data' => ['run' => ['id' => $run->id]]], 200);
        }

        return Http::response(['data' => []], 200);
    }

    /** @var array<int, array<string, mixed>> */
    private array $finishes = [];

    /** @return array<string, mixed> */
    private function lastFinish(): array
    {
        $this->assertNotEmpty($this->finishes, '没有把同步结果报回 ai-service');

        return end($this->finishes);
    }

    /** @return array<int, string> 平台上的写调用（去掉 GET） */
    private function writes(): array
    {
        return array_values(array_filter($this->writeSequence(), static fn (string $c): bool => ! str_starts_with($c, 'GET ')));
    }

    /** @return array<int, string> 平台调用（不含 ai-service 自己） */
    private function writeSequence(): array
    {
        return array_map(static fn (array $c): string => $c['method'].' '.$c['url'], $this->calls);
    }

    private function callCount(string $call): int
    {
        return count(array_filter($this->writeSequence(), static fn (string $c): bool => $c === $call));
    }

    /** @return array<int, array<string, mixed>> */
    private function bodiesFor(string $method, string $url): array
    {
        return array_values(array_map(
            static fn (array $c): array => $c['body'],
            array_filter($this->calls, static fn (array $c): bool => $c['method'] === $method && $c['url'] === $url),
        ));
    }

    /**
     * @param  array<int, array{method: string, url: string, body: array<string, mixed>}>  $calls
     * @return array<string, mixed>
     */
    private function bodyOf(array $calls, string $method, string $url): array
    {
        foreach ($calls as $call) {
            if ($call['method'] === $method && $call['url'] === $url) {
                return $call['body'];
            }
        }

        $this->fail("没有调用 {$method} {$url}");
    }

    // ---------- 蓝图 ----------

    /** @return array<string, mixed> 地址簿：同步前平台上的样子 */
    private function idMap(): array
    {
        return [
            'app' => ['id' => self::APP],
            'columns' => ['grp_sales' => 201, 'frm_contract' => 202, 'grp_old' => 205, 'frm_old' => 204],
            'definitions' => ['frm_contract' => 301, 'frm_old' => 302],
            'prints' => ['合同打印' => 401, '旧单打印' => 402],
            'flows' => ['frm_contract' => ['id' => 501, 'enabled' => true]],
            'data_flows' => [
                'contract_amount_by_month' => ['id' => 600, 'published' => true],
                'old_report' => ['id' => 601, 'published' => true],
            ],
        ];
    }

    /** @return array<string, mixed> 上次落库的蓝图 */
    private function published(): array
    {
        $field = static fn (string $code, string $label): array => ['id' => $code, 'code' => $code, 'type' => 'input', 'label' => $label];

        return [
            'app' => ['name' => '合同管理'],
            'columns' => [
                ['key' => 'grp_sales', 'name' => '销售', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_contract', 'name' => '合同', 'node_type' => 'flow_form', 'parent_key' => 'grp_sales'],
                ['key' => 'grp_old', 'name' => '旧分组', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_old', 'name' => '旧单', 'node_type' => 'form', 'parent_key' => 'grp_old'],
            ],
            'forms' => [
                'frm_contract' => ['formSchema' => ['title' => '合同'], 'fieldSchema' => [$field('contract_no', '合同编号'), $field('amount', '金额')], 'runtimeState' => []],
                'frm_old' => ['formSchema' => ['title' => '旧单'], 'fieldSchema' => [$field('memo', '备注')], 'runtimeState' => []],
            ],
            'print_templates' => [
                ['__columnKey' => 'frm_contract', 'form_name' => '合同', 'name' => '合同打印', 'data' => ['v' => 1]],
                ['__columnKey' => 'frm_old', 'form_name' => '旧单', 'name' => '旧单打印', 'data' => ['v' => 1]],
            ],
            'approval_flows' => [
                ['__columnKey' => 'frm_contract', 'form_name' => '合同', 'flow' => ['nodes' => [['id' => 'n1', 'name' => '主管审批']]]],
            ],
            'data_flows' => [
                $this->dataFlow('contract_amount_by_month', '合同金额月度统计', 'frm_contract', ['contract_no']),
                $this->dataFlow('old_report', '旧报表', 'frm_old', ['memo']),
            ],
        ];
    }

    /** @return array<string, mixed> 这次要同步的蓝图：各种改动都有 */
    private function current(): array
    {
        $bp = $this->published();
        $field = static fn (string $code, string $label): array => ['id' => $code, 'code' => $code, 'type' => 'input', 'label' => $label];

        $bp['app']['name'] = '合同管理（新）';
        $bp['columns'] = [
            ['key' => 'grp_sales', 'name' => '销售', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'frm_contract', 'name' => '合同台账', 'node_type' => 'flow_form', 'parent_key' => 'grp_sales'],
            ['key' => 'frm_pay', 'name' => '付款', 'node_type' => 'form', 'parent_key' => 'grp_sales'],
        ];
        $bp['forms'] = [
            'frm_contract' => ['formSchema' => ['title' => '合同'], 'fieldSchema' => [$field('contract_no', '合同编号'), $field('amount', '金额'), $field('sign_date', '签订日期')], 'runtimeState' => []],
            'frm_pay' => ['formSchema' => ['title' => '付款'], 'fieldSchema' => [
                ['id' => 'contract', 'code' => 'contract', 'type' => 'select_data', 'label' => '合同', 'specialSettings' => ['__targetFormKey' => 'frm_contract']],
                $field('pay_contract_no', '合同编号'),
            ], 'runtimeState' => []],
        ];
        // 合同审批通过后自动生成付款单，把合同编号带过去
        $bp['doc_rules'] = [$this->rule('frm_contract', 'frm_pay', 'contract_no', 'pay_contract_no')];
        $bp['print_templates'] = [
            ['__columnKey' => 'frm_contract', 'form_name' => '合同台账', 'name' => '合同台账打印', 'data' => ['v' => 2]],
            ['__columnKey' => 'frm_pay', 'form_name' => '付款', 'name' => '付款打印', 'data' => ['v' => 1]],
        ];
        $bp['approval_flows'] = [
            ['__columnKey' => 'frm_contract', 'form_name' => '合同台账', 'flow' => ['nodes' => [['id' => 'n1', 'name' => '经理审批']]]],
        ];
        $bp['data_flows'] = [
            $this->dataFlow('contract_amount_by_month', '合同金额月度统计', 'frm_contract', ['contract_no', 'amount']),
        ];

        return $bp;
    }

    /**
     * @param  array<int, string>  $codes
     * @return array<string, mixed>
     */
    private function dataFlow(string $code, string $name, string $columnKey, array $codes): array
    {
        return [
            '__columnKey' => $columnKey,
            'form_name' => $name,
            'pattern_code' => $code,
            'name' => $name,
            'schedule' => 'daily_1',
            'data' => [
                'nodes' => [
                    ['client_id' => 'n_input', 'type' => 'input', 'name' => '输入', 'config' => ['dataset_code' => '{{cube:'.$columnKey.'}}', 'select_field_codes' => $codes]],
                    ['client_id' => 'n_output', 'type' => 'output', 'name' => '输出', 'config' => ['dataset_name' => $name]],
                ],
                'edges' => [['from_client_id' => 'n_input', 'to_client_id' => 'n_output']],
            ],
        ];
    }
}

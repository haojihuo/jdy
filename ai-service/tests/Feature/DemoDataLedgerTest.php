<?php

namespace Tests\Feature;

use App\Domain\Generation\ImportRunStatus;
use App\Jobs\SeedDemoDataJob;
use App\Models\AiDemoInstance;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use App\Publish\AiRunClient;
use App\Publish\DemoData\DemoDataSeeder;
use App\Publish\TenantWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 演示数据账本：写一条记一条；清除只按账本逐条核对后删，真实数据碰不到。
 *
 * 全部用 Http::fake 扮演 forms / workflow / company / datafactory，断言的是
 * 「发出去的请求长什么样」—— 这正是「绝不删真实数据」要守住的边界。
 */
class DemoDataLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 1;

    private const SESSION = 7;

    private const APP = 18;

    /** @var array<int, array{method: string, url: string, body: array<string, mixed>, headers: array<string, mixed>}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->calls = [];

        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.acl_enabled' => false,
            'atomic.demo_data_enabled' => true,
            'atomic.self_url' => 'http://ai.stub',
            'atomic.internal_token' => 'test-internal-token',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.workflow_url' => 'http://workflow.stub',
            'atomic.data_factory_url' => 'http://datafactory.stub',
            'atomic.data_factory_app_id' => 1,
        ]);
    }

    // ---------- 生成：记账 + 自动审批 ----------

    public function test_seed_by_default_submits_as_the_operator_and_never_acts_as_other_approvers(): void
    {
        // 审计 Z-048：默认不冒用真实成员。创建人 = 操作人本人（5）；审批人是别人（41）的待办不代办，单子停在审批中
        $this->fakePlatform();

        $result = (new DemoDataSeeder)->seed(
            new AiRunClient(self::COMPANY, 5),
            new TenantWriter(self::COMPANY, 5),
            self::COMPANY,
            self::SESSION,
            $this->claim(),
            static function (): void {},
        );

        $this->assertSame('succeeded', $result['status'], json_encode($result['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(4, $result['progress']['rows_written']);
        $this->assertSame(0, $result['progress']['approvals_walked']);

        foreach ($this->callsTo('POST', 'http://forms.stub/api/v1/forms/instances') as $post) {
            $this->assertSame('5', $post['headers']['X-User-Id'][0]);
        }
        $this->assertCount(0, $this->callsTo('POST', 'http://workflow.stub/api/v1/approval-runtime/tasks/901/actions'));

        $rows = AiDemoInstance::query()->orderBy('id')->get();
        foreach ($rows as $row) {
            $this->assertSame(5, $row->created_by);
        }
        foreach ($rows->where('form_key', 'frm_so') as $row) {
            $this->assertSame(AiDemoInstance::APPROVAL_RUNNING, $row->approval_status);
            $this->assertNull($row->last_error);
        }
    }

    public function test_seed_records_each_written_row_and_walks_the_approval_as_the_real_assignee(): void
    {
        // 旧行为（冒用成员身份把流程走完）现在要显式打开
        config(['atomic.demo_impersonate_members' => true]);
        $this->fakePlatform();

        $seeder = new DemoDataSeeder;
        $result = $seeder->seed(
            new AiRunClient(self::COMPANY, 5),
            new TenantWriter(self::COMPANY, 5),
            self::COMPANY,
            self::SESSION,
            $this->claim(),
            static function (): void {},
        );

        $this->assertSame('succeeded', $result['status'], json_encode($result['errors'], JSON_UNESCAPED_UNICODE));
        // 客户 2 行 + 订单 2 行
        $this->assertSame(4, $result['progress']['rows_written']);
        $this->assertSame(2, $result['progress']['approvals_walked']);

        $rows = AiDemoInstance::query()->orderBy('id')->get();
        $this->assertCount(4, $rows);

        foreach ($rows as $row) {
            $this->assertSame(self::COMPANY, $row->company_id);
            $this->assertSame(self::SESSION, $row->session_id);
            $this->assertSame(self::APP, $row->system_id);
            $this->assertNull($row->deleted_at);
            $this->assertSame(24, strlen($row->mongo_instance_id));
            // 创建人是企业里真实的成员（成员列表里只有 31 / 32）
            $this->assertContains($row->created_by, [31, 32]);
        }

        $posts = $this->callsTo('POST', 'http://forms.stub/api/v1/forms/instances');
        $this->assertCount(4, $posts);

        foreach ($posts as $post) {
            // 没有任何演示标记、没有 created_at：和人在页面上录一条完全一样
            $this->assertArrayNotHasKey('X-Seed-Demo', $post['headers']);
            $this->assertArrayNotHasKey('created_at', $post['body']);
            $this->assertSame('submit', $post['body']['submit_mode']);
            $this->assertSame((string) self::APP, $post['headers']['X-System-Id'][0]);
            $this->assertContains($post['headers']['X-User-Id'][0], ['31', '32']);
        }

        // 订单是流程表单：以任务 assignee（41）的身份办理，而不是当前操作人（5）
        $acts = $this->callsTo('POST', 'http://workflow.stub/api/v1/approval-runtime/tasks/901/actions');
        $this->assertCount(2, $acts);
        $this->assertSame('41', $acts[0]['headers']['X-User-Id'][0]);
        $this->assertContains($acts[0]['body']['action'], ['approve', 'reject']);
        $this->assertSame(self::APP, $acts[0]['body']['system_id']);

        $flowRows = $rows->where('form_key', 'frm_so');
        $this->assertCount(2, $flowRows);
        foreach ($flowRows as $row) {
            $this->assertSame(77, $row->approval_instance_id);
            $this->assertContains($row->approval_status, [AiDemoInstance::APPROVAL_APPROVED, AiDemoInstance::APPROVAL_REJECTED]);
        }

        $this->assertNull($rows->firstWhere('form_key', 'frm_customer')?->approval_status);
    }

    public function test_seed_marks_the_row_stuck_but_keeps_it_when_the_approval_cannot_be_walked(): void
    {
        $this->fakePlatform(function (ClientRequest $request) {
            // 实例在跑，但没有任何待办：节点没配人
            if (str_contains($request->url(), '/approval-runtime/instances/77')) {
                return Http::response(['id' => 77, 'status' => 'running', 'initiator_id' => 31, 'tasks' => []], 200);
            }

            return null;
        });

        $result = (new DemoDataSeeder)->seed(
            new AiRunClient(self::COMPANY, 5),
            new TenantWriter(self::COMPANY, 5),
            self::COMPANY,
            self::SESSION,
            $this->claim(),
            static function (): void {},
        );

        $this->assertSame('partially_succeeded', $result['status']);
        $this->assertSame(4, $result['progress']['rows_written']);
        $this->assertSame(2, $result['progress']['approvals_stuck']);

        $stuck = AiDemoInstance::query()->where('approval_status', AiDemoInstance::APPROVAL_STUCK)->get();
        $this->assertCount(2, $stuck);
        $this->assertNull($stuck[0]->deleted_at);
        $this->assertStringContainsString('没有待办', (string) $stuck[0]->last_error);
    }

    // ---------- 清除：只按账本、逐条核对 ----------

    public function test_clear_deletes_only_ledger_rows_after_verifying_each_one(): void
    {
        $ok = $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa1', ['created_by' => 31, 'index_id' => 11]);
        $mismatch = $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa2', ['created_by' => 31, 'index_id' => 12]);
        $gone = $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa3', ['created_by' => 32, 'index_id' => 13]);
        $running = $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa4', [
            'created_by' => 32, 'index_id' => 14, 'form_key' => 'frm_so',
            'approval_instance_id' => 77, 'approval_status' => AiDemoInstance::APPROVAL_RUNNING,
        ]);

        // 上游详情：1 号 / 4 号与账本一致；2 号上游说是 99 号用户建的（账本记的是 31）→ 不是我们写的，绝不删；
        // 3 号不在表里 → 404
        $this->fakePlatform(createdByOf: [
            $ok->mongo_instance_id => 31,
            $mismatch->mongo_instance_id => 99,
            $running->mongo_instance_id => 32,
        ]);

        $result = (new DemoDataSeeder)->clear(
            new TenantWriter(self::COMPANY, 5),
            self::COMPANY,
            self::SESSION,
            self::APP,
            ['data_flows' => ['contract_amount_by_month' => ['id' => 600, 'published' => true]]],
        );

        $this->assertSame(['deleted' => 2, 'gone' => 1, 'mismatch' => 1, 'failed' => 0, 'remaining' => 1, 'instances' => 3], array_diff_key($result, ['errors' => 1]));

        // 删除请求：只有核对通过的两条，每条一个 mongo_instance_id，没有任何批量条件
        $deletes = $this->callsTo('DELETE', 'http://forms.stub/api/v1/forms/instances');
        $this->assertCount(2, $deletes);
        $this->assertSame(
            [$ok->mongo_instance_id, $running->mongo_instance_id],
            array_column(array_column($deletes, 'body'), 'mongo_instance_id'),
        );
        foreach ($deletes as $delete) {
            // 仍然只按「这一条」定位，没有任何批量条件；system_id / column_id 是 forms-service 栏目核对要的归属参数（复核 R3-01）
            $this->assertSame(['definition_id', 'mongo_instance_id', 'system_id', 'column_id'], array_keys($delete['body']));
            $this->assertSame(self::APP, $delete['body']['system_id']);
            $this->assertGreaterThan(0, $delete['body']['column_id']);
            $this->assertSame(300, $delete['body']['definition_id']);
            $this->assertSame('1', $delete['headers']['X-Form-Is-Super-Admin'][0]);
        }

        // 在途审批先以发起人身份撤回
        $revokes = $this->callsTo('POST', 'http://workflow.stub/api/v1/approval-runtime/instances/77/revoke');
        $this->assertCount(1, $revokes);
        $this->assertSame('32', $revokes[0]['headers']['X-User-Id'][0]);

        $this->assertNotNull($ok->refresh()->deleted_at);
        $this->assertSame(AiDemoInstance::REASON_CLEARED, $ok->delete_reason);
        $this->assertNotNull($gone->refresh()->deleted_at);
        $this->assertSame(AiDemoInstance::REASON_GONE, $gone->delete_reason);
        $this->assertNull($mismatch->refresh()->deleted_at);
        $this->assertStringContainsString('创建人不一致', (string) $mismatch->last_error);
        $this->assertSame(AiDemoInstance::APPROVAL_REVOKED, $running->refresh()->approval_status);

        // 删了东西才重跑报表
        $this->assertCount(1, $this->callsTo('POST', 'http://datafactory.stub/api/v1/flows/600/run'));
    }

    public function test_clear_with_an_empty_ledger_sends_nothing(): void
    {
        Http::fake();

        $result = (new DemoDataSeeder)->clear(new TenantWriter(self::COMPANY, 5), self::COMPANY, self::SESSION, self::APP, [
            'data_flows' => ['x' => ['id' => 600, 'published' => true]],
        ]);

        $this->assertSame(0, $result['deleted']);
        $this->assertSame(0, $result['instances']);
        Http::assertNothingSent();
    }

    public function test_clear_keeps_rows_the_upstream_refused_to_delete_for_a_retry(): void
    {
        $row = $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa1', ['created_by' => 31, 'index_id' => 11]);

        $this->fakePlatform(function (ClientRequest $request) {
            if ($request->method() === 'DELETE' && str_ends_with($request->url(), '/forms/instances')) {
                return Http::response(['message' => 'mongo down'], 500);
            }

            return null;
        }, createdByOf: ['aaaaaaaaaaaaaaaaaaaaaaa1' => 31]);

        $result = (new DemoDataSeeder)->clear(new TenantWriter(self::COMPANY, 5), self::COMPANY, self::SESSION, self::APP, []);

        $this->assertSame(1, $result['failed']);
        $this->assertSame(0, $result['deleted']);
        $this->assertNull($row->refresh()->deleted_at);
        $this->assertStringContainsString('mongo down', (string) $row->last_error);
    }

    public function test_clear_never_sees_rows_of_another_company_session_or_system(): void
    {
        $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa1', ['company_id' => 2]);
        $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa2', ['session_id' => 8]);
        $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa3', ['system_id' => 19]);
        $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa4', ['deleted_at' => now(), 'delete_reason' => 'cleared']);

        Http::fake();

        $result = (new DemoDataSeeder)->clear(new TenantWriter(self::COMPANY, 5), self::COMPANY, self::SESSION, self::APP, []);

        $this->assertSame(0, $result['deleted'] + $result['gone'] + $result['mismatch'] + $result['failed']);
        Http::assertNothingSent();
        $this->assertSame(3, AiDemoInstance::query()->whereNull('deleted_at')->count());
    }

    public function test_rolling_back_the_system_closes_the_ledger_without_any_request(): void
    {
        $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa1');
        $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa2', ['system_id' => 19]);

        Http::fake();

        $this->assertSame(1, DemoDataSeeder::closeLedgerForRolledBackSystem(self::COMPANY, self::APP));

        Http::assertNothingSent();
        $closed = AiDemoInstance::query()->where('mongo_instance_id', 'aaaaaaaaaaaaaaaaaaaaaaa1')->first();
        $this->assertSame(AiDemoInstance::REASON_ROLLED_BACK, $closed->delete_reason);
        $this->assertNull(AiDemoInstance::query()->where('system_id', 19)->first()->deleted_at);
    }

    // ---------- 接口：互斥与统计 ----------

    public function test_seed_endpoint_refuses_a_second_batch_unless_append_is_asked_for(): void
    {
        Queue::fake();
        $this->publishedSession();
        $this->fakePlatform();
        $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa1');

        $this->postJson('/api/v1/ai/sessions/'.self::SESSION.'/demo-data', [], $this->authHeader())
            ->assertStatus(409)
            ->assertJsonPath('code', 'DEMO_EXISTS')
            ->assertJsonPath('data.live', 1);
        Queue::assertNothingPushed();

        $this->postJson('/api/v1/ai/sessions/'.self::SESSION.'/demo-data', ['append' => true], $this->authHeader())
            ->assertStatus(202)
            ->assertJsonPath('data.existing', 1);
        Queue::assertPushed(SeedDemoDataJob::class, 1);
    }

    public function test_seed_and_clear_are_refused_while_a_demo_run_is_still_running(): void
    {
        Queue::fake();
        $session = $this->publishedSession();
        $this->fakePlatform();
        $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa1');

        AiGenImportRun::query()->create([
            'session_id' => $session->id,
            'company_id' => self::COMPANY,
            'kind' => AiGenImportRun::KIND_DEMO,
            'blueprint_id' => $session->published_blueprint_id,
            'status' => ImportRunStatus::Running->value,
            'target_system_app_id' => self::APP,
            'attempt' => 1,
            'created_by' => 5,
            'started_at' => now(),
        ]);

        $this->postJson('/api/v1/ai/sessions/'.self::SESSION.'/demo-data', ['append' => true], $this->authHeader())
            ->assertStatus(409)
            ->assertJsonPath('code', 'DEMO_BUSY');

        $this->deleteJson('/api/v1/ai/sessions/'.self::SESSION.'/demo-data', [], $this->authHeader())
            ->assertStatus(409)
            ->assertJsonPath('code', 'DEMO_BUSY');

        Queue::assertNothingPushed();
        $this->assertCount(0, $this->callsTo('DELETE', 'http://forms.stub/api/v1/forms/instances'));
    }

    public function test_summary_endpoint_counts_live_rows_by_form(): void
    {
        $this->publishedSession();
        $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa1', ['form_key' => 'frm_customer']);
        $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa2', ['form_key' => 'frm_so', 'approval_status' => AiDemoInstance::APPROVAL_STUCK]);
        $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa3', ['form_key' => 'frm_so', 'deleted_at' => now(), 'delete_reason' => 'cleared']);

        $this->getJson('/api/v1/ai/sessions/'.self::SESSION.'/demo-data', $this->authHeader())
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.live', 2)
            ->assertJsonPath('data.by_form.frm_customer', 1)
            ->assertJsonPath('data.by_form.frm_so', 1)
            ->assertJsonPath('data.stuck_approvals', 1);
    }

    public function test_clear_endpoint_returns_the_breakdown(): void
    {
        $this->publishedSession();
        $this->fakePlatform(createdByOf: ['aaaaaaaaaaaaaaaaaaaaaaa1' => 31]);
        $this->ledgerRow('aaaaaaaaaaaaaaaaaaaaaaa1', ['created_by' => 31, 'index_id' => 11]);

        $this->deleteJson('/api/v1/ai/sessions/'.self::SESSION.'/demo-data', [], $this->authHeader())
            ->assertOk()
            ->assertJsonPath('data.deleted', 1)
            ->assertJsonPath('data.remaining', 0);

        $this->assertCount(1, $this->callsTo('DELETE', 'http://forms.stub/api/v1/forms/instances'));
        $this->assertSame(0, AiDemoInstance::query()->whereNull('deleted_at')->count());
    }

    // ---------- 夹具 ----------

    /** @param array<string, mixed> $overrides */
    private function ledgerRow(string $mongoId, array $overrides = []): AiDemoInstance
    {
        return AiDemoInstance::query()->create($overrides + [
            'company_id' => self::COMPANY,
            'session_id' => self::SESSION,
            'system_id' => self::APP,
            'definition_id' => 300,
            'column_id' => 201,
            'form_key' => 'frm_customer',
            'mongo_instance_id' => $mongoId,
            'index_id' => 0,
            'created_by' => 31,
            'batch' => '00000000-0000-0000-0000-000000000001',
        ]);
    }

    private function publishedSession(): AiGenSession
    {
        return AiGenSession::query()->forceCreate([
            'id' => self::SESSION,
            'company_id' => self::COMPANY,
            'user_id' => 5,
            'title' => '刀具制造ERP',
            'intent_text' => '刀具制造ERP',
            'mode' => 'studio',
            'stage' => 'done',
            'phase' => 'published',
            'status' => 'active',
            'target_system_app_id' => self::APP,
            'published_blueprint_id' => 1,
        ]);
    }

    /** @return array<string, mixed> demo-runs 的 claim 数据：客户（普通表单）→ 销售订单（流程表单） */
    private function claim(): array
    {
        $field = static fn (string $code, string $label, string $type, array $extra = []): array => $extra + ['code' => $code, 'label' => $label, 'type' => $type];

        return [
            'run' => [
                'id' => 9,
                'system_app_id' => self::APP,
                'id_map' => [
                    'app' => ['id' => self::APP],
                    'columns' => ['frm_customer' => 201, 'frm_so' => 202],
                    'definitions' => ['frm_customer' => 300, 'frm_so' => 301],
                    'data_flows' => ['contract_amount_by_month' => ['id' => 600, 'published' => true]],
                ],
            ],
            'plan' => [
                'forms' => [
                    [
                        'key' => 'frm_customer', 'name' => '客户档案', 'node_type' => 'form', 'parents' => [], 'subforms' => [],
                        'fields' => [$field('customer_name', '客户名称', 'input_text'), $field('owner', '负责人', 'member_picker')],
                    ],
                    [
                        'key' => 'frm_so', 'name' => '销售订单', 'node_type' => 'flow_form', 'parents' => ['frm_customer'], 'subforms' => [],
                        'fields' => [$field('customer', '客户', 'select_data', ['target_form_key' => 'frm_customer']), $field('remark', '备注', 'input_text')],
                    ],
                ],
            ],
        ];
    }

    /**
     * 扮演各原子服务。$overrides 先于默认回答；createdByOf 让 detail 核对按账本回「就是那个人建的」。
     *
     * @param  array<string, int>  $createdByOf  mongo_instance_id → created_by
     */
    private function fakePlatform(?callable $overrides = null, array $createdByOf = []): void
    {
        $seq = 0;
        $approvalState = 'running';

        Http::fake(function (ClientRequest $request) use ($overrides, $createdByOf, &$seq, &$approvalState) {
            $url = $request->url();
            $method = $request->method();
            $body = json_decode($request->body() ?: '[]', true);
            $this->calls[] = ['method' => $method, 'url' => strtok($url, '?'), 'body' => is_array($body) ? $body : [], 'headers' => $request->headers()];

            if ($overrides !== null && ($r = $overrides($request)) !== null) {
                return $r;
            }

            if (str_contains($url, 'ai.stub')) {
                if (str_contains($url, '/demo-data/rows')) {
                    $key = (string) ($body['form_key'] ?? '');

                    return Http::response(['data' => ['form_key' => $key, 'rows' => [
                        ['values' => $key === 'frm_so' ? ['customer' => 1, 'remark' => '演示一'] : ['customer_name' => '演示客户一']],
                        ['values' => $key === 'frm_so' ? ['customer' => 2, 'remark' => '演示二'] : ['customer_name' => '演示客户二']],
                    ]]], 200);
                }

                if (str_ends_with($url, '/latest') || str_contains($url, '/latest?')) {
                    return Http::response(['data' => ['run' => [
                        'id' => 9, 'status' => 'succeeded', 'system_app_id' => self::APP,
                        'id_map' => ['app' => ['id' => self::APP], 'data_flows' => []],
                    ]]], 200);
                }

                return Http::response(['data' => []], 200);
            }

            if (str_contains($url, '/org/members')) {
                return Http::response(['items' => [
                    ['id' => 31, 'display_name' => '张三', 'primary_dept_id' => 3, 'primary_department_name' => '销售部'],
                    ['id' => 32, 'display_name' => '李四', 'primary_dept_id' => 3, 'primary_department_name' => '销售部'],
                ]], 200);
            }

            if ($method === 'POST' && str_ends_with($url, '/forms/instances')) {
                $seq++;
                $definitionId = (int) ($body['definition_id'] ?? 0);

                return Http::response([
                    'mongo_instance_id' => str_pad(dechex($seq), 24, 'b', STR_PAD_LEFT),
                    'index_id' => 100 + $seq,
                    'approval' => $definitionId === 301 ? ['ok' => true, 'instance_id' => 77, 'status' => 'running'] : null,
                ], 201);
            }

            if (str_contains($url, '/forms/instances/detail')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $mid = (string) ($q['mongo_instance_id'] ?? '');

                if (! array_key_exists($mid, $createdByOf)) {
                    return Http::response(['message' => 'instance not found'], 404);
                }

                return Http::response([
                    'index_id' => (int) substr($mid, -1) + 10,
                    'mongo_instance_id' => $mid,
                    'definition_id' => (int) ($q['definition_id'] ?? 0),
                    'status' => 'submitted',
                    'created_by' => $createdByOf[$mid],
                ], 200);
            }

            if ($method === 'DELETE' && str_ends_with($url, '/forms/instances')) {
                return Http::response(['message' => 'deleted', 'mongo_instance_id' => $body['mongo_instance_id'] ?? ''], 200);
            }

            // 审批实例 77 的小状态机：查状态时复位为 running（每条流程单都从头走），
            // 第一次读实例有一个待办给 41，办完一步就结束
            if (str_contains($url, '/approval-runtime/instance-state')) {
                $approvalState = 'running';

                return Http::response(['status' => 'running', 'instance_id' => 77, 'initiator_id' => (int) $request->header('X-User-Id')[0]], 200);
            }

            if (str_contains($url, '/approval-runtime/instances/77') && $method === 'GET') {
                $running = $approvalState === 'running';

                return Http::response([
                    'id' => 77, 'status' => $approvalState, 'initiator_id' => 31,
                    'tasks' => $running ? [['id' => 901, 'node_id' => 'n1', 'assignee_id' => 41, 'task_type' => 'approve', 'status' => 'pending']] : [],
                ], 200);
            }

            if (str_contains($url, '/approval-runtime/tasks/901/actions')) {
                $approvalState = ($body['action'] ?? '') === 'reject' ? 'rejected' : 'approved';

                return Http::response(['task' => ['id' => 901, 'status' => 'done'], 'instance_status' => $approvalState], 200);
            }

            if (str_contains($url, '/approval-runtime/instances/77/revoke')) {
                return Http::response(['instance_status' => 'revoked'], 200);
            }

            if (str_contains($url, 'datafactory.stub')) {
                return Http::response(['ok' => true], 200);
            }

            return Http::response(['message' => 'unexpected call '.$method.' '.$url], 500);
        });
    }

    /** @return array<int, array{method: string, url: string, body: array<string, mixed>, headers: array<string, mixed>}> */
    private function callsTo(string $method, string $url): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (array $c): bool => $c['method'] === $method && $c['url'] === $url,
        ));
    }

    /** @return array<string, string> */
    private function authHeader(): array
    {
        return ['X-Company-Id' => (string) self::COMPANY, 'X-User-Id' => '5'];
    }
}

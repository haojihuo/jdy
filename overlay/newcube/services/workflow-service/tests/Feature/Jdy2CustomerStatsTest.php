<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（W3 客户统计）：workflow-service customer-stats。
 * 租户库用 sqlite ATTACH ':memory:' AS jdy2_company_<id> 模拟；只建本接口读到的列。
 */
class Jdy2CustomerStatsTest extends TestCase
{
    private const P = '/api/v1/internal/customer-stats';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.w3' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'jdy2_customer_stats.connection' => 'w3',
            'jdy2_customer_stats.stats_token' => 'stok',
            'jdy2_audit.internal_token' => 'itok',
            'tenant.db_prefix' => 'jdy2_company_',
            'tenant.app_table_prefix' => 'system_',
        ]);
        DB::purge('w3');
    }

    private function h(): array
    {
        // X3 / E4：custops 带统计口令；另带服务间口令只为过本服务的全局「先带后验」守卫
        return ['X-Customer-Stats-Token' => 'stok', 'X-Internal-Service-Token' => 'itok'];
    }

    private function tenant(int $cid): void
    {
        DB::connection('w3')->statement("ATTACH DATABASE ':memory:' AS jdy2_company_{$cid}");
    }

    private function flowsTable(int $cid, int $sid): void
    {
        DB::connection('w3')->statement("CREATE TABLE jdy2_company_{$cid}.system_{$sid}_approval_flows (id INTEGER PRIMARY KEY, system_id INT, column_id INT, version INT, status VARCHAR(32), flow_json TEXT, node_count INT, created_by INT, published_by INT NULL, published_at DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL)");
    }

    private function runtimeTables(int $cid, int $sid): void
    {
        DB::connection('w3')->statement("CREATE TABLE jdy2_company_{$cid}.system_{$sid}_approval_instances (id INTEGER PRIMARY KEY, system_id INT, column_id INT, form_data TEXT, status VARCHAR(32), created_at DATETIME NULL, updated_at DATETIME NULL)");
        DB::connection('w3')->statement("CREATE TABLE jdy2_company_{$cid}.system_{$sid}_approval_tasks (id INTEGER PRIMARY KEY, instance_id INT, status VARCHAR(32), created_at DATETIME NULL)");
    }

    private function seedData(): void
    {
        $this->tenant(7);
        $this->flowsTable(7, 2);
        $this->runtimeTables(7, 2);
        $this->flowsTable(7, 5); // 系统 5 只有流程、从没发起过（运行表懒建不存在）
        $c = DB::connection('w3');
        $flow = json_encode(['nodes' => [['id' => 'n1', 'type' => 'approver', 'config' => ['webhook_secret' => 'S3CR3T', 'name' => '主管']]]]);
        $c->table('jdy2_company_7.system_2_approval_flows')->insert([
            ['id' => 1, 'system_id' => 2, 'column_id' => 10, 'version' => 1, 'status' => 'history', 'flow_json' => '{"nodes":[]}', 'node_count' => 1, 'created_by' => 1, 'published_at' => '2026-11-01 10:00:00', 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00'],
            ['id' => 2, 'system_id' => 2, 'column_id' => 10, 'version' => 2, 'status' => 'active', 'flow_json' => $flow, 'node_count' => 3, 'created_by' => 1, 'published_at' => '2026-12-01 10:00:00', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00'],
            ['id' => 3, 'system_id' => 2, 'column_id' => 11, 'version' => 1, 'status' => 'draft', 'flow_json' => '{"nodes":[{"id":"d"}]}', 'node_count' => 1, 'created_by' => 1, 'published_at' => null, 'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00'],
        ]);
        $c->table('jdy2_company_7.system_5_approval_flows')->insert(['id' => 1, 'system_id' => 5, 'column_id' => 20, 'version' => 1, 'status' => 'active', 'flow_json' => '{}', 'node_count' => 2, 'created_by' => 1]);
        $now = Carbon::now();
        $c->table('jdy2_company_7.system_2_approval_instances')->insert([
            ['id' => 1, 'system_id' => 2, 'column_id' => 10, 'form_data' => '{"phone":"13800001111"}', 'status' => 'running', 'created_at' => $now->copy()->subDays(1)->toDateTimeString()],
            ['id' => 2, 'system_id' => 2, 'column_id' => 10, 'form_data' => '{}', 'status' => 'approved', 'created_at' => $now->copy()->subDays(40)->toDateTimeString()],
            ['id' => 3, 'system_id' => 2, 'column_id' => 10, 'form_data' => '{}', 'status' => 'paused', 'created_at' => $now->copy()->subDays(2)->toDateTimeString()],
        ]);
        $c->table('jdy2_company_7.system_2_approval_tasks')->insert([
            ['id' => 1, 'instance_id' => 1, 'status' => 'pending'],
            ['id' => 2, 'instance_id' => 1, 'status' => 'done'],
            ['id' => 3, 'instance_id' => 3, 'status' => 'pending'],
        ]);
    }

    /** X3 / 契约 23 E4：只认独立统计口令；网关转发时会自动附带的服务间口令、网关口令一律不认 */
    public function test_x3_only_stats_token_is_accepted(): void
    {
        $this->getJson(self::P.'?company_ids=1', ['X-Internal-Service-Token' => 'itok', 'X-Gateway-Internal-Token' => 'itok'])
            ->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::P.'?company_ids=1', ['X-Customer-Stats-Token' => 'itok', 'X-Internal-Service-Token' => 'itok'])->assertStatus(403);
        // 统计口令对了才进到参数校验
        $this->getJson(self::P.'?company_ids=0', $this->h())->assertStatus(422);
        $this->getJson(self::P.'?company_ids=0', ['X-Customer-Stats-Token' => 'stok'])->assertStatus(422);
    }

    public function test_token_required_and_fail_closed(): void
    {
        $this->getJson(self::P.'?company_ids=1')->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::P.'?company_ids=1', ['X-Internal-Service-Token' => 'bad'])->assertStatus(403);
        $this->getJson(self::P.'/1/inventory')->assertStatus(403);
        $this->getJson(self::P.'/1/flows/10')->assertStatus(403);
        config(['jdy2_customer_stats.stats_token' => '']);
        $this->getJson(self::P.'?company_ids=1', ['X-Internal-Service-Token' => ''])->assertStatus(403);
    }

    public function test_company_ids_validation(): void
    {
        $this->getJson(self::P, $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonPath('data', null);
        $this->getJson(self::P.'?company_ids=1,abc', $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::P.'?company_ids=0', $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::P.'?company_ids='.implode(',', range(1, 201)), $this->h())->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
        $res = $this->getJson(self::P.'?company_ids='.implode(',', range(1, 200)), $this->h())->assertOk();
        $this->assertCount(200, $res->json('data.companies'));
    }

    public function test_batch_counts_and_lazy_tables(): void
    {
        $this->seedData();
        $this->tenant(8); // 租户库在，但一张审批表都没建
        $res = $this->getJson(self::P.'?company_ids=7,8,9,7', $this->h())->assertOk()
            ->assertJsonPath('code', 'OK')->assertJsonPath('data.service', 'workflow')->assertJsonPath('data.schema_version', 1);
        $this->assertSame([7, 8, 9], array_keys($res->json('data.companies')));
        $this->assertStringEndsWith('+08:00', $res->json('data.generated_at'));
        $a = $res->json('data.companies.7');
        $this->assertTrue($a['tenant_db']);
        $this->assertSame(4, $a['flows']);
        $this->assertSame(3, $a['instances_total']);
        $this->assertSame(2, $a['instances_30d']);
        $this->assertSame(2, $a['todo_open']);
        $this->assertSame(3, $a['flow_columns']);
        $this->assertSame(2, $a['flows_active']);
        $this->assertSame(2, $a['instances_running']);
        $this->assertStringEndsWith('+08:00', $a['last_instance_at']);
        $b = $res->json('data.companies.8');
        $this->assertSame([true, 0, 0, 0], [$b['tenant_db'], $b['flows'], $b['instances_total'], $b['todo_open']]);
        $c = $res->json('data.companies.9');
        $this->assertSame([false, 0, null], [$c['tenant_db'], $c['flows'], $c['last_instance_at']]);
        $this->assertSame([], $res->json('data.errors'));
        $this->assertStringNotContainsString('13800001111', $res->getContent());
    }

    public function test_inventory_metadata_only(): void
    {
        $this->seedData();
        $res = $this->getJson(self::P.'/7/inventory', $this->h())->assertOk()->assertJsonPath('data.company_id', 7)
            ->assertJsonPath('data.summary.flows', 4)->assertJsonPath('data.truncated', false);
        $this->assertSame([10, 11, 20], array_keys($res->json('data.columns')));
        $c10 = $res->json('data.columns.10');
        $this->assertSame([2, 2, 2, 2, 3, 2, 2], [$c10['system_id'], $c10['flows'], $c10['active_version'], $c10['latest_version'], $c10['instances'], $c10['instances_30d'], $c10['instances_running']]);
        $this->assertSame([5, 1, 0], [$res->json('data.columns.20.system_id'), $res->json('data.columns.20.flows'), $res->json('data.columns.20.instances')]);
        $this->assertStringNotContainsString('S3CR3T', $res->getContent());
        $this->assertStringNotContainsString('flow_json', $res->getContent());
        $this->assertStringNotContainsString('13800001111', $res->getContent());
        config(['jdy2_customer_stats.inventory_limit' => 2]);
        $res = $this->getJson(self::P.'/7/inventory', $this->h())->assertOk()->assertJsonPath('data.truncated', true);
        $this->assertCount(2, $res->json('data.columns'));
        $this->getJson(self::P.'/99/inventory', $this->h())->assertOk()->assertJsonPath('data.summary.tenant_db', false)->assertJsonPath('data.columns', []);
    }

    public function test_flow_definition_readonly_and_masked(): void
    {
        $this->seedData();
        $res = $this->getJson(self::P.'/7/flows/10', $this->h())->assertOk()
            ->assertJsonPath('data.kind', 'flow')->assertJsonPath('data.id', '10')->assertJsonPath('data.readonly', true)
            ->assertJsonPath('data.flow_id', 2)->assertJsonPath('data.status', 'active')->assertJsonPath('data.system_id', 2)
            ->assertJsonPath('data.definition.version', 2)
            ->assertJsonPath('data.definition.nodes.0.config.webhook_secret', '***')
            ->assertJsonPath('data.definition.nodes.0.config.name', '主管');
        $this->assertStringNotContainsString('S3CR3T', $res->getContent());
        // 没有启用版本：取最新版本；别的系统表里的栏目也能找到
        $this->getJson(self::P.'/7/flows/11', $this->h())->assertOk()->assertJsonPath('data.status', 'draft');
        $this->getJson(self::P.'/7/flows/20', $this->h())->assertOk()->assertJsonPath('data.system_id', 5);
        $this->getJson(self::P.'/7/flows/99', $this->h())->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->getJson(self::P.'/8/flows/10', $this->h())->assertStatus(404);
        // 超过 2 MB → 413
        config(['jdy2_customer_stats.definition_max_bytes' => 100]);
        $this->getJson(self::P.'/7/flows/10', $this->h())->assertStatus(413)->assertJsonPath('code', 'DEFINITION_TOO_LARGE');
        // 只读：没有写口；不建表
        $this->postJson(self::P.'/7/flows/10', [], $this->h())->assertStatus(405);
        $this->assertSame(0, (int) DB::connection('w3')->selectOne("SELECT COUNT(*) AS c FROM jdy2_company_7.sqlite_master WHERE name = 'system_5_approval_instances'")->c);
    }
}

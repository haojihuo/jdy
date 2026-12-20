<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（W3 客户统计）：datafactory-service customer-stats。
 * 中心库与租户库都用 sqlite 内存库（租户库 ATTACH），只建本接口读到的列（列名取自线上表结构）。
 */
class Jdy2CustomerStatsTest extends TestCase
{
    private const P = '/api/v1/internal/customer-stats';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'w3',
            'database.connections.w3' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'jdy2_customer_stats.connection' => 'w3',
            'jdy2_customer_stats.stats_token' => 'stok',
            'jdy2_df.internal_token' => 'itok',
            'tenant.db_prefix' => 'jdy2_company_',
        ]);
        DB::purge('w3');
        $this->schema();
    }

    private function h(): array
    {
        // X3 / E4：custops 带统计口令；另带服务间口令只为过本服务的全局「先带后验」守卫
        return ['X-Customer-Stats-Token' => 'stok', 'X-Internal-Service-Token' => 'itok'];
    }

    private function schema(): void
    {
        $c = DB::connection('w3');
        $c->statement('CREATE TABLE df_flows (id INTEGER PRIMARY KEY, company_id INT, app_id INT, flow_code VARCHAR(64), flow_name VARCHAR(128), flow_type VARCHAR(32) NULL, status TINYINT, publish_status TINYINT, publish_version INT, published_at DATETIME NULL, canvas_json TEXT NULL, last_run_time DATETIME NULL, last_run_status VARCHAR(32) NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $c->statement('CREATE TABLE df_flow_schedules (id INTEGER PRIMARY KEY, company_id INT, app_id INT, flow_id INT, is_enabled TINYINT, cron_expression VARCHAR(128) NULL, next_run_at DATETIME NULL, last_scheduled_at DATETIME NULL)');
        $c->statement('CREATE TABLE df_data_sources (id INTEGER PRIMARY KEY, company_id INT, app_id INT, source_code VARCHAR(64), source_name VARCHAR(128), source_type VARCHAR(32), source_category VARCHAR(32), connection_type VARCHAR(32), config_json TEXT, status TINYINT, updated_at DATETIME NULL)');
        $c->statement('CREATE TABLE df_external_connections (id INTEGER PRIMARY KEY, company_id INT, app_id INT, connection_name VARCHAR(128), db_type VARCHAR(32), host VARCHAR(255), port INT, default_database VARCHAR(64), username VARCHAR(64), password_encrypted TEXT, status TINYINT, updated_at DATETIME NULL)');
        $c->statement('CREATE TABLE df_result_tables (id INTEGER PRIMARY KEY, company_id INT, app_id INT, flow_id INT, dataset_name VARCHAR(128), table_name VARCHAR(128), status TINYINT, last_update_time DATETIME NULL)');
        $c->statement('CREATE TABLE df_flow_runs (id INTEGER PRIMARY KEY, company_id INT, app_id INT, flow_id INT, status VARCHAR(32), error_message TEXT NULL, sql_snapshot TEXT NULL, created_at DATETIME NULL)');
        $c->statement('CREATE TABLE df_flow_nodes (id INTEGER PRIMARY KEY, company_id INT, app_id INT, flow_id INT, node_code VARCHAR(64), node_name VARCHAR(128), node_type VARCHAR(32), pos_x REAL, pos_y REAL, config_json TEXT, sort_no INT DEFAULT 0)');
        $c->statement('CREATE TABLE df_flow_edges (id INTEGER PRIMARY KEY, company_id INT, app_id INT, flow_id INT, edge_code VARCHAR(64), from_node_id INT, to_node_id INT, sort_no INT DEFAULT 0)');
        $c->statement('CREATE TABLE df_node_input_config (id INTEGER PRIMARY KEY, flow_id INT, node_id INT, data_source_id INT)');
    }

    private function seedData(): void
    {
        $c = DB::connection('w3');
        $now = Carbon::now();
        $c->table('df_flows')->insert([
            ['id' => 1, 'company_id' => 7, 'app_id' => 4, 'flow_code' => 'f1', 'flow_name' => '销售汇总', 'status' => 1, 'publish_status' => 1, 'publish_version' => 2, 'canvas_json' => '{"zoom":1,"db_password":"P@ss"}', 'updated_at' => '2026-12-01 10:00:00'],
            ['id' => 2, 'company_id' => 7, 'app_id' => 4, 'flow_code' => 'f2', 'flow_name' => '草稿', 'status' => 1, 'publish_status' => 0, 'publish_version' => 0, 'canvas_json' => null, 'updated_at' => '2026-12-02 10:00:00'],
            ['id' => 3, 'company_id' => 8, 'app_id' => 9, 'flow_code' => 'g1', 'flow_name' => '别家', 'status' => 1, 'publish_status' => 1, 'publish_version' => 1, 'canvas_json' => null, 'updated_at' => null],
        ]);
        $c->table('df_flow_schedules')->insert([
            ['company_id' => 7, 'app_id' => 4, 'flow_id' => 1, 'is_enabled' => 1, 'cron_expression' => '0 2 * * *'],
            ['company_id' => 7, 'app_id' => 4, 'flow_id' => 2, 'is_enabled' => 0, 'cron_expression' => null],
        ]);
        $c->table('df_data_sources')->insert([
            ['id' => 11, 'company_id' => 7, 'app_id' => 4, 'source_code' => 'cube_4_1', 'source_name' => '订单', 'source_type' => 'cube_form', 'source_category' => 'form', 'connection_type' => 'internal', 'config_json' => '{"password":"DBPASS"}', 'status' => 1],
            ['id' => 12, 'company_id' => 7, 'app_id' => 4, 'source_code' => 'x', 'source_name' => '停用', 'source_type' => 'mysql', 'source_category' => 'external', 'connection_type' => 'external', 'config_json' => '{}', 'status' => 0],
        ]);
        $c->table('df_external_connections')->insert(['id' => 21, 'company_id' => 7, 'app_id' => 4, 'connection_name' => 'ERP 库', 'db_type' => 'mysql', 'host' => '10.0.0.8', 'port' => 3306, 'default_database' => 'erp', 'username' => 'erpuser', 'password_encrypted' => 'ENCRYPTEDBLOB', 'status' => 1]);
        $c->table('df_result_tables')->insert([
            ['company_id' => 7, 'app_id' => 4, 'flow_id' => 1, 'dataset_name' => '销售汇总', 'table_name' => 'df_rt_7_4_out_abc', 'status' => 1],
        ]);
        $c->table('df_flow_runs')->insert([
            ['company_id' => 7, 'app_id' => 4, 'flow_id' => 1, 'status' => 'success', 'error_message' => null, 'created_at' => $now->copy()->subDays(1)->toDateTimeString()],
            ['company_id' => 7, 'app_id' => 4, 'flow_id' => 1, 'status' => 'failed', 'error_message' => 'SQLSTATE secret detail', 'created_at' => $now->copy()->subDays(2)->toDateTimeString()],
            ['company_id' => 7, 'app_id' => 4, 'flow_id' => 1, 'status' => 'failed', 'error_message' => null, 'created_at' => $now->copy()->subDays(45)->toDateTimeString()],
            ['company_id' => 7, 'app_id' => 4, 'flow_id' => 2, 'status' => 'running', 'error_message' => null, 'created_at' => $now->toDateTimeString()],
        ]);
        $c->table('df_flow_nodes')->insert([
            ['id' => 101, 'company_id' => 7, 'app_id' => 4, 'flow_id' => 1, 'node_code' => 'in1', 'node_name' => '输入', 'node_type' => 'input', 'pos_x' => 1, 'pos_y' => 2, 'config_json' => '{"datasetCode":"cube_4_1","connection":{"username":"u","password":"PW"}}', 'sort_no' => 1],
            ['id' => 102, 'company_id' => 7, 'app_id' => 4, 'flow_id' => 1, 'node_code' => 'out1', 'node_name' => '输出', 'node_type' => 'output', 'pos_x' => 3, 'pos_y' => 4, 'config_json' => '{"output_dataset_name":"销售汇总"}', 'sort_no' => 2],
        ]);
        $c->table('df_flow_edges')->insert(['company_id' => 7, 'app_id' => 4, 'flow_id' => 1, 'edge_code' => 'e1', 'from_node_id' => 101, 'to_node_id' => 102]);
        $c->table('df_node_input_config')->insert(['flow_id' => 1, 'node_id' => 101, 'data_source_id' => 11]);
        $c->statement("ATTACH DATABASE ':memory:' AS jdy2_company_7");
        $c->statement('CREATE TABLE jdy2_company_7.df_rt_7_4_out_abc (id INTEGER PRIMARY KEY, v TEXT)');
        $c->statement('CREATE TABLE jdy2_company_7.system_apps (id INTEGER PRIMARY KEY)');
    }

    /** X3 / 契约 23 E4：只认独立统计口令；网关转发时会自动附带的服务间口令、网关口令一律不认 */
    public function test_x3_only_stats_token_is_accepted(): void
    {
        $this->getJson(self::P.'?company_ids=7', ['X-Internal-Service-Token' => 'itok', 'X-Gateway-Internal-Token' => 'itok'])
            ->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::P.'?company_ids=7', ['X-Customer-Stats-Token' => 'itok', 'X-Internal-Service-Token' => 'itok'])->assertStatus(403);
        // 统计口令对了才进到参数校验
        $this->getJson(self::P.'?company_ids=0', $this->h())->assertStatus(422);
        $this->getJson(self::P.'?company_ids=0', ['X-Customer-Stats-Token' => 'stok'])->assertStatus(422);
    }

    public function test_token_required(): void
    {
        $this->getJson(self::P.'?company_ids=7')->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::P.'/7/inventory', ['X-Internal-Service-Token' => 'x'])->assertStatus(403);
        $this->getJson(self::P.'/7/flows/1')->assertStatus(403);
        config(['jdy2_customer_stats.stats_token' => '']);
        $this->getJson(self::P.'?company_ids=7', ['X-Internal-Service-Token' => ''])->assertStatus(403);
    }

    public function test_company_ids_validation(): void
    {
        $this->getJson(self::P, $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::P.'?company_ids=-1', $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::P.'?company_ids='.implode(',', range(1, 201)), $this->h())->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
    }

    public function test_batch_counts(): void
    {
        $this->seedData();
        $res = $this->getJson(self::P.'?company_ids=7,8,9', $this->h())->assertOk()->assertJsonPath('data.service', 'datafactory');
        $a = $res->json('data.companies.7');
        $this->assertSame(
            [2, 1, 1, 3, 1, 1, 2, 1, 1, 1, 1],
            [$a['flows'], $a['flows_published'], $a['schedules'], $a['runs_30d'], $a['runs_failed_30d'], $a['result_tables'], $a['flows_enabled'], $a['data_sources'], $a['external_connections'], $a['runs_running'], $a['result_tables_physical']]
        );
        $this->assertArrayHasKey('result_rows', $a);
        $this->assertStringEndsWith('+08:00', $a['last_run_at']);
        $b = $res->json('data.companies.8');
        $this->assertSame([1, 0, 0], [$b['flows'], $b['runs_30d'], $b['result_tables_physical']]);
        $c = $res->json('data.companies.9');
        $this->assertSame([0, 0, null], [$c['flows'], $c['result_rows'], $c['last_run_at']]);
        foreach (['ENCRYPTEDBLOB', 'erpuser', '10.0.0.8', 'DBPASS', 'SQLSTATE'] as $leak) {
            $this->assertStringNotContainsString($leak, $res->getContent());
        }
    }

    public function test_inventory_metadata_only(): void
    {
        $this->seedData();
        $res = $this->getJson(self::P.'/7/inventory', $this->h())->assertOk()->assertJsonPath('data.summary.flows', 2)
            ->assertJsonCount(2, 'data.flows')->assertJsonCount(1, 'data.result_tables')->assertJsonCount(2, 'data.data_sources')->assertJsonCount(1, 'data.external_connections')
            ->assertJsonPath('data.truncated', false);
        $f = $res->json('data.flows.0');
        $this->assertSame(['销售汇总', true, true, 2, 1, '0 2 * * *'], [$f['name'], $f['published'], $f['scheduled'], $f['runs_30d'], $f['runs_failed_30d'], $f['cron']]);
        $this->assertFalse($res->json('data.flows.1.scheduled'));
        $this->assertTrue($res->json('data.result_tables.0.exists'));
        $this->assertSame(['connection_id' => 21, 'type' => 'mysql'], $res->json('data.external_connections.0'));
        foreach (['ENCRYPTEDBLOB', 'erpuser', '10.0.0.8', 'DBPASS', 'config_json', 'P@ss', '别家', 'ERP 库'] as $leak) {
            $this->assertStringNotContainsString($leak, $res->getContent());
        }
        config(['jdy2_customer_stats.inventory_limit' => 1]);
        $this->getJson(self::P.'/7/inventory', $this->h())->assertOk()->assertJsonCount(1, 'data.flows')->assertJsonPath('data.truncated', true);
    }

    public function test_flow_canvas_readonly_and_masked(): void
    {
        $this->seedData();
        DB::connection('w3')->table('df_flow_nodes')->where('id', 102)->update(['config_json' => '{"output_dataset_name":"销售汇总","sql":"select * from t where u=\'root\' and p=\'xx\'","external_connection":{"id":21,"db_type":"mysql","host":"10.0.0.8","username":"erpuser"}}']);
        $res = $this->getJson(self::P.'/7/flows/1', $this->h())->assertOk()->assertJsonPath('data.readonly', true)
            ->assertJsonPath('data.kind', 'df_flow')->assertJsonPath('data.id', '1')->assertJsonPath('data.name', '销售汇总')
            ->assertJsonCount(2, 'data.definition.nodes')->assertJsonCount(1, 'data.definition.edges')
            ->assertJsonPath('data.definition.edges.0.from_client_id', 'in1')
            ->assertJsonPath('data.definition.nodes.0.config.datasetCode', 'cube_4_1')
            ->assertJsonPath('data.definition.nodes.0.config.connection.connection_id', null)
            ->assertJsonPath('data.definition.nodes.1.config.sql', '***')
            ->assertJsonPath('data.definition.nodes.1.config.external_connection', ['connection_id' => 21, 'type' => 'mysql'])
            ->assertJsonPath('data.definition.canvas_json.db_password', '***')
            ->assertJsonPath('data.definition.data_sources.0.source_name', '订单');
        foreach (['"PW"', 'P@ss', 'DBPASS', 'ENCRYPTEDBLOB', 'root', '10.0.0.8', 'erpuser'] as $leak) {
            $this->assertStringNotContainsString($leak, $res->getContent());
        }
        // 别家企业的流程、不存在的流程：404
        $this->getJson(self::P.'/7/flows/3', $this->h())->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->getJson(self::P.'/7/flows/999', $this->h())->assertStatus(404);
        $this->deleteJson(self::P.'/7/flows/1', [], $this->h())->assertStatus(405);
        config(['jdy2_customer_stats.definition_max_bytes' => 50]);
        $this->getJson(self::P.'/7/flows/1', $this->h())->assertStatus(413);
    }
}

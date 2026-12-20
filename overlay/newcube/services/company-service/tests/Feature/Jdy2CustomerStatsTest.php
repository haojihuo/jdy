<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（W3 客户统计，C0 §3.1）：company-service customer-stats。
 * 主库走 phpunit 的 sqlite 内存库（RefreshDatabase）；租户库用另一条 sqlite 连接 ATTACH ':memory:' AS jdy2_company_<id> 模拟。
 */
class Jdy2CustomerStatsTest extends TestCase
{
    use RefreshDatabase;

    private const P = '/api/v1/internal/customer-stats';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.w3' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'jdy2_customer_stats.connection' => 'w3',
            'jdy2_customer_stats.stats_token' => 'stok',
            'services.internal.token' => 'itok',
            'services.rules.url' => '',
            'tenant.db_prefix' => 'jdy2_company_',
            'tenant.app_table_prefix' => 'system_',
            'jdy2.org_guard' => false,
            'jdy2.company_write_guard' => 'off',
        ]);
        DB::purge('w3');
    }

    private function h(): array
    {
        // X3 / E4：custops 带统计口令；另带服务间口令只为过本服务的全局「先带后验」守卫
        return ['X-Customer-Stats-Token' => 'stok', 'X-Internal-Service-Token' => 'itok'];
    }

    private function company(int $id, string $name, array $extra = []): void
    {
        DB::table('companies')->insert(array_merge([
            'id' => $id, 'name' => $name, 'code' => 'C'.$id, 'status' => 'active', 'creator_user_id' => 100 + $id,
            'registered_at' => '2026-11-01 08:00:00', 'provision_status' => 'ready', 'created_at' => now(), 'updated_at' => now(),
            'wechat_appsecret' => 'WXSECRET'.$id,
        ], $extra));
    }

    private function tenant(int $cid): void
    {
        $c = DB::connection('w3');
        $c->statement("ATTACH DATABASE ':memory:' AS jdy2_company_{$cid}");
        $s = "jdy2_company_{$cid}";
        $c->statement("CREATE TABLE {$s}.system_apps (id INTEGER PRIMARY KEY, name VARCHAR(64), icon VARCHAR(64), code VARCHAR(64), created_by_user_id INT, created_at DATETIME, updated_at DATETIME)");
        $c->statement("CREATE TABLE {$s}.system_columns (id INTEGER PRIMARY KEY, system_app_id INT, parent_id INT, node_type VARCHAR(32), name VARCHAR(64), sort_no DECIMAL(20,6), code VARCHAR(64), status VARCHAR(16), version INT, deleted_at DATETIME NULL, created_at DATETIME, updated_at DATETIME)");
        $c->statement("CREATE TABLE {$s}.iam_user (id INTEGER PRIMARY KEY, company_id INT, user_id INT, display_name VARCHAR(64), email VARCHAR(64), permission_level VARCHAR(16), employment_status INT, deleted_at DATETIME NULL)");
        $c->statement("CREATE TABLE {$s}.org_dept (id INTEGER PRIMARY KEY, company_id INT, name VARCHAR(64), deleted_at DATETIME NULL)");
        $c->statement("CREATE TABLE {$s}.dashboard_definitions (id INTEGER PRIMARY KEY, system_app_id INT, column_id INT, version INT, schema_json TEXT, created_by INT, created_at DATETIME, updated_at DATETIME)");
    }

    private function seedTenant(): void
    {
        $this->company(7, '客户甲');
        $this->company(8, '客户乙（无租户库）');
        DB::table('company_cert_profiles')->insert(['company_id' => 7, 'credit_code' => '91330000X', 'industry' => '制造业',
            'business_address' => '浙江省杭州市西湖区文三路 100 号 3 楼', 'legal_representative' => '张三', 'legal_phone' => '13800001111',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('company_follow_ups')->insert(['company_id' => 7, 'customer_portrait' => '画像正文', 'followers_json' => json_encode([['id' => '1', 'name' => '销售小王']]),
            'created_at' => now(), 'updated_at' => now()]);

        $this->tenant(7);
        $c = DB::connection('w3');
        $s = 'jdy2_company_7';
        $c->table("{$s}.system_apps")->insert([
            ['id' => 1, 'name' => '采购系统', 'code' => 'a', 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-02 10:00:00'],
            ['id' => 2, 'name' => '仓储系统', 'code' => 'b', 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-03 10:00:00'],
        ]);
        $c->table("{$s}.system_columns")->insert([
            ['id' => 10, 'system_app_id' => 1, 'parent_id' => 0, 'node_type' => 'group', 'name' => '采购', 'sort_no' => 1, 'code' => 'c10', 'status' => 'enabled', 'version' => 1, 'deleted_at' => null, 'created_at' => now(), 'updated_at' => '2026-12-01 10:00:00'],
            ['id' => 11, 'system_app_id' => 1, 'parent_id' => 10, 'node_type' => 'flow_form', 'name' => '采购申请', 'sort_no' => 2, 'code' => 'c11', 'status' => 'enabled', 'version' => 1, 'deleted_at' => null, 'created_at' => now(), 'updated_at' => '2026-12-02 10:00:00'],
            ['id' => 12, 'system_app_id' => 1, 'parent_id' => 10, 'node_type' => 'dashboard', 'name' => '采购看板', 'sort_no' => 3, 'code' => 'c12', 'status' => 'enabled', 'version' => 1, 'deleted_at' => null, 'created_at' => now(), 'updated_at' => '2026-12-02 10:00:00'],
            ['id' => 13, 'system_app_id' => 2, 'parent_id' => 0, 'node_type' => 'form', 'name' => '入库单', 'sort_no' => 1, 'code' => 'c13', 'status' => 'enabled', 'version' => 1, 'deleted_at' => null, 'created_at' => now(), 'updated_at' => '2026-12-02 10:00:00'],
            ['id' => 14, 'system_app_id' => 2, 'parent_id' => 0, 'node_type' => 'weird', 'name' => '怪节点', 'sort_no' => 2, 'code' => 'c14', 'status' => 'enabled', 'version' => 1, 'deleted_at' => null, 'created_at' => now(), 'updated_at' => '2026-12-02 10:00:00'],
            ['id' => 15, 'system_app_id' => 2, 'parent_id' => 0, 'node_type' => 'form', 'name' => '已删表单', 'sort_no' => 3, 'code' => 'c15', 'status' => 'enabled', 'version' => 1, 'deleted_at' => '2026-12-03 10:00:00', 'created_at' => now(), 'updated_at' => '2026-12-03 10:00:00'],
        ]);
        $c->table("{$s}.iam_user")->insert([
            ['id' => 1, 'company_id' => 7, 'user_id' => 501, 'display_name' => '李四', 'email' => 'li@example.com', 'permission_level' => 'super_admin', 'employment_status' => 1, 'deleted_at' => null],
            ['id' => 2, 'company_id' => 7, 'user_id' => 502, 'display_name' => '王五', 'email' => null, 'permission_level' => 'admin', 'employment_status' => 1, 'deleted_at' => null],
            ['id' => 3, 'company_id' => 7, 'user_id' => 503, 'display_name' => '赵六', 'email' => null, 'permission_level' => 'employee', 'employment_status' => 1, 'deleted_at' => null],
            ['id' => 4, 'company_id' => 7, 'user_id' => 504, 'display_name' => '离职', 'email' => null, 'permission_level' => 'employee', 'employment_status' => 2, 'deleted_at' => null],
            ['id' => 5, 'company_id' => 7, 'user_id' => 505, 'display_name' => '删掉', 'email' => null, 'permission_level' => 'admin', 'employment_status' => 1, 'deleted_at' => '2026-12-01 00:00:00'],
        ]);
        $c->table("{$s}.org_dept")->insert([['id' => 1, 'company_id' => 7, 'name' => '总部', 'deleted_at' => null], ['id' => 2, 'company_id' => 7, 'name' => '旧部门', 'deleted_at' => '2026-12-01 00:00:00']]);
        $c->table("{$s}.dashboard_definitions")->insert([
            ['id' => 1, 'system_app_id' => 1, 'column_id' => 12, 'version' => 1, 'schema_json' => '{"widgets":[]}', 'created_by' => 1, 'created_at' => now(), 'updated_at' => '2026-12-01 09:00:00'],
            ['id' => 2, 'system_app_id' => 1, 'column_id' => 12, 'version' => 2, 'created_by' => 1, 'created_at' => now(), 'updated_at' => '2026-12-02 09:00:00',
                'schema_json' => json_encode(['pageName' => '采购看板', 'widgets' => [['widgetId' => 'w1', 'title' => '金额', 'dataSource' => ['api_token' => 'TOKVALUE', 'form_key' => 'fk_1'], 'sampleData' => [['客户' => '机密客户名']]]]])],
        ]);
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

    public function test_token_required_and_fail_closed(): void
    {
        $this->getJson(self::P.'?company_ids=7')->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::P.'?company_ids=7', ['X-Internal-Service-Token' => 'bad'])->assertStatus(403);
        $this->getJson(self::P.'/companies', ['X-Internal-Service-Token' => 'bad'])->assertStatus(403);
        $this->getJson(self::P.'/7/inventory', ['X-Internal-Service-Token' => 'bad'])->assertStatus(403);
        $this->getJson(self::P.'/7/columns/12', ['X-Internal-Service-Token' => 'bad'])->assertStatus(403);
        // 身份头不能替代口令
        $this->getJson(self::P.'?company_ids=7', ['X-Company-Id' => '7', 'X-User-Id' => '1'])->assertStatus(403);
        config(['jdy2_customer_stats.stats_token' => '']);
        $this->getJson(self::P.'?company_ids=7', ['X-Internal-Service-Token' => ''])->assertStatus(403);
        $this->getJson(self::P.'?company_ids=7', ['X-Internal-Service-Token' => 'itok'])->assertStatus(403);
    }

    public function test_validation(): void
    {
        foreach (['', 'abc', '0', '-1', '1,,2', '1.5'] as $bad) {
            $this->getJson(self::P.'?company_ids='.urlencode($bad), $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonPath('data', null);
        }
        $this->getJson(self::P.'?company_ids='.implode(',', range(1, 201)), $this->h())->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
        // 去重后 200 个可以
        $this->getJson(self::P.'?company_ids='.implode(',', range(1, 200)).',1', $this->h())->assertOk();
        $this->getJson(self::P.'/companies?limit=201', $this->h())->assertStatus(422);
        $this->getJson(self::P.'/companies?after_id=x', $this->h())->assertStatus(422);
        $this->getJson(self::P.'/abc/inventory', $this->h())->assertStatus(404);
    }

    public function test_batch_counts_and_lazy_tables(): void
    {
        $this->seedTenant();
        $r = $this->getJson(self::P.'?company_ids=7,8,999', $this->h())->assertOk()->assertJsonPath('code', 'OK');
        $r->assertJsonPath('data.service', 'company')->assertJsonPath('data.schema_version', 1);
        $d = $r->json('data.companies');
        $this->assertSame(['7', '8', '999'], array_map('strval', array_keys($d)));

        $a = $d['7'];
        $this->assertTrue($a['exists']);
        $this->assertTrue($a['tenant_db']);
        $this->assertSame(2, $a['systems']);
        $this->assertSame(5, $a['columns_total'], '已删栏目不算');
        $this->assertSame(['group' => 1, 'form' => 1, 'flow_form' => 1, 'dashboard' => 1, 'aggregate' => 0, 'custom_page' => 0, 'other' => 1], $a['columns_by_type']);
        $this->assertSame(3, $a['members'], '离职 / 删除不算');
        $this->assertSame(2, $a['admins']);
        $this->assertSame(501, $a['owner_user_id']);
        $this->assertSame(1, $a['depts']);
        $this->assertSame(1, $a['dashboards'], '同栏目多版本按 1 个');
        $this->assertSame(2, $a['dashboard_versions']);
        $this->assertSame(0, $a['aggregates'], '懒建表不存在 → 0');
        $this->assertSame(0, $a['qr_codes']);
        $this->assertSame(0, $a['msg_tasks']);
        $this->assertNull($a['max_employees'], 'rules 未配置 → null');
        $this->assertArrayHasKey('tenant_db_mb', $a);

        $b = $d['8'];
        $this->assertTrue($b['exists']);
        $this->assertFalse($b['tenant_db']);
        $this->assertSame(0, $b['systems']);
        $this->assertSame(0, $b['members']);
        $this->assertSame(0.0, (float) $b['tenant_db_mb']);
        $this->assertFalse($d['999']['exists']);

        $raw = $r->getContent();
        foreach (['李四', 'li@example.com', 'WXSECRET', '13800001111'] as $leak) {
            $this->assertStringNotContainsString($leak, $raw);
        }
    }

    public function test_companies_roster_paginates(): void
    {
        $this->seedTenant();
        $this->company(9, '客户丙', ['status' => 'suspended', 'registered_at' => null]);
        DB::table('company_cert_applications')->insert(['company_id' => 9, 'applicant_user_id' => 1, 'action' => 'submit', 'source' => 'user', 'status' => 'pending',
            'submitted_company_name' => '客户丙', 'industry' => '零售', 'register_address' => '广东省深圳市南山区科技园', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $r = $this->getJson(self::P.'/companies?after_id=0&limit=2', $this->h())->assertOk();
        $items = $r->json('data.items');
        $this->assertSame([7, 8], array_column($items, 'id'));
        $this->assertSame(8, $r->json('data.next_after_id'));
        $first = $items[0];
        $this->assertSame('客户甲', $first['name']);
        $this->assertSame('approved', $first['cert_status']);
        $this->assertSame('制造业', $first['industry']);
        $this->assertSame('浙江省 杭州市', $first['region']);
        $this->assertSame(['销售小王'], $first['follower_names']);
        $this->assertSame(107, $first['creator_user_id']);
        $this->assertStringEndsWith('+08:00', (string) $first['registered_at']);
        $this->assertSame('none', $items[1]['cert_status']);
        $this->assertSame([], $items[1]['follower_names']);

        $r2 = $this->getJson(self::P.'/companies?after_id=8&limit=2', $this->h())->assertOk();
        $this->assertSame([9], array_column($r2->json('data.items'), 'id'));
        $this->assertNull($r2->json('data.next_after_id'));
        $c = $r2->json('data.items.0');
        $this->assertSame('suspended', $c['status']);
        $this->assertSame('pending', $c['cert_status']);
        $this->assertSame('广东省 深圳市', $c['region']);
        $this->assertNotNull($c['registered_at'], '没有 registered_at 用 created_at');

        $raw = $r->getContent().$r2->getContent();
        foreach (['文三路', '张三', '13800001111', 'WXSECRET', '画像正文', '91330000X'] as $leak) {
            $this->assertStringNotContainsString($leak, $raw);
        }
    }

    public function test_inventory_tree_and_definition(): void
    {
        $this->seedTenant();
        $r = $this->getJson(self::P.'/7/inventory', $this->h())->assertOk();
        $r->assertJsonPath('data.company_id', 7)->assertJsonPath('data.truncated', false)->assertJsonPath('data.summary.systems', 2);
        $systems = $r->json('data.systems');
        $this->assertSame([1, 2], array_column($systems, 'id'));
        $this->assertSame('采购系统', $systems[0]['name']);
        $this->assertSame([10, 11, 12], array_column($systems[0]['columns'], 'id'));
        $this->assertSame(10, $systems[0]['columns'][1]['parent_id']);
        $this->assertSame('flow_form', $systems[0]['columns'][1]['node_type']);
        $this->assertSame([13, 14], array_column($systems[1]['columns'], 'id'), '已删栏目不列');
        $this->assertSame(['qr_codes' => 0, 'msg_tasks' => 0], $r->json('data.counts'));

        // 无租户库：空树
        $this->getJson(self::P.'/8/inventory', $this->h())->assertOk()->assertJsonPath('data.systems', [])->assertJsonPath('data.summary.tenant_db', false);

        // 仪表盘定义：最新版本，口令打码，示例数据去掉，form_key 保留
        $d = $this->getJson(self::P.'/7/columns/12', $this->h())->assertOk();
        $d->assertJsonPath('data.kind', 'dashboard')->assertJsonPath('data.id', '12')->assertJsonPath('data.name', '采购看板')
            ->assertJsonPath('data.version', 2)->assertJsonPath('data.definition.widgets.0.dataSource.api_token', '***')
            ->assertJsonPath('data.definition.widgets.0.dataSource.form_key', 'fk_1');
        $this->assertStringNotContainsString('TOKVALUE', $d->getContent());
        $this->assertStringNotContainsString('机密客户名', $d->getContent());
        $this->assertArrayNotHasKey('sampleData', $d->json('data.definition.widgets.0'));

        // 非仪表盘 / 聚合、不存在、跨企业 → 404
        $this->getJson(self::P.'/7/columns/11', $this->h())->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->getJson(self::P.'/7/columns/999', $this->h())->assertStatus(404);
        $this->getJson(self::P.'/8/columns/12', $this->h())->assertStatus(404);
        $this->getJson(self::P.'/999/columns/12', $this->h())->assertStatus(404);

        // 只读：调用前后租户库表不变（不懒建）
        $tables = fn () => collect(DB::connection('w3')->select("SELECT name FROM jdy2_company_7.sqlite_master WHERE type='table'"))->pluck('name')->sort()->values()->all();
        $before = $tables();
        $this->getJson(self::P.'?company_ids=7', $this->h())->assertOk();
        $this->getJson(self::P.'/7/inventory', $this->h())->assertOk();
        $this->assertSame($before, $tables());
    }

    public function test_b1_split_column_tables_are_counted(): void
    {
        $this->company(7, '客户甲');
        $this->tenant(7);
        $c = DB::connection('w3');
        $c->statement('CREATE TABLE jdy2_company_7.system_3_columns (id INTEGER PRIMARY KEY, system_app_id INT, parent_id INT, node_type VARCHAR(32), name VARCHAR(64), sort_no DECIMAL(20,6), status VARCHAR(16), deleted_at DATETIME NULL, updated_at DATETIME)');
        $c->table('jdy2_company_7.system_apps')->insert(['id' => 3, 'name' => '分表系统', 'code' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $c->table('jdy2_company_7.system_3_columns')->insert([
            ['id' => 1, 'system_app_id' => 3, 'parent_id' => 0, 'node_type' => 'aggregate', 'name' => '汇总', 'sort_no' => 1, 'status' => 'enabled', 'deleted_at' => null, 'updated_at' => now()],
            ['id' => 2, 'system_app_id' => 3, 'parent_id' => 0, 'node_type' => 'custom_page', 'name' => '页面', 'sort_no' => 2, 'status' => 'enabled', 'deleted_at' => null, 'updated_at' => now()],
        ]);
        $a = $this->getJson(self::P.'?company_ids=7', $this->h())->assertOk()->json('data.companies.7');
        $this->assertSame(2, $a['columns_total']);
        $this->assertSame(1, $a['columns_by_type']['aggregate']);
        $this->assertSame(1, $a['columns_by_type']['custom_page']);
        $inv = $this->getJson(self::P.'/7/inventory', $this->h())->assertOk();
        $this->assertSame([1, 2], array_column($inv->json('data.systems.0.columns'), 'id'));
        // 聚合栏目有栏目没定义 → 404
        $this->getJson(self::P.'/7/columns/1', $this->h())->assertStatus(404);
        unset($a);
        Carbon::setTestNow();
    }
}

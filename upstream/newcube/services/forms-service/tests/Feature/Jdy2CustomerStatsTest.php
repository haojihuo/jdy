<?php

namespace Tests\Feature;

use App\Jdy2\CustomerStats\FormsMongoStats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（W3 客户统计，C0 §3.3）：forms-service customer-stats。
 * 租户库用 sqlite ATTACH ':memory:' AS jdy2_company_<id> 模拟；Mongo 用替身（只回 dbStats 字节数与 schema 文档）。
 */
class Jdy2CustomerStatsTest extends TestCase
{
    private const P = '/api/v1/internal/customer-stats';

    /** @var array<string, array<string, mixed>> collection/oid => doc */
    private array $docs = [];

    private ?int $mongoBytes = 3 * 1048576;

    /** @var list<string> */
    private array $mongoCalls = [];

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
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'Asia/Shanghai'));
        $mongo = Mockery::mock(FormsMongoStats::class);
        $mongo->shouldReceive('dbBytes')->andReturnUsing(function (string $db) {
            $this->mongoCalls[] = 'stats:'.$db;

            return $this->mongoBytes;
        });
        $mongo->shouldReceive('schemaDocument')->andReturnUsing(function (string $db, string $col, string $oid) {
            $this->mongoCalls[] = "doc:{$db}.{$col}:{$oid}";

            return $this->docs[$db.'.'.$col.':'.$oid] ?? null;
        });
        $this->app->instance(FormsMongoStats::class, $mongo);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function h(): array
    {
        // X3 / E4：custops 带统计口令；另带服务间口令只为过本服务的全局「先带后验」守卫
        return ['X-Customer-Stats-Token' => 'stok', 'X-Internal-Service-Token' => 'itok'];
    }

    private function tenant(int $cid, bool $withIndex = true): void
    {
        $c = DB::connection('w3');
        $c->statement("ATTACH DATABASE ':memory:' AS jdy2_company_{$cid}");
        $c->statement("CREATE TABLE jdy2_company_{$cid}.form_designer_definitions (id INTEGER PRIMARY KEY, system_id INT, column_id INT, mongo_object_id VARCHAR(24), form_key VARCHAR(64), title VARCHAR(64), version INT, status VARCHAR(16), created_by INT, created_at DATETIME, updated_at DATETIME)");
        if ($withIndex) {
            $c->statement("CREATE TABLE jdy2_company_{$cid}.form_instances_index (id INTEGER PRIMARY KEY, definition_id INT, mongo_instance_id VARCHAR(24), system_id INT, column_id INT, status VARCHAR(16), created_by INT, created_at DATETIME, updated_at DATETIME)");
        }
    }

    private function seedTenant(): void
    {
        $this->tenant(7);
        $this->tenant(9, false); // 有定义、从没提交过记录：索引表懒建不存在
        $c = DB::connection('w3');
        $c->table('jdy2_company_7.form_designer_definitions')->insert([
            ['id' => 1, 'system_id' => 1, 'column_id' => 11, 'mongo_object_id' => str_repeat('a', 24), 'form_key' => 'f11', 'title' => '采购申请', 'version' => 1, 'status' => 'draft', 'created_by' => 1, 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00'],
            ['id' => 2, 'system_id' => 1, 'column_id' => 11, 'mongo_object_id' => str_repeat('b', 24), 'form_key' => 'f11', 'title' => '采购申请', 'version' => 1, 'status' => 'draft', 'created_by' => 1, 'created_at' => '2026-11-05 10:00:00', 'updated_at' => '2026-11-05 10:00:00'],
            ['id' => 3, 'system_id' => 1, 'column_id' => 11, 'mongo_object_id' => str_repeat('c', 24), 'form_key' => 'f11', 'title' => '采购申请', 'version' => 1, 'status' => 'draft', 'created_by' => 1, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00'],
            ['id' => 4, 'system_id' => 2, 'column_id' => 13, 'mongo_object_id' => str_repeat('d', 24), 'form_key' => 'f13', 'title' => '入库单', 'version' => 1, 'status' => 'draft', 'created_by' => 1, 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-02 10:00:00'],
        ]);
        $rows = [];
        $id = 0;
        // 栏目 11：近 30 天 2 条（含今天）、更早 1 条、删除 1 条、草稿 1 条（算记录）
        foreach ([['2026-12-08 01:00:00', 'submitted'], ['2026-11-09 08:00:00', 'submitted'], ['2026-10-01 08:00:00', 'submitted'], ['2026-12-07 08:00:00', 'deleted'], ['2026-11-20 08:00:00', 'draft']] as [$at, $st]) {
            $rows[] = ['id' => ++$id, 'definition_id' => 3, 'mongo_instance_id' => sprintf('%024d', $id), 'system_id' => 1, 'column_id' => 11, 'status' => $st, 'created_by' => 5, 'created_at' => $at, 'updated_at' => $at];
        }
        $rows[] = ['id' => ++$id, 'definition_id' => 4, 'mongo_instance_id' => sprintf('%024d', $id), 'system_id' => 2, 'column_id' => 13, 'status' => 'submitted', 'created_by' => 5, 'created_at' => '2026-11-01 08:00:00', 'updated_at' => '2026-11-01 08:00:00'];
        $c->table('jdy2_company_7.form_instances_index')->insert($rows);
        $c->table('jdy2_company_9.form_designer_definitions')->insert(['id' => 1, 'system_id' => 1, 'column_id' => 5, 'mongo_object_id' => str_repeat('e', 24), 'form_key' => 'x', 'title' => 'x', 'version' => 1, 'status' => 'draft', 'created_by' => 1, 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00']);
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
        $this->getJson(self::P.'?company_ids=7', ['X-Internal-Service-Token' => 'nope'])->assertStatus(403);
        $this->getJson(self::P.'/7/inventory', ['X-Internal-Service-Token' => 'nope'])->assertStatus(403);
        $this->getJson(self::P.'/7/forms/11/schema', ['X-Company-Id' => '7', 'X-User-Id' => '1'])->assertStatus(403);
        config(['jdy2_customer_stats.stats_token' => '']);
        $this->getJson(self::P.'?company_ids=7', $this->h())->assertStatus(403);
        $this->assertSame([], $this->mongoCalls);
    }

    public function test_validation(): void
    {
        foreach (['', 'x', '0', '-3', '2,,3'] as $bad) {
            $this->getJson(self::P.'?company_ids='.urlencode($bad), $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        }
        $this->getJson(self::P.'?company_ids='.implode(',', range(1, 201)), $this->h())->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
        $this->getJson(self::P.'/7x/inventory', $this->h())->assertStatus(404);
    }

    public function test_batch_counts_lazy_tables_and_mongo_down(): void
    {
        $this->seedTenant();
        $r = $this->getJson(self::P.'?company_ids=7,9,8', $this->h())->assertOk()->assertJsonPath('data.service', 'forms');
        $a = $r->json('data.companies.7');
        $this->assertTrue($a['tenant_db']);
        $this->assertSame(2, $a['forms_total']);
        $this->assertSame(4, $a['definition_versions']);
        $this->assertSame(5, $a['records_total'], '删除的不算，草稿算');
        $this->assertSame(1, $a['records_deleted']);
        $this->assertSame(1, $a['drafts']);
        $this->assertSame(3, $a['records_30d'], '近 30 天含今天：12-08、11-09、11-20');
        $this->assertSame('2026-12-08T09:00:00+08:00', $a['last_record_at']);
        $this->assertEquals(3.0, $a['mongo_mb']);

        $b = $r->json('data.companies.9');
        $this->assertSame(1, $b['forms_total']);
        $this->assertSame(0, $b['records_total'], '索引表懒建不存在 → 0');
        $this->assertNull($b['last_record_at']);

        $n = $r->json('data.companies.8');
        $this->assertFalse($n['tenant_db']);
        $this->assertSame(0, $n['records_total']);
        $this->assertNotContains('stats:jdy2_company_8', $this->mongoCalls, '租户库不在不问 Mongo');

        // Mongo 连不上：mongo_mb = null，其余照常
        $this->mongoBytes = null;
        $a2 = $this->getJson(self::P.'?company_ids=7', $this->h())->assertOk()->json('data.companies.7');
        $this->assertNull($a2['mongo_mb']);
        $this->assertSame(5, $a2['records_total']);
        // 批量只问 dbStats，不读任何文档
        $this->assertSame([], array_values(array_filter($this->mongoCalls, fn ($c) => str_starts_with($c, 'doc:'))));
    }

    public function test_inventory_columns(): void
    {
        $this->seedTenant();
        $r = $this->getJson(self::P.'/7/inventory', $this->h())->assertOk();
        $r->assertJsonPath('data.company_id', 7)->assertJsonPath('data.truncated', false)->assertJsonPath('data.summary.records_total', 5);
        $cols = $r->json('data.columns');
        $this->assertSame(['11', '13'], array_map('strval', array_keys($cols)));
        $this->assertSame(['records' => 4, 'records_30d' => 3, 'versions' => 3, 'last_record_at' => '2026-12-08T09:00:00+08:00', 'updated_at' => '2026-12-01T18:00:00+08:00'], $cols['11']);
        $this->assertSame(1, $cols['13']['records']);
        $this->assertSame(0, $cols['13']['records_30d']);
        $this->getJson(self::P.'/8/inventory', $this->h())->assertOk()->assertJsonPath('data.summary.tenant_db', false);
    }

    public function test_schema_published_version_fields_only(): void
    {
        $this->seedTenant();
        $c = DB::connection('w3');
        $c->statement('CREATE TABLE jdy2_company_7.form_publish (id INTEGER PRIMARY KEY, company_id INT, system_app_id INT, column_id INT, definition_id INT, form_key VARCHAR(64), status INT, version INT, published_by INT, published_at DATETIME, created_at DATETIME, updated_at DATETIME)');
        $c->table('jdy2_company_7.form_publish')->insert(['id' => 1, 'company_id' => 7, 'system_app_id' => 1, 'column_id' => 11, 'definition_id' => 2, 'form_key' => 'f11', 'status' => 1, 'version' => 2, 'published_by' => 1, 'published_at' => '2026-11-06 10:00:00']);
        // 发布表也装仪表盘 / 聚合的发布行（definition_id 指的是它们自己的定义表）：不算表单
        $c->table('jdy2_company_7.form_publish')->insert(['id' => 2, 'company_id' => 7, 'system_app_id' => 1, 'column_id' => 99, 'definition_id' => 1, 'form_key' => null, 'status' => 1, 'version' => 1, 'published_by' => 1, 'published_at' => '2026-11-06 10:00:00']);
        $this->assertSame(1, $this->getJson(self::P.'?company_ids=7', $this->h())->assertOk()->json('data.companies.7.forms_published'));
        $this->docs['jdy2_company_7.form_designer_schemas:'.str_repeat('b', 24)] = ['schema' => [
            'formSchema' => ['title' => '采购申请', 'layoutMode' => 'grid', 'buttonConfig' => ['x' => 1]],
            'fieldSchema' => [
                ['id' => 'f1', 'code' => 'amount', 'label' => '金额', 'type' => 'number', 'order' => 2, 'required' => true, 'specialSettings' => ['precision' => 2, 'defaultValue' => '88888']],
                ['id' => 'f0', 'code' => 'kind', 'label' => '类型', 'type' => 'select', 'order' => 1, 'specialSettings' => ['options' => [['label' => '办公', 'value' => 'o', 'color' => '#f00']], 'defaultValue' => 'o']],
                ['id' => 'g1', 'code' => '', 'label' => '分组', 'type' => 'group', 'order' => 3],
                ['id' => 's1', 'code' => 'lines', 'label' => '明细', 'type' => 'subform', 'order' => 4, 'parentId' => 'g1'],
                ['id' => 's1a', 'code' => 'sku', 'label' => '物料', 'type' => 'input_text', 'order' => 5, 'parentId' => 's1', 'specialSettings' => ['defaultValue' => '某机密物料']],
                ['id' => 'm1', 'code' => 'owner', 'label' => '负责人', 'type' => 'member_picker', 'order' => 6, 'specialSettings' => ['customScopeMembers' => [['id' => 9, 'name' => '王小明', 'mobile' => '13900002222']]]],
                ['id' => 'w1', 'code' => 'hook', 'label' => '回调', 'type' => 'input_text', 'order' => 7, 'specialSettings' => ['api_token' => 'HOOKTOKEN']],
            ],
        ]];
        $r = $this->getJson(self::P.'/7/forms/11/schema', $this->h())->assertOk();
        $r->assertJsonPath('data.kind', 'form_schema')->assertJsonPath('data.id', '11')->assertJsonPath('data.name', '采购申请')
            ->assertJsonPath('data.definition.version', 2)->assertJsonPath('data.definition.definition_id', 2)
            ->assertJsonPath('data.definition.published', true)->assertJsonPath('data.definition.publish_version', 2)->assertJsonPath('data.definition.layout.layout_mode', 'grid');
        $fields = $r->json('data.definition.fields');
        $this->assertSame(['kind', 'amount', 'lines', 'owner', 'hook'], array_column($fields, 'key'), '按 order 排、布局容器不出、子表字段收进 sub_fields');
        $this->assertSame([['label' => '办公', 'value' => 'o']], $fields[0]['options']);
        $this->assertSame(['precision' => 2], $fields[1]['settings']);
        $this->assertTrue($fields[1]['required']);
        $this->assertTrue($fields[1]['has_default']);
        $this->assertSame(['sku'], array_column($fields[2]['sub_fields'], 'key'));
        $raw = $r->getContent();
        foreach (['88888', '某机密物料', '王小明', '13900002222', 'HOOKTOKEN', 'buttonConfig'] as $leak) {
            $this->assertStringNotContainsString($leak, $raw);
        }
        $this->assertContains('doc:jdy2_company_7.form_designer_schemas:'.str_repeat('b', 24), $this->mongoCalls, '读的是发布表指向的那一版');

        // 无发布记录：最新一版；Mongo 文档没了 → 404
        $this->getJson(self::P.'/7/forms/13/schema', $this->h())->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->assertContains('doc:jdy2_company_7.form_designer_schemas:'.str_repeat('d', 24), $this->mongoCalls);
        // 不存在的栏目、别家企业、无租户库 → 404
        $this->getJson(self::P.'/7/forms/999/schema', $this->h())->assertStatus(404);
        $this->getJson(self::P.'/9/forms/11/schema', $this->h())->assertStatus(404);
        $this->getJson(self::P.'/8/forms/11/schema', $this->h())->assertStatus(404);
    }

    public function test_b1_split_tables(): void
    {
        $c = DB::connection('w3');
        $c->statement("ATTACH DATABASE ':memory:' AS jdy2_company_7");
        $c->statement('CREATE TABLE jdy2_company_7.system_4_form_definitions (id INTEGER PRIMARY KEY, system_id INT, column_id INT, mongo_object_id VARCHAR(24), title VARCHAR(64), created_at DATETIME, updated_at DATETIME)');
        $c->statement('CREATE TABLE jdy2_company_7.system_4_form_instances_index (id INTEGER PRIMARY KEY, system_id INT, column_id INT, status VARCHAR(16), created_at DATETIME)');
        $c->table('jdy2_company_7.system_4_form_definitions')->insert(['id' => 1, 'system_id' => 4, 'column_id' => 40, 'mongo_object_id' => str_repeat('f', 24), 'title' => '分表表单', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
        $c->table('jdy2_company_7.system_4_form_instances_index')->insert([
            ['id' => 1, 'system_id' => 4, 'column_id' => 40, 'status' => 'submitted', 'created_at' => '2026-12-05 00:00:00'],
            ['id' => 2, 'system_id' => 4, 'column_id' => 40, 'status' => 'submitted', 'created_at' => '2026-12-06 00:00:00'],
        ]);
        $a = $this->getJson(self::P.'?company_ids=7', $this->h())->assertOk()->json('data.companies.7');
        $this->assertSame(1, $a['forms_total']);
        $this->assertSame(2, $a['records_total']);
        $this->assertSame(2, $a['records_30d']);
        $this->docs['jdy2_company_7.system_4_form_schemas:'.str_repeat('f', 24)] = ['schema' => ['fieldSchema' => [['id' => 'a', 'code' => 'n', 'label' => '名称', 'type' => 'input_text']]]];
        $this->getJson(self::P.'/7/forms/40/schema', $this->h())->assertOk()->assertJsonPath('data.definition.fields.0.key', 'n')->assertJsonPath('data.system_id', 4);
    }
}

<?php

namespace Tests\Feature;

use App\Domain\PrintTemplate\Exceptions\PrintTemplateNotFoundException;
use App\Domain\PrintTemplate\PrintTemplateService;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（W3 客户统计）：print-service customer-stats。租户库用 sqlite ATTACH 模拟；Mongo 正文由 PrintTemplateService 替身给。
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
            'jdy2_print.internal_token' => 'itok',
            'tenant.db_prefix' => 'jdy2_company_',
            'tenant.app_table_prefix' => 'system_',
            'tenant.app_db_enabled' => true,
        ]);
        DB::purge('w3');
    }

    private function h(): array
    {
        // X3 / E4：custops 带统计口令；另带服务间口令只为过本服务的全局「先带后验」守卫
        return ['X-Customer-Stats-Token' => 'stok', 'X-Internal-Service-Token' => 'itok'];
    }

    private function table(int $cid, string $name): void
    {
        DB::connection('w3')->statement("CREATE TABLE jdy2_company_{$cid}.{$name} (id INTEGER PRIMARY KEY, system_id INT, column_id INT, name VARCHAR(128), mongo_object_id VARCHAR(32), is_default TINYINT, created_by INT NULL, created_at DATETIME NULL, updated_at DATETIME NULL, deleted_at DATETIME NULL)");
    }

    private function seedData(): void
    {
        $c = DB::connection('w3');
        $c->statement("ATTACH DATABASE ':memory:' AS jdy2_company_7");
        $this->table(7, 'system_2_print_templates');
        $this->table(7, 'system_4_print_templates');
        $this->table(7, 'print_templates'); // 旧单表也在
        $c->table('jdy2_company_7.system_2_print_templates')->insert([
            ['id' => 1, 'system_id' => 2, 'column_id' => 10, 'name' => '出库单', 'mongo_object_id' => 'a', 'is_default' => 1, 'created_by' => 3, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-03 10:00:00', 'deleted_at' => null],
            ['id' => 2, 'system_id' => 2, 'column_id' => 10, 'name' => '出库单2', 'mongo_object_id' => 'b', 'is_default' => 0, 'created_by' => 3, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-02 10:00:00', 'deleted_at' => null],
            ['id' => 3, 'system_id' => 2, 'column_id' => 11, 'name' => '已删', 'mongo_object_id' => 'c', 'is_default' => 0, 'created_by' => 3, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-05 10:00:00', 'deleted_at' => '2026-12-05 10:00:00'],
        ]);
        $c->table('jdy2_company_7.print_templates')->insert(['id' => 9, 'system_id' => 6, 'column_id' => 60, 'name' => '旧模板', 'mongo_object_id' => 'z', 'is_default' => 0, 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00']);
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

    public function test_token_required(): void
    {
        $this->getJson(self::P.'?company_ids=1')->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::P.'/1/inventory', ['X-Internal-Service-Token' => 'nope'])->assertStatus(403);
        $this->getJson(self::P.'/1/templates/1')->assertStatus(403);
        config(['jdy2_customer_stats.stats_token' => '']);
        $this->getJson(self::P.'?company_ids=1', ['X-Internal-Service-Token' => ''])->assertStatus(403);
    }

    public function test_company_ids_validation(): void
    {
        $this->getJson(self::P.'?company_ids=', $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::P.'?company_ids=-3', $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::P.'?company_ids='.implode(',', range(1, 201)), $this->h())->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
    }

    public function test_batch_counts_both_layouts_and_lazy(): void
    {
        $this->seedData();
        DB::connection('w3')->statement("ATTACH DATABASE ':memory:' AS jdy2_company_8");
        $res = $this->getJson(self::P.'?company_ids=7,8,9', $this->h())->assertOk()->assertJsonPath('data.service', 'print');
        $a = $res->json('data.companies.7');
        $this->assertSame([true, 3, 'mixed', 1, 2, 2], [$a['tenant_db'], $a['templates'], $a['table_layout'], $a['templates_deleted'], $a['template_systems'], $a['template_columns']]);
        $this->assertStringStartsWith('2026-12-03', $a['last_updated_at']);
        $this->assertSame([true, 'none', 0], [$res->json('data.companies.8.tenant_db'), $res->json('data.companies.8.table_layout'), $res->json('data.companies.8.templates')]);
        $this->assertSame([false, 0], [$res->json('data.companies.9.tenant_db'), $res->json('data.companies.9.templates')]);
        $this->assertStringNotContainsString('mongo_object_id', $res->getContent());
    }

    public function test_inventory(): void
    {
        $this->seedData();
        $res = $this->getJson(self::P.'/7/inventory', $this->h())->assertOk()->assertJsonCount(3, 'data.templates')
            ->assertJsonPath('data.truncated', false)->assertJsonPath('data.summary.templates', 3);
        $this->assertSame(['出库单', 2, 10, true, 'per_app'], [$res->json('data.templates.0.name'), $res->json('data.templates.0.system_id'), $res->json('data.templates.0.column_id'), $res->json('data.templates.0.is_default'), $res->json('data.templates.0.storage')]);
        $this->assertSame('legacy', $res->json('data.templates.2.storage'));
        $this->assertStringNotContainsString('已删', $res->getContent());
        $this->assertStringNotContainsString('mongo_object_id', $res->getContent());
        config(['jdy2_customer_stats.inventory_limit' => 2]);
        $this->getJson(self::P.'/7/inventory', $this->h())->assertOk()->assertJsonCount(2, 'data.templates')->assertJsonPath('data.truncated', true);
    }

    public function test_template_definition_readonly_masked_and_never_creates_table(): void
    {
        $this->seedData();
        // 系统 4 里也有一个 1 号模板：不带 system_id 时撞号
        DB::connection('w3')->table('jdy2_company_7.system_4_print_templates')->insert(['id' => 1, 'system_id' => 4, 'column_id' => 40, 'name' => '别的', 'mongo_object_id' => 'q', 'is_default' => 0]);
        $svc = Mockery::mock(PrintTemplateService::class);
        $svc->shouldReceive('show')->with(7, 1, 2)->once()->andReturn([
            'template' => ['id' => 1, 'system_id' => 2, 'column_id' => 10, 'name' => '出库单', 'is_default' => true, 'created_by' => 3, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-03 10:00:00'],
            'data' => ['paper' => 'A4', 'blocks' => [['type' => 'text', 'value' => '{{客户}}']], 'qr' => ['sign_key' => 'SIGNKEYVALUE', 'api_token' => 'APITOKENVALUE']],
        ]);
        $this->app->instance(PrintTemplateService::class, $svc);

        $this->getJson(self::P.'/7/templates/1', $this->h())->assertStatus(409)->assertJsonPath('code', 'AMBIGUOUS_ID');
        $res = $this->getJson(self::P.'/7/templates/1?system_id=2', $this->h())->assertOk()
            ->assertJsonPath('data.kind', 'print_template')->assertJsonPath('data.id', '1')->assertJsonPath('data.readonly', true)
            ->assertJsonPath('data.name', '出库单')->assertJsonPath('data.system_id', 2)->assertJsonPath('data.definition.paper', 'A4')
            ->assertJsonPath('data.definition.qr.sign_key', '***')->assertJsonPath('data.definition.qr.api_token', '***');
        $this->assertStringNotContainsString('APITOKENVALUE', $res->getContent());
        $this->assertStringNotContainsString('SIGNKEYVALUE', $res->getContent());
        $this->assertStringEndsWith('+08:00', $res->json('data.updated_at'));
        // 已删 / 不存在 / 别家：404，且不调用 show（show 会懒建表）
        $this->getJson(self::P.'/7/templates/3', $this->h())->assertStatus(404);
        $this->getJson(self::P.'/7/templates/99', $this->h())->assertStatus(404);
        $this->getJson(self::P.'/7/templates/1?system_id=3', $this->h())->assertStatus(404);
        $this->getJson(self::P.'/8/templates/1', $this->h())->assertStatus(404);
        $this->getJson(self::P.'/7/templates/1?system_id=x', $this->h())->assertStatus(422);
        $this->assertSame(0, (int) DB::connection('w3')->selectOne("SELECT COUNT(*) AS c FROM jdy2_company_7.sqlite_master WHERE name = 'system_3_print_templates'")->c);
    }

    public function test_template_mongo_missing_or_layout_mismatch_is_404(): void
    {
        $this->seedData();
        $svc = Mockery::mock(PrintTemplateService::class);
        $svc->shouldReceive('show')->with(7, 2, 2)->once()->andThrow(new PrintTemplateNotFoundException('template document not found'));
        $this->app->instance(PrintTemplateService::class, $svc);
        $this->getJson(self::P.'/7/templates/2', $this->h())->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        // 开关开（按系统分表）但模板只在旧单表里：不调用 show（它会去建 system_6_print_templates），直接 404
        $this->getJson(self::P.'/7/templates/9', $this->h())->assertStatus(404);
        $this->assertSame(0, (int) DB::connection('w3')->selectOne("SELECT COUNT(*) AS c FROM jdy2_company_7.sqlite_master WHERE name = 'system_6_print_templates'")->c);
    }
}

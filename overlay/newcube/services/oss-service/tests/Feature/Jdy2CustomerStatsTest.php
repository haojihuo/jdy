<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（W3 客户统计）：oss-service customer-stats。sqlite 内存库，只建用到的列（取自上游迁移 / 线上表结构）。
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
            'jdy2_customer_stats.stats_token' => 'stok',
            'jdy2_oss.internal_token' => 'itok',
        ]);
        DB::purge('w3');
        $c = DB::connection('w3');
        $c->statement('CREATE TABLE oss_files (id INTEGER PRIMARY KEY, enterprise_id INT, biz_domain VARCHAR(64) NULL, object_key VARCHAR(255), origin_filename VARCHAR(255), mime_type VARCHAR(128) NULL, size INT, status VARCHAR(16), created_at DATETIME NULL, deleted_at DATETIME NULL)');
        $c->statement('CREATE TABLE oss_file_variants (id INTEGER PRIMARY KEY, file_id INT, size INT)');
    }

    private function h(): array
    {
        // X3 / E4：custops 带统计口令；另带服务间口令只为过本服务的全局「先带后验」守卫
        return ['X-Customer-Stats-Token' => 'stok', 'X-Internal-Service-Token' => 'itok'];
    }

    private function seedData(): void
    {
        $c = DB::connection('w3');
        $c->table('oss_files')->insert([
            ['id' => 1, 'enterprise_id' => 7, 'biz_domain' => 'cube-form', 'object_key' => 'k/secret-key-1', 'origin_filename' => '张三身份证.jpg', 'mime_type' => 'image/jpeg', 'size' => 1000, 'status' => 'active', 'created_at' => '2026-12-01 10:00:00', 'deleted_at' => null],
            ['id' => 2, 'enterprise_id' => 7, 'biz_domain' => 'cube-form', 'object_key' => 'k/2', 'origin_filename' => '合同.pdf', 'mime_type' => 'application/pdf', 'size' => 500, 'status' => 'active', 'created_at' => '2026-12-03 10:00:00', 'deleted_at' => null],
            ['id' => 3, 'enterprise_id' => 7, 'biz_domain' => 'contract', 'object_key' => 'k/3', 'origin_filename' => 'x.pdf', 'mime_type' => 'application/pdf', 'size' => 200, 'status' => 'deleted', 'created_at' => '2026-12-02 10:00:00', 'deleted_at' => '2026-12-04 10:00:00'],
            ['id' => 4, 'enterprise_id' => 8, 'biz_domain' => 'cube-form', 'object_key' => 'k/4', 'origin_filename' => 'y.png', 'mime_type' => 'image/png', 'size' => 9, 'status' => 'active', 'created_at' => '2026-12-01 10:00:00', 'deleted_at' => null],
        ]);
        $c->table('oss_file_variants')->insert([['file_id' => 1, 'size' => 50], ['file_id' => 3, 'size' => 70]]);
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
        $this->getJson(self::P.'/7/inventory', ['X-Internal-Service-Token' => 'bad'])->assertStatus(403);
        config(['jdy2_customer_stats.stats_token' => '']);
        $this->getJson(self::P.'?company_ids=7', ['X-Internal-Service-Token' => ''])->assertStatus(403);
    }

    public function test_company_ids_validation(): void
    {
        $this->getJson(self::P.'?company_ids=,', $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::P.'?company_ids=1.5', $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::P.'?company_ids='.implode(',', range(1, 201)), $this->h())->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
    }

    public function test_batch_counts(): void
    {
        $this->seedData();
        DB::connection('w3')->table('oss_files')->where('id', 2)->update(['size' => 2 * 1048576]);
        $res = $this->getJson(self::P.'?company_ids=7,8,9', $this->h())->assertOk()->assertJsonPath('data.service', 'oss');
        $a = $res->json('data.companies.7');
        $this->assertEquals([2, 2.0, 1, 0.0], [$a['files'], $a['storage_mb'], $a['recycle_files'], $a['recycle_mb']]);
        $this->assertStringStartsWith('2026-12-03', $a['last_upload_at']);
        $this->assertStringEndsWith('+08:00', $a['last_upload_at']);
        $this->assertEquals([1, 0.0], [$res->json('data.companies.8.files'), $res->json('data.companies.8.storage_mb')]);
        $this->assertEquals([0, 0.0, null], [$res->json('data.companies.9.files'), $res->json('data.companies.9.storage_mb'), $res->json('data.companies.9.last_upload_at')]);
        foreach (['身份证', 'secret-key', 'object_key'] as $leak) {
            $this->assertStringNotContainsString($leak, $res->getContent());
        }
    }

    public function test_inventory_groups_without_filenames(): void
    {
        $this->seedData();
        $res = $this->getJson(self::P.'/7/inventory', $this->h())->assertOk()->assertJsonPath('data.summary.files', 2)
            ->assertJsonCount(2, 'data.by_biz_domain')->assertJsonCount(2, 'data.by_mime_type');
        $this->assertSame(['cube-form', 2, 0], [$res->json('data.by_biz_domain.1.biz_domain'), $res->json('data.by_biz_domain.1.files'), $res->json('data.by_biz_domain.1.recycle_files')]);
        $this->assertSame(['contract', 0, 1], [$res->json('data.by_biz_domain.0.biz_domain'), $res->json('data.by_biz_domain.0.files'), $res->json('data.by_biz_domain.0.recycle_files')]);
        $this->assertSame(['application', 1], [$res->json('data.by_mime_type.0.type'), $res->json('data.by_mime_type.0.files')]);
        foreach (['身份证', '合同', 'y.png'] as $leak) {
            $this->assertStringNotContainsString($leak, $res->getContent());
        }
        $this->getJson(self::P.'/99/inventory', $this->h())->assertOk()->assertJsonCount(0, 'data.by_biz_domain')->assertJsonPath('data.summary.files', 0);
    }
}

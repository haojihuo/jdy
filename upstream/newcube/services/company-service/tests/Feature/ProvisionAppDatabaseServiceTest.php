<?php

namespace Tests\Feature;

use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\ProvisionAppDatabaseService;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ProvisionAppDatabaseService（方案 B1）测试：
 * 使用 SQLite 内存库注册到 tenant_mysql 连接，验证开关控制、按应用建表与幂等。
 */
class ProvisionAppDatabaseServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.'.TenantConnectionManager::MYSQL_CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);

        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
    }

    private function service(): ProvisionAppDatabaseService
    {
        return app(ProvisionAppDatabaseService::class);
    }

    public function test_does_nothing_when_app_db_disabled(): void
    {
        config()->set('tenant.app_db_enabled', false);

        $created = $this->service()->provision(7);

        $this->assertSame([], $created);
        $this->assertFalse(
            Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->hasTable('system_7_columns')
        );
    }

    public function test_creates_per_app_columns_table_when_enabled(): void
    {
        config()->set('tenant.app_db_enabled', true);
        config()->set('tenant.app_table_prefix', 'system_');

        $created = $this->service()->provision(7);

        $this->assertSame(['system_7_columns'], $created);

        $schema = Schema::connection(TenantConnectionManager::MYSQL_CONNECTION);
        $this->assertTrue($schema->hasTable('system_7_columns'));
        $this->assertTrue($schema->hasColumn('system_7_columns', 'system_app_id'));
        $this->assertTrue($schema->hasColumn('system_7_columns', 'node_type'));
        $this->assertTrue($schema->hasColumn('system_7_columns', 'version'));
    }

    public function test_is_idempotent(): void
    {
        config()->set('tenant.app_db_enabled', true);

        $first = $this->service()->provision(7);
        $second = $this->service()->provision(7);

        $this->assertSame(['system_7_columns'], $first);
        $this->assertSame([], $second);
    }

    public function test_isolates_tables_per_app(): void
    {
        config()->set('tenant.app_db_enabled', true);

        $this->service()->provision(7);
        $this->service()->provision(8);

        $schema = Schema::connection(TenantConnectionManager::MYSQL_CONNECTION);
        $this->assertTrue($schema->hasTable('system_7_columns'));
        $this->assertTrue($schema->hasTable('system_8_columns'));
    }

    public function test_uses_app_object_names_for_naming(): void
    {
        config()->set('tenant.app_db_enabled', true);

        $names = app(AppObjectNames::class);
        $this->service()->provision(99);

        $this->assertTrue(
            Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->hasTable($names->columns(99))
        );
    }
}

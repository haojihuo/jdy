<?php

namespace Tests\Feature;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * tenant:migrate-app-columns（方案 B1）测试。
 *
 * 命令内部会调用 TenantConnectionManager::configureMysql() 重新装配 tenant_mysql 连接，
 * 因此用「文件型 SQLite」作为租户库：把模板连接设为 sqlite，并用绝对路径前缀（tenant.db_prefix）
 * 让 company_{id} 映射到一个可控的临时文件，从而真实执行建表与拷贝逻辑。
 */
class MigrateAppColumnsCommandTest extends TestCase
{
    private string $dbFilePrefix;

    private int $companyId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dbFilePrefix = storage_path('app/mig_cols_test_');
        $this->cleanupDbFiles();

        // 模板连接 → sqlite；configureMysql 会把 database 覆写为 db_prefix.companyId（绝对路径文件）。
        config(['database.connections.mysql' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
        config(['tenant.mysql_template_connection' => 'mysql']);
        config(['tenant.db_prefix' => $this->dbFilePrefix]);
        config(['tenant.app_db_enabled' => true]);
        config(['tenant.app_table_prefix' => 'system_']);
    }

    protected function tearDown(): void
    {
        $this->cleanupDbFiles();

        parent::tearDown();
    }

    private function cleanupDbFiles(): void
    {
        // 先断开 sqlite 连接，否则 Windows 下文件被占用无法删除。
        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);

        foreach (glob($this->dbFilePrefix.'*') ?: [] as $file) {
            @unlink($file);
        }
    }

    private function seedLegacyColumns(): void
    {
        // 新版 SQLite 连接器要求库文件必须已存在，先创建空文件。
        @touch($this->dbFilePrefix.$this->companyId);

        app(TenantConnectionManager::class)->configureMysql($this->companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        Schema::connection($conn)->create('system_columns', function ($t): void {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('system_app_id');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('node_type', 32);
            $t->string('name', 100);
            $t->decimal('sort_no', 20, 10)->default(0);
            $t->string('code', 64)->nullable();
            $t->string('status', 16)->default('draft');
            $t->string('client_node_id', 64)->nullable();
            $t->unsignedBigInteger('created_by_user_id');
            $t->unsignedBigInteger('updated_by_user_id');
            $t->unsignedInteger('version')->default(1);
            $t->timestamp('deleted_at')->nullable();
            $t->timestamps();
        });

        $now = now();
        $rows = [
            ['id' => 10, 'system_app_id' => 7, 'parent_id' => null, 'node_type' => 'group', 'name' => 'A7-1', 'sort_no' => 1, 'code' => 'col_10', 'status' => 'active', 'client_node_id' => null, 'created_by_user_id' => 1, 'updated_by_user_id' => 1, 'version' => 1, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 11, 'system_app_id' => 7, 'parent_id' => 10, 'node_type' => 'form', 'name' => 'A7-2', 'sort_no' => 2, 'code' => 'col_11', 'status' => 'active', 'client_node_id' => null, 'created_by_user_id' => 1, 'updated_by_user_id' => 1, 'version' => 1, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 20, 'system_app_id' => 8, 'parent_id' => null, 'node_type' => 'group', 'name' => 'A8-1', 'sort_no' => 1, 'code' => 'col_20', 'status' => 'active', 'client_node_id' => null, 'created_by_user_id' => 1, 'updated_by_user_id' => 1, 'version' => 1, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
        ];
        DB::connection($conn)->table('system_columns')->insert($rows);

        DB::purge($conn);
    }

    public function test_dry_run_does_not_write(): void
    {
        $this->seedLegacyColumns();

        Artisan::call('tenant:migrate-app-columns', ['companyId' => $this->companyId]);

        app(TenantConnectionManager::class)->configureMysql($this->companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $this->assertFalse(Schema::connection($conn)->hasTable('system_7_columns'));
        $this->assertFalse(Schema::connection($conn)->hasTable('system_8_columns'));
    }

    public function test_apply_migrates_per_app_and_preserves_ids(): void
    {
        $this->seedLegacyColumns();

        Artisan::call('tenant:migrate-app-columns', ['companyId' => $this->companyId, '--apply' => true]);

        app(TenantConnectionManager::class)->configureMysql($this->companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        $this->assertTrue(Schema::connection($conn)->hasTable('system_7_columns'));
        $this->assertTrue(Schema::connection($conn)->hasTable('system_8_columns'));

        $app7 = DB::connection($conn)->table('system_7_columns')->orderBy('id')->pluck('id')->all();
        $app8 = DB::connection($conn)->table('system_8_columns')->orderBy('id')->pluck('id')->all();

        $this->assertSame([10, 11], array_map('intval', $app7));
        $this->assertSame([20], array_map('intval', $app8));

        // 源表不被删除
        $this->assertSame(3, (int) DB::connection($conn)->table('system_columns')->count());
    }

    public function test_apply_is_idempotent(): void
    {
        $this->seedLegacyColumns();

        Artisan::call('tenant:migrate-app-columns', ['companyId' => $this->companyId, '--apply' => true]);
        Artisan::call('tenant:migrate-app-columns', ['companyId' => $this->companyId, '--apply' => true]);

        app(TenantConnectionManager::class)->configureMysql($this->companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        $this->assertSame(2, (int) DB::connection($conn)->table('system_7_columns')->count());
        $this->assertSame(1, (int) DB::connection($conn)->table('system_8_columns')->count());
    }

    public function test_only_app_option_filters(): void
    {
        $this->seedLegacyColumns();

        Artisan::call('tenant:migrate-app-columns', ['companyId' => $this->companyId, '--app' => [7], '--apply' => true]);

        app(TenantConnectionManager::class)->configureMysql($this->companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        $this->assertTrue(Schema::connection($conn)->hasTable('system_7_columns'));
        $this->assertFalse(Schema::connection($conn)->hasTable('system_8_columns'));
    }
}

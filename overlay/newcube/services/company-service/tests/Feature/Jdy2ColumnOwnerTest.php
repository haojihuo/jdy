<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * jdy2 overlay（P4 系统搭建权限）：路径写系统 1、栏目编号却是系统 2 的，改名 / 移动 / 删除 / 恢复都要 404 且数据不变。
 * 在没修之前的代码上跑，test_foreign_* 会失败，即越权的证据。
 */
class Jdy2ColumnOwnerTest extends TestCase
{
    use RefreshDatabase;

    private array $h = [];

    protected function setUp(): void
    {
        parent::setUp();
        $c = TenantConnectionManager::MYSQL_CONNECTION;
        config(['tenant.app_db_enabled' => false, 'database.connections.'.$c => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge($c);
        $schema = Schema::connection($c);
        $schema->create('iam_user', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('employee_no', 32)->nullable();
            $t->string('display_name', 64);
            $t->string('email', 128)->nullable();
            $t->string('permission_level', 16);
            $t->unsignedBigInteger('primary_dept_id')->nullable();
            $t->unsignedTinyInteger('employment_status')->default(1);
            $t->string('remark')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('system_apps', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 50);
            $t->string('icon', 512)->nullable();
            $t->string('code', 64)->nullable();
            $t->unsignedBigInteger('created_by_user_id')->nullable();
            $t->timestamps();
        });
        $schema->create('system_columns', function (Blueprint $t): void {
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
        $this->mock(TenantConnectionManager::class, fn ($m) => $m->shouldReceive('configureMysql')->andReturnNull());
        $this->mock(TenantMysqlMigrationService::class, fn ($m) => $m->shouldReceive('ensureSchema')->andReturnNull());

        $company = Company::query()->create(['name' => 'P4', 'code' => 'P4-'.uniqid(), 'provision_status' => 'ready']);
        IamUser::query()->create(['company_id' => $company->id, 'user_id' => 5, 'display_name' => 'u', 'permission_level' => 'super_admin', 'employment_status' => 1]);
        $this->h = ['X-Company-Id' => (string) $company->id, 'X-User-Id' => '5'];
        foreach ([1, 2] as $s) {
            DB::connection($c)->table('system_apps')->insert(['id' => $s, 'name' => 's'.$s]);
            foreach ([0, 1] as $deleted) {
                DB::connection($c)->table('system_columns')->insert([
                    'id' => $s * 10 + $deleted, 'system_app_id' => $s, 'node_type' => 'form', 'name' => 'old', 'sort_no' => 1,
                    'created_by_user_id' => 5, 'updated_by_user_id' => 5, 'deleted_at' => $deleted ? now() : null,
                ]);
            }
        }
    }

    private function row(int $id): object
    {
        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table('system_columns')->find($id);
    }

    public function test_foreign_rename_move_delete_are_rejected(): void
    {
        $before = $this->row(20);
        $this->withHeaders($this->h)->putJson('/api/v1/system-apps/1/columns/20/name', ['name' => 'hacked'])->assertStatus(404);
        $this->withHeaders($this->h)->putJson('/api/v1/system-apps/1/columns/20/move', [])->assertStatus(404);
        $this->withHeaders($this->h)->deleteJson('/api/v1/system-apps/1/columns/20')->assertStatus(404);
        $this->assertEquals($before, $this->row(20));
    }

    public function test_foreign_restore_is_rejected(): void
    {
        $this->withHeaders($this->h)->postJson('/api/v1/system-apps/1/columns/21/restore')->assertStatus(404);
        $this->assertNotNull($this->row(21)->deleted_at);
    }

    public function test_own_columns_still_work(): void
    {
        $this->withHeaders($this->h)->putJson('/api/v1/system-apps/2/columns/20/name', ['name' => 'new'])->assertOk();
        $this->withHeaders($this->h)->putJson('/api/v1/system-apps/2/columns/20/move', [])->assertOk();
        $this->withHeaders($this->h)->postJson('/api/v1/system-apps/2/columns/21/restore')->assertOk();
        $this->withHeaders($this->h)->deleteJson('/api/v1/system-apps/2/columns/20')->assertOk();
        $this->assertNotNull($this->row(20)->deleted_at);
        $this->assertNull($this->row(21)->deleted_at);
    }
}

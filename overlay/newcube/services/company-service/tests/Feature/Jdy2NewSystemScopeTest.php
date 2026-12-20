<?php

namespace Tests\Feature;

use App\Domain\Menus\AdminPermService;
use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** jdy2 overlay（P4）：管理员新建的系统加进他自己的搭建范围；别的系统一个也加不进去 */
class Jdy2NewSystemScopeTest extends TestCase
{
    use RefreshDatabase;

    private const C = TenantConnectionManager::MYSQL_CONNECTION;

    private int $company;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenant.app_db_enabled' => false, 'database.connections.'.self::C => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge(self::C);
        $s = Schema::connection(self::C);
        $s->create('iam_user', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('display_name', 64);
            $t->string('permission_level', 16);
            $t->unsignedTinyInteger('employment_status')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('system_apps', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 50);
            $t->unsignedBigInteger('created_by_user_id')->nullable();
            $t->timestamps();
        });
        $s->create('admin_perm_group', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('domain', 32);
            $t->string('name', 64);
            $t->integer('sort_order')->default(0);
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        foreach (['member' => ['iam_user_id'], 'item' => ['perm_key', 'access_level']] as $name => $cols) {
            $s->create('admin_perm_group_'.$name, function (Blueprint $t) use ($cols): void {
                $t->id();
                $t->unsignedBigInteger('company_id');
                $t->unsignedBigInteger('group_id');
                foreach ($cols as $c) {
                    $t->string($c, 64);
                }
                $t->timestamps();
            });
        }
        $s->create('admin_perm_build_scope', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('group_id');
            $t->string('scope_mode', 16);
            $t->unsignedBigInteger('system_app_id')->nullable();
            $t->unsignedBigInteger('column_id')->nullable();
            $t->timestamps();
        });
        $this->mock(TenantConnectionManager::class, fn ($m) => $m->shouldReceive('configureMysql')->andReturnNull());
        $this->mock(TenantMysqlMigrationService::class, fn ($m) => $m->shouldReceive('ensureSchema')->andReturnNull());
        $this->company = (int) Company::query()->create(['name' => 'P4', 'code' => 'P4-'.uniqid(), 'provision_status' => 'ready'])->id;
        foreach ([5 => 'admin', 6 => 'admin', 7 => 'super_admin', 8 => 'employee'] as $u => $level) {
            IamUser::query()->forceCreate(['id' => $u * 10, 'company_id' => $this->company, 'user_id' => $u, 'display_name' => 'u', 'permission_level' => $level, 'employment_status' => 1]);
        }
        // 1 老系统（别人的）；2 用户 5 刚建；3 用户 5 很早建的；4 用户 6 刚建
        foreach ([1 => [7, 9000], 2 => [5, 1], 3 => [5, 9000], 4 => [6, 1]] as $id => [$by, $ago]) {
            DB::connection(self::C)->table('system_apps')->insert(['id' => $id, 'name' => 's'.$id, 'created_by_user_id' => $by, 'created_at' => now()->subSeconds($ago), 'updated_at' => now()]);
        }
    }

    /** @param list<int>|null $systems null = 全部系统，[] = 没配 */
    private function group(array $users, string $level, ?array $systems, int $status = 1): int
    {
        $c = DB::connection(self::C);
        $id = (int) $c->table('admin_perm_group')->insertGetId(['company_id' => $this->company, 'domain' => 'basic', 'name' => 'g', 'status' => $status]);
        foreach ($users as $u) {
            $c->table('admin_perm_group_member')->insert(['company_id' => $this->company, 'group_id' => $id, 'iam_user_id' => $u * 10]);
        }
        $c->table('admin_perm_group_item')->insert(['company_id' => $this->company, 'group_id' => $id, 'perm_key' => 'formDesignerMaintain', 'access_level' => $level]);
        foreach ($systems ?? [null] as $s) {
            $c->table('admin_perm_build_scope')->insert(['company_id' => $this->company, 'group_id' => $id, 'scope_mode' => $s === null ? 'all' : 'custom', 'system_app_id' => $s]);
        }

        return $id;
    }

    private function claim(int $user, int $system, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['X-Company-Id' => (string) $this->company, 'X-User-Id' => (string) $user])->postJson("/api/v1/internal/jdy2/system-apps/{$system}/claim-build-scope", $body);
    }

    private function scope(int $user): ?array
    {
        return app(AdminPermService::class)->effectiveBuildScopeSystemIds($this->company, $user);
    }

    public function test_fresh_own_system_is_added_to_the_smallest_group_only(): void
    {
        $big = $this->group([5, 6], 'edit', [1]);
        $small = $this->group([5], 'edit', [1]);
        $this->group([5], 'none', [1]);
        $this->claim(5, 2, ['id' => 1, 'system_app_id' => 1])->assertOk()->assertExactJson(['granted' => true, 'group_id' => $small]);
        $this->assertEqualsCanonicalizing([1, 2], $this->scope(5));
        $this->assertSame([1], $this->scope(6));
        $this->assertSame(1, DB::connection(self::C)->table('admin_perm_build_scope')->where('group_id', $big)->count());
        $this->claim(5, 2)->assertOk()->assertExactJson(['granted' => false]);
    }

    public function test_other_peoples_old_and_missing_systems_are_refused(): void
    {
        $this->group([5], 'edit', [99]);
        foreach ([1, 3, 4, 12345] as $system) {
            $this->claim(5, $system)->assertStatus(403);
        }
        $this->assertSame([99], $this->scope(5));
    }

    public function test_system_taken_out_of_scope_by_admin_cannot_be_claimed_into_another_group(): void
    {
        $this->group([5], 'edit', [1]);
        $this->group([6], 'edit', [2]); // 已经有人配过这个系统
        $this->claim(5, 2)->assertStatus(403);
    }

    public function test_no_change_for_super_admin_all_scope_unscoped_and_employee(): void
    {
        $this->claim(7, 2)->assertOk()->assertExactJson(['granted' => false]);
        $this->claim(8, 2)->assertOk()->assertExactJson(['granted' => false]);
        $this->claim(5, 2)->assertOk()->assertExactJson(['granted' => false]);
        $this->group([5], 'edit', null);
        $this->group([5], 'edit', [1]);
        $this->claim(5, 2)->assertOk()->assertExactJson(['granted' => false]);
    }

    public function test_without_maintain_or_with_disabled_group_nothing_is_added(): void
    {
        $this->group([5], 'none', [1]);
        $this->group([5], 'edit', [1], 0);
        $this->claim(5, 2)->assertStatus(403);
        $this->assertSame([1], $this->scope(5));
    }
}

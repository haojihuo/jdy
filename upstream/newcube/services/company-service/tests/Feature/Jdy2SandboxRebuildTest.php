<?php

namespace Tests\Feature;

use App\Domain\Companies\ProvisionDatabaseService;
use App\Domain\Menus\MenuEnableService;
use App\Domain\Org\OrgProvisionService;
use App\Models\Company;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use App\Support\Jdy2\Delegation\DelegateMembers;
use App\Support\Jdy2\Sandbox\SandboxCompanies;
use App\Support\Jdy2\Sandbox\SandboxDatabases;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试：拆掉的沙箱不能被建回来；真企业的开通和重试照旧。
 */
class Jdy2SandboxRebuildTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> 真正走到建库步骤的企业 */
    private array $built = [];

    /** @var list<string> */
    private array $left = [];

    /** @var (callable(int): void)|null 建库中途要做的事 */
    private $during = null;

    private int $drops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.token' => 'itok', 'tenant.db_prefix' => 'jdy2_company_', 'tenant.mongodb_enabled' => false,
            'jdy2.org_guard' => false, 'jdy2.company_write_guard' => 'off']);
        $schema = Mockery::mock(TenantMysqlMigrationService::class);
        $schema->shouldReceive('ensureSchema')->andReturnUsing(function (int $id) {
            $this->built[] = $id;
            if ($this->during !== null) {
                ($this->during)($id);
            }
        });
        $org = Mockery::mock(OrgProvisionService::class)->shouldIgnoreMissing();
        $menu = Mockery::mock(MenuEnableService::class)->shouldIgnoreMissing();
        // sqlite 没有 CREATE DATABASE：只把这一句换掉，其余走真代码
        $this->app->instance(ProvisionDatabaseService::class, new ProvisionDatabaseService($schema, $org, $menu));
        config(['tenant.mysql_template_connection' => 'tpl']);
        DB::extend('tpl', static fn () => new class(new \PDO('sqlite::memory:'), '', '', []) extends \Illuminate\Database\SQLiteConnection
        {
            public function statement($query, $bindings = [])
            {
                return true;
            }
        });
        config(['database.connections.tpl' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $dbs = Mockery::mock(SandboxDatabases::class);
        $dbs->shouldReceive('drop')->andReturnUsing(function () {
            $this->drops++;
        });
        $dbs->shouldReceive('remaining')->andReturnUsing(fn () => $this->left);
        $this->app->instance(SandboxDatabases::class, $dbs);
    }

    private function company(string $code, string $state = 'failed', int $minutesAgo = 30): Company
    {
        $c = Company::query()->create(['name' => $code, 'code' => $code, 'status' => 'active', 'provision_status' => $state]);
        DB::table('companies')->where('id', $c->id)->update(['updated_at' => now()->subMinutes($minutesAgo)]);

        return $c->fresh();
    }

    private function sandbox(int $dlg, string $status = 'ready', ?string $destroyedAt = null, string $state = 'ready', int $minutesAgo = 30): Company
    {
        $c = $this->company('sbx-'.$dlg.'-abcd', $state, $minutesAgo);
        DB::table(SandboxCompanies::TABLE)->insert(['company_id' => $c->id, 'parent_company_id' => 1, 'delegation_id' => $dlg, 'delegation_no' => '',
            'status' => $status, 'destroyed_at' => $destroyedAt, 'created_at' => now(), 'updated_at' => now()]);

        return $c;
    }

    private function destroy(int $id)
    {
        return $this->deleteJson('/api/v1/internal/jdy2/sandbox-companies/'.$id, [], ['X-Internal-Service-Token' => 'itok']);
    }

    public function test_retry_skips_sandboxes_but_still_retries_real_companies(): void
    {
        $gone = $this->sandbox(1, 'destroyed', now()->toDateTimeString(), 'failed');
        $half = $this->sandbox(2, 'failed', null, 'failed');
        $failed = $this->company('REAL-1', 'failed');
        $stuck = $this->company('REAL-2', 'creating');
        $fresh = $this->company('REAL-3', 'creating', 0);
        $this->artisan('jdy2:retry-provision')->assertSuccessful();
        $this->assertSame([$failed->id, $stuck->id], $this->built, '只重试两家真企业');
        $this->assertSame('ready', $failed->fresh()->provision_status);
        $this->assertSame('ready', $stuck->fresh()->provision_status);
        $this->assertSame('creating', $fresh->fresh()->provision_status, '刚开始建的不动');
        $this->assertSame('failed', $gone->fresh()->provision_status);
        $this->assertSame('failed', $half->fresh()->provision_status);
    }

    public function test_many_dead_sandboxes_do_not_use_up_the_batch(): void
    {
        for ($i = 1; $i <= 8; $i++) {
            $this->sandbox($i, 'destroyed', now()->toDateTimeString(), 'failed');
        }
        $real = $this->company('REAL-9', 'failed');
        $this->artisan('jdy2:retry-provision', ['--limit' => 5])->assertSuccessful();
        $this->assertSame([$real->id], $this->built, '一次最多 5 家，不能被拆掉的沙箱占满');
    }

    public function test_provision_refuses_destroyed_sandbox_from_any_entry(): void
    {
        foreach (['failed', 'ready', 'creating'] as $i => $state) {
            $c = $this->sandbox(10 + $i, 'destroyed', now()->toDateTimeString(), $state);
            $this->postJson('/api/v1/companies/'.$c->id.'/provision-db')->assertStatus(409)->assertJsonPath('status', 'failed');
            $this->assertSame($state, $c->fresh()->provision_status, '拒绝时不改企业状态');
        }
        $c = $this->sandbox(20, SandboxCompanies::DESTROYING, null, 'failed');
        $this->postJson('/api/v1/companies/'.$c->id.'/provision-db')->assertStatus(409);
        $this->assertSame([], $this->built);
    }

    public function test_new_sandbox_and_real_company_still_build(): void
    {
        $real = $this->company('REAL-1', 'pending');
        $sbx = $this->sandbox(30, 'creating', null, 'creating');
        $this->postJson('/api/v1/companies/'.$real->id.'/provision-db')->assertOk()->assertJsonPath('status', 'ready');
        $this->postJson('/api/v1/companies/'.$sbx->id.'/provision-db')->assertOk()->assertJsonPath('status', 'ready');
        $this->assertSame([$real->id, $sbx->id], $this->built);
    }

    public function test_registry_unreadable_never_blocks_real_companies(): void
    {
        $real = $this->company('REAL-1', 'failed');
        $sbx = $this->sandbox(40, 'destroyed', now()->toDateTimeString(), 'failed');
        // 表在、但读不了。不能靠删列来造：SQLite 把不认识的列名当字符串，不报错（MySQL 会报）
        $broken = true;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$broken): void {
            if ($broken && preg_match('/from ["`]'.SandboxCompanies::TABLE.'["`]/', $sql) === 1) {
                throw new \RuntimeException('registry unreadable');
            }
        });
        $this->assertNull(SandboxCompanies::isGone($real->id));
        $this->postJson('/api/v1/companies/'.$real->id.'/provision-db')->assertOk();
        $this->postJson('/api/v1/companies/'.$sbx->id.'/provision-db')->assertStatus(409);
        $broken = false;
        // 表整张没有：没装过这个功能的环境，照原样
        Schema::drop(SandboxCompanies::TABLE);
        $real2 = $this->company('REAL-2', 'failed');
        $this->artisan('jdy2:retry-provision');
        $this->assertContains($real2->id, $this->built);
    }

    /** 登记表在、但整张读不了：定时重试不能跟着停，真企业照常重试；编码认得出是沙箱的仍然不碰 */
    public function test_registry_unreadable_does_not_stop_retrying_real_companies(): void
    {
        $sbx = $this->sandbox(41, 'destroyed', now()->toDateTimeString(), 'failed');
        $real = $this->company('REAL-1', 'failed');
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (preg_match('/from ["`]'.SandboxCompanies::TABLE.'["`]/', $sql) === 1) {
                throw new \RuntimeException('registry unreadable');
            }
        });
        $this->artisan('jdy2:retry-provision')->assertExitCode(0);
        $this->assertSame([$real->id], $this->built);
        $this->assertSame('ready', $real->fresh()->provision_status);
        $this->assertSame('failed', $sbx->fresh()->provision_status);
    }

    /** 登记表找不到，或者换成了一读就报错的视图：hasTable 都回 false。已拆的沙箱不能建回来，真企业照常 */
    public function test_registry_missing_or_view_never_rebuilds_sandboxes(): void
    {
        foreach (['missing', 'view'] as $i => $how) {
            $sbx = $this->sandbox(50 + $i, 'destroyed', now()->toDateTimeString(), 'failed');
            $real = $this->company('REAL-'.$how, 'failed');
            Schema::rename(SandboxCompanies::TABLE, 'keep_registry');
            if ($how === 'view') {
                DB::statement('create view '.SandboxCompanies::TABLE.' as select * from no_such_table');
            }
            $this->assertFalse(Schema::hasTable(SandboxCompanies::TABLE), $how);
            $this->built = [];
            $this->postJson('/api/v1/companies/'.$sbx->id.'/provision-db')->assertStatus(409);
            $this->artisan('jdy2:retry-provision')->assertExitCode(0);
            $this->assertSame([$real->id], $this->built, $how);
            $this->assertSame('ready', $real->fresh()->provision_status, $how);
            if ($how === 'view') {
                DB::statement('drop view '.SandboxCompanies::TABLE);
            }
            Schema::rename('keep_registry', SandboxCompanies::TABLE);
        }
    }

    /** 登记表读得到时只认登记表：真企业的编码碰巧也是 sbx- 开头，照样开通、照样重试 */
    public function test_real_company_with_sandbox_like_code_is_not_blocked_when_registry_is_readable(): void
    {
        $real = $this->company('sbx-lookalike', 'failed');
        $this->artisan('jdy2:retry-provision');
        $this->assertSame([$real->id], $this->built);
        $this->postJson('/api/v1/companies/'.$real->id.'/provision-db')->assertOk();
    }

    public function test_destroy_is_refused_while_building(): void
    {
        $c = $this->sandbox(50, 'creating', null, 'creating', 1);
        $this->destroy($c->id)->assertStatus(409)->assertJsonPath('code', 'SANDBOX_BUILDING');
        $this->assertSame(0, $this->drops);
        // 锁被建库占着
        $r = $this->sandbox(51);
        $lock = Cache::lock('tenant:provision:'.$r->id, 60);
        $this->assertTrue($lock->get());
        $this->destroy($r->id)->assertStatus(409)->assertJsonPath('code', 'SANDBOX_BUILDING');
        $lock->release();
        $this->destroy($r->id)->assertOk();
        // 建库进程死了、一直停在 creating：过了 10 分钟照拆
        DB::table('companies')->where('id', $c->id)->update(['updated_at' => now()->subMinutes(11)]);
        $this->destroy($c->id)->assertOk();
        $this->assertSame(2, $this->drops);
    }

    public function test_destroy_during_a_real_build_is_refused(): void
    {
        $c = $this->sandbox(60, 'creating', null, 'creating');
        $code = null;
        $this->during = function (int $id) use (&$code) {
            $code = $this->destroy($id)->json('code');
        };
        $this->postJson('/api/v1/companies/'.$c->id.'/provision-db')->assertOk();
        $this->assertSame('SANDBOX_BUILDING', $code);
        $this->assertSame(0, $this->drops);
    }

    public function test_build_that_outlives_its_lock_is_not_marked_ready(): void
    {
        $c = $this->sandbox(61, 'creating', null, 'creating');
        $this->during = static function (int $id) {
            DB::table(SandboxCompanies::TABLE)->where('company_id', $id)->update(['status' => 'destroyed', 'destroyed_at' => now()]);
        };
        $this->postJson('/api/v1/companies/'.$c->id.'/provision-db')->assertStatus(409);
        $this->assertSame('failed', $c->fresh()->provision_status);
        $this->assertSame('cancelled', $c->fresh()->status);
    }

    public function test_not_marked_destroyed_until_database_is_really_gone(): void
    {
        $c = $this->sandbox(70);
        $this->left = ['mongodb'];
        $this->destroy($c->id)->assertStatus(502)->assertJsonPath('code', 'SANDBOX_DESTROY_FAILED');
        $row = DB::table(SandboxCompanies::TABLE)->where('company_id', $c->id)->first();
        $this->assertNull($row->destroyed_at);
        $this->assertSame(SandboxCompanies::DESTROYING, $row->status);
        $this->postJson('/api/v1/companies/'.$c->id.'/provision-db')->assertStatus(409);
        $this->postJson('/api/v1/internal/jdy2/sandbox-companies', ['origin_company_id' => $this->company('REAL-1')->id, 'delegation_id' => 70], ['X-Internal-Service-Token' => 'itok'])
            ->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
        $this->left = [];
        $this->destroy($c->id)->assertOk()->assertJsonPath('data.replayed', false);
        $this->assertNotNull(DB::table(SandboxCompanies::TABLE)->where('company_id', $c->id)->value('destroyed_at'));
        // 锁放掉了
        $this->assertTrue(Cache::lock('tenant:provision:'.$c->id, 5)->get());
    }

    public function test_replay_reports_leftover_and_never_drops_again(): void
    {
        $c = $this->sandbox(80, 'destroyed', now()->toDateTimeString(), 'ready');
        $this->left = ['mysql'];
        $this->destroy($c->id)->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.remaining', ['mysql']);
        $this->assertSame(0, $this->drops);
        // 明确要求才再删一次；库已经没了就不删
        $this->deleteJson('/api/v1/internal/jdy2/sandbox-companies/'.$c->id.'?redrop=1', [], ['X-Internal-Service-Token' => 'itok'])->assertStatus(502);
        $this->assertSame(1, $this->drops);
        $this->assertSame('destroyed', DB::table(SandboxCompanies::TABLE)->where('company_id', $c->id)->value('status'), '补删没成也不能退回「没拆」');
        $this->left = [];
        $this->deleteJson('/api/v1/internal/jdy2/sandbox-companies/'.$c->id.'?redrop=1', [], ['X-Internal-Service-Token' => 'itok'])->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertSame(1, $this->drops);
        // 真企业带上 redrop 也不行
        $this->deleteJson('/api/v1/internal/jdy2/sandbox-companies/'.$this->company('REAL-1')->id.'?redrop=1', [], ['X-Internal-Service-Token' => 'itok'])->assertStatus(404);
        $this->assertSame(1, $this->drops);
    }

    public function test_retrying_a_stuck_build_refreshes_the_building_mark(): void
    {
        $c = $this->sandbox(90, 'creating', null, 'creating', 30);
        // 库名也已经写好：重试时没有任何字段变化
        DB::table('companies')->where('id', $c->id)->update(['mysql_database' => 'jdy2_company_'.$c->id, 'mongodb_database' => 'jdy2_company_'.$c->id]);
        $code = null;
        $this->during = function (int $id) use (&$code) {
            Cache::lock('tenant:provision:'.$id)->forceRelease(); // 建得慢，锁过期了
            $code = $this->destroy($id)->json('code');
        };
        $this->postJson('/api/v1/companies/'.$c->id.'/provision-db')->assertOk();
        $this->assertSame('SANDBOX_BUILDING', $code);
        $this->assertSame(0, $this->drops);
    }

    /** 申请读到「建失败了」之后、写结果之前，登记被别人改了：不能盖掉 */
    public function test_store_never_overwrites_what_happened_while_it_was_building(): void
    {
        $origin = $this->company('REAL-1')->id;
        $gone = now()->toDateTimeString();
        $cases = [
            // [建库期间别人写的, 建库结果, 应答, 登记最后应该是]
            [['status' => SandboxCompanies::DESTROYING], 'failed', 409, SandboxCompanies::DESTROYING],
            [['status' => 'destroyed', 'destroyed_at' => $gone], 'failed', 409, 'destroyed'],
            [['status' => 'ready'], 'failed', 409, 'ready'],
            [['status' => SandboxCompanies::DESTROYING], 'ready', 409, SandboxCompanies::DESTROYING],
            [['status' => 'destroyed', 'destroyed_at' => $gone], 'ready', 409, 'destroyed'],
            [['status' => 'ready'], 'ready', 200, 'ready'],
            [[], 'failed', 409, 'failed'],
            [[], 'ready', 200, 'ready'],
        ];
        foreach ($cases as $i => [$other, $result, $http, $status]) {
            $c = $this->sandbox(200 + $i, 'failed', null, 'failed');
            $row = DB::table(SandboxCompanies::TABLE)->where('company_id', $c->id);
            $mock = Mockery::mock(ProvisionDatabaseService::class);
            $mock->shouldReceive('provision')->once()->andReturnUsing(static function () use ($row, $other, $result) {
                if ($other !== []) {
                    (clone $row)->update($other);
                }

                return ['status' => $result, 'message' => 'x'];
            });
            $this->app->instance(ProvisionDatabaseService::class, $mock);
            $r = $this->postJson('/api/v1/internal/jdy2/sandbox-companies', ['origin_company_id' => $origin, 'delegation_id' => 200 + $i], ['X-Internal-Service-Token' => 'itok']);
            $this->assertSame($http, $r->status(), "第 {$i} 种");
            $now = (clone $row)->first();
            $this->assertSame($status, $now->status, "第 {$i} 种");
            $this->assertSame($other['destroyed_at'] ?? null, $now->destroyed_at, "第 {$i} 种");
        }
    }

    /** 库不存在时 migrate --force 会自己建库：组织、菜单、权限这些接口都会走到 ensureSchema */
    public function test_schema_check_never_brings_a_destroyed_sandbox_back(): void
    {
        $ran = 0;
        Artisan::shouldReceive('call')->with('migrate', Mockery::any())->andReturnUsing(static function () use (&$ran): int {
            $ran++;

            return 0;
        });
        $svc = new TenantMysqlMigrationService(app(TenantConnectionManager::class));
        $refused = function (int $id) use ($svc): bool {
            try {
                $svc->ensureSchema($id);
            } catch (\RuntimeException $e) {
                return $e->getMessage() === 'jdy2 sandbox destroyed';
            }

            return false;
        };
        $gone = $this->sandbox(301, 'destroyed', now()->toDateTimeString(), 'failed')->id;
        $half = $this->sandbox(302, SandboxCompanies::DESTROYING)->id;
        $live = $this->sandbox(303)->id;
        $real = $this->company('REAL-1', 'ready')->id;
        $alike = $this->company('sbx-real', 'ready')->id;
        $this->assertTrue($refused($gone));
        $this->assertTrue($refused($half));
        $this->assertSame(0, $ran);
        $this->assertFalse($refused($live));
        $this->assertFalse($refused($real));
        $this->assertFalse($refused($alike), '登记表读得到时不看编码');
        $this->assertSame(3, $ran);
        // 登记表没了：真企业照常，编码是沙箱前缀的一律挡
        Schema::drop(SandboxCompanies::TABLE);
        $this->assertFalse($refused($real));
        $this->assertTrue($refused($gone));
        $this->assertTrue($refused($live));
        $this->assertSame(4, $ran);
    }

    public function test_registry_and_company_are_marked_destroyed_together(): void
    {
        $c = $this->sandbox(310);
        $fail = true;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$fail): void {
            if ($fail && str_starts_with($sql, 'update "companies"')) {
                throw new \RuntimeException('主库抖了一下');
            }
        });
        $this->destroy($c->id)->assertStatus(500);
        $row = DB::table(SandboxCompanies::TABLE)->where('company_id', $c->id)->first();
        $this->assertSame([SandboxCompanies::DESTROYING, null], [$row->status, $row->destroyed_at], '企业主表没写成，登记也不能写成已拆');
        $fail = false;
        $this->destroy($c->id)->assertOk()->assertJsonPath('data.replayed', false);
        $this->assertSame(['cancelled', 'failed'], [$c->fresh()->status, $c->fresh()->provision_status]);
        $this->assertSame('destroyed', DB::table(SandboxCompanies::TABLE)->where('company_id', $c->id)->value('status'));
    }

    public function test_store_repairs_a_ready_sandbox_whose_company_was_marked_failed(): void
    {
        $origin = $this->company('REAL-1')->id;
        $c = $this->sandbox(320, 'ready', null, 'failed');
        $this->postJson('/api/v1/internal/jdy2/sandbox-companies', ['origin_company_id' => $origin, 'delegation_id' => 320], ['X-Internal-Service-Token' => 'itok'])
            ->assertOk()->assertJsonPath('data.sandbox_company_id', $c->id);
        $this->assertSame([$c->id], $this->built);
        $this->assertSame('ready', $c->fresh()->provision_status);
    }

    public function test_two_first_requests_share_one_sandbox(): void
    {
        $origin = $this->company('REAL-1')->id;
        $first = null;
        $seen = 0;
        DB::connection()->beforeExecuting(function (string $sql) use (&$first, &$seen): void {
            // 进了事务、正要锁原企业那一行时，另一个人已经先登记好了
            if ($first === null && DB::transactionLevel() > 1 && str_starts_with($sql, 'select * from "companies"') && ++$seen === 1) {
                $first = 0;
                $first = $this->sandbox(330)->id;
            }
        });
        $this->postJson('/api/v1/internal/jdy2/sandbox-companies', ['origin_company_id' => $origin, 'delegation_id' => 330], ['X-Internal-Service-Token' => 'itok'])
            ->assertOk()->assertJsonPath('data.sandbox_company_id', $first);
        $this->assertGreaterThan(0, (int) $first);
        $this->assertSame(1, DB::table(SandboxCompanies::TABLE)->where('delegation_id', 330)->count());
    }

    public function test_someone_else_building_is_not_recorded_as_failed(): void
    {
        $origin = $this->company('REAL-1')->id;
        $c = $this->sandbox(340, 'creating', null, 'creating', 0);
        $lock = Cache::lock('tenant:provision:'.$c->id, 60);
        $lock->get();
        $this->postJson('/api/v1/internal/jdy2/sandbox-companies', ['origin_company_id' => $origin, 'delegation_id' => 340], ['X-Internal-Service-Token' => 'itok'])
            ->assertStatus(409)->assertJsonPath('data.status', 'creating');
        $this->assertSame('creating', DB::table(SandboxCompanies::TABLE)->where('company_id', $c->id)->value('status'));
    }

    public function test_dropping_again_keeps_the_first_destroyed_time(): void
    {
        $at = now()->subDays(3)->toDateTimeString();
        $c = $this->sandbox(350, 'destroyed', $at, 'failed');
        $asked = 0;
        $dbs = Mockery::mock(SandboxDatabases::class);
        $dbs->shouldReceive('drop')->once();
        $dbs->shouldReceive('remaining')->andReturnUsing(static function () use (&$asked): array {
            return $asked++ === 0 ? ['mysql'] : [];
        });
        $this->app->instance(SandboxDatabases::class, $dbs);
        $this->deleteJson('/api/v1/internal/jdy2/sandbox-companies/'.$c->id.'?redrop=1', [], ['X-Internal-Service-Token' => 'itok'])->assertOk();
        $this->assertSame($at, (string) DB::table(SandboxCompanies::TABLE)->where('company_id', $c->id)->value('destroyed_at'));
    }

    public function test_removing_delegates_of_a_destroyed_sandbox_only_closes_the_records(): void
    {
        $touched = [];
        $schema = Mockery::mock(TenantMysqlMigrationService::class);
        $schema->shouldReceive('ensureSchema')->andReturnUsing(static function (int $id) use (&$touched): void {
            $touched[] = $id;
        });
        $this->app->instance(TenantMysqlMigrationService::class, $schema);
        $add = static fn (int $cid, int $dlg, int $uid) => DB::table(DelegateMembers::TABLE)->insert(['company_id' => $cid, 'user_id' => $uid, 'delegation_id' => $dlg, 'iam_user_id' => 0,
            'target_kind' => 'sandbox', 'role' => 'lead', 'scope_json' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $gone = $this->sandbox(360, 'destroyed', now()->toDateTimeString(), 'failed')->id;
        $live = $this->sandbox(361)->id;
        $add($gone, 360, 71);
        $add($gone, 360, 72);
        $add($gone, 999, 73);
        $add($live, 361, 71);
        $this->assertSame([71, 72], DelegateMembers::remove($gone, 360));
        $this->assertSame([], $touched, '已拆的不碰租户库');
        $this->assertSame([73], DB::table(DelegateMembers::TABLE)->where('company_id', $gone)->whereNull('removed_at')->pluck('user_id')->map(static fn ($v) => (int) $v)->all(), '别的委托单不动');
        $this->assertSame([], DelegateMembers::remove($gone, 360), '再来一次没有要收的');
        $this->assertSame([71], DelegateMembers::remove($live, 361));
        $this->assertSame([$live], $touched, '没拆的照旧');
    }
}

<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\Tenant\TenantConnectionManager;
use App\Support\Jdy2\Sandbox\SandboxCompanies;
use App\Support\Jdy2\Sandbox\SandboxDatabases;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** 试用间专用口：四样都对上才写，差一样整批拒、一行不写；只读查询如实回答。 */
class Jdy2TryRunTest extends TestCase
{
    use RefreshDatabase;

    private const RUN = 7;

    private const DLG = 8800000007;

    private const U = 1980000140;   // 第 7 次的起点

    private int $room;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.token' => 'itok', 'jdy2_tryrun.enabled' => true, 'jdy2_tryrun.token' => 'ttok',
            'database.connections.'.TenantConnectionManager::MYSQL_CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        $s = Schema::connection(TenantConnectionManager::MYSQL_CONNECTION);
        $s->create('system_apps', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 50);
        });
        $s->create('iam_user', function (Blueprint $t): void {
            $t->id();
            foreach (['company_id', 'user_id'] as $c) {
                $t->unsignedBigInteger($c);
            }
            $t->string('display_name', 64);
            $t->string('permission_level', 16)->default('employee');
            $t->unsignedBigInteger('primary_dept_id')->nullable();
            $t->unsignedTinyInteger('employment_status')->default(1);
            $t->string('remark')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('org_dept', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('name', 128);
            $t->integer('sort_order')->default(0);
            $t->unsignedTinyInteger('status')->default(1);
            $t->string('path', 512);
            $t->unsignedTinyInteger('depth')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('org_user_dept', function (Blueprint $t): void {
            $t->id();
            foreach (['company_id', 'iam_user_id', 'dept_id'] as $c) {
                $t->unsignedBigInteger($c);
            }
            $t->boolean('is_primary')->default(false);
            $t->boolean('is_dept_head')->default(false);
            $t->timestamps();
        });
        $s->create('sys_app_access_member', function (Blueprint $t): void {
            $t->id();
            foreach (['company_id', 'system_app_id', 'iam_user_id'] as $c) {
                $t->unsignedBigInteger($c);
            }
            $t->unsignedTinyInteger('status')->default(1);
            $t->unsignedBigInteger('granted_by')->nullable();
            $t->timestamps();
        });
        $this->mock(TenantConnectionManager::class, function ($m): void {
            $m->shouldReceive('configureMysql')->andReturnNull();
            $m->shouldReceive('tenantMysqlDatabaseName')->andReturnUsing(static fn (int $id): string => 'jdy2_company_'.$id);
        });
        $this->mock(SandboxDatabases::class, function ($m): void {
            $m->shouldReceive('remaining')->andReturn([]);
        });
        $this->room = $this->company(self::DLG);
        $this->t('org_dept')->insert(['id' => 1, 'company_id' => $this->room, 'name' => '根', 'path' => '/1/', 'depth' => 0]);
        $this->t('iam_user')->insert(['id' => 1, 'company_id' => $this->room, 'user_id' => self::U, 'display_name' => '搭建员', 'permission_level' => 'super_admin']);
        $this->t('system_apps')->insert(['id' => 3, 'name' => '试用系统']);
    }

    private function t(string $table)
    {
        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table($table);
    }

    private function company(?int $delegation, string $status = 'ready'): int
    {
        $id = (int) Company::query()->create(['name' => 'x', 'code' => ($delegation === null ? 'c' : 'sbx-'.$delegation.'-').uniqid(), 'status' => 'active', 'provision_status' => 'ready'])->id;
        if ($delegation !== null) {
            DB::table(SandboxCompanies::TABLE)->insert(['company_id' => $id, 'parent_company_id' => 1, 'delegation_id' => $delegation, 'delegation_no' => '', 'status' => $status,
                'destroyed_at' => $status === 'destroyed' ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    private function call2(string $m, string $path, array $body = [], array $h = [])
    {
        return $this->json($m, '/api/v1/internal/jdy2'.$path, $body, $h + ['X-Internal-Service-Token' => 'itok', 'X-TryRun-Token' => 'ttok']);
    }

    private function people(array $over = []): array
    {
        return $over + ['delegation_id' => self::DLG,
            'departments' => [['code' => 'd2', 'name' => '试用-上级部门', 'parent' => null], ['code' => 'd1', 'name' => '试用-一线部门', 'parent' => 'd2']],
            'people' => [['user_id' => self::U + 1, 'name' => '试用-员工', 'dept' => 'd1'], ['user_id' => self::U + 2, 'name' => '试用-主管', 'dept' => 'd2', 'heads' => ['d1', 'd2']]]];
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $o = [];
        foreach (['iam_user', 'org_dept', 'org_user_dept', 'sys_app_access_member'] as $x) {
            $o[$x] = $this->t($x)->count();
        }

        return $o;
    }

    public function test_place_then_open(): void
    {
        $r = $this->call2('POST', "/sandbox-companies/{$this->room}/test-staff", $this->people())->assertOk();
        $r->assertJsonPath('data.departments', ['d2' => 1960000140, 'd1' => 1960000141]);
        $r->assertJsonPath('data.people', [(string) (self::U + 1) => 1970000141, (string) (self::U + 2) => 1970000142]);
        $this->assertSame(['/1/1960000140/1960000141/', 2], [$this->t('org_dept')->where('id', 1960000141)->value('path'), (int) $this->t('org_dept')->where('id', 1960000141)->value('depth')]);
        $this->assertSame(['employee'], $this->t('iam_user')->where('user_id', '<>', self::U)->distinct()->pluck('permission_level')->all());
        $this->assertSame(2, $this->t('org_user_dept')->where('is_dept_head', 1)->count());
        $this->assertSame(1, $this->t('org_user_dept')->where('iam_user_id', 1970000142)->where('is_primary', 1)->count());

        $b = ['delegation_id' => self::DLG, 'system_id' => 3, 'user_ids' => [self::U + 1, self::U + 2]];
        $this->call2('POST', "/sandbox-companies/{$this->room}/open-system", $b)->assertOk()->assertJsonPath('data.opened', 2);
        $this->call2('POST', "/sandbox-companies/{$this->room}/open-system", $b)->assertOk()->assertJsonPath('data.opened', 0);
        $this->assertSame(2, $this->t('sys_app_access_member')->count());
        $this->call2('POST', "/sandbox-companies/{$this->room}/test-staff", $this->people())->assertStatus(409)->assertJsonPath('code', 'TRYRUN_STAFF_EXISTS');
    }

    public function test_wrong_room_or_wrong_person_writes_nothing(): void
    {
        $this->t('iam_user')->insert(['id' => 5, 'company_id' => $this->room, 'user_id' => 88, 'display_name' => '真员工']);
        $rooms = ['真企业' => [$this->company(null), self::DLG], '伙伴的沙箱' => [$this->company(2000000007), 2000000007], '市场的沙箱' => [$this->company(1990000000), 1990000000],
            '拆掉的' => [$this->company(8800000008, 'destroyed'), 8800000008], '正在拆的' => [$this->company(8800000009, 'destroying'), 8800000009], '没建好的' => [$this->company(8800000010, 'creating'), 8800000010],
            '委托号对不上' => [$this->room, 8800000008], '号段外' => [$this->company(8800499000), 8800499000], '没有这家' => [999999, self::DLG]];
        $before = $this->counts();
        foreach ($rooms as $why => [$cid, $dlg]) {
            foreach (['test-staff' => $this->people(['delegation_id' => $dlg]), 'open-system' => ['delegation_id' => $dlg, 'system_id' => 3, 'user_ids' => [self::U + 1]]] as $path => $body) {
                $this->assertContains($this->call2('POST', "/sandbox-companies/$cid/$path", $body)->status(), [409, 422], "$why $path");
            }
        }
        foreach (['真员工' => 88, '搭建员' => self::U, '别次试用的' => self::U + 20, '上一次的' => self::U - 1, '市场审核的' => 1990000001, '还没放进来的' => self::U + 5] as $why => $uid) {
            $b = $this->people();
            $b['people'][1]['user_id'] = $uid;
            if ($why !== '还没放进来的') {
                $this->call2('POST', "/sandbox-companies/{$this->room}/test-staff", $b)->assertStatus(422);
            }
            $this->call2('POST', "/sandbox-companies/{$this->room}/open-system", ['delegation_id' => self::DLG, 'system_id' => 3, 'user_ids' => [$uid]])->assertStatus(422);
        }
        $this->assertSame($before, $this->counts());
        // 混进一个不对的，整批都不写
        $this->call2('POST', "/sandbox-companies/{$this->room}/test-staff", $this->people())->assertOk();
        $before = $this->counts();
        $this->call2('POST', "/sandbox-companies/{$this->room}/open-system", ['delegation_id' => self::DLG, 'system_id' => 3, 'user_ids' => [self::U + 1, 88]])->assertStatus(422);
        $this->call2('POST', "/sandbox-companies/{$this->room}/open-system", ['delegation_id' => self::DLG, 'system_id' => 4, 'user_ids' => [self::U + 1]])->assertStatus(422)->assertJsonPath('code', 'TRYRUN_SYSTEM_NOT_FOUND');
        $this->t('iam_user')->where('user_id', self::U + 1)->update(['permission_level' => 'super_admin']);
        $this->call2('POST', "/sandbox-companies/{$this->room}/open-system", ['delegation_id' => self::DLG, 'system_id' => 3, 'user_ids' => [self::U + 1]])->assertStatus(422);
        $this->assertSame($before, $this->counts());
    }

    public function test_tokens_and_switch(): void
    {
        $go = fn (array $h = []) => $this->call2('POST', "/sandbox-companies/{$this->room}/test-staff", $this->people(), $h);
        $before = $this->counts();
        $go(['X-TryRun-Token' => 'bad'])->assertStatus(403);
        $go(['X-TryRun-Token' => ''])->assertStatus(403);
        $go(['X-Internal-Service-Token' => 'bad'])->assertStatus(403);
        config(['jdy2_tryrun.enabled' => false]);
        $go()->assertStatus(403);
        $this->call2('GET', '/tryrun/org-gaps', [], ['X-Company-Id' => '1'])->assertStatus(403);
        $this->call2('GET', "/sandbox-companies/{$this->room}")->assertOk();   // 只读查询不受开关影响
        config(['jdy2_tryrun.enabled' => true, 'jdy2_tryrun.token' => '']);
        $go(['X-TryRun-Token' => ''])->assertStatus(403);
        config(['jdy2_tryrun.token' => 'itok']);
        $go(['X-TryRun-Token' => 'itok'])->assertStatus(403);
        $this->assertSame($before, $this->counts());
        $this->assertFalse((require base_path('config/jdy2_tryrun.php'))['enabled'], '默认关');
    }

    public function test_registry_answers_honestly(): void
    {
        $this->call2('GET', "/sandbox-companies/{$this->room}")->assertOk()->assertJsonPath('data.status', 'ready')->assertJsonPath('data.delegation_id', self::DLG)->assertJsonPath('data.remaining', null);
        $real = $this->company(null);
        $this->call2('GET', "/sandbox-companies/$real")->assertStatus(404)->assertJsonPath('code', 'SANDBOX_NOT_FOUND');
        $old = $this->company(8800000020, 'destroyed');
        $new = $this->company(8800000020);
        $this->call2('GET', '/sandbox-companies/by-delegation/8800000020')->assertOk()->assertJsonPath('data.company_id', $new);
        $this->call2('GET', "/sandbox-companies/$old")->assertOk()->assertJsonPath('data.status', 'destroyed')->assertJsonPath('data.remaining', []);
        $this->call2('GET', '/sandbox-companies/by-delegation/8800000099')->assertStatus(404);
        $this->call2('GET', "/sandbox-companies/{$this->room}", [], ['X-Internal-Service-Token' => 'bad'])->assertStatus(403);
        Schema::drop(SandboxCompanies::TABLE);   // 读不到不能说成「没有」
        $this->call2('GET', "/sandbox-companies/$real")->assertStatus(503);
        $this->call2('POST', "/sandbox-companies/{$this->room}/test-staff", $this->people())->assertStatus(503);
    }

    public function test_org_gaps_reads_only_numbers(): void
    {
        $cid = $this->company(null);
        $this->t('org_dept')->insert(['id' => 10, 'company_id' => $cid, 'name' => '保密部门', 'path' => '/10/']);
        $this->t('org_dept')->insert(['id' => 11, 'company_id' => $cid, 'parent_id' => 10, 'name' => '保密二部', 'path' => '/10/11/']);
        foreach ([[21, 10, 1, 1], [22, 11, 0, 1], [23, 11, 1, 0]] as [$iam, $dept, $head, $on]) {
            $this->t('iam_user')->insert(['id' => $iam, 'company_id' => $cid, 'user_id' => $iam, 'display_name' => '张三', 'employment_status' => $on]);
            $this->t('org_user_dept')->insert(['company_id' => $cid, 'iam_user_id' => $iam, 'dept_id' => $dept, 'is_dept_head' => $head]);
        }
        $this->t('sys_app_access_member')->insert(['company_id' => $cid, 'system_app_id' => 3, 'iam_user_id' => 21]);
        $before = $this->counts();
        $r = $this->call2('GET', '/tryrun/org-gaps?system_id=3', [], ['X-Company-Id' => (string) $cid])->assertOk();
        $r->assertExactJson(['code' => 'OK', 'message' => 'ok', 'data' => ['access_members' => 1, 'departments' => [
            ['id' => 10, 'parent_id' => null, 'has_head' => true, 'members' => 1], ['id' => 11, 'parent_id' => 10, 'has_head' => false, 'members' => 1]]]]);
        $this->assertStringNotContainsString('张三', $r->getContent());
        $this->assertStringNotContainsString('保密', $r->getContent());
        $this->assertSame($before, $this->counts());
        $this->call2('GET', '/tryrun/org-gaps', [], ['X-Company-Id' => '0'])->assertStatus(404);
    }

    /** 登记的企业号被改成真企业：拆不动、查不出、开通不了。库一个都不许删 */
    public function test_a_registry_row_pointing_at_a_real_company_is_refused_everywhere(): void
    {
        $real = $this->company(null);
        DB::table(SandboxCompanies::TABLE)->where('company_id', $this->room)->update(['company_id' => $real]);
        $this->mock(SandboxDatabases::class, function ($m): void {
            $m->shouldNotReceive('drop');
            $m->shouldReceive('remaining')->andReturn([]);
        });
        foreach (['', '?redrop=1'] as $q) {
            $this->call2('DELETE', "/sandbox-companies/{$real}{$q}")->assertStatus(409)->assertJsonPath('code', 'SANDBOX_REGISTRY_MISMATCH');
        }
        $this->call2('GET', "/sandbox-companies/{$real}")->assertStatus(409)->assertJsonPath('code', 'SANDBOX_REGISTRY_MISMATCH');
        $this->call2('GET', '/sandbox-companies/by-delegation/'.self::DLG)->assertStatus(409)->assertJsonPath('code', 'SANDBOX_REGISTRY_MISMATCH');
        $before = $this->counts();
        $this->call2('POST', "/sandbox-companies/{$real}/test-staff", $this->people())->assertStatus(409)->assertJsonPath('code', 'TRYRUN_NOT_A_ROOM');
        $this->assertSame($before, $this->counts());
        $this->assertSame(['active', 'ready'], [Company::query()->find($real)->status, Company::query()->find($real)->provision_status]);
        $this->assertSame('ready', DB::table(SandboxCompanies::TABLE)->where('company_id', $real)->value('status'), '也没写成正在拆');

        // 别的委托单的沙箱也不行
        $other = $this->company(8800000099);
        DB::table(SandboxCompanies::TABLE)->where('company_id', $real)->update(['company_id' => $other + 1000]);
        DB::table(SandboxCompanies::TABLE)->where('company_id', $other)->update(['delegation_id' => self::DLG]);
        $this->call2('DELETE', "/sandbox-companies/{$other}")->assertStatus(409)->assertJsonPath('code', 'SANDBOX_REGISTRY_MISMATCH');
    }
}

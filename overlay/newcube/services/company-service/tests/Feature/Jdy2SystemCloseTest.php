<?php

namespace Tests\Feature;

use App\Domain\SystemApps\Jdy2Close\SystemLifecycle;
use App\Models\Company;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** 系统关闭 / 恢复 / 删除 / 找回（契约 product/60）。sqlite 内存库，不连任何真实库。 */
class Jdy2SystemCloseTest extends TestCase
{
    use RefreshDatabase;

    private const T = TenantConnectionManager::MYSQL_CONNECTION;

    private const OK = '我已确认删除，知悉无法恢复的后果';

    private int $cid;

    /** billing 给的上限：-1 不限 */
    private array $limits = ['max_cube_systems' => -1, 'max_records' => -1, 'storage_mb' => -1];

    /** 到期冻结（契约 67）；null 时返回里没有这个键 */
    private ?string $hold = null;

    private bool $billingDown = false;

    private array $ossCalls = [];

    private bool $ossDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.'.self::T => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge(self::T);
        // 真的 ensureSchema 会切到企业 MySQL；这里换成空的，表由下面自己建
        $this->app->instance(TenantMysqlMigrationService::class, new class extends TenantMysqlMigrationService
        {
            public function __construct() {}

            public function ensureSchema(int $companyId): void {}
        });
        $this->app->instance(TenantConnectionManager::class, new class extends TenantConnectionManager
        {
            public function __construct() {}

            public function configureMysql(int $companyId): void {}
        });
        $s = Schema::connection(self::T);
        $s->create('system_apps', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->string('icon')->nullable();
            $t->string('code')->nullable()->unique();
            $t->unsignedBigInteger('created_by_user_id')->nullable();
            $t->timestamps();
        });
        $s->create('system_columns', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_app_id');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('node_type');
            $t->string('name');
            $t->decimal('sort_no', 20, 10)->default(0);
            $t->string('code')->nullable();
            $t->string('status')->default('draft');
            $t->string('client_node_id')->nullable();
            $t->unsignedBigInteger('created_by_user_id')->default(0);
            $t->unsignedBigInteger('updated_by_user_id')->default(0);
            $t->unsignedInteger('version')->default(1);
            $t->softDeletes();
            $t->timestamps();
        });
        $s->create('sys_app_access_member', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('system_app_id');
            $t->unsignedBigInteger('iam_user_id');
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('granted_by')->nullable();
            $t->timestamps();
        });
        $s->create('form_instances_index', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id');
            $t->unsignedBigInteger('column_id');
            $t->string('status')->default('submitted');
            $t->string('mongo_instance_id')->nullable();
        });
        $s->create('iam_user', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('display_name')->nullable();
            $t->string('permission_level');
            $t->string('employment_status');
            $t->softDeletes();
            $t->timestamps();
        });
        $this->assertTrue(\App\Domain\SystemApps\Jdy2Close\CloseSchema::ensure(self::T));

        $this->cid = (int) Company::query()->create(['name' => '关闭测试企业', 'code' => 'CLOSE-1', 'plan_id' => 10, 'status' => 'active', 'provision_status' => 'ready'])->id;
        foreach ([[7, '超管', 'super_admin'], [8, '管理员', 'admin'], [9, '员工', 'employee']] as [$uid, $name, $level]) {
            DB::connection(self::T)->table('iam_user')->insert(['company_id' => $this->cid, 'user_id' => $uid, 'display_name' => $name, 'permission_level' => $level, 'employment_status' => \App\Models\Tenant\IamUser::EMPLOYMENT_ACTIVE]);
        }
        config(['jdy2_customer_ops.token' => 'ops-test', 'jdy2_system_close.oss_url' => 'http://oss.stub']);
        $this->fakeHttp();
    }

    private function fakeHttp(): void
    {
        config(['jdy2_billing.url' => 'http://billing.stub', 'jdy2_billing.token' => 't', 'jdy2_billing.enabled' => true, 'jdy2_billing.cache_ttl' => 0]);
        Http::fake(function ($r) {
            if (str_starts_with($r->url(), 'http://oss.stub')) {
                $this->ossCalls[] = [$r->method(), $r->data()];

                return $this->ossDown ? Http::response('', 500) : Http::response(['file_count' => 3, 'file_bytes' => 2097152, 'used_bytes' => 1048576]);
            }

            if (str_starts_with($r->url(), 'http://users.stub/')) { // 发布给指定成员前，会问 TA 有没有被冻结
                return Http::response(['items' => array_map(static fn ($i): array => ['id' => (int) $i, 'member_status' => 'active'], explode(',', (string) ($r->data()['ids'] ?? '')))]);
            }

            if (str_contains($r->url(), '/entitlements/')) {
                if ($this->billingDown) {
                    return Http::response('', 500);
                }

                return Http::response(['code' => 'OK', 'data' => ($this->hold === null ? [] : ['data_hold' => $this->hold]) + ['meters' => array_map(static fn (int $v): array => ['limit' => $v], $this->limits)]]);
            }

            return Http::response(['code' => 'QUOTA_EXCEEDED', 'message' => '额度不足', 'data' => null], 402);
        });
    }

    /** @return int 系统编号，带 1 个分组、2 张表单（1 张在回收站）、3 条单据、2 个访问成员 */
    private function system(string $name = '仓库'): int
    {
        $db = DB::connection(self::T);
        $id = (int) $db->table('system_apps')->insertGetId(['name' => $name, 'icon' => 'i.png', 'created_by_user_id' => 7, 'created_at' => now(), 'updated_at' => now()]);
        $db->table('system_apps')->where('id', $id)->update(['code' => 'app_'.$id]);
        $g = $db->table('system_columns')->insertGetId(['system_app_id' => $id, 'node_type' => 'group', 'name' => '分组', 'sort_no' => '1.5000000000']);
        $f = $db->table('system_columns')->insertGetId(['system_app_id' => $id, 'parent_id' => $g, 'node_type' => 'form', 'name' => '入库单']);
        $db->table('system_columns')->insert(['system_app_id' => $id, 'node_type' => 'flow_form', 'name' => '旧表', 'deleted_at' => now()]);
        foreach (['submitted', 'draft', 'deleted'] as $st) {
            $db->table('form_instances_index')->insert(['system_id' => $id, 'column_id' => $f, 'status' => $st]);
        }
        foreach ([1, 2] as $m) {
            $db->table('sys_app_access_member')->insert(['company_id' => $this->cid, 'system_app_id' => $id, 'iam_user_id' => $m]);
        }

        return $id;
    }

    private function as(int $user = 7): self
    {
        return $this->withHeaders(['X-Company-Id' => (string) $this->cid, 'X-User-Id' => (string) $user]);
    }

    private function ops(string $method, string $path, array $data = [])
    {
        return $this->withHeaders(['X-Custops-Ops-Token' => 'ops-test'])->json($method, '/api/v1/internal/customer-ops'.$path, $data);
    }

    private function dump(int $id): array
    {
        $db = DB::connection(self::T);

        return json_decode(json_encode([
            $db->table('system_apps')->where('id', $id)->get(),
            $db->table('system_columns')->where('system_app_id', $id)->orderBy('id')->get(),
            $db->table('sys_app_access_member')->where('system_app_id', $id)->orderBy('id')->get(),
            $db->table('form_instances_index')->where('system_id', $id)->orderBy('id')->get(),
        ]), true);
    }

    private function names(string $path, int $user = 7): array
    {
        return array_column($this->as($user)->getJson('/api/v1'.$path)->assertOk()->json(), 'name');
    }

    public function test_有数据也能关_恢复后逐项一样(): void
    {
        $id = $this->system();
        $before = $this->dump($id);
        $this->as()->postJson("/api/v1/system-apps/$id/close")->assertOk()->assertJson(['already' => false]);
        $this->as()->postJson("/api/v1/system-apps/$id/close")->assertOk()->assertJson(['already' => true]);
        $this->assertSame(['closed' => [$id], 'gone' => [], 'names' => [$id => '仓库']], $this->as()->getJson('/api/v1/internal/jdy2/system-apps/states')->json());
        $this->as()->postJson("/api/v1/system-apps/$id/reopen")->assertOk()->assertJson(['already' => false]);
        $this->as()->postJson("/api/v1/system-apps/$id/reopen")->assertOk()->assertJson(['already' => true]);
        $this->assertSame($before, $this->dump($id));
        $this->assertSame(1, DB::connection(self::T)->table('jdy2_system_closures')->whereNotNull('reopened_at')->count());
    }

    public function test_列表默认全给_按状态筛_日常打开看不到已关闭的(): void
    {
        [$a, $b] = [$this->system('甲'), $this->system('乙')];
        $this->as()->postJson("/api/v1/system-apps/$b/close")->assertOk();
        $this->assertSame(['乙', '甲'], $this->names('/system-apps'));
        $this->assertSame(['甲'], $this->names('/system-apps?state=active'));
        $this->assertSame(['乙'], $this->names('/system-apps?state=closed'));
        $this->assertSame(['甲'], $this->names('/system-apps/accessible'));
        $this->assertSame(['甲'], $this->names('/system-apps/designable'));
        $this->assertSame(['乙'], $this->names('/system-apps/designable?state=closed'));
        $this->assertCount(2, $this->names('/system-apps/designable?state=all'));
        $this->assertSame(['甲'], $this->names('/system-apps/accessible?state=all'), '日常打开的列表不认这个参数');
        $row = $this->as()->getJson('/api/v1/system-apps/designable?state=closed')->json('0');
        $this->assertStringEndsWith('Z', $row['closed_at']);
        $this->assertSame(7, (int) $row['closed_by']);
        $this->assertSame(['甲'], $this->names('/system-apps/accessible', 9) ?: ['甲']);
    }

    /** 退款自动卸载：系统关着，安装服务也能收回填写权限、没删成再放回去。只认点了名的系统、只认发布范围这一个口，做完系统还是关着 */
    public function test_已关闭的系统_安装服务点名后只能改发布范围(): void
    {
        config(['services.users.base_url' => 'http://users.stub', 'jdy2.installer_undo_token' => 'undo-tok']);
        [$id, $other] = [$this->system(), $this->system('别的')];
        $was = DB::getDefaultConnection();
        DB::setDefaultConnection(self::T);
        foreach (['2026_07_14_100000_create_form_publish_table', '2026_07_14_100100_create_form_publish_scope_table', '2026_07_14_100200_create_form_publish_scope_member_table', '2026_10_29_100000_add_name_to_form_publish_scope_table'] as $m) {
            (require database_path("migrations/tenant_mysql/$m.php"))->up();
        }
        DB::setDefaultConnection($was);
        $db = DB::connection(self::T);
        $col = fn (int $sys): int => (int) $db->table('system_columns')->where('system_app_id', $sys)->where('node_type', 'form')->value('id');
        $req = fn (string $method, int $sys, string $path, array $data, ?string $undo, string $from = 'installer-service', int $user = 7, ?int $company = null, string $token = 'undo-tok') => $this
            ->withHeaders(['X-Company-Id' => (string) ($company ?? $this->cid), 'X-User-Id' => (string) $user, 'X-Service-Name' => $from, 'X-Jdy2-Undo-Systems' => (string) $undo, 'X-Installer-Undo-Token' => $token])
            ->json($method, "/api/v1/system-apps/$sys$path", $data);
        $put = fn (int $sys, array $who, ?string $undo, ...$more) => $req('PUT', $sys, "/columns/{$col($sys)}/publish", ['form_key' => 'k', 'scopes' => [['data_scope' => 'manage_all', 'sort_order' => 0]
            + ($who === [] ? ['member_scope' => 'all'] : ['member_scope' => 'custom', 'iam_user_ids' => $who])]], $undo, ...$more);
        $scope = fn (int $sys): array => [$db->table('form_publish_scope')->where('system_app_id', $sys)->pluck('member_scope')->all(), $db->table('form_publish_scope_member')->where('system_app_id', $sys)->pluck('iam_user_id')->all()];

        foreach ([$id, $other] as $sys) {
            $put($sys, [], null)->assertOk();
            $this->as()->postJson("/api/v1/system-apps/$sys/close")->assertOk();
        }
        $shut = $db->table('system_apps')->orderBy('id')->get()->toJson();
        $two = (int) Company::query()->create(['name' => '另一家', 'code' => 'CLOSE-2', 'plan_id' => 10, 'status' => 'active', 'provision_status' => 'ready'])->id;
        foreach ([
            '没点名（升级、安装走的就是这样）' => $put($id, [1], null),
            '点的是别的系统' => $put($id, [1], (string) $other),
            '点了这个，改的是别的' => $put($other, [1], (string) $id),
            '编号只对了一截' => $put($id, [1], $id.'0,1'.$id),
            '不是安装服务' => $put($id, [1], (string) $id, 'docgen-service'),
            '没有搭建权限的员工' => $put($id, [1], (string) $id, 'installer-service', 9),
            '别的企业' => $put($id, [1], (string) $id, 'installer-service', 7, $two),
            '没带专用口令' => $put($id, [1], (string) $id, 'installer-service', 7, null, ''),
            '专用口令不对' => $put($id, [1], (string) $id, 'installer-service', 7, null, 'undo-to'),
            '看板定义不放开' => $req('POST', $id, "/columns/{$col($id)}/dashboard/definition", ['schema' => ['a' => 1]], (string) $id),
        ] as $what => $r) {
            $this->assertSame(403, $r->status(), $what.'：'.$r->getContent());
        }
        config(['jdy2.installer_undo_token' => '']);
        foreach (['', 'undo-tok'] as $t) {
            $this->assertSame(403, $put($id, [1], (string) $id, 'installer-service', 7, null, $t)->status(), '企业服务没配这把口令，一律不放');
        }
        config(['jdy2.installer_undo_token' => 'undo-tok']);
        $this->assertSame([[['all'], []], [['all'], []]], [$scope($id), $scope($other)], '一个都没改动');
        $req('GET', $id, "/columns/{$col($id)}/publish", [], (string) $id)->assertOk();
        $put($id, [1], $other.','.$id)->assertOk();
        $this->assertSame([[['custom'], [1]], [['all'], []]], [$scope($id), $scope($other)], '收回：只动点名的那个');
        $put($id, [], (string) $id)->assertOk();
        $this->assertSame([['all'], []], $scope($id), '放回');
        $this->assertSame($shut, $db->table('system_apps')->orderBy('id')->get()->toJson(), '两个系统都还关着，关闭时间没变');
        $this->assertSame(0, $db->table('jdy2_system_closures')->whereNotNull('reopened_at')->count());
        $this->withHeaders(['X-Jdy2-Undo-Systems' => (string) $id, 'X-Service-Name' => 'installer-service', 'X-Installer-Undo-Token' => 'undo-tok']);
        $this->assertSame([], $this->names('/system-apps/designable'), '列表照旧不显示已关闭的');
        $this->assertSame([], $this->names('/system-apps/accessible'));
    }

    public function test_没关的不能删_话不对不能删_不是超管不能删(): void
    {
        $id = $this->system();
        $this->as()->postJson("/api/v1/system-apps/$id/destroy", ['confirm_text' => self::OK])->assertStatus(409)->assertJson(['code' => 'SYSTEM_NOT_CLOSED']);
        $this->as()->postJson("/api/v1/system-apps/$id/close")->assertOk();
        $before = $this->dump($id);
        foreach (['', '我已确认删除', self::OK.'。', '我已确认删除知悉无法恢复的后果', null, ['x']] as $bad) {
            $this->as()->postJson("/api/v1/system-apps/$id/destroy", ['confirm_text' => $bad])->assertStatus(422)->assertJson(['code' => 'SYSTEM_CONFIRM_TEXT']);
        }
        foreach ([8, 9, 999] as $u) {
            $this->as($u)->postJson("/api/v1/system-apps/$id/destroy", ['confirm_text' => self::OK])->assertStatus(403)->assertJson(['code' => 'SUPER_ADMIN_ONLY']);
        }
        $this->assertSame($before, $this->dump($id));
        $this->assertTrue(SystemLifecycle::confirmed("  \u{3000}我已确认删除,知悉无法恢复的后果 \n"));
    }

    public function test_删除后留底_单据还在_不占记录数_找回后逐项一样且是已关闭(): void
    {
        $id = $this->system();
        $other = $this->system('别的');
        $svc = $this->app->make(SystemLifecycle::class);
        $this->assertSame(6, $svc->recordsInUse());
        $this->as()->postJson("/api/v1/system-apps/$id/close")->assertOk();
        $this->assertSame(6, $svc->recordsInUse(), '已关闭的照旧占');
        $closed = $this->dump($id);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-08-31 10:00:00'));
        $r = $this->as()->postJson("/api/v1/system-apps/$id/destroy", ['confirm_text' => self::OK])->assertOk()->json();
        $this->assertSame('2027-02-28T10:00:00.000000Z', $r['expires_at']);
        $this->assertSame(3, $r['record_count']);
        $this->assertCount(2, $r['deleted_form_column_ids']);
        $now = $this->dump($id);
        $this->assertSame([[], [], []], array_slice($now, 0, 3));
        $this->assertSame($closed[3], $now[3], '单据留在原处');
        $this->assertSame(3, $svc->recordsInUse(), '已删除的不占');
        $this->assertSame([$id], $svc->states()['gone']);
        $this->assertCount(1, $this->dump($other)[0]);

        $row = $this->ops('GET', '/system-trash')->assertOk()->json('data.items.0');
        $this->assertSame([$id, '仓库', '超管', 2, 1, 3, 3, 2097152, 'KEPT', '关闭测试企业'], [$row['system_id'], $row['name'], $row['deleted_by_name'], $row['column_count'], $row['form_count'], $row['record_count'], $row['file_count'], $row['file_bytes'], $row['status'], $row['company_name']]);

        $this->ops('POST', "/companies/{$this->cid}/system-trash/{$r['trash_id']}/recover", ['reason' => '误删'])->assertOk()->assertJsonPath('data.status', 'RECOVERED');
        $this->ops('POST', "/companies/{$this->cid}/system-trash/{$r['trash_id']}/recover", ['reason' => '误删'])->assertOk()->assertJsonPath('data.already', true);
        $this->assertSame($closed, $this->dump($id), '找回后和删除前一样，状态是已关闭');
        $this->assertSame(6, $svc->recordsInUse());
        $this->assertSame([true, false], array_column(array_column(array_filter($this->ossCalls, static fn ($c) => $c[0] === 'POST'), 1), 'gone'));
        // 找回后可以再恢复、再关、再删，会多一条新的留底
        $this->as()->postJson("/api/v1/system-apps/$id/reopen")->assertOk();
        $this->as()->postJson("/api/v1/system-apps/$id/close")->assertOk();
        $this->as()->postJson("/api/v1/system-apps/$id/destroy", ['confirm_text' => self::OK])->assertOk();
        $this->assertSame(3, $svc->recordsInUse());
        $this->assertSame(2, $this->ops('GET', '/system-trash')->json('data.total'));
    }

    public function test_附件服务不通_删除照样成功_之后补上(): void
    {
        $id = $this->system();
        $this->as()->postJson("/api/v1/system-apps/$id/close")->assertOk();
        $this->ossDown = true;
        $this->as()->postJson("/api/v1/system-apps/$id/destroy", ['confirm_text' => self::OK])->assertOk();
        $this->assertNull($this->ops('GET', '/system-trash')->json('data.items.0.file_count'));
        $this->ossDown = false;
        $this->assertSame(3, $this->ops('GET', '/system-trash')->json('data.items.0.file_count'));
    }

    public function test_延长_同一张单重试只算一次_找回后不能延长(): void
    {
        $id = $this->system();
        $this->as()->postJson("/api/v1/system-apps/$id/close")->assertOk();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-10 00:00:00'));
        $t = $this->as()->postJson("/api/v1/system-apps/$id/destroy", ['confirm_text' => self::OK])->json('trash_id');
        $go = fn (string $k) => $this->ops('POST', "/companies/{$this->cid}/system-trash/$t/extend", ['reason' => '客户要求', 'months' => 2, 'op_key' => $k]);
        $go('cs-ops-1')->assertOk()->assertJsonPath('data.expires_at', '2026-09-10 00:00:00');
        $go('cs-ops-1')->assertOk()->assertJsonPath('data.expires_at', '2026-09-10 00:00:00')->assertJsonPath('data.already', true);
        $go('cs-ops-2')->assertOk()->assertJsonPath('data.expires_at', '2026-11-10 00:00:00');
        $this->ops('POST', "/companies/{$this->cid}/system-trash/$t/recover", ['reason' => 'x'])->assertOk();
        $go('cs-ops-3')->assertStatus(409);
    }

    public function test_找回要重新核额度_放不下就拒绝_升级后能找回(): void
    {
        $id = $this->system();
        $this->as()->postJson("/api/v1/system-apps/$id/close")->assertOk();
        $t = $this->as()->postJson("/api/v1/system-apps/$id/destroy", ['confirm_text' => self::OK])->json('trash_id');
        $this->system('新建的');
        $go = fn () => $this->ops('POST', "/companies/{$this->cid}/system-trash/$t/recover", ['reason' => 'x']);
        $this->limits['max_cube_systems'] = 1;
        $this->assertContains($go()->status(), [402, 409]);
        $this->limits = ['max_cube_systems' => 2, 'max_records' => 5, 'storage_mb' => -1];
        $go()->assertStatus(409)->assertJson(['code' => 'RECOVER_QUOTA_RECORDS', 'message' => '记录数放不下：上限 5 条，已用 3 条，这个系统有 3 条，还差 1 条']);
        $this->limits = ['max_cube_systems' => 2, 'max_records' => 6, 'storage_mb' => 2];
        $go()->assertStatus(409)->assertJson(['code' => 'RECOVER_QUOTA_STORAGE']);
        $this->ossDown = true;
        $go()->assertStatus(503)->assertJson(['code' => 'RECOVER_QUOTA_UNKNOWN']);
        $this->ossDown = false;
        $this->assertSame([], $this->dump($id)[0]);
        $this->limits['storage_mb'] = 3;
        $go()->assertOk();
        $this->assertCount(1, $this->dump($id)[0]);
    }

    public function test_企业到期冻结时不能单独找回_查不通也不找回(): void
    {
        $id = $this->system();
        $this->as()->postJson("/api/v1/system-apps/$id/close")->assertOk();
        $t = $this->as()->postJson("/api/v1/system-apps/$id/destroy", ['confirm_text' => self::OK])->json('trash_id');
        $go = fn () => $this->ops('POST', "/companies/{$this->cid}/system-trash/$t/recover", ['reason' => 'x']);
        foreach (['frozen', 'releasing', 'released'] as $this->hold) {
            $go()->assertStatus(409)->assertJson(['code' => 'COMPANY_FROZEN']);
        }
        $this->hold = null;
        $this->billingDown = true;
        $go()->assertStatus(503)->assertJson(['code' => 'RECOVER_HOLD_UNKNOWN']);
        $this->billingDown = false;
        $this->travel(1)->minutes(); // 套餐服务刚断过，几秒内不会再问
        $go()->assertOk();
    }

    public function test_关闭前的影响_在办审批和开着的提醒(): void
    {
        $id = $this->system();
        $s = Schema::connection(self::T);
        $url = "/api/v1/internal/jdy2/system-apps/$id/activity";
        $this->as()->getJson($url)->assertOk()->assertJsonPath('approvals.count', 0)->assertJsonPath('push_tasks.count', 0)
            ->assertJsonPath('summary', ['name' => '仓库', 'closed' => false, 'column_count' => 2, 'form_count' => 1, 'record_count' => 3, 'keep_months' => 6]);
        $s->create("system_{$id}_approval_instances", fn (Blueprint $t) => $t->string('status'));
        $s->create('taskmessage', function (Blueprint $t): void {
            foreach (['systemid', 'title', 'isdel', 'status'] as $c) {
                $t->string($c)->nullable();
            }
        });
        DB::connection(self::T)->table("system_{$id}_approval_instances")->insert([['status' => 'running'], ['status' => 'running'], ['status' => 'approved']]);
        DB::connection(self::T)->table('taskmessage')->insert([
            ['systemid' => (string) $id, 'title' => '周报', 'isdel' => '0', 'status' => '启用'], ['systemid' => (string) $id, 'title' => '停的', 'isdel' => '0', 'status' => '停用'],
            ['systemid' => (string) $id, 'title' => '删的', 'isdel' => '1', 'status' => '启用'], ['systemid' => '999', 'title' => '别人的', 'isdel' => '0', 'status' => '启用']]);
        $this->as()->getJson($url)->assertJsonPath('approvals.count', 2)->assertJsonPath('push_tasks', ['count' => 1, 'items' => ['周报']]);
    }

    public function test_清理中的不能找回_编号被占不能找回(): void
    {
        $id = $this->system();
        $this->as()->postJson("/api/v1/system-apps/$id/close")->assertOk();
        $t = $this->as()->postJson("/api/v1/system-apps/$id/destroy", ['confirm_text' => self::OK])->json('trash_id');
        $db = DB::connection(self::T);
        foreach (['PURGING', 'PURGED'] as $st) {
            $db->table('jdy2_system_trash')->update(['status' => $st]);
            $this->ops('POST', "/companies/{$this->cid}/system-trash/$t/recover", ['reason' => 'x'])->assertStatus(409)->assertJson(['code' => 'SYSTEM_TRASH_STATE']);
        }
        $db->table('jdy2_system_trash')->update(['status' => 'KEPT']);
        $db->table('system_apps')->insert(['id' => $id, 'name' => '占位', 'code' => 'zz']);
        $this->ops('POST', "/companies/{$this->cid}/system-trash/$t/recover", ['reason' => 'x'])->assertStatus(409)->assertJson(['code' => 'SYSTEM_TRASH_CONFLICT']);
    }

    public function test_保留期设置只影响以后删除的_平台接口要口令(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-31 00:00:00'));
        $mk = function (): string {
            $id = $this->system();
            $this->as()->postJson("/api/v1/system-apps/$id/close")->assertOk();

            return (string) $this->as()->postJson("/api/v1/system-apps/$id/destroy", ['confirm_text' => self::OK])->json('expires_at');
        };
        $this->assertSame('2026-07-31T00:00:00.000000Z', $mk());
        $this->ops('POST', '/system-trash/settings', ['months' => 61, 'reason' => 'x'])->assertStatus(422);
        $this->ops('POST', '/system-trash/settings', ['months' => 1])->assertStatus(422);
        $this->ops('POST', '/system-trash/settings', ['months' => 1, 'reason' => '测试'])->assertOk()->assertJsonPath('data.before', 6);
        $this->assertSame('2026-02-28T00:00:00.000000Z', $mk());
        $this->assertSame(['2026-02-28T08:00:00+08:00', '2026-07-31T08:00:00+08:00'], array_column($this->ops('GET', '/system-trash')->json('data.items'), 'expires_at'));
        $this->flushHeaders();
        $this->getJson('/api/v1/internal/customer-ops/system-trash')->assertStatus(403);
    }

    public function test_留底列表的筛选(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-10 08:00:00'));
        $t = [];
        foreach (['甲仓', '乙仓'] as $n) {
            $id = $this->system($n);
            $this->as()->postJson("/api/v1/system-apps/$id/close")->assertOk();
            $t[$n] = $this->as()->postJson("/api/v1/system-apps/$id/destroy", ['confirm_text' => self::OK])->json('trash_id');
            $this->travel(10)->days();
        }
        $q = fn (string $s): array => array_column($this->ops('GET', '/system-trash?'.$s)->assertOk()->json('data.items'), 'name');
        $this->assertSame(['甲仓', '乙仓'], $q(''));
        $this->assertSame(['乙仓', '甲仓'], $q('sort=-expires_at'));
        $this->assertSame(['甲仓'], $q('name='.urlencode('甲')));
        $this->assertSame(['甲仓', '乙仓'], $q('company='.$this->cid));
        $this->assertSame([], $q('company=nope'));
        $this->assertSame(['甲仓', '乙仓'], $q('deleted_by='.urlencode('超管')));
        $this->assertSame(['甲仓'], $q('deleted_to=2026-01-10'));
        $this->assertSame(['乙仓'], $q('deleted_from=2026-01-11'));
        $this->assertSame(['甲仓'], $q('days_left_max=165'));
        $this->assertSame(['乙仓'], $q('status=RECOVERING&recovering='.$this->cid.':'.$t['乙仓'].',9:9'));
        $this->assertSame([], $q('status=RECOVERING'));
        $this->assertSame(['甲仓'], $q('status=KEPT&name=仓&recovering='.$this->cid.':'.$t['乙仓'])); // 找回审批中的不混在留底中里
        $this->assertSame([], $q('status=PURGED'));
    }

    public function test_原来的内部删除接口不变_有数据仍然不让删(): void
    {
        $id = $this->system();
        $this->as()->deleteJson("/api/v1/system-apps/$id")->assertStatus(409)->assertJson(['code' => 'SYSTEM_APP_HAS_COLUMN_DATA']);
        DB::connection(self::T)->table('form_instances_index')->delete();
        $this->as()->deleteJson("/api/v1/system-apps/$id")->assertOk()->assertJson(['deleted' => true]);
        $this->assertSame(0, DB::connection(self::T)->table('jdy2_system_trash')->count());
    }

    public function test_不存在的系统_别的企业(): void
    {
        foreach (['close', 'reopen'] as $op) {
            $this->as()->postJson("/api/v1/system-apps/999/$op")->assertStatus(404)->assertJson(['code' => 'SYSTEM_APP_NOT_FOUND']);
        }
        $this->as()->postJson('/api/v1/system-apps/999/destroy', ['confirm_text' => self::OK])->assertStatus(404);
        $this->withHeaders(['X-Company-Id' => '99999', 'X-User-Id' => '7'])->postJson('/api/v1/system-apps/1/close')->assertStatus(404)->assertJson(['code' => 'COMPANY_NOT_FOUND']);
    }
}

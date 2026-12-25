<?php

namespace Tests\Feature;

use App\Domain\Companies\CompanyInfoService;
use App\Models\Company;
use App\Models\Tenant\SystemColumn;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * jdy2-aggpub：在页面上发布汇总表（聚合页）以后，员工要能打开；没点发布的草稿不能露出去。
 * 走真接口：保存草稿 → 发布 → 员工 / 超管读。权限判断不替换，只替换「找企业」「建库」「切库」三样。
 */
class Jdy2AggregatePublishPinTest extends TestCase
{
    private const CID = 100;

    private const APP = 1;

    private const ADMIN = 11;

    private const STAFF = 12;

    private const OUTSIDER = 13;

    private int $agg;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.'.TenantConnectionManager::MYSQL_CONNECTION => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['tenant.app_db_enabled' => false]);
        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        $this->tables();

        // 总库的企业表：「有没有表单设计器维护权限」要查它
        Schema::create('companies', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->string('code', 64)->nullable();
            $t->string('provision_status', 32)->nullable();
            $t->timestamps();
        });
        DB::table('companies')->insert(['id' => self::CID, 'name' => 'C', 'code' => 'c100', 'provision_status' => 'ready']);

        // 发给指定员工时要核对有没有被冻结（同 FormPublishFrozenMemberTest）
        config(['services.users.base_url' => 'http://users.test']);
        Http::fake(['http://users.test/api/v1/users/batch*' => Http::response(['items' => [
            ['id' => self::STAFF, 'mobile' => '', 'wechat_bound' => false, 'member_status' => 'active'],
        ]])]);

        $this->mock(CompanyInfoService::class, function ($m): void {
            $c = new Company;
            $c->forceFill(['id' => self::CID, 'provision_status' => 'ready']);
            $m->shouldReceive('getById')->andReturn($c);
        });
        $this->mock(TenantMysqlMigrationService::class, fn ($m) => $m->shouldReceive('ensureSchema')->andReturnNull());
        $this->mock(TenantConnectionManager::class, fn ($m) => $m->shouldReceive('configureMysql')->andReturnNull());

        $this->db('system_apps')->insert(['id' => self::APP, 'name' => 'App', 'code' => 'a1', 'created_by_user_id' => self::ADMIN]);
        foreach ([[1, self::ADMIN, 'super_admin'], [2, self::STAFF, 'employee'], [3, self::OUTSIDER, 'employee']] as [$id, $uid, $level]) {
            $this->db('iam_user')->insert(['id' => $id, 'company_id' => self::CID, 'user_id' => $uid, 'display_name' => 'U'.$id, 'permission_level' => $level, 'employment_status' => 1]);
            $this->db('sys_app_access_member')->insert(['company_id' => self::CID, 'system_app_id' => self::APP, 'iam_user_id' => $id, 'status' => 1]);
        }
        $this->agg = $this->column(SystemColumn::TYPE_AGGREGATE, 'Agg');
    }

    /** 页面现在发的内容：没有 definition_id */
    public function test_staff_can_open_an_aggregate_page_published_from_the_dialog(): void
    {
        $this->draft('第一版');
        $this->publish($this->agg)->assertOk();

        $this->read(self::STAFF)->assertOk()->assertJsonPath('schema.pageName', '第一版');
    }

    /** 超管看得到：运行页对超管读的是草稿接口，不看发布记录 */
    public function test_super_admin_reads_the_draft_endpoint_and_staff_cannot(): void
    {
        $this->draft('第一版');
        $this->publish($this->agg)->assertOk();

        $draft = $this->url($this->agg, 'aggregate/definition');
        $this->getJson($draft, $this->as(self::ADMIN))->assertOk()->assertJsonPath('schema.pageName', '第一版');
        $this->getJson($draft, $this->as(self::STAFF))->assertStatus(403);
        $access = $this->url($this->agg, 'publish/effective-access');
        $this->getJson($access, $this->as(self::ADMIN))->assertOk()->assertJsonPath('is_super_admin', true);
        $this->getJson($access, $this->as(self::STAFF))->assertOk()->assertJsonPath('is_super_admin', false)->assertJsonPath('can_read', true);
    }

    /** 发布以后又存的草稿，员工看不到；再点一次发布才换 */
    public function test_a_later_draft_stays_hidden_until_the_next_publish(): void
    {
        $this->draft('第一版');
        $this->publish($this->agg)->assertOk();
        $this->draft('还没想好的第二版');

        $this->read(self::STAFF)->assertOk()->assertJsonPath('schema.pageName', '第一版');
        $this->publish($this->agg)->assertOk();
        $this->read(self::STAFF)->assertOk()->assertJsonPath('schema.pageName', '还没想好的第二版');
    }

    /** 从来没点过发布：员工打不开，草稿也不露 */
    public function test_never_published_stays_closed_to_staff(): void
    {
        $this->draft('草稿');

        $this->read(self::STAFF)->assertStatus(403);
    }

    /** 带了编号的照旧：指定哪版就是哪版 */
    public function test_an_explicit_id_is_kept_as_sent(): void
    {
        $first = $this->draft('第一版');
        $this->draft('第二版');
        $this->publish($this->agg, ['definition_id' => $first])->assertOk()->assertJsonPath('definition_id', $first);

        $this->read(self::STAFF)->assertOk()->assertJsonPath('schema.pageName', '第一版');
    }

    /** 明着传空 = 不指定哪一版：照旧清空，员工看到「尚未发布」 */
    public function test_an_explicit_null_still_clears(): void
    {
        $first = $this->draft('第一版');
        $this->publish($this->agg, ['definition_id' => $first])->assertOk();
        $this->publish($this->agg, ['definition_id' => null])->assertOk()->assertJsonPath('definition_id', null);

        $this->read(self::STAFF)->assertOk()->assertJsonPath('schema', null);
    }

    /** 一版都没存过就点发布：不报错，还是「尚未发布」 */
    public function test_publishing_without_any_saved_version_stays_unpublished(): void
    {
        $this->publish($this->agg)->assertOk()->assertJsonPath('definition_id', null);

        $this->read(self::STAFF)->assertOk()->assertJsonPath('schema', null);
    }

    /** 可见范围照旧管用：不在名单里的员工打不开 */
    public function test_staff_outside_the_visible_scope_is_still_refused(): void
    {
        $this->draft('第一版');
        $this->publish($this->agg, [], [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'iam_user_ids' => [2]]])->assertOk();

        $this->read(self::STAFF)->assertOk()->assertJsonPath('schema.pageName', '第一版');
        $this->read(self::OUTSIDER)->assertStatus(403);
    }

    /** 不拿别的栏目的版本 */
    public function test_only_this_columns_own_version_is_used(): void
    {
        $other = $this->column(SystemColumn::TYPE_AGGREGATE, 'Agg 2');
        $mine = $this->draft('我的');
        $this->draft('别人的', $other);

        $this->publish($this->agg)->assertOk()->assertJsonPath('definition_id', $mine);
    }

    /** 已经坏了的（发布过、编号是空的）：再点一次发布就好，不用改数据 */
    public function test_a_row_already_left_empty_recovers_by_publishing_again(): void
    {
        $this->draft('第一版');
        $this->publish($this->agg)->assertOk();
        $this->db('form_publish')->update(['definition_id' => null]);
        $this->read(self::STAFF)->assertOk()->assertJsonPath('schema', null);

        $this->publish($this->agg)->assertOk();
        $this->read(self::STAFF)->assertOk()->assertJsonPath('schema.pageName', '第一版');
    }

    /** 安装 / AI 建系统：存一版、带编号发布，员工看到的就是装好的那一版；客户后来改的草稿不露 */
    public function test_an_installed_page_shows_the_installed_version(): void
    {
        $installed = $this->draft('装好的');
        $this->publish($this->agg, ['definition_id' => $installed])->assertOk()->assertJsonPath('definition_id', $installed);
        $this->draft('客户改到一半');

        $this->read(self::STAFF)->assertOk()->assertJsonPath('schema.pageName', '装好的');
    }

    /** 装进已有系统：先只给安装人看，再放开给全员。放开时没带编号，员工也要看得到装好的那一版 */
    public function test_an_installed_page_stays_open_after_going_live(): void
    {
        $installed = $this->draft('装好的');
        $this->publish($this->agg, ['definition_id' => $installed], [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'iam_user_ids' => [2]]])->assertOk();
        $this->read(self::OUTSIDER)->assertStatus(403);

        $this->publish($this->agg)->assertOk()->assertJsonPath('definition_id', $installed);
        $this->read(self::OUTSIDER)->assertOk()->assertJsonPath('schema.pageName', '装好的');
    }

    /** 普通表单、流程表单、看板不变：没带编号照旧存空（表单的空 = 跟着最新版走，别的服务按这个读） */
    public function test_other_kinds_keep_their_behavior(): void
    {
        foreach ([SystemColumn::TYPE_FORM, SystemColumn::TYPE_FLOW_FORM, SystemColumn::TYPE_DASHBOARD] as $type) {
            $this->publish($this->column($type, $type))->assertOk()->assertJsonPath('definition_id', null);
        }
    }

    // ---------------------------------------------------------------- 工具

    private function draft(string $name, ?int $column = null): int
    {
        $r = $this->postJson($this->url($column ?? $this->agg, 'aggregate/definition'), ['schema' => ['pageType' => 'aggregate', 'pageName' => $name, 'selectedFields' => []]], $this->as(self::ADMIN));
        $r->assertCreated();

        return (int) $r->json('id');
    }

    /** 默认就是发布弹窗现在发的内容 */
    private function publish(int $column, array $extra = [], ?array $scopes = null): TestResponse
    {
        return $this->putJson($this->url($column, 'publish'), $extra + [
            'form_key' => (string) $column,
            'scopes' => $scopes ?? [['name' => '权限 1', 'data_scope' => 'manage_all', 'member_scope' => 'all', 'sort_order' => 0, 'iam_user_ids' => []]],
        ], $this->as(self::ADMIN));
    }

    private function read(int $user): TestResponse
    {
        return $this->getJson($this->url($this->agg, 'aggregate/published'), $this->as($user));
    }

    private function url(int $column, string $tail): string
    {
        return '/api/v1/system-apps/'.self::APP.'/columns/'.$column.'/'.$tail;
    }

    /** @return array<string, string> */
    private function as(int $user): array
    {
        return ['X-Company-Id' => (string) self::CID, 'X-User-Id' => (string) $user];
    }

    private function column(string $type, string $name): int
    {
        return (int) $this->db('system_columns')->insertGetId(['system_app_id' => self::APP, 'node_type' => $type, 'name' => $name, 'created_by_user_id' => self::ADMIN, 'updated_by_user_id' => self::ADMIN]);
    }

    private function db(string $table): \Illuminate\Database\Query\Builder
    {
        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table($table);
    }

    private function tables(): void
    {
        $s = Schema::connection(TenantConnectionManager::MYSQL_CONNECTION);
        $s->create('system_apps', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 50);
            $t->string('icon', 512)->nullable();
            $t->string('code', 64)->nullable();
            $t->unsignedBigInteger('created_by_user_id')->nullable();
            $t->timestamps();
        });
        $s->create('system_columns', function (Blueprint $t): void {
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
        $s->create('iam_user', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('display_name', 64);
            $t->string('permission_level', 16)->default('employee');
            $t->unsignedBigInteger('primary_dept_id')->nullable();
            $t->unsignedTinyInteger('employment_status')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('org_user_dept', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('iam_user_id');
            $t->unsignedBigInteger('dept_id');
            $t->boolean('is_primary')->default(false);
            $t->boolean('is_dept_head')->default(false);
            $t->timestamps();
        });
        $s->create('sys_app_access_member', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('system_app_id');
            $t->unsignedBigInteger('iam_user_id');
            $t->unsignedTinyInteger('status')->default(1);
            $t->unsignedBigInteger('granted_by')->nullable();
            $t->timestamps();
        });
        foreach (['aggregate_definitions', 'dashboard_definitions'] as $name) {
            $s->create($name, function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('system_app_id');
                $t->unsignedBigInteger('column_id');
                $t->unsignedInteger('version');
                $t->json('schema_json');
                $t->unsignedBigInteger('created_by');
                $t->timestamps();
            });
        }
        $s->create('form_publish', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('system_app_id');
            $t->unsignedBigInteger('column_id');
            $t->unsignedBigInteger('definition_id')->nullable();
            $t->string('form_key', 64)->nullable();
            $t->unsignedTinyInteger('status')->default(1);
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('published_by')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
        $s->create('form_publish_scope', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('publish_id');
            $t->unsignedBigInteger('system_app_id');
            $t->unsignedBigInteger('column_id');
            $t->string('data_scope', 32);
            $t->string('name', 100)->nullable();
            $t->string('member_scope', 16);
            $t->integer('sort_order')->default(0);
            $t->timestamps();
        });
        $s->create('form_publish_scope_member', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('scope_id');
            $t->unsignedBigInteger('publish_id');
            $t->unsignedBigInteger('system_app_id');
            $t->unsignedBigInteger('iam_user_id');
            $t->timestamps();
        });
    }
}

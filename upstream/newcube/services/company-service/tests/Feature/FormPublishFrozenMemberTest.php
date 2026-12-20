<?php

namespace Tests\Feature;

use App\Domain\Forms\FormPublishService;
use App\Domain\SystemApps\SysAppAccessService;
use App\Models\Tenant\FormPublish;
use App\Models\Tenant\FormPublishScopeMember;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\SysAppAccessMember;
use App\Models\Tenant\SystemApp;
use App\Models\Tenant\SystemColumn;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Custom form publish and system access grants must reject frozen members before writing.
 */
class FormPublishFrozenMemberTest extends TestCase
{
    private const COMPANY_ID = 100;

    private FormPublishService $publish;

    private SysAppAccessService $access;

    private int $systemAppId;

    private int $columnId;

    private int $activeIamId;

    private int $frozenIamId;

    private int $otherCompanyIamId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.'.TenantConnectionManager::MYSQL_CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
        config(['services.users.base_url' => 'http://users.test']);
        config(['tenant.app_db_enabled' => false]);

        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        $this->createTables();
        $this->seedFixtures();

        $this->mock(TenantConnectionManager::class, function ($mock): void {
            $mock->shouldReceive('configureMysql')->andReturnNull();
        });

        Http::fake([
            'http://users.test/api/v1/users/batch*' => Http::response([
                'items' => [
                    ['id' => 11, 'mobile' => '13800000011', 'wechat_bound' => false, 'member_status' => 'active'],
                    ['id' => 12, 'mobile' => '13800000012', 'wechat_bound' => false, 'member_status' => 'frozen'],
                    ['id' => 13, 'mobile' => '13800000013', 'wechat_bound' => false, 'member_status' => 'active'],
                ],
            ], 200),
        ]);

        $this->publish = app(FormPublishService::class);
        $this->access = app(SysAppAccessService::class);
    }

    public function test_active_member_can_be_published(): void
    {
        $saved = $this->publish->save(self::COMPANY_ID, $this->systemAppId, $this->columnId, [
            'scopes' => [[
                'data_scope' => 'add_only',
                'member_scope' => 'custom',
                'iam_user_ids' => [$this->activeIamId],
            ]],
        ]);

        $this->assertSame(1, (int) $saved['status']);
        $this->assertSame(
            [$this->activeIamId],
            FormPublishScopeMember::query()->pluck('iam_user_id')->map(static fn ($id) => (int) $id)->all()
        );
    }

    public function test_scope_name_is_saved_updated_and_returned(): void
    {
        foreach ([' 权限 111 ' => '权限 111', '新名称' => '新名称', '' => null] as $input => $expected) {
            $saved = $this->publish->save(self::COMPANY_ID, $this->systemAppId, $this->columnId, [
                'scopes' => [[
                    'name' => $input,
                    'data_scope' => 'add_only',
                    'member_scope' => 'all',
                ]],
            ]);

            $this->assertSame($expected, $saved['scopes'][0]['name']);
            $loaded = $this->publish->get(self::COMPANY_ID, $this->systemAppId, $this->columnId);
            $this->assertSame($expected, $loaded['scopes'][0]['name']);
        }

        $saved = $this->publish->save(self::COMPANY_ID, $this->systemAppId, $this->columnId, [
            'scopes' => [['data_scope' => 'add_only', 'member_scope' => 'all']],
        ]);
        $this->assertNull($saved['scopes'][0]['name']);
    }

    public function test_scope_name_rejects_overlong_input_before_writing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->publish->save(self::COMPANY_ID, $this->systemAppId, $this->columnId, [
            'scopes' => [[
                'name' => str_repeat('名', 101),
                'data_scope' => 'add_only',
                'member_scope' => 'all',
            ]],
        ]);
    }

    public function test_frozen_member_is_rejected_and_nothing_is_written(): void
    {
        try {
            $this->publish->save(self::COMPANY_ID, $this->systemAppId, $this->columnId, [
                'scopes' => [[
                    'data_scope' => 'add_only',
                    'member_scope' => 'custom',
                    'iam_user_ids' => [$this->frozenIamId],
                ]],
            ]);
            $this->fail('frozen member should be rejected');
        } catch (InvalidArgumentException $e) {
            $this->assertSame("\u{6210}\u{5458}\u{5DF2}\u{51BB}\u{7ED3}\u{FF0C}\u{4E0D}\u{80FD}\u{6388}\u{4E88}\u{6743}\u{9650}", $e->getMessage());
        }

        $this->assertSame(0, FormPublish::query()->count());
        $this->assertSame(0, FormPublishScopeMember::query()->count());
    }

    public function test_mixed_active_and_frozen_rejects_the_whole_request_and_keeps_previous_grant(): void
    {
        $this->publish->save(self::COMPANY_ID, $this->systemAppId, $this->columnId, [
            'scopes' => [[
                'data_scope' => 'add_only',
                'member_scope' => 'custom',
                'iam_user_ids' => [$this->activeIamId],
            ]],
        ]);
        $version = (int) FormPublish::query()->value('version');

        try {
            $this->publish->save(self::COMPANY_ID, $this->systemAppId, $this->columnId, [
                'scopes' => [[
                    'data_scope' => 'manage_own',
                    'member_scope' => 'custom',
                    'iam_user_ids' => [$this->activeIamId, $this->frozenIamId],
                ]],
            ]);
            $this->fail('mixed grant should be rejected');
        } catch (InvalidArgumentException $e) {
            $this->assertSame("\u{6210}\u{5458}\u{5DF2}\u{51BB}\u{7ED3}\u{FF0C}\u{4E0D}\u{80FD}\u{6388}\u{4E88}\u{6743}\u{9650}", $e->getMessage());
        }

        $this->assertSame($version, (int) FormPublish::query()->value('version'));
        $this->assertSame(
            [$this->activeIamId],
            FormPublishScopeMember::query()->pluck('iam_user_id')->map(static fn ($id) => (int) $id)->all()
        );
    }

    public function test_other_company_member_is_not_granted(): void
    {
        try {
            $this->publish->save(self::COMPANY_ID, $this->systemAppId, $this->columnId, [
                'scopes' => [[
                    'data_scope' => 'add_only',
                    'member_scope' => 'custom',
                    'iam_user_ids' => [$this->otherCompanyIamId],
                ]],
            ]);
            $this->fail('other company member should be rejected');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('is not in system access members', $e->getMessage());
        }

        $this->assertSame(0, FormPublish::query()->count());
        $this->assertSame(0, FormPublishScopeMember::query()->count());
    }

    public function test_all_member_scope_still_publishes_without_checking_individual_ids(): void
    {
        $saved = $this->publish->save(self::COMPANY_ID, $this->systemAppId, $this->columnId, [
            'scopes' => [[
                'data_scope' => 'add_only',
                'member_scope' => 'all',
                'iam_user_ids' => [],
            ]],
        ]);

        $this->assertSame('all', $saved['scopes'][0]['member_scope']);
        $this->assertSame(0, FormPublishScopeMember::query()->count());
    }

    public function test_missing_member_status_rejects_before_write(): void
    {
        config(['services.users.base_url' => 'http://users-down.test']);
        Http::fake([
            'http://users-down.test/*' => Http::response([], 500),
        ]);

        try {
            $this->publish->save(self::COMPANY_ID, $this->systemAppId, $this->columnId, [
                'scopes' => [[
                    'data_scope' => 'add_only',
                    'member_scope' => 'custom',
                    'iam_user_ids' => [$this->activeIamId],
                ]],
            ]);
            $this->fail('unavailable member status should be rejected');
        } catch (InvalidArgumentException $e) {
            $this->assertSame("\u{65E0}\u{6CD5}\u{786E}\u{8BA4}\u{6210}\u{5458}\u{72B6}\u{6001}\u{FF0C}\u{8BF7}\u{7A0D}\u{540E}\u{91CD}\u{8BD5}", $e->getMessage());
        }

        $this->assertSame(0, FormPublish::query()->count());
    }

    public function test_replace_access_members_rejects_frozen_and_keeps_existing_rows(): void
    {
        $before = SysAppAccessMember::query()->orderBy('iam_user_id')->pluck('iam_user_id')->all();

        try {
            $this->access->replaceMembers(self::COMPANY_ID, $this->systemAppId, [
                $this->activeIamId,
                $this->frozenIamId,
            ]);
            $this->fail('frozen access member should be rejected');
        } catch (InvalidArgumentException $e) {
            $this->assertSame("\u{6210}\u{5458}\u{5DF2}\u{51BB}\u{7ED3}\u{FF0C}\u{4E0D}\u{80FD}\u{6388}\u{4E88}\u{6743}\u{9650}", $e->getMessage());
        }

        $this->assertSame(
            $before,
            SysAppAccessMember::query()->orderBy('iam_user_id')->pluck('iam_user_id')->all()
        );
    }

    public function test_list_members_returns_member_status(): void
    {
        $items = $this->access->listMembers(self::COMPANY_ID, $this->systemAppId);
        $byIam = [];
        foreach ($items as $item) {
            $byIam[(int) $item['iam_user_id']] = $item['member_status'];
        }

        $this->assertSame('active', $byIam[$this->activeIamId]);
        $this->assertSame('frozen', $byIam[$this->frozenIamId]);
    }

    private function seedFixtures(): void
    {
        $app = SystemApp::query()->create([
            'name' => 'App',
            'code' => 'app_frozen',
            'created_by_user_id' => 9,
        ]);
        $this->systemAppId = (int) $app->id;

        $column = SystemColumn::query()->create([
            'system_app_id' => $this->systemAppId,
            'node_type' => SystemColumn::TYPE_FORM,
            'name' => 'Form',
            'created_by_user_id' => 9,
            'updated_by_user_id' => 9,
        ]);
        $this->columnId = (int) $column->id;

        $active = IamUser::query()->create([
            'company_id' => self::COMPANY_ID,
            'user_id' => 11,
            'display_name' => 'Active',
            'permission_level' => IamUser::PERMISSION_EMPLOYEE,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
        $frozen = IamUser::query()->create([
            'company_id' => self::COMPANY_ID,
            'user_id' => 12,
            'display_name' => 'Frozen',
            'permission_level' => IamUser::PERMISSION_EMPLOYEE,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
        $other = IamUser::query()->create([
            'company_id' => self::COMPANY_ID + 1,
            'user_id' => 13,
            'display_name' => 'Other',
            'permission_level' => IamUser::PERMISSION_EMPLOYEE,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
        $this->activeIamId = (int) $active->id;
        $this->frozenIamId = (int) $frozen->id;
        $this->otherCompanyIamId = (int) $other->id;

        foreach ([$this->activeIamId, $this->frozenIamId] as $iamUserId) {
            SysAppAccessMember::query()->create([
                'company_id' => self::COMPANY_ID,
                'system_app_id' => $this->systemAppId,
                'iam_user_id' => $iamUserId,
                'status' => 1,
            ]);
        }
    }

    private function createTables(): void
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        Schema::connection($conn)->create('system_apps', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 50);
            $table->string('icon', 512)->nullable();
            $table->string('code', 64)->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
        });

        Schema::connection($conn)->create('system_columns', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('system_app_id');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('node_type', 32);
            $table->string('name', 100);
            $table->decimal('sort_no', 20, 10)->default(0);
            $table->string('code', 64)->nullable();
            $table->string('status', 16)->default('draft');
            $table->string('client_node_id', 64)->nullable();
            $table->unsignedBigInteger('created_by_user_id');
            $table->unsignedBigInteger('updated_by_user_id');
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::connection($conn)->create('iam_user', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->string('employee_no', 32)->nullable();
            $table->string('display_name', 64);
            $table->string('email', 128)->nullable();
            $table->string('permission_level', 16)->default('employee');
            $table->unsignedBigInteger('primary_dept_id')->nullable();
            $table->unsignedTinyInteger('employment_status')->default(1);
            $table->string('remark', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::connection($conn)->create('org_dept', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name', 128);
            $table->integer('sort_order')->default(0);
            $table->unsignedTinyInteger('status')->default(1);
            $table->string('path', 512)->default('/');
            $table->unsignedTinyInteger('depth')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::connection($conn)->create('org_user_dept', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('iam_user_id');
            $table->unsignedBigInteger('dept_id');
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_dept_head')->default(false);
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();
        });

        Schema::connection($conn)->create('sys_app_access_member', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('system_app_id');
            $table->unsignedBigInteger('iam_user_id');
            $table->unsignedTinyInteger('status')->default(1);
            $table->unsignedBigInteger('granted_by')->nullable();
            $table->timestamps();
        });

        Schema::connection($conn)->create('form_publish', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('system_app_id');
            $table->unsignedBigInteger('column_id');
            $table->unsignedBigInteger('definition_id')->nullable();
            $table->string('form_key', 64)->nullable();
            $table->unsignedTinyInteger('status')->default(1);
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('published_by')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        Schema::connection($conn)->create('form_publish_scope', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('publish_id');
            $table->unsignedBigInteger('system_app_id');
            $table->unsignedBigInteger('column_id');
            $table->string('data_scope', 32);
            $table->string('name', 100)->nullable();
            $table->string('member_scope', 16);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::connection($conn)->create('form_publish_scope_member', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('scope_id');
            $table->unsignedBigInteger('publish_id');
            $table->unsignedBigInteger('system_app_id');
            $table->unsignedBigInteger('iam_user_id');
            $table->timestamps();
        });
    }
}

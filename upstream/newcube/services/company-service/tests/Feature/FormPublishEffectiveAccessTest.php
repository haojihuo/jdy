<?php

namespace Tests\Feature;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Forms\FormPublishService;
use App\Domain\Menus\AdminPermService;
use App\Domain\SystemApps\SysAppAccessService;
use App\Domain\SystemColumns\SystemColumnService;
use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\SystemColumn;
use App\Services\Tenant\TenantMysqlMigrationService;
use Tests\TestCase;

/**
 * 有效发布权限：栏目被删除后，不论是否超管都不得再解析出读写权限。
 */
class FormPublishEffectiveAccessTest extends TestCase
{
    private const COMPANY_ID = 7;

    private const SYSTEM_APP_ID = 3;

    private const COLUMN_ID = 14;

    private const USER_ID = 21;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(CompanyInfoService::class, function ($mock): void {
            $company = new Company;
            $company->forceFill(['id' => self::COMPANY_ID, 'provision_status' => 'ready']);
            $mock->shouldReceive('getById')->andReturn($company);
        });
        $this->mock(TenantMysqlMigrationService::class, function ($mock): void {
            $mock->shouldReceive('ensureSchema')->andReturnNull();
        });
        $this->mock(SysAppAccessService::class, function ($mock): void {
            $mock->shouldReceive('listAccessibleSystemApps')->andReturn([['id' => self::SYSTEM_APP_ID]]);
        });
    }

    public function test_super_admin_gets_404_when_column_is_deleted(): void
    {
        $this->mockColumn(null);
        $this->mockPermissionLevel(IamUser::PERMISSION_SUPER_ADMIN);

        $this->requestEffectiveAccess()
            ->assertStatus(404)
            ->assertJsonPath('message', '栏目不存在或已删除');
    }

    public function test_member_gets_404_when_column_is_deleted_without_resolving_access(): void
    {
        $this->mockColumn(null);
        $this->mockPermissionLevel(IamUser::PERMISSION_EMPLOYEE);
        $this->mock(FormPublishService::class, function ($mock): void {
            $mock->shouldNotReceive('resolveEffectiveAccess');
        });

        $this->requestEffectiveAccess()->assertStatus(404);
    }

    public function test_column_of_another_system_app_is_treated_as_missing(): void
    {
        $this->mockColumn($this->makeColumn(self::SYSTEM_APP_ID + 1));
        $this->mockPermissionLevel(IamUser::PERMISSION_SUPER_ADMIN);

        $this->requestEffectiveAccess()->assertStatus(404);
    }

    public function test_super_admin_still_gets_full_access_for_existing_column(): void
    {
        $this->mockColumn($this->makeColumn(self::SYSTEM_APP_ID));
        $this->mockPermissionLevel(IamUser::PERMISSION_SUPER_ADMIN);

        $this->requestEffectiveAccess()
            ->assertOk()
            ->assertJsonPath('data_scope', 'manage_all')
            ->assertJsonPath('can_read', true)
            ->assertJsonPath('is_super_admin', true);
    }

    public function test_member_access_is_resolved_for_existing_column(): void
    {
        $this->mockColumn($this->makeColumn(self::SYSTEM_APP_ID));
        $this->mockPermissionLevel(IamUser::PERMISSION_EMPLOYEE);
        $this->mock(FormPublishService::class, function ($mock): void {
            $mock->shouldReceive('resolveEffectiveAccess')
                ->once()
                ->with(self::COMPANY_ID, self::SYSTEM_APP_ID, self::COLUMN_ID, self::USER_ID)
                ->andReturn([
                    'data_scope' => 'manage_own',
                    'created_by_user_ids' => [self::USER_ID],
                    'can_create' => true,
                    'can_read' => true,
                    'can_mutate' => true,
                ]);
        });

        $this->requestEffectiveAccess()
            ->assertOk()
            ->assertJsonPath('data_scope', 'manage_own')
            ->assertJsonPath('is_super_admin', false);
    }

    private function requestEffectiveAccess(): \Illuminate\Testing\TestResponse
    {
        return $this->getJson(
            '/api/v1/system-apps/'.self::SYSTEM_APP_ID.'/columns/'.self::COLUMN_ID.'/publish/effective-access',
            ['X-Company-Id' => (string) self::COMPANY_ID, 'X-User-Id' => (string) self::USER_ID]
        );
    }

    private function mockColumn(?SystemColumn $column): void
    {
        $this->mock(SystemColumnService::class, function ($mock) use ($column): void {
            $mock->shouldReceive('find')
                ->with(self::COLUMN_ID, self::SYSTEM_APP_ID)
                ->andReturn($column);
        });
    }

    private function mockPermissionLevel(?string $level): void
    {
        $this->mock(AdminPermService::class, function ($mock) use ($level): void {
            $mock->shouldReceive('getPermissionLevel')->andReturn($level);
        });
    }

    private function makeColumn(int $systemAppId): SystemColumn
    {
        $column = new SystemColumn;
        $column->forceFill(['id' => self::COLUMN_ID, 'system_app_id' => $systemAppId]);

        return $column;
    }
}

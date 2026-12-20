<?php

namespace Tests\Feature;

use App\Domain\SystemApps\SystemAppService;
use App\Domain\SystemColumns\SystemColumnService;
use App\Models\Tenant\SystemApp;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\ProvisionAppDatabaseService;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 方案 B1 隔离模式（app_db_enabled=true）下 SystemColumnService 读写测试：
 * 验证栏目按应用 system_id 落到独立表 system_{appId}_columns，且应用间互相隔离。
 */
class SystemColumnServicePerAppTest extends TestCase
{
    private SystemColumnService $service;

    private AppObjectNames $names;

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

        config()->set('tenant.app_db_enabled', true);
        config()->set('tenant.app_table_prefix', 'system_');

        // 共享注册表
        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('system_apps', function (Blueprint $t): void {
                $t->id();
                $t->string('name', 50);
                $t->string('icon', 512)->nullable();
                $t->string('code', 64)->nullable();
                $t->unsignedBigInteger('created_by_user_id')->nullable();
                $t->timestamps();
            });

        SystemApp::query()->create(['name' => '应用甲', 'code' => 'app_1', 'created_by_user_id' => 9]);
        SystemApp::query()->create(['name' => '应用乙', 'code' => 'app_2', 'created_by_user_id' => 9]);

        // 为两个应用物理建表
        $provision = app(ProvisionAppDatabaseService::class);
        $provision->provision(1);
        $provision->provision(2);

        $this->names = app(AppObjectNames::class);
        $this->service = app(SystemColumnService::class);
    }

    public function test_create_writes_into_per_app_table(): void
    {
        $col = $this->service->create(1, ['node_type' => 'group'], 9);

        $this->assertTrue(
            DB::connection(TenantConnectionManager::MYSQL_CONNECTION)
                ->table($this->names->columns(1))
                ->where('id', $col->id)
                ->exists()
        );
    }

    public function test_columns_are_isolated_between_apps(): void
    {
        $a1 = $this->service->create(1, ['node_type' => 'group', 'name' => '甲分组'], 9);
        $a2 = $this->service->create(2, ['node_type' => 'group', 'name' => '乙分组'], 9);

        // 各自表各一条
        $this->assertSame(1, DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table($this->names->columns(1))->count());
        $this->assertSame(1, DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table($this->names->columns(2))->count());

        // 应用 1 的树只看到自己的节点
        $tree1 = $this->service->tree(1);
        $this->assertCount(1, $tree1);
        $this->assertSame('甲分组', $tree1[0]['name']);

        $tree2 = $this->service->tree(2);
        $this->assertCount(1, $tree2);
        $this->assertSame('乙分组', $tree2[0]['name']);

        // id 各自独立自增（互不影响）
        $this->assertSame($a1->id, $a2->id);
    }

    public function test_form_column_ids_for_app_only_include_its_forms(): void
    {
        $form = $this->service->create(1, ['node_type' => 'form'], 9);
        $flowForm = $this->service->create(1, ['node_type' => 'flow_form'], 9);
        $this->service->create(1, ['node_type' => 'dashboard'], 9);
        $this->service->create(2, ['node_type' => 'form'], 9);
        $this->service->softDelete($flowForm->id, false, 9, 1);

        $this->assertSame(
            [$form->id, $flowForm->id],
            $this->service->formColumnIdsForApp(1)
        );
        $this->assertSame([], $this->service->formColumnIdsForApp(0));
    }

    public function test_deleting_app_returns_its_form_ids_after_successful_transaction(): void
    {
        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('sys_app_access_member', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('system_app_id');
            });
        $form = $this->service->create(1, ['node_type' => 'form'], 9);
        $this->service->create(1, ['node_type' => 'dashboard'], 9);
        $otherForm = $this->service->create(2, ['node_type' => 'form'], 9);

        $this->assertSame([$form->id], app(SystemAppService::class)->deleteWithFormColumnIds(1));
        $this->assertNull(SystemApp::query()->find(1));
        $this->assertNotNull(SystemApp::query()->find(2));
        $this->assertSame([$otherForm->id], $this->service->formColumnIdsForApp(2));
    }

    public function test_rename_and_delete_with_app_id(): void
    {
        $g = $this->service->create(1, ['node_type' => 'group'], 9);

        $renamed = $this->service->rename($g->id, '改名后', $g->version, 9, 1);
        $this->assertSame('改名后', $renamed->name);

        $deleted = $this->service->softDelete($g->id, false, 9, 1);
        $this->assertNotNull($deleted->deleted_at);
        $this->assertSame(0, $this->service->tree(1) === [] ? 0 : count($this->service->tree(1)));
    }

    public function test_enabled_mode_requires_app_id(): void
    {
        $g = $this->service->create(1, ['node_type' => 'group'], 9);

        $this->expectException(\InvalidArgumentException::class);
        // 不传 systemAppId（模拟旧 id-only 路由）→ 隔离模式禁止回退默认表
        $this->service->rename($g->id, 'x', $g->version, 9, 0);
    }
}

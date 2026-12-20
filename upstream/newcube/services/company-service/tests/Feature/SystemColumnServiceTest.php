<?php

namespace Tests\Feature;

use App\Domain\SystemColumns\SystemColumnDeletionBlockedException;
use App\Domain\SystemColumns\SystemColumnService;
use App\Domain\SystemColumns\SystemColumnVersionConflictException;
use App\Models\Tenant\SystemApp;
use App\Models\Tenant\SystemColumn;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * SystemColumnService 领域逻辑测试：
 * 使用 SQLite 内存库注册到 tenant_mysql 连接，覆盖创建/重命名/移动/删除/构树关键路径。
 */
class SystemColumnServiceTest extends TestCase
{
    private SystemColumnService $service;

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

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('system_apps', function (Blueprint $t): void {
                $t->id();
                $t->string('name', 50);
                $t->string('icon', 512)->nullable();
                $t->string('code', 64)->nullable();
                $t->unsignedBigInteger('created_by_user_id')->nullable();
                $t->timestamps();
            });

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('system_columns', function (Blueprint $t): void {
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
                $t->unique(['system_app_id', 'client_node_id'], 'uniq_app_client_node');
                $t->unique('code', 'uniq_code');
            });

        SystemApp::query()->create([
            'name' => '测试应用',
            'code' => 'app_1',
            'created_by_user_id' => 9,
        ]);

        $this->service = app(SystemColumnService::class);
    }

    public function test_create_group_then_form_with_default_name_and_code(): void
    {
        $g1 = $this->service->create(1, ['node_type' => SystemColumn::TYPE_GROUP], 9);
        $this->assertSame('未命名分组1', $g1->name);
        $this->assertNull($g1->code);

        $g2 = $this->service->create(1, ['node_type' => SystemColumn::TYPE_GROUP], 9);
        $this->assertSame('未命名分组2', $g2->name);

        $f1 = $this->service->create(1, [
            'node_type' => SystemColumn::TYPE_FORM,
            'parent_id' => $g1->id,
        ], 9);
        $this->assertSame('未命名表单1', $f1->name);
        $this->assertSame('col_'.$f1->id, $f1->code);
        $this->assertSame($g1->id, (int) $f1->parent_id);
        $this->assertSame('draft', $f1->status);
    }

    public function test_create_is_idempotent_on_client_node_id(): void
    {
        $a = $this->service->create(1, [
            'node_type' => SystemColumn::TYPE_FORM,
            'client_node_id' => 'local-xyz',
        ], 9);
        $b = $this->service->create(1, [
            'node_type' => SystemColumn::TYPE_FORM,
            'client_node_id' => 'local-xyz',
            'name' => '其他名',
        ], 9);
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, SystemColumn::query()->count());
    }

    public function test_rename_updates_status_and_version(): void
    {
        $g = $this->service->create(1, ['node_type' => SystemColumn::TYPE_GROUP], 9);

        $renamed = $this->service->rename($g->id, '经营看板', $g->version, 9);
        $this->assertSame('经营看板', $renamed->name);
        $this->assertSame('active', $renamed->status);
        $this->assertSame(2, (int) $renamed->version);
    }

    public function test_rename_throws_on_version_conflict(): void
    {
        $g = $this->service->create(1, ['node_type' => SystemColumn::TYPE_GROUP], 9);
        $this->service->rename($g->id, '改一次', $g->version, 9);

        $this->expectException(SystemColumnVersionConflictException::class);
        $this->service->rename($g->id, '又改', 1, 9);
    }

    public function test_move_to_end_and_between_prev_next(): void
    {
        $g = $this->service->create(1, ['node_type' => SystemColumn::TYPE_GROUP], 9);

        $f1 = $this->service->create(1, ['node_type' => SystemColumn::TYPE_FORM, 'parent_id' => $g->id], 9);
        $f2 = $this->service->create(1, ['node_type' => SystemColumn::TYPE_FORM, 'parent_id' => $g->id], 9);
        $f3 = $this->service->create(1, ['node_type' => SystemColumn::TYPE_FORM, 'parent_id' => $g->id], 9);

        $movedToEnd = $this->service->move($f1->id, $g->id, $f3->id, null, $f1->version, 9);
        $this->assertGreaterThan((float) $f3->sort_no, (float) $movedToEnd->sort_no);

        $between = $this->service->move($movedToEnd->id, $g->id, $f2->id, $f3->id, $movedToEnd->version, 9);
        $this->assertGreaterThan((float) $f2->sort_no, (float) $between->sort_no);
        $this->assertLessThan((float) $f3->sort_no, (float) $between->sort_no);
    }

    public function test_move_prevents_self_descendant_cycle(): void
    {
        $a = $this->service->create(1, ['node_type' => SystemColumn::TYPE_GROUP], 9);
        $b = $this->service->create(1, ['node_type' => SystemColumn::TYPE_GROUP, 'parent_id' => $a->id], 9);

        $this->expectException(\InvalidArgumentException::class);
        $this->service->move($a->id, $b->id, null, null, $a->version, 9);
    }

    public function test_soft_delete_blocks_non_empty_group_without_cascade(): void
    {
        $g = $this->service->create(1, ['node_type' => SystemColumn::TYPE_GROUP], 9);
        $this->service->create(1, ['node_type' => SystemColumn::TYPE_FORM, 'parent_id' => $g->id], 9);

        $this->expectException(SystemColumnDeletionBlockedException::class);
        $this->service->softDelete($g->id, false, 9);
    }

    public function test_soft_delete_cascades_descendants(): void
    {
        $g = $this->service->create(1, ['node_type' => SystemColumn::TYPE_GROUP], 9);
        $f1 = $this->service->create(1, ['node_type' => SystemColumn::TYPE_FORM, 'parent_id' => $g->id], 9);
        $sub = $this->service->create(1, ['node_type' => SystemColumn::TYPE_GROUP, 'parent_id' => $g->id], 9);
        $f2 = $this->service->create(1, ['node_type' => SystemColumn::TYPE_FORM, 'parent_id' => $sub->id], 9);

        $this->service->softDelete($g->id, true, 9);

        $aliveCount = SystemColumn::query()->whereIn('id', [$g->id, $f1->id, $sub->id, $f2->id])->count();
        $this->assertSame(0, $aliveCount, '所有子孙节点均应被软删除');
    }

    public function test_tree_assembles_with_children(): void
    {
        $g1 = $this->service->create(1, ['node_type' => SystemColumn::TYPE_GROUP], 9);
        $this->service->rename($g1->id, '看板组', $g1->version, 9);

        $f1 = $this->service->create(1, ['node_type' => SystemColumn::TYPE_FORM, 'parent_id' => $g1->id], 9);
        $this->service->rename($f1->id, '表单A', $f1->version, 9);

        $g2 = $this->service->create(1, ['node_type' => SystemColumn::TYPE_GROUP], 9);
        $this->service->rename($g2->id, '其他组', $g2->version, 9);

        $tree = $this->service->tree(1);
        $this->assertCount(2, $tree);
        $this->assertSame('看板组', $tree[0]['name']);
        $this->assertArrayHasKey('children', $tree[0]);
        $this->assertSame('表单A', $tree[0]['children'][0]['name']);
        $this->assertSame('其他组', $tree[1]['name']);
    }

    public function test_create_under_non_group_parent_is_rejected(): void
    {
        $f = $this->service->create(1, ['node_type' => SystemColumn::TYPE_FORM], 9);

        $this->expectException(\InvalidArgumentException::class);
        $this->service->create(1, [
            'node_type' => SystemColumn::TYPE_FORM,
            'parent_id' => $f->id,
        ], 9);
    }
}

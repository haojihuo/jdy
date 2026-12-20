<?php

namespace Tests\Feature;

use App\Domain\Aggregates\AggregateDefinitionService;
use App\Domain\SystemColumns\SystemColumnService;
use App\Models\Tenant\AggregateDefinition;
use App\Models\Tenant\SystemApp;
use App\Models\Tenant\SystemColumn;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * jdy2-g5：聚合页已发布版按 form_publish.definition_id 读取（照仪表盘）。
 */
class Jdy2AggregatePublishedServiceTest extends TestCase
{
    private AggregateDefinitionService $definitions;

    private SystemColumnService $columns;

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

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('aggregate_definitions', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('system_app_id');
                $t->unsignedBigInteger('column_id');
                $t->unsignedInteger('version');
                $t->json('schema_json');
                $t->unsignedBigInteger('created_by');
                $t->timestamps();
                $t->unique(['system_app_id', 'column_id', 'version'], 'uk_aggregate_def_app_col_ver');
            });

        SystemApp::query()->create([
            'name' => '测试应用',
            'code' => 'app_1',
            'created_by_user_id' => 9,
        ]);

        $this->columns = app(SystemColumnService::class);
        $this->definitions = app(AggregateDefinitionService::class);
    }

    public function test_get_latest_returns_null_when_never_saved(): void
    {
        $column = $this->columns->create(1, ['node_type' => SystemColumn::TYPE_AGGREGATE], 9);

        $this->assertNull($this->definitions->getLatest(1, (int) $column->id));
    }

    public function test_save_inserts_new_version_and_get_latest_reads_it(): void
    {
        $column = $this->columns->create(1, ['node_type' => SystemColumn::TYPE_AGGREGATE], 9);
        $columnId = (int) $column->id;

        $first = $this->definitions->save(1, $columnId, [
            'pageType' => 'aggregate',
            'pageName' => '空盘',
            'widgets' => [],
        ], 9);
        $this->assertSame(1, (int) $first->version);

        $second = $this->definitions->save(1, $columnId, [
            'pageType' => 'aggregate',
            'pageName' => '经营看板',
            'widgets' => [['widgetId' => 'w1']],
        ], 9);
        $this->assertSame(2, (int) $second->version);

        $this->assertSame(2, AggregateDefinition::query()->where('column_id', $columnId)->count());

        $latest = $this->definitions->getLatest(1, $columnId);
        $this->assertNotNull($latest);
        $this->assertSame((int) $second->id, (int) $latest->id);
        $this->assertSame('经营看板', $latest->schema_json['pageName'] ?? null);
        $this->assertSame('空盘', AggregateDefinition::query()->find($first->id)?->schema_json['pageName'] ?? null);
    }

    public function test_get_published_reads_form_publish_definition_id(): void
    {
        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('form_publish', function (Blueprint $t): void {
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

        $column = $this->columns->create(1, ['node_type' => SystemColumn::TYPE_AGGREGATE], 9);
        $columnId = (int) $column->id;

        $first = $this->definitions->save(1, $columnId, [
            'pageType' => 'aggregate',
            'pageName' => '草稿一',
            'widgets' => [],
        ], 9);
        $second = $this->definitions->save(1, $columnId, [
            'pageType' => 'aggregate',
            'pageName' => '草稿二',
            'widgets' => [],
        ], 9);

        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table('form_publish')->insert([
            'company_id' => 1,
            'system_app_id' => 1,
            'column_id' => $columnId,
            'definition_id' => (int) $first->id,
            'status' => 1,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $published = $this->definitions->getPublished(1, 1, $columnId);
        $this->assertNotNull($published);
        $this->assertSame((int) $first->id, (int) $published->id);
        $this->assertSame('草稿一', $published->schema_json['pageName'] ?? null);
        $this->assertNotSame((int) $second->id, (int) $published->id);
    }

    public function test_save_rejects_non_aggregate_column(): void
    {
        $column = $this->columns->create(1, ['node_type' => SystemColumn::TYPE_FORM], 9);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('column is not an aggregate page');

        $this->definitions->save(1, (int) $column->id, [
            'pageType' => 'aggregate',
            'widgets' => [],
        ], 9);
    }
    public function test_get_published_returns_null_when_not_published(): void
    {
        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('form_publish', function (Blueprint $t): void {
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
        $column = $this->columns->create(1, ['node_type' => SystemColumn::TYPE_AGGREGATE], 9);
        $this->definitions->save(1, (int) $column->id, ['pageType' => 'aggregate', 'pageName' => '草稿'], 9);
        $this->assertNull($this->definitions->getPublished(1, 1, (int) $column->id));
        // 别的企业发布的不算
        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table('form_publish')->insert([
            'company_id' => 2, 'system_app_id' => 1, 'column_id' => (int) $column->id, 'definition_id' => 1,
            'status' => 1, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertNull($this->definitions->getPublished(1, 1, (int) $column->id));
    }
}

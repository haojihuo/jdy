<?php

namespace Tests\Unit;

use App\Domain\PrintTemplate\PrintTemplateService;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Fakes\FakeTenantMongoStore;
use Tests\TestCase;

class PrintTemplateServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenant.enabled' => true,
            'tenant.mongodb_enabled' => true,
            'tenant.app_db_enabled' => true,
        ]);
    }

    public function test_store_writes_index_and_links_fake_mongo_document(): void
    {
        $mongo = new FakeTenantMongoStore;
        $service = $this->service($mongo);

        $countQuery = Mockery::mock();
        $countQuery->shouldReceive('whereNull')->once()->with('deleted_at')->andReturnSelf();
        $countQuery->shouldReceive('where')->once()->with('system_id', 8)->andReturnSelf();
        $countQuery->shouldReceive('where')->once()->with('column_id', 3)->andReturnSelf();
        $countQuery->shouldReceive('count')->once()->andReturn(0);
        $insertQuery = Mockery::mock();
        $insertQuery->shouldReceive('insertGetId')->once()->withArgs(function (array $values): bool {
            return $values['system_id'] === 8
                && $values['column_id'] === 3
                && $values['name'] === '采购订单'
                && $values['mongo_object_id'] === 'fake-1'
                && $values['is_default'] === 1
                && $values['created_by'] === 99;
        })->andReturn(1);
        $connection = Mockery::mock();
        $connection->shouldReceive('table')->with('system_8_print_templates')->andReturn($countQuery, $insertQuery);
        $this->mockExistingIndexTable($connection);
        DB::shouldReceive('connection')->with(TenantConnectionManager::MYSQL_CONNECTION)->andReturn($connection);
        DB::shouldReceive('purge')->once()->with(TenantConnectionManager::MYSQL_CONNECTION);

        $created = $service->store(10, 99, 8, 3, '采购订单', [
            'cells' => [['value' => '采购订单']],
        ]);

        $this->assertSame(1, $created['id']);
        $this->assertSame('fake-1', $created['mongo_object_id']);
        $this->assertSame([
            'cells' => [['value' => '采购订单']],
            'system_id' => 8,
            'column_id' => 3,
            'created_by' => 99,
            'mysql_id' => 1,
        ], $mongo->findOneById('company_10', 'system_8_print_templates', 'fake-1'));
    }

    public function test_update_changes_fake_mongo_document_after_template_scope_lookup(): void
    {
        $mongo = new FakeTenantMongoStore;
        $mongo->seed('company_10', 'system_8_print_templates', 'fake-1', [
            'cells' => [['value' => '旧内容']],
            'mysql_id' => 7,
        ]);
        $service = $this->service($mongo);

        $findQuery = Mockery::mock();
        $findQuery->shouldReceive('whereNull')->once()->with('deleted_at')->andReturnSelf();
        $findQuery->shouldReceive('where')->once()->with('id', 7)->andReturnSelf();
        $findQuery->shouldReceive('where')->once()->with('system_id', 8)->andReturnSelf();
        $findQuery->shouldReceive('first')->once()->andReturn((object) ['mongo_object_id' => 'fake-1']);
        $updateQuery = Mockery::mock();
        $updateQuery->shouldReceive('where')->once()->with('id', 7)->andReturnSelf();
        $updateQuery->shouldReceive('update')->once()->withArgs(function (array $values): bool {
            return $values['name'] === '更新后的模板' && array_key_exists('updated_at', $values);
        })->andReturn(1);
        $connection = Mockery::mock();
        $connection->shouldReceive('table')->with('system_8_print_templates')->andReturn($findQuery, $updateQuery);
        $this->mockExistingIndexTable($connection);
        DB::shouldReceive('connection')->with(TenantConnectionManager::MYSQL_CONNECTION)->andReturn($connection);
        DB::shouldReceive('purge')->once()->with(TenantConnectionManager::MYSQL_CONNECTION);

        $service->update(10, 7, 8, '更新后的模板', [
            'cells' => [['value' => '新内容']],
        ]);

        $this->assertSame([
            'cells' => [['value' => '新内容']],
            'mysql_id' => 7,
        ], $mongo->findOneById('company_10', 'system_8_print_templates', 'fake-1'));
    }

    private function service(FakeTenantMongoStore $mongo): PrintTemplateService
    {
        $connections = Mockery::mock(TenantConnectionManager::class);
        $connections->shouldReceive('configureMysql')->with(10)->andReturnNull();
        $connections->shouldReceive('tenantMysqlDatabaseName')->with(10)->andReturn('company_10');

        return new PrintTemplateService($connections, $mongo, new AppObjectNames);
    }

    private function mockExistingIndexTable(object $connection): void
    {
        $schema = Mockery::mock();
        $schema->shouldReceive('hasTable')->once()->with('system_8_print_templates')->andReturnTrue();
        $connection->shouldReceive('getSchemaBuilder')->once()->andReturn($schema);
    }
}

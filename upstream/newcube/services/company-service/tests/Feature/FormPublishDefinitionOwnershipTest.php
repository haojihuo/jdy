<?php

namespace Tests\Feature;

use App\Domain\Forms\FormPublishService;
use App\Models\Tenant\FormPublish;
use App\Models\Tenant\FormPublishScope;
use App\Models\Tenant\SystemApp;
use App\Models\Tenant\SystemColumn;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use stdClass;
use Tests\TestCase;

class FormPublishDefinitionOwnershipTest extends TestCase
{
    private const COMPANY_ID = 100;

    private const NOT_IN_COLUMN = "\u{5b9a}\u{4e49}\u{4e0d}\u{5c5e}\u{4e8e}\u{5f53}\u{524d}\u{680f}\u{76ee}";

    private FormPublishService $publish;

    private stdClass $configuredCompanies;

    private int $appId;

    private int $otherAppId;

    private int $formColumnId;

    private int $flowColumnId;

    private int $dashboardColumnId;

    private int $otherDashboardColumnId;

    private int $aggregateColumnId;

    private int $otherAggregateColumnId;

    private int $groupColumnId;

    private int $unknownColumnId;

    private int $otherFormColumnId;

    private int $otherAppColumnId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.'.TenantConnectionManager::MYSQL_CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
        config(['tenant.app_db_enabled' => false]);
        config(['tenant.app_table_prefix' => 'system_']);

        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        $this->createTables();
        $this->seedFixtures();

        $this->configuredCompanies = new stdClass;
        $this->configuredCompanies->ids = [];
        $bucket = $this->configuredCompanies;
        $this->mock(TenantConnectionManager::class, function ($mock) use ($bucket): void {
            $mock->shouldReceive('configureMysql')->andReturnUsing(function (int $companyId) use ($bucket): void {
                $bucket->ids[] = $companyId;
            });
        });

        $this->publish = app(FormPublishService::class);
    }

    public function test_form_definition_names_match_forms_service(): void
    {
        $names = app(AppObjectNames::class);

        config(['tenant.app_db_enabled' => false]);
        $this->assertSame('form_designer_definitions', $names->formDefinitions(7));

        config(['tenant.app_db_enabled' => true]);
        $this->assertSame('system_7_form_definitions', $names->formDefinitions(7));
        $this->assertSame('system_8_form_definitions', $names->formDefinitions(8));
    }

    public function test_current_form_definition_publishes_and_bumps_version(): void
    {
        $saved = $this->publish($this->appId, $this->formColumnId, 5);

        $this->assertSame(5, $saved['definition_id']);
        $this->assertSame(27, $saved['version']);
        $this->assertArrayHasKey('scopes', $saved);
        $this->assertRow($this->formColumnId, 5, 27);
        $this->assertTenantStayed();
    }

    public function test_current_flow_form_definition_publishes(): void
    {
        $saved = $this->publish($this->appId, $this->flowColumnId, 8);

        $this->assertSame(8, $saved['definition_id']);
        $this->assertSame(1, $saved['version']);
        $this->assertRow($this->formColumnId, 5, 26);
        $this->assertTenantStayed();
    }

    public function test_missing_other_column_and_other_app_definitions_are_rejected(): void
    {
        $this->assertRejected($this->appId, $this->formColumnId, 999999);
        $this->assertRejected($this->appId, $this->formColumnId, 212);
        $this->assertRejected($this->appId, $this->formColumnId, 300);
    }

    public function test_definition_that_exists_only_on_another_company_connection_is_rejected(): void
    {
        $other = 'other_company';
        config(['database.connections.'.$other => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
        DB::purge($other);
        $this->createFormDefinitionTable($other, 'form_designer_definitions');
        DB::connection($other)->table('form_designer_definitions')->insert(
            $this->formDefinitionRow(880, $this->appId, $this->formColumnId)
        );
        DB::connection($other)->flushQueryLog();
        DB::connection($other)->enableQueryLog();

        $this->assertRejected($this->appId, $this->formColumnId, 880);

        $this->assertSame([], DB::connection($other)->getQueryLog());
    }

    public function test_column_from_another_app_is_rejected_without_writing(): void
    {
        $this->assertRejected(
            $this->appId,
            $this->otherAppColumnId,
            5,
            'column_id not found in system'
        );
    }

    public function test_illegal_definition_id_types_are_rejected(): void
    {
        foreach ([0, -1, 2.5, '2.5', 'abc', [], new stdClass] as $value) {
            $this->assertRejected($this->appId, $this->formColumnId, $value);
        }
    }

    public function test_omitted_definition_id_keeps_the_previous_clearing_behavior(): void
    {
        $saved = $this->publish->save(self::COMPANY_ID, $this->appId, $this->formColumnId, [
            'scopes' => $this->scopes(),
        ]);

        $this->assertNull($saved['definition_id']);
        $this->assertSame(27, $saved['version']);
        $this->assertRow($this->formColumnId, null, 27);
    }

    public function test_null_definition_id_keeps_the_previous_clearing_behavior(): void
    {
        $saved = $this->publish($this->appId, $this->formColumnId, null);

        $this->assertNull($saved['definition_id']);
        $this->assertSame(27, $saved['version']);
    }

    public function test_numeric_string_is_accepted_when_it_belongs_to_the_column(): void
    {
        $saved = $this->publish($this->appId, $this->formColumnId, '2');

        $this->assertSame(2, $saved['definition_id']);
        $this->assertSame(27, $saved['version']);
    }

    public function test_dashboard_definition_must_belong_to_the_same_column(): void
    {
        $saved = $this->publish($this->appId, $this->dashboardColumnId, 11);
        $this->assertSame(11, $saved['definition_id']);
        $this->assertSame(5, $saved['version']);

        $this->assertRejected($this->appId, $this->dashboardColumnId, 12);
        $this->assertRejected($this->appId, $this->dashboardColumnId, 99);
        $this->assertRejected($this->appId, $this->dashboardColumnId, 2);
        $this->assertRow($this->dashboardColumnId, 11, 5);
    }

    public function test_aggregate_definition_must_belong_to_the_same_column(): void
    {
        $saved = $this->publish($this->appId, $this->aggregateColumnId, 21);
        $this->assertSame(21, $saved['definition_id']);
        $this->assertSame(3, $saved['version']);

        $this->assertRejected($this->appId, $this->aggregateColumnId, 22);
        $this->assertRejected($this->appId, $this->aggregateColumnId, 2);
        $this->assertRow($this->aggregateColumnId, 21, 3);
    }

    public function test_group_and_unknown_columns_cannot_carry_a_definition_id(): void
    {
        $this->assertRejected($this->appId, $this->groupColumnId, 5);
        $this->assertRejected($this->appId, $this->unknownColumnId, 5);

        $saved = $this->publish->save(self::COMPANY_ID, $this->appId, $this->groupColumnId, [
            'scopes' => $this->scopes(),
        ]);

        $this->assertNull($saved['definition_id']);
        $this->assertSame(1, $saved['version']);
        $this->assertRow($this->formColumnId, 5, 26);
    }

    public function test_enabled_app_isolation_reads_only_the_current_app_table_on_the_current_connection(): void
    {
        config(['tenant.app_db_enabled' => true]);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $currentTable = 'system_'.$this->appId.'_form_definitions';
        $otherTable = 'system_'.$this->otherAppId.'_form_definitions';
        $columnTable = 'system_'.$this->appId.'_columns';

        $this->createColumnTable($conn, $columnTable);
        $this->createFormDefinitionTable($conn, $currentTable);
        $this->createFormDefinitionTable($conn, $otherTable);

        DB::connection($conn)->table($columnTable)->insert([
            'id' => 900,
            'system_app_id' => $this->appId,
            'node_type' => SystemColumn::TYPE_FORM,
            'name' => 'Isolated',
            'created_by_user_id' => 9,
            'updated_by_user_id' => 9,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection($conn)->table($currentTable)->insert($this->formDefinitionRow(4, $this->appId, 900));
        DB::connection($conn)->table($otherTable)->insert($this->formDefinitionRow(50, $this->otherAppId, 900));

        $other = 'other_company';
        config(['database.connections.'.$other => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
        DB::purge($other);
        $this->createFormDefinitionTable($other, $currentTable);
        DB::connection($other)->table($currentTable)->insert($this->formDefinitionRow(4, $this->appId, 900));
        DB::connection($other)->table($currentTable)->insert($this->formDefinitionRow(880, $this->appId, 900));
        DB::connection($other)->flushQueryLog();
        DB::connection($other)->enableQueryLog();

        $this->seedPublish(900, 4, 3);
        $this->assertRejected($this->appId, 900, 50);
        $this->assertRejected($this->appId, 900, 880);
        $this->assertSame([], DB::connection($other)->getQueryLog());

        DB::connection($conn)->flushQueryLog();
        DB::connection($conn)->enableQueryLog();
        $saved = $this->publish($this->appId, 900, 4);
        $sql = implode("\n", array_column(DB::connection($conn)->getQueryLog(), 'query'));

        $this->assertSame(4, $saved['definition_id']);
        $this->assertSame(4, $saved['version']);
        $this->assertStringContainsString($currentTable, $sql);
        $this->assertStringNotContainsString($otherTable, $sql);
        $this->assertSame([], DB::connection($other)->getQueryLog());
    }

    /**
     * @return array<string, mixed>
     */
    private function publish(int $systemAppId, int $columnId, mixed $definitionId): array
    {
        $payload = ['scopes' => $this->scopes()];
        if (func_num_args() >= 3) {
            $payload['definition_id'] = $definitionId;
        }

        $saved = $this->publish->save(self::COMPANY_ID, $systemAppId, $columnId, $payload);
        $this->assertTenantStayed();

        return $saved;
    }

    private function assertRejected(int $systemAppId, int $columnId, mixed $definitionId, string $message = self::NOT_IN_COLUMN): void
    {
        $before = $this->snapshot();
        try {
            $this->publish->save(self::COMPANY_ID, $systemAppId, $columnId, [
                'definition_id' => $definitionId,
                'scopes' => $this->scopes(),
            ]);
            $this->fail('expected the definition to be rejected');
        } catch (InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertTenantStayed();
    }

    private function assertRow(int $columnId, ?int $definitionId, int $version): void
    {
        $row = FormPublish::query()
            ->where('company_id', self::COMPANY_ID)
            ->where('column_id', $columnId)
            ->first();
        $this->assertNotNull($row);
        $this->assertSame($definitionId, $row->definition_id !== null ? (int) $row->definition_id : null);
        $this->assertSame($version, (int) $row->version);
    }

    /**
     * @return list<array{column_id: int, definition_id: int|null, version: int}>
     */
    private function snapshot(): array
    {
        return FormPublish::query()
            ->orderBy('id')
            ->get()
            ->map(static function (FormPublish $row): array {
                return [
                    'column_id' => (int) $row->column_id,
                    'definition_id' => $row->definition_id !== null ? (int) $row->definition_id : null,
                    'version' => (int) $row->version,
                ];
            })
            ->all();
    }

    private function assertTenantStayed(): void
    {
        $this->assertNotEmpty($this->configuredCompanies->ids);
        foreach ($this->configuredCompanies->ids as $companyId) {
            $this->assertSame(self::COMPANY_ID, $companyId);
        }
    }

    /**
     * @return list<array{data_scope: string, member_scope: string}>
     */
    private function scopes(): array
    {
        return [[
            'data_scope' => 'manage_own',
            'member_scope' => 'all',
        ]];
    }

    private function seedFixtures(): void
    {
        $app = SystemApp::query()->create([
            'name' => 'App',
            'code' => 'app_def',
            'created_by_user_id' => 9,
        ]);
        $other = SystemApp::query()->create([
            'name' => 'Other',
            'code' => 'app_other',
            'created_by_user_id' => 9,
        ]);
        $this->appId = (int) $app->id;
        $this->otherAppId = (int) $other->id;

        $this->formColumnId = $this->seedColumn($this->appId, SystemColumn::TYPE_FORM, 'Form');
        $this->flowColumnId = $this->seedColumn($this->appId, SystemColumn::TYPE_FLOW_FORM, 'Flow');
        $this->dashboardColumnId = $this->seedColumn($this->appId, SystemColumn::TYPE_DASHBOARD, 'Dash');
        $this->otherDashboardColumnId = $this->seedColumn($this->appId, SystemColumn::TYPE_DASHBOARD, 'Dash 2');
        $this->aggregateColumnId = $this->seedColumn($this->appId, SystemColumn::TYPE_AGGREGATE, 'Agg');
        $this->otherAggregateColumnId = $this->seedColumn($this->appId, SystemColumn::TYPE_AGGREGATE, 'Agg 2');
        $this->groupColumnId = $this->seedColumn($this->appId, SystemColumn::TYPE_GROUP, 'Group');
        $this->unknownColumnId = $this->seedColumn($this->appId, 'unknown', 'Unknown');
        $this->otherFormColumnId = $this->seedColumn($this->appId, SystemColumn::TYPE_FORM, 'Other form');
        $this->otherAppColumnId = $this->seedColumn($this->otherAppId, SystemColumn::TYPE_FORM, 'Other app');

        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        DB::connection($conn)->table('form_designer_definitions')->insert([
            $this->formDefinitionRow(2, $this->appId, $this->formColumnId),
            $this->formDefinitionRow(5, $this->appId, $this->formColumnId),
            $this->formDefinitionRow(8, $this->appId, $this->flowColumnId),
            $this->formDefinitionRow(212, $this->appId, $this->otherFormColumnId),
            $this->formDefinitionRow(300, $this->otherAppId, $this->otherAppColumnId),
        ]);
        DB::connection($conn)->table('dashboard_definitions')->insert([
            $this->scopedDefinitionRow(11, $this->appId, $this->dashboardColumnId),
            $this->scopedDefinitionRow(12, $this->appId, $this->otherDashboardColumnId),
            $this->scopedDefinitionRow(99, $this->otherAppId, $this->dashboardColumnId),
        ]);
        DB::connection($conn)->table('aggregate_definitions')->insert([
            $this->scopedDefinitionRow(21, $this->appId, $this->aggregateColumnId),
            $this->scopedDefinitionRow(22, $this->appId, $this->otherAggregateColumnId),
        ]);

        $this->seedPublish($this->formColumnId, 5, 26);
        $this->seedPublish($this->dashboardColumnId, 11, 4);
        $this->seedPublish($this->aggregateColumnId, 21, 2);
    }

    private function seedColumn(int $systemAppId, string $nodeType, string $name): int
    {
        $column = SystemColumn::query()->create([
            'system_app_id' => $systemAppId,
            'node_type' => $nodeType,
            'name' => $name,
            'created_by_user_id' => 9,
            'updated_by_user_id' => 9,
            'version' => 1,
        ]);

        return (int) $column->id;
    }

    private function seedPublish(int $columnId, int $definitionId, int $version): void
    {
        $publish = FormPublish::query()->create([
            'company_id' => self::COMPANY_ID,
            'system_app_id' => $this->appId,
            'column_id' => $columnId,
            'definition_id' => $definitionId,
            'status' => FormPublish::STATUS_PUBLISHED,
            'version' => $version,
        ]);
        FormPublishScope::query()->create([
            'company_id' => self::COMPANY_ID,
            'publish_id' => $publish->id,
            'system_app_id' => $this->appId,
            'column_id' => $columnId,
            'data_scope' => 'manage_own',
            'member_scope' => 'all',
            'sort_order' => 0,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formDefinitionRow(int $id, int $systemId, int $columnId): array
    {
        return [
            'id' => $id,
            'system_id' => $systemId,
            'column_id' => $columnId,
            'mongo_object_id' => str_pad((string) $id, 24, 'a', STR_PAD_LEFT),
            'form_key' => null,
            'title' => 'Def '.$id,
            'version' => 1,
            'status' => 'draft',
            'created_by' => 9,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scopedDefinitionRow(int $id, int $systemAppId, int $columnId): array
    {
        return [
            'id' => $id,
            'system_app_id' => $systemAppId,
            'column_id' => $columnId,
            'version' => 1,
            'schema_json' => '{}',
            'created_by' => 9,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function createTables(): void
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        Schema::connection($conn)->create('system_apps', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 50);
            $table->string('code', 64)->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
        });
        $this->createColumnTable($conn, 'system_columns');
        $this->createFormDefinitionTable($conn, 'form_designer_definitions');

        Schema::connection($conn)->create('dashboard_definitions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('system_app_id');
            $table->unsignedBigInteger('column_id');
            $table->unsignedInteger('version');
            $table->json('schema_json');
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
        });
        Schema::connection($conn)->create('aggregate_definitions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('system_app_id');
            $table->unsignedBigInteger('column_id');
            $table->unsignedInteger('version');
            $table->json('schema_json');
            $table->unsignedBigInteger('created_by');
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

    private function createColumnTable(string $conn, string $table): void
    {
        Schema::connection($conn)->create($table, function (Blueprint $table): void {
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
    }

    private function createFormDefinitionTable(string $conn, string $table): void
    {
        Schema::connection($conn)->create($table, function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedInteger('system_id');
            $table->unsignedInteger('column_id');
            $table->string('mongo_object_id', 24)->unique();
            $table->string('form_key', 64)->nullable();
            $table->string('title', 255)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 32)->default('draft');
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
        });
    }
}

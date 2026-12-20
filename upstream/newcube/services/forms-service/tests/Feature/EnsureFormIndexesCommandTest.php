<?php

namespace Tests\Feature;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\TenantConnectionManager;
use Tests\TestCase;

class EnsureFormIndexesCommandTest extends TestCase
{
    public function test_fails_when_mongodb_disabled(): void
    {
        config(['tenant.mongodb_enabled' => false]);

        $this->artisan('tenant:ensure-form-indexes', ['companyId' => 1])
            ->expectsOutputToContain('mongodb 不可用')
            ->assertExitCode(1);
    }

    public function test_rejects_non_positive_company_id(): void
    {
        $this->artisan('tenant:ensure-form-indexes', ['companyId' => 0])
            ->expectsOutputToContain('companyId 必须为正整数')
            ->assertExitCode(1);
    }

    public function test_dry_run_reports_missing_indexes_without_creating(): void
    {
        $writer = $this->fakeWriter(
            collections: ['form_instances', 'form_instance_lines'],
            existingIndexes: ['_id_'],
        );

        $this->artisan('tenant:ensure-form-indexes', ['companyId' => 7])
            ->expectsOutputToContain('[DRY-RUN]')
            ->expectsOutputToContain('idx_form_inst_scope')
            ->assertExitCode(0);

        $this->assertSame([], $writer->created, 'dry-run 不允许真的建索引');
    }

    /**
     * 迁移完成的库里只有 system_{appId}_* 集合、没有旧命名集合。
     * 早先版本从 MySQL 旧定义表推应用 ID，这种库会推出空集合而漏掉全部索引，
     * 且输出「索引齐全」掩盖问题；改为枚举实际集合后必须全部覆盖到。
     */
    public function test_covers_per_app_collections_when_legacy_ones_are_absent(): void
    {
        $writer = $this->fakeWriter(
            collections: [
                '_tenant_init',
                'system_15_form_instances',
                'system_15_form_instance_lines',
                'system_15_form_schemas',
                'system_19_form_instances',
                'system_19_form_instance_lines',
                'system_19_print_templates',
            ],
            existingIndexes: ['_id_'],
        );

        $this->artisan('tenant:ensure-form-indexes', ['companyId' => 2, '--apply' => true])
            ->expectsOutputToContain('匹配到 4 个表单集合')
            ->assertExitCode(0);

        $created = [];
        foreach ($writer->created as $call) {
            $created[$call['collection']] = array_column($call['indexes'], 'name');
        }

        $this->assertSame([
            'system_15_form_instances' => ['idx_form_inst_scope'],
            'system_15_form_instance_lines' => ['idx_form_lines_instance', 'idx_form_lines_field'],
            'system_19_form_instances' => ['idx_form_inst_scope'],
            'system_19_form_instance_lines' => ['idx_form_lines_instance', 'idx_form_lines_field'],
        ], $created);
    }

    public function test_warns_instead_of_claiming_complete_when_no_form_collection_found(): void
    {
        $writer = $this->fakeWriter(
            collections: ['_tenant_init', 'system_16_form_schemas'],
            existingIndexes: ['_id_'],
        );

        $this->artisan('tenant:ensure-form-indexes', ['companyId' => 3, '--apply' => true])
            ->expectsOutputToContain('未发现任何表单实例集合')
            ->doesntExpectOutputToContain('索引齐全')
            ->assertExitCode(0);

        $this->assertSame([], $writer->created);
    }

    public function test_app_option_narrows_to_the_given_apps(): void
    {
        $writer = $this->fakeWriter(
            collections: [
                'form_instances',
                'system_15_form_instances',
                'system_19_form_instances',
            ],
            existingIndexes: ['_id_'],
        );

        $this->artisan('tenant:ensure-form-indexes', [
            'companyId' => 2,
            '--app' => [15],
            '--apply' => true,
        ])->assertExitCode(0);

        $this->assertSame(
            ['system_15_form_instances'],
            array_column($writer->created, 'collection'),
            '--app 应排除其它应用与不属于任何应用的旧命名集合'
        );
    }

    public function test_apply_creates_only_the_missing_indexes(): void
    {
        // 主单集合的索引已存在，子表行集合只差一条，另一条已建好
        $writer = $this->fakeWriter(
            collections: ['form_instances', 'form_instance_lines'],
            existingIndexes: ['_id_', 'idx_form_inst_scope', 'idx_form_lines_instance'],
        );

        $this->artisan('tenant:ensure-form-indexes', ['companyId' => 7, '--apply' => true])
            ->expectsOutputToContain('[APPLY]')
            ->assertExitCode(0);

        $created = $writer->created;
        $this->assertCount(1, $created, '已存在的索引不应重复下发');
        $this->assertSame('form_instance_lines', $created[0]['collection']);
        $this->assertSame(['idx_form_lines_field'], array_column($created[0]['indexes'], 'name'));
    }

    public function test_index_keys_match_the_dashboard_match_and_sort_shape(): void
    {
        $writer = $this->fakeWriter(
            collections: ['form_instances', 'form_instance_lines'],
            existingIndexes: ['_id_'],
        );

        $this->artisan('tenant:ensure-form-indexes', ['companyId' => 7, '--apply' => true])
            ->assertExitCode(0);

        $byCollection = [];
        foreach ($writer->created as $call) {
            foreach ($call['indexes'] as $index) {
                $byCollection[$call['collection']][$index['name']] = $index['key'];
            }
        }

        // 仪表盘 buildBaseMatch 是 system_id + column_id + status，默认排序 _id 倒序，
        // 键顺序必须是「等值前缀在前、排序键在末位」，否则 Mongo 用不上这条索引。
        $this->assertSame(
            ['system_id' => 1, 'column_id' => 1, 'status' => 1, '_id' => -1],
            $byCollection['form_instances']['idx_form_inst_scope']
        );

        // 子表行以 instance_id 起头、按 line_no 排序；另一条覆盖只按 subform_field_id 的筛选查询
        $this->assertSame(
            ['instance_id' => 1, 'subform_field_id' => 1, 'line_no' => 1],
            $byCollection['form_instance_lines']['idx_form_lines_instance']
        );
        $this->assertSame(
            ['subform_field_id' => 1],
            $byCollection['form_instance_lines']['idx_form_lines_field']
        );
    }

    /**
     * 用假的 Mongo 封装替掉容器里的实现：本地/CI 无 Mongo 也能跑，
     * 且能断言「下发了哪些索引」而不是只看输出文本。
     *
     * @param  list<string>  $collections
     * @param  list<string>  $existingIndexes
     */
    private function fakeWriter(array $collections, array $existingIndexes): object
    {
        config([
            'tenant.mongodb_enabled' => true,
            'tenant.app_table_prefix' => 'system_',
        ]);

        $writer = new class($collections, $existingIndexes) extends TenantMongoWriter
        {
            /** @var list<array{collection: string, indexes: list<array{key: array<string, int>, name: string}>}> */
            public array $created = [];

            /**
             * @param  list<string>  $collections
             * @param  list<string>  $existingIndexes
             */
            public function __construct(
                private readonly array $collections,
                private readonly array $existingIndexes
            ) {
                parent::__construct(new TenantConnectionManager);
            }

            public function listCollectionNames(string $databaseName): array
            {
                return $this->collections;
            }

            public function listIndexNames(string $databaseName, string $collection): array
            {
                return $this->existingIndexes;
            }

            public function createIndexes(string $databaseName, string $collection, array $indexes): void
            {
                $this->created[] = ['collection' => $collection, 'indexes' => $indexes];
            }
        };

        $this->app->instance(TenantMongoWriter::class, $writer);

        return $writer;
    }
}

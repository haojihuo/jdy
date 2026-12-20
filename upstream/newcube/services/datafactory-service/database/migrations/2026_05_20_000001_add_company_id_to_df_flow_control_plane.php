<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $tables = [
        'df_flows',
        'df_flow_nodes',
        'df_flow_edges',
        'df_node_input_config',
        'df_node_join_config',
        'df_node_aggregate_config',
        'df_node_filter_config',
        'df_node_output_config',
        'df_result_tables',
        'df_result_table_fields',
    ];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'company_id')) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($table): void {
                $t->unsignedBigInteger('company_id')->nullable()->after('tenant_id')
                    ->comment('企业隔离：X-Company-Id')->index();
                if ($table === 'df_flows') {
                    $t->index(['company_id', 'app_id'], 'idx_df_flows_company_app');
                }
            });
        }

        if (Schema::hasTable('df_result_tables') && ! Schema::hasColumn('df_result_tables', 'storage_database')) {
            Schema::table('df_result_tables', function (Blueprint $t): void {
                $t->string('storage_database', 128)->nullable()->after('storage_type')
                    ->comment('物理库名，如 company_1');
            });
        }

        if (Schema::hasTable('df_result_tables')) {
            $this->migrateResultTableUniqueKey();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('df_result_tables')) {
            Schema::table('df_result_tables', function (Blueprint $t): void {
                if (Schema::hasColumn('df_result_tables', 'storage_database')) {
                    $t->dropColumn('storage_database');
                }
            });
            try {
                Schema::table('df_result_tables', function (Blueprint $t): void {
                    $t->dropUnique('uk_df_result_tables_company_table');
                });
            } catch (\Throwable) {
                // ignore
            }
            Schema::table('df_result_tables', function (Blueprint $t): void {
                if (! $this->indexExists('df_result_tables', 'uk_df_result_tables_table_name')) {
                    $t->unique(['table_name'], 'uk_df_result_tables_table_name');
                }
            });
        }

        foreach (array_reverse($this->tables) as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'company_id')) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($table): void {
                if ($table === 'df_flows') {
                    try {
                        $t->dropIndex('idx_df_flows_company_app');
                    } catch (\Throwable) {
                        // ignore
                    }
                }
                $t->dropColumn('company_id');
            });
        }
    }

    private function migrateResultTableUniqueKey(): void
    {
        try {
            Schema::table('df_result_tables', function (Blueprint $t): void {
                $t->dropUnique('uk_df_result_tables_table_name');
            });
        } catch (Throwable) {
            // 可能已迁移或不存在
        }

        if (! $this->indexExists('df_result_tables', 'uk_df_result_tables_company_table')) {
            Schema::table('df_result_tables', function (Blueprint $t): void {
                $t->unique(['company_id', 'table_name'], 'uk_df_result_tables_company_table');
            });
        }
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $conn = Schema::getConnection();
        $db = $conn->getDatabaseName();
        $row = $conn->selectOne(
            'SELECT 1 FROM information_schema.statistics WHERE table_schema = ? AND table_name = ? AND index_name = ? LIMIT 1',
            [$db, $table, $indexName],
        );

        return $row !== null;
    }
};

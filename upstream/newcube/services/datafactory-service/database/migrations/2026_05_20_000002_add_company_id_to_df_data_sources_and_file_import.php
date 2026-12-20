<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $tables = [
        'df_data_sources',
        'df_data_source_objects',
        'df_data_source_fields',
        'df_file_import_jobs',
        'df_file_import_columns',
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
                if ($table === 'df_data_sources') {
                    $t->index(['company_id', 'app_id'], 'idx_df_data_sources_company_app');
                }
            });
        }

        if (Schema::hasTable('df_data_sources')) {
            $this->migrateDataSourceUniqueKey();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('df_data_sources')) {
            try {
                Schema::table('df_data_sources', function (Blueprint $t): void {
                    $t->dropUnique('uk_df_data_sources_company_app_code');
                });
            } catch (\Throwable) {
                // ignore
            }
            if (! $this->indexExists('df_data_sources', 'uk_df_data_sources_app_code')) {
                Schema::table('df_data_sources', function (Blueprint $t): void {
                    $t->unique(['app_id', 'source_code'], 'uk_df_data_sources_app_code');
                });
            }
        }

        foreach (array_reverse($this->tables) as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'company_id')) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($table): void {
                if ($table === 'df_data_sources') {
                    try {
                        $t->dropIndex('idx_df_data_sources_company_app');
                    } catch (\Throwable) {
                        // ignore
                    }
                }
                $t->dropColumn('company_id');
            });
        }
    }

    private function migrateDataSourceUniqueKey(): void
    {
        try {
            Schema::table('df_data_sources', function (Blueprint $t): void {
                $t->dropUnique('uk_df_data_sources_app_code');
            });
        } catch (\Throwable) {
            // 可能已迁移或不存在
        }

        if (! $this->indexExists('df_data_sources', 'uk_df_data_sources_company_app_code')) {
            Schema::table('df_data_sources', function (Blueprint $t): void {
                $t->unique(['company_id', 'app_id', 'source_code'], 'uk_df_data_sources_company_app_code');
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

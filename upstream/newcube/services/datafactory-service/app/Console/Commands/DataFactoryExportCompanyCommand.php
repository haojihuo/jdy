<?php

namespace App\Console\Commands;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * php artisan data-factory:export-company 12
 * php artisan data-factory:export-company 12 --output=storage/export
 * php artisan data-factory:export-company 12 --with-data-plane
 * php artisan data-factory:export-company 12 --skip-audit --skip-run-logs
 */
class DataFactoryExportCompanyCommand extends Command
{
    protected $signature = "data-factory:export-company
        {companyId : \u{4F01}\u{4E1A} ID}
        {--output=storage/export : \u{5BFC}\u{51FA}\u{6587}\u{4EF6}\u{8F93}\u{51FA}\u{76EE}\u{5F55}}
        {--batch=500 : \u{6BCF}\u{6761} INSERT \u{5305}\u{542B}\u{7684}\u{6700}\u{5927}\u{884C}\u{6570}}
        {--with-data-plane : \u{663E}\u{5F0F}\u{5305}\u{542B}\u{6570}\u{636E}\u{9762}\u{7269}\u{7406}\u{8F93}\u{51FA}\u{8868}\u{5BFC}\u{51FA}\u{FF08}\u{9ED8}\u{8BA4}\u{8DF3}\u{8FC7}\u{FF09}}
        {--skip-audit : \u{8DF3}\u{8FC7}\u{5BA1}\u{8BA1}\u{65E5}\u{5FD7}\u{5BFC}\u{51FA}}
        {--skip-run-logs : \u{8DF3}\u{8FC7}\u{8FD0}\u{884C}\u{65E5}\u{5FD7}\u{5BFC}\u{51FA}\u{FF08}\u{6570}\u{636E}\u{91CF}\u{5927}\u{65F6}\u{53EF}\u{9009}\u{8DF3}\u{8FC7}\u{FF09}}";

    protected $description = "\u{5BFC}\u{51FA}\u{6307}\u{5B9A}\u{4F01}\u{4E1A}\u{7684}\u{5168}\u{90E8}\u{6570}\u{636E}\u{5DE5}\u{5382}\u{6570}\u{636E}\u{FF08}\u{63A7}\u{5236}\u{9762} + \u{6570}\u{636E}\u{9762}\u{FF09}\u{FF0C}\u{7528}\u{4E8E}\u{72EC}\u{7ACB}\u{90E8}\u{7F72}";

    /** 19 tables with company_id column, ordered by dependency */
    private const TABLES_WITH_COMPANY_ID = [
        'df_external_connections',
        'df_datasets',
        'df_data_sources',
        'df_data_source_objects',
        'df_data_source_fields',
        'df_file_import_jobs',
        'df_file_import_columns',
        'df_flows',
        'df_flow_nodes',
        'df_flow_edges',
        'df_node_input_config',
        'df_node_join_config',
        'df_node_aggregate_config',
        'df_node_filter_config',
        'df_node_output_config',
        'df_flow_runs',
        'df_flow_schedules',
        'df_result_tables',
        'df_result_table_fields',
    ];

    private const PASSWORD_FIELD = 'password_encrypted';

    private const PASSWORD_TABLE = 'df_external_connections';

    public function handle(TenantConnectionManager $tenantConnManager): int
    {
        $companyId = (int) $this->argument('companyId');
        $outputDir = rtrim((string) $this->option('output'), '/\\');
        $batch = max(1, (int) $this->option('batch'));

        if ($companyId <= 0) {
            $this->error('companyId must be a positive integer.');

            return self::FAILURE;
        }

        $outputDir = base_path($outputDir).'/'.$companyId;
        if (! is_dir($outputDir) && ! mkdir($outputDir, 0755, true)) {
            $this->error("Cannot create output directory: {$outputDir}");

            return self::FAILURE;
        }

        $this->info("Exporting data-factory data for company {$companyId}...");
        $this->newLine();

        $manifest = [
            'company_id' => $companyId,
            'exported_at' => now()->toIso8601String(),
            'control_plane' => [],
            'join_tables' => [],
            'data_plane' => [],
            'warnings' => [],
            'total_rows' => 0,
        ];

        // ---- 1. Control-plane tables ----
        $ctrlFile = $outputDir.'/control_plane.sql';
        $ctrlHandle = fopen($ctrlFile, 'w');
        if ($ctrlHandle === false) {
            $this->error("Cannot open file for writing: {$ctrlFile}");

            return self::FAILURE;
        }

        fwrite($ctrlHandle, "-- DataFactory control-plane export for company_id={$companyId}\n");
        fwrite($ctrlHandle, "-- Generated at: ".now()->toIso8601String()."\n");
        fwrite($ctrlHandle, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");

        foreach (self::TABLES_WITH_COMPANY_ID as $table) {
            $count = $this->exportTableByCompanyId(
                $ctrlHandle, $table, $companyId, $batch,
                $table === self::PASSWORD_TABLE
            );
            $manifest['control_plane'][$table] = $count;
            $manifest['total_rows'] += $count;
        }

        // ---- 2. Join tables (no company_id) ----
        $joinCount = $this->exportDatasetFields($ctrlHandle, $companyId, $batch);
        $manifest['join_tables']['df_dataset_fields'] = $joinCount;
        $manifest['total_rows'] += $joinCount;

        if (! $this->option('skip-run-logs')) {
            $runLogCount = $this->exportFlowRunLogs($ctrlHandle, $companyId, $batch);
            $manifest['join_tables']['df_flow_run_logs'] = $runLogCount;
            $manifest['total_rows'] += $runLogCount;
        } else {
            $manifest['join_tables']['df_flow_run_logs'] = 'skipped';
        }

        if (! $this->option('skip-audit')) {
            $auditCount = $this->exportAuditLogs($ctrlHandle, $companyId, $batch);
            $manifest['join_tables']['df_data_factory_audit_logs'] = $auditCount;
            $manifest['total_rows'] += $auditCount;
        } else {
            $manifest['join_tables']['df_data_factory_audit_logs'] = 'skipped';
        }

        fwrite($ctrlHandle, "\nSET FOREIGN_KEY_CHECKS = 1;\n");
        fclose($ctrlHandle);

        $this->info("  Control-plane written to: {$ctrlFile}");

        // ---- 3. Data-plane (physical output tables) ----
        if ($this->option('with-data-plane')) {
            $manifest['data_plane'] = $this->exportDataPlane(
                $outputDir, $companyId, $tenantConnManager, $batch
            );
            foreach ($manifest['data_plane'] as $info) {
                if (is_array($info) && isset($info['rows'])) {
                    $manifest['total_rows'] += $info['rows'];
                }
            }
        } else {
            $manifest['data_plane'] = 'skipped';
        }

        // ---- 4. Password warning ----
        $pwCount = (int) $manifest['control_plane'][self::PASSWORD_TABLE];
        if ($pwCount > 0) {
            $manifest['warnings'][] = sprintf(
                'df_external_connections.password_encrypted has been nullified for %d rows. '
                .'Re-configure passwords in the target environment after import.',
                $pwCount
            );
        }
        $manifest['warnings'][] = 'df_result_tables.storage_database may need updating if the target tenant DB name differs.';
        $manifest['warnings'][] = 'df_flow_schedules.next_run_at may be in the past; the scheduler will trigger immediately after import.';

        // ---- 5. Write manifest ----
        $manifestFile = $outputDir.'/manifest.json';
        file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $this->newLine();
        $this->info("  Manifest written to: {$manifestFile}");
        $this->newLine();
        $this->info("Export complete. Total rows: {$manifest['total_rows']}");

        return self::SUCCESS;
    }

    /**
     * Export a table filtered by company_id. Returns row count.
     */
    private function exportTableByCompanyId(
        mixed $handle,
        string $table,
        int $companyId,
        int $batch,
        bool $nullifyPassword = false
    ): int {
        if (! Schema::hasTable($table)) {
            $this->warn("  Table {$table} does not exist, skipping.");

            return 0;
        }

        $total = 0;
        $columns = null;

        DB::table($table)
            ->where('company_id', $companyId)
            ->orderBy('id')
            ->chunk($batch, function ($rows) use ($handle, $table, $nullifyPassword, &$total, &$columns) {
                if ($columns === null) {
                    $columns = array_keys((array) $rows->first());
                }

                $values = [];
                foreach ($rows as $row) {
                    $rowArr = (array) $row;
                    if ($nullifyPassword && array_key_exists(self::PASSWORD_FIELD, $rowArr)) {
                        $rowArr[self::PASSWORD_FIELD] = null;
                    }
                    $values[] = '('.$this->quoteRow($rowArr).')';
                }

                $colList = implode(', ', array_map(fn ($c) => "`{$c}`", $columns));
                fwrite($handle, "REPLACE INTO `{$table}` ({$colList}) VALUES\n");
                fwrite($handle, implode(",\n", $values).";\n\n");
                $total += count($values);
            });

        $this->line("  <info>\u{2713}</info> {$table}: {$total} rows");

        return $total;
    }

    /**
     * df_dataset_fields: no company_id, JOIN via df_datasets.
     */
    private function exportDatasetFields(mixed $handle, int $companyId, int $batch): int
    {
        if (! Schema::hasTable('df_dataset_fields') || ! Schema::hasTable('df_datasets')) {
            return 0;
        }

        $table = 'df_dataset_fields';
        $total = 0;
        $columns = null;

        $datasetIds = DB::table('df_datasets')
            ->where('company_id', $companyId)
            ->pluck('id')
            ->all();

        if ($datasetIds === []) {
            $this->line("  <info>\u{2713}</info> {$table}: 0 rows");

            return 0;
        }

        DB::table($table)
            ->whereIn('dataset_id', $datasetIds)
            ->orderBy('id')
            ->chunk($batch, function ($rows) use ($handle, $table, &$total, &$columns) {
                if ($columns === null) {
                    $columns = array_keys((array) $rows->first());
                }

                $values = [];
                foreach ($rows as $row) {
                    $values[] = '('.$this->quoteRow((array) $row).')';
                }

                $colList = implode(', ', array_map(fn ($c) => "`{$c}`", $columns));
                fwrite($handle, "REPLACE INTO `{$table}` ({$colList}) VALUES\n");
                fwrite($handle, implode(",\n", $values).";\n\n");
                $total += count($values);
            });

        $this->line("  <info>\u{2713}</info> {$table}: {$total} rows (via df_datasets JOIN)");

        return $total;
    }

    /**
     * df_flow_run_logs: no company_id, JOIN via df_flow_runs.
     */
    private function exportFlowRunLogs(mixed $handle, int $companyId, int $batch): int
    {
        if (! Schema::hasTable('df_flow_run_logs') || ! Schema::hasTable('df_flow_runs')) {
            return 0;
        }

        $table = 'df_flow_run_logs';
        $total = 0;
        $columns = null;

        $runIds = DB::table('df_flow_runs')
            ->where('company_id', $companyId)
            ->pluck('id')
            ->all();

        if ($runIds === []) {
            $this->line("  <info>\u{2713}</info> {$table}: 0 rows");

            return 0;
        }

        foreach (array_chunk($runIds, 200) as $chunk) {
            DB::table($table)
                ->whereIn('run_id', $chunk)
                ->orderBy('id')
                ->chunk($batch, function ($rows) use ($handle, $table, &$total, &$columns) {
                    if ($columns === null) {
                        $columns = array_keys((array) $rows->first());
                    }

                    $values = [];
                    foreach ($rows as $row) {
                        $values[] = '('.$this->quoteRow((array) $row).')';
                    }

                    $colList = implode(', ', array_map(fn ($c) => "`{$c}`", $columns));
                    fwrite($handle, "REPLACE INTO `{$table}` ({$colList}) VALUES\n");
                    fwrite($handle, implode(",\n", $values).";\n\n");
                    $total += count($values);
                });
        }

        $this->line("  <info>\u{2713}</info> {$table}: {$total} rows (via df_flow_runs JOIN)");

        return $total;
    }

    /**
     * df_data_factory_audit_logs: no company_id, filtered by app_id from company flows.
     */
    private function exportAuditLogs(mixed $handle, int $companyId, int $batch): int
    {
        if (! Schema::hasTable('df_data_factory_audit_logs')) {
            return 0;
        }

        $table = 'df_data_factory_audit_logs';
        $total = 0;
        $columns = null;

        $appIds = DB::table('df_flows')
            ->where('company_id', $companyId)
            ->select('app_id')
            ->distinct()
            ->pluck('app_id')
            ->all();

        if ($appIds === []) {
            $this->line("  <info>\u{2713}</info> {$table}: 0 rows");

            return 0;
        }

        DB::table($table)
            ->whereIn('app_id', $appIds)
            ->orderBy('id')
            ->chunk($batch, function ($rows) use ($handle, $table, &$total, &$columns) {
                if ($columns === null) {
                    $columns = array_keys((array) $rows->first());
                }

                $values = [];
                foreach ($rows as $row) {
                    $values[] = '('.$this->quoteRow((array) $row).')';
                }

                $colList = implode(', ', array_map(fn ($c) => "`{$c}`", $columns));
                fwrite($handle, "REPLACE INTO `{$table}` ({$colList}) VALUES\n");
                fwrite($handle, implode(",\n", $values).";\n\n");
                $total += count($values);
            });

        $this->line("  <info>\u{2713}</info> {$table}: {$total} rows (via app_id match)");

        return $total;
    }

    /**
     * Export physical output tables from the tenant database.
     *
     * @return array<string, array{table: string, database: string, rows: int}|string>
     */
    private function exportDataPlane(
        string $outputDir,
        int $companyId,
        TenantConnectionManager $tenantConnManager,
        int $batch
    ): array {
        $resultTables = DB::table('df_result_tables')
            ->where('company_id', $companyId)
            ->whereNotNull('table_name')
            ->get(['table_name', 'storage_database', 'storage_type']);

        if ($resultTables->isEmpty()) {
            $this->line('  No physical output tables found.');

            return [];
        }

        $dataFile = $outputDir.'/data_plane.sql';
        $dataHandle = fopen($dataFile, 'w');
        if ($dataHandle === false) {
            $this->error("Cannot open file: {$dataFile}");

            return ['error' => 'cannot open data_plane.sql'];
        }

        fwrite($dataHandle, "-- DataFactory data-plane export for company_id={$companyId}\n");
        fwrite($dataHandle, "-- Generated at: ".now()->toIso8601String()."\n");
        fwrite($dataHandle, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");

        $tenantConnManager->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        $report = [];

        foreach ($resultTables as $rt) {
            $tableName = $rt->table_name;
            $storageDb = $rt->storage_database ?? "company_{$companyId}";

            if (! Schema::connection($conn)->hasTable($tableName)) {
                $this->warn("  Table {$tableName} not found in {$storageDb}, skipping.");
                $report[$tableName] = 'table_not_found';

                continue;
            }

            $createSql = DB::connection($conn)
                ->select("SHOW CREATE TABLE `{$tableName}`");
            if (! empty($createSql)) {
                $ddl = $createSql[0]->{'Create Table'} ?? '';
                fwrite($dataHandle, "DROP TABLE IF EXISTS `{$tableName}`;\n");
                fwrite($dataHandle, $ddl.";\n\n");
            }

            $total = 0;
            $columns = null;

            DB::connection($conn)->table($tableName)
                ->orderBy('id')
                ->chunk($batch, function ($rows) use ($dataHandle, $tableName, &$total, &$columns) {
                    if ($columns === null) {
                        $columns = array_keys((array) $rows->first());
                    }

                    $values = [];
                    foreach ($rows as $row) {
                        $values[] = '('.$this->quoteRow((array) $row).')';
                    }

                    $colList = implode(', ', array_map(fn ($c) => "`{$c}`", $columns));
                    fwrite($dataHandle, "INSERT INTO `{$tableName}` ({$colList}) VALUES\n");
                    fwrite($dataHandle, implode(",\n", $values).";\n\n");
                    $total += count($values);
                });

            $this->line("  <info>\u{2713}</info> [data-plane] {$storageDb}.{$tableName}: {$total} rows");
            $report[$tableName] = ['table' => $tableName, 'database' => $storageDb, 'rows' => $total];
        }

        fwrite($dataHandle, "\nSET FOREIGN_KEY_CHECKS = 1;\n");
        fclose($dataHandle);

        $this->info("  Data-plane written to: {$dataFile}");

        return $report;
    }

    /**
     * Quote a row's values for SQL INSERT.
     */
    private function quoteRow(array $row): string
    {
        $pdo = DB::getPdo();

        return implode(', ', array_map(function ($value) use ($pdo) {
            if ($value === null) {
                return 'NULL';
            }
            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }
            if (is_bool($value)) {
                return $value ? '1' : '0';
            }

            return $pdo->quote((string) $value);
        }, $row));
    }
}

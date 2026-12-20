<?php

namespace App\Console\Commands;

use App\Models\DfDataFactoryAuditLog;
use App\Models\DfFlowRun;
use App\Models\DfFlowRunLog;
use App\Services\Mongo\DataFactoryMongoClient;
use App\Services\Mongo\FlowRunDetailMongoRepository;
use App\Services\Mongo\FlowRunLogMongoRepository;
use Illuminate\Console\Command;

class DataFactoryMongoSetupCommand extends Command
{
    protected $signature = 'df:mongo-setup
        {--migrate-logs : Migrate existing df_flow_run_logs from MySQL to MongoDB}
        {--migrate-details : Migrate large text fields from df_flow_runs to MongoDB}
        {--migrate-audit : Migrate df_data_factory_audit_logs to MongoDB}
        {--batch=500 : Batch size for migration}
        {--indexes-only : Only create indexes, skip all migrations}';

    protected $description = 'Set up MongoDB indexes and optionally migrate existing data from MySQL';

    public function handle(
        DataFactoryMongoClient $mongo,
        FlowRunLogMongoRepository $logRepo,
        FlowRunDetailMongoRepository $detailRepo,
    ): int {
        $this->info('Creating MongoDB indexes...');

        try {
            $mongo->ensureIndexes();
            $this->info('Indexes created successfully.');
        } catch (\Throwable $e) {
            $this->error('Failed to create indexes: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($this->option('indexes-only')) {
            return self::SUCCESS;
        }

        $batch = max(1, (int) $this->option('batch'));

        if ($this->option('migrate-logs')) {
            $this->migrateLogs($mongo, $batch);
        }

        if ($this->option('migrate-details')) {
            $this->migrateDetails($detailRepo, $batch);
        }

        if ($this->option('migrate-audit')) {
            $this->migrateAuditLogs($mongo, $batch);
        }

        $this->info('Done.');

        return self::SUCCESS;
    }

    private function migrateLogs(DataFactoryMongoClient $mongo, int $batch): void
    {
        $this->info('Migrating df_flow_run_logs to MongoDB...');
        $total = DfFlowRunLog::query()->count();
        $this->info("Total rows: {$total}");

        if ($total === 0) {
            return;
        }

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        DfFlowRunLog::query()
            ->orderBy('id')
            ->chunk($batch, function ($rows) use ($mongo, $bar) {
                $docs = [];
                foreach ($rows as $row) {
                    $docs[] = [
                        'run_id' => (int) $row->run_id,
                        'flow_id' => (int) $row->flow_id,
                        'app_id' => (int) $row->app_id,
                        'node_id' => $row->node_id !== null ? (int) $row->node_id : null,
                        'log_level' => (string) ($row->log_level ?? 'INFO'),
                        'log_time' => $row->log_time
                            ? new \MongoDB\BSON\UTCDateTime((int) ($row->log_time->getTimestamp() * 1000))
                            : new \MongoDB\BSON\UTCDateTime((int) (time() * 1000)),
                        'message' => (string) ($row->message ?? ''),
                        'detail' => $row->detail_json,
                    ];
                }
                $mongo->insertMany('df_flow_run_logs', $docs);
                $bar->advance(count($docs));
            });

        $bar->finish();
        $this->newLine();
        $this->info("Migrated {$total} run log rows.");
    }

    private function migrateDetails(FlowRunDetailMongoRepository $detailRepo, int $batch): void
    {
        $this->info('Migrating df_flow_runs large text fields to MongoDB...');

        $q = DfFlowRun::query()
            ->whereNotNull('sql_snapshot')
            ->orWhereNotNull('error_stack')
            ->orWhereNotNull('error_message');

        $total = $q->count();
        $this->info("Runs with large text: {$total}");

        if ($total === 0) {
            return;
        }

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        DfFlowRun::query()
            ->where(function ($q) {
                $q->whereNotNull('sql_snapshot')
                    ->orWhereNotNull('error_stack')
                    ->orWhereNotNull('error_message');
            })
            ->orderBy('id')
            ->chunk($batch, function ($runs) use ($detailRepo, $bar) {
                foreach ($runs as $run) {
                    $detailRepo->upsert((int) $run->id, [
                        'sql_snapshot' => $run->sql_snapshot,
                        'error_message' => $run->error_message,
                        'error_stack' => $run->error_stack,
                        'input_summary' => $run->input_summary_json,
                        'output_summary' => $run->output_summary_json,
                    ]);
                    $bar->advance();
                }
            });

        $bar->finish();
        $this->newLine();
        $this->info("Migrated {$total} run detail records.");
    }

    private function migrateAuditLogs(DataFactoryMongoClient $mongo, int $batch): void
    {
        $this->info('Migrating df_data_factory_audit_logs to MongoDB...');
        $total = DfDataFactoryAuditLog::query()->count();
        $this->info("Total audit rows: {$total}");

        if ($total === 0) {
            return;
        }

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        DfDataFactoryAuditLog::query()
            ->orderBy('id')
            ->chunk($batch, function ($rows) use ($mongo, $bar) {
                $docs = [];
                foreach ($rows as $row) {
                    $docs[] = [
                        'mysql_id' => (int) $row->id,
                        'company_id' => $row->company_id !== null ? (int) $row->company_id : null,
                        'app_id' => (int) $row->app_id,
                        'action' => (string) $row->action,
                        'entity_type' => (string) $row->entity_type,
                        'entity_id' => (int) $row->entity_id,
                        'operator_id' => $row->operator_id !== null ? (int) $row->operator_id : null,
                        'request_ip' => $row->request_ip,
                        'detail' => $row->detail_json,
                        'created_at' => $row->created_at
                            ? new \MongoDB\BSON\UTCDateTime((int) ($row->created_at->getTimestamp() * 1000))
                            : new \MongoDB\BSON\UTCDateTime((int) (time() * 1000)),
                    ];
                }
                $mongo->insertMany('df_audit_logs', $docs);
                $bar->advance(count($docs));
            });

        $bar->finish();
        $this->newLine();
        $this->info("Migrated {$total} audit log rows.");
    }
}

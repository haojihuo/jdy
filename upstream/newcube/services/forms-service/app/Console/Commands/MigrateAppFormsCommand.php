<?php

namespace App\Console\Commands;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MongoDB\Driver\Manager;

/**
 * 方案 B1：把公司库内旧单表/单集合的表单数据，按 system_id 拆分迁移到应用表/集合。
 *
 * MySQL（租户库 company_{id}）：
 * - form_designer_definitions → system_{appId}_form_definitions
 * - form_instances_index      → system_{appId}_form_instances_index
 * Mongo（同名库 company_{id}）：
 * - form_designer_schemas     → system_{appId}_form_schemas      （按文档 system_id）
 * - form_instances            → system_{appId}_form_instances    （按文档 system_id）
 * - form_instance_lines       → system_{appId}_form_instance_lines（按其 instance_id 归属的应用）
 *
 * - 默认 dry-run（只统计、不写入），加 --apply 才实际写入；
 * - 幂等：按 _id / id 保留已存在文档，可重复执行；
 * - 保留原始 id / _id，确保定义与实例、实例与子表行的引用关系不变；
 * - 不删除旧表/集合数据（迁移与回滚解耦，确认无误并切换开关后再单独清理）。
 *
 * 用法：
 *   php artisan tenant:migrate-app-forms {companyId}            # 预演，全部应用
 *   php artisan tenant:migrate-app-forms {companyId} --app=12   # 预演，仅应用 12
 *   php artisan tenant:migrate-app-forms {companyId} --apply    # 实际写入
 */
class MigrateAppFormsCommand extends Command
{
    protected $signature = 'tenant:migrate-app-forms
        {companyId : 公司 ID（对应租户库 company_{id}）}
        {--app=* : 仅迁移指定 system_id，可多次传入；不传则迁移全部}
        {--apply : 实际写入（默认仅预演 dry-run）}
        {--chunk=500 : MySQL 每批拷贝行数}';

    protected $description = '将表单定义/实例（MySQL + Mongo）按 system_id 迁移到应用表/集合（方案 B1）';

    public function handle(
        TenantConnectionManager $connections,
        AppObjectNames $names,
        TenantMongoWriter $mongo
    ): int {
        $companyId = (int) $this->argument('companyId');
        if ($companyId <= 0) {
            $this->error('companyId 必须为正整数');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $chunk = max(1, (int) $this->option('chunk'));
        $onlyApps = array_values(array_filter(array_map('intval', (array) $this->option('app')), static fn (int $v): bool => $v > 0));

        $connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $connections->tenantMysqlDatabaseName($companyId);

        $appIds = $this->resolveAppIds($conn, $onlyApps);
        if ($appIds === []) {
            $this->info('没有需要迁移的 system_id（form_designer_definitions 为空或不存在）。');

            return self::SUCCESS;
        }

        $this->info(($apply ? '[APPLY] ' : '[DRY-RUN] ')."company_{$companyId}：待迁移应用 ".implode(',', $appIds));

        $mongoReady = (bool) config('tenant.mongodb_enabled', true) && class_exists(Manager::class);
        if (! $mongoReady) {
            $this->warn('mongodb 不可用：本次仅迁移 MySQL 索引表，Mongo 集合跳过。');
        }

        foreach ($appIds as $appId) {
            $this->line("应用 {$appId}：");
            $this->migrateMysql($conn, $names, $appId, $apply, $chunk);
            if ($mongoReady) {
                $this->migrateMongo($mongo, $dbName, $names, $appId, $apply);
            }
        }

        $this->info($apply ? '迁移完成。' : '预演完成。加 --apply 实际执行。');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, int>  $onlyApps
     * @return array<int, int>
     */
    private function resolveAppIds(string $conn, array $onlyApps): array
    {
        $legacyDef = AppObjectNames::LEGACY_FORM_DEFINITIONS;
        if (! Schema::connection($conn)->hasTable($legacyDef)) {
            return [];
        }

        $q = DB::connection($conn)->table($legacyDef)->select('system_id')->distinct();
        if ($onlyApps !== []) {
            $q->whereIn('system_id', $onlyApps);
        }

        return $q->pluck('system_id')
            ->map(static fn ($v): int => (int) $v)
            ->filter(static fn (int $v): bool => $v > 0)
            ->values()
            ->all();
    }

    private function migrateMysql(string $conn, AppObjectNames $names, int $appId, bool $apply, int $chunk): void
    {
        $this->copyMysqlTable(
            $conn,
            AppObjectNames::LEGACY_FORM_DEFINITIONS,
            $names->perAppFormDefinitions($appId),
            $appId,
            $apply,
            $chunk,
            fn (string $table) => $this->createDefinitionsTable($conn, $table, $appId)
        );

        $this->copyMysqlTable(
            $conn,
            AppObjectNames::LEGACY_FORM_INSTANCES_INDEX,
            $names->perAppFormInstancesIndex($appId),
            $appId,
            $apply,
            $chunk,
            fn (string $table) => $this->createInstancesIndexTable($conn, $table, $appId)
        );
    }

    /**
     * @param  callable(string):void  $createTarget
     */
    private function copyMysqlTable(
        string $conn,
        string $source,
        string $target,
        int $appId,
        bool $apply,
        int $chunk,
        callable $createTarget
    ): void {
        if (! Schema::connection($conn)->hasTable($source)) {
            return;
        }

        $sourceCount = (int) DB::connection($conn)->table($source)->where('system_id', $appId)->count();
        if ($sourceCount === 0) {
            $this->line("  [mysql] {$source}: 该应用无数据，跳过");

            return;
        }

        if ($apply && ! Schema::connection($conn)->hasTable($target)) {
            $createTarget($target);
        }

        $existingSet = Schema::connection($conn)->hasTable($target)
            ? array_flip(DB::connection($conn)->table($target)->pluck('id')->map(static fn ($v): int => (int) $v)->all())
            : [];

        $copied = 0;
        DB::connection($conn)->table($source)
            ->where('system_id', $appId)
            ->orderBy('id')
            ->chunk($chunk, function ($rows) use (&$copied, $existingSet, $apply, $conn, $target): void {
                $batch = [];
                foreach ($rows as $row) {
                    $arr = (array) $row;
                    $id = (int) ($arr['id'] ?? 0);
                    if ($id <= 0 || isset($existingSet[$id])) {
                        continue;
                    }
                    $batch[] = $arr;
                }
                if ($batch === []) {
                    return;
                }
                if ($apply) {
                    DB::connection($conn)->table($target)->insert($batch);
                }
                $copied += count($batch);
            });

        $this->line("  [mysql] {$source}: 源 {$sourceCount} 行，".($apply ? '已写入' : '将写入')." {$copied} 行 → {$target}");
    }

    private function migrateMongo(TenantMongoWriter $mongo, string $dbName, AppObjectNames $names, int $appId, bool $apply): void
    {
        $schemasSrc = AppObjectNames::LEGACY_MONGO_FORM_SCHEMAS;
        $instancesSrc = AppObjectNames::LEGACY_MONGO_FORM_INSTANCES;
        $linesSrc = AppObjectNames::LEGACY_MONGO_FORM_INSTANCE_LINES;

        $schemasDst = $names->perAppMongoFormSchemas($appId);
        $instancesDst = $names->perAppMongoFormInstances($appId);
        $linesDst = $names->perAppMongoFormInstanceLines($appId);

        // 1) schemas / instances：直接按文档 system_id 过滤后 $merge（按 _id 幂等）。
        $schemaCount = $mongo->collectionExists($dbName, $schemasSrc)
            ? $mongo->countDocuments($dbName, $schemasSrc, ['system_id' => $appId])
            : 0;
        $instanceCount = $mongo->collectionExists($dbName, $instancesSrc)
            ? $mongo->countDocuments($dbName, $instancesSrc, ['system_id' => $appId])
            : 0;

        if ($apply && $schemaCount > 0) {
            $mongo->runWriteAggregate($dbName, $schemasSrc, [
                ['$match' => ['system_id' => $appId]],
                ['$merge' => ['into' => $schemasDst, 'on' => '_id', 'whenMatched' => 'keepExisting', 'whenNotMatched' => 'insert']],
            ]);
        }
        if ($apply && $instanceCount > 0) {
            $mongo->runWriteAggregate($dbName, $instancesSrc, [
                ['$match' => ['system_id' => $appId]],
                ['$merge' => ['into' => $instancesDst, 'on' => '_id', 'whenMatched' => 'keepExisting', 'whenNotMatched' => 'insert']],
            ]);
        }

        $this->line("  [mongo] {$schemasSrc}: ".($apply ? '已合并' : '将合并')." {$schemaCount} 文档 → {$schemasDst}");
        $this->line("  [mongo] {$instancesSrc}: ".($apply ? '已合并' : '将合并')." {$instanceCount} 文档 → {$instancesDst}");

        // 2) lines：无 system_id 字段，通过 $lookup 到「已迁移的应用实例集合」判断归属，再 $merge。
        //    必须在实例集合迁移完成后执行（上面已先迁移实例）。
        if ($apply && $instanceCount > 0 && $mongo->collectionExists($dbName, $linesSrc)) {
            $mongo->runWriteAggregate($dbName, $linesSrc, [
                ['$lookup' => [
                    'from' => $instancesDst,
                    'localField' => 'instance_id',
                    'foreignField' => '_id',
                    'as' => '__owner',
                ]],
                ['$match' => ['__owner.0' => ['$exists' => true]]],
                ['$project' => ['__owner' => 0]],
                ['$merge' => ['into' => $linesDst, 'on' => '_id', 'whenMatched' => 'keepExisting', 'whenNotMatched' => 'insert']],
            ]);
            $this->line("  [mongo] {$linesSrc}: 已按实例归属合并 → {$linesDst}");
        } else {
            $this->line("  [mongo] {$linesSrc}: ".($apply ? '本应用无实例，跳过' : '将按实例归属合并（apply 时执行）')." → {$linesDst}");
        }
    }

    private function createDefinitionsTable(string $conn, string $table, int $appId): void
    {
        if (Schema::connection($conn)->hasTable($table)) {
            return;
        }

        $s = (string) $appId;
        Schema::connection($conn)->create($table, function (Blueprint $t) use ($s): void {
            $t->id();
            $t->unsignedInteger('system_id');
            $t->unsignedInteger('column_id');
            $t->string('mongo_object_id', 24)->unique();
            $t->string('form_key', 64)->nullable();
            $t->string('title', 255)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->string('status', 32)->default('draft');
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
            $t->index(['system_id', 'column_id', 'created_at'], 'idx_fd_sys_'.$s);
            $t->index(['form_key', 'version'], 'idx_fd_fkey_'.$s);
        });
    }

    private function createInstancesIndexTable(string $conn, string $table, int $appId): void
    {
        if (Schema::connection($conn)->hasTable($table)) {
            return;
        }

        $s = (string) $appId;
        Schema::connection($conn)->create($table, function (Blueprint $t) use ($s): void {
            $t->id();
            $t->unsignedBigInteger('definition_id');
            $t->string('mongo_instance_id', 24);
            $t->unsignedInteger('system_id');
            $t->unsignedInteger('column_id');
            $t->string('status', 32)->default('draft');
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
            $t->index(['definition_id', 'created_at'], 'idx_fii_def_'.$s);
            $t->index(['system_id', 'column_id', 'created_at'], 'idx_fii_sys_'.$s);
            $t->index(['mongo_instance_id'], 'idx_fii_mongo_'.$s);
        });
    }
}

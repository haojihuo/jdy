<?php

namespace App\Console\Commands;

use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\ProvisionAppDatabaseService;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 方案 B1：把公司库内旧单表 system_columns 的栏目数据，按 system_app_id 拆分迁移到应用表 system_{appId}_columns。
 *
 * - 默认 dry-run（只统计、不写入），加 --apply 才实际写入；
 * - 幂等：目标表已存在的 id 跳过，可重复执行；
 * - 保留原始 id，确保 forms 定义/实例中的 column_id 引用在应用表内仍然一致；
 * - 不删除旧表数据（迁移与回滚解耦：确认无误并切换开关后再单独清理）。
 *
 * 用法：
 *   php artisan tenant:migrate-app-columns {companyId}            # 预演，全部应用
 *   php artisan tenant:migrate-app-columns {companyId} --app=12   # 预演，仅应用 12
 *   php artisan tenant:migrate-app-columns {companyId} --apply    # 实际写入
 */
class MigrateAppColumnsCommand extends Command
{
    protected $signature = 'tenant:migrate-app-columns
        {companyId : 公司 ID（对应租户库 company_{id}）}
        {--app=* : 仅迁移指定 system_app_id，可多次传入；不传则迁移全部}
        {--apply : 实际写入（默认仅预演 dry-run）}
        {--chunk=500 : 每批拷贝行数}';

    protected $description = '将 system_columns 按 system_app_id 迁移到应用表 system_{appId}_columns（方案 B1）';

    public function handle(
        TenantConnectionManager $connections,
        AppObjectNames $names,
        ProvisionAppDatabaseService $provisioner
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
        $legacy = AppObjectNames::LEGACY_COLUMNS;

        if (! Schema::connection($conn)->hasTable($legacy)) {
            $this->warn("租户库 company_{$companyId} 不存在表 {$legacy}，无需迁移。");

            return self::SUCCESS;
        }

        $appIdsQuery = DB::connection($conn)->table($legacy)
            ->select('system_app_id')
            ->distinct();
        if ($onlyApps !== []) {
            $appIdsQuery->whereIn('system_app_id', $onlyApps);
        }
        $appIds = $appIdsQuery->pluck('system_app_id')->map(static fn ($v): int => (int) $v)->filter(static fn (int $v): bool => $v > 0)->values()->all();

        if ($appIds === []) {
            $this->info('没有需要迁移的 system_app_id。');

            return self::SUCCESS;
        }

        $this->info(($apply ? '[APPLY] ' : '[DRY-RUN] ')."company_{$companyId}：待迁移应用 ".implode(',', $appIds));

        $totalCopied = 0;
        foreach ($appIds as $appId) {
            $target = $names->perAppColumns($appId);
            $sourceCount = (int) DB::connection($conn)->table($legacy)->where('system_app_id', $appId)->count();

            if ($apply) {
                $provisioner->provisionForApp($appId);
            } elseif (! Schema::connection($conn)->hasTable($target)) {
                $this->line("  app {$appId}: 目标表 {$target} 将被创建；源行数 {$sourceCount}（预演不写入）");

                continue;
            }

            $existingIds = Schema::connection($conn)->hasTable($target)
                ? DB::connection($conn)->table($target)->pluck('id')->map(static fn ($v): int => (int) $v)->all()
                : [];
            $existingSet = array_flip($existingIds);

            $copied = 0;
            DB::connection($conn)->table($legacy)
                ->where('system_app_id', $appId)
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

            $totalCopied += $copied;
            $this->line("  app {$appId}: 源 {$sourceCount} 行，".($apply ? '已写入' : '将写入')." {$copied} 行 → {$target}");
        }

        $this->info(($apply ? '完成迁移，共写入 ' : '预演完成，预计写入 ')."{$totalCopied} 行。".($apply ? '' : ' 加 --apply 实际执行。'));

        return self::SUCCESS;
    }
}

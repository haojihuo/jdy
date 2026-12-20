<?php

namespace App\Console\Commands;

use App\Models\PlatformMenuTemplate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 将平台菜单模板中缺失的 route_key 补入各租户 company_menu_enable（只 INSERT，不 UPDATE）。
 *
 * 阶段 1：租户表 company_menu_enable 已就绪；--apply 只 INSERT 缺失 route_key。
 *
 * 用法：
 *   php artisan menu:sync-enable                         # 预览模板
 *   php artisan menu:sync-enable --company=5 --apply     # 对指定企业写入
 */
class MenuSyncEnableCommand extends Command
{
    protected $signature = 'menu:sync-enable
        {--company=* : 指定 company_id，可多次传入}
        {--apply : 实际写入租户 company_menu_enable（默认仅预览）}
        {--default-enabled=1 : 新插入行的 is_enabled 默认值（platform_operator 受众仍按规则默认 0）}';

    protected $description = '按 platform_menu_template 为租户补齐 company_menu_enable 缺失行（只 INSERT 不 UPDATE）';

    public function handle(): int
    {
        $templates = PlatformMenuTemplate::query()
            ->where('status', 1)
            ->orderByRaw('CASE WHEN parent_id IS NULL THEN id ELSE parent_id END')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'route_key', 'title', 'audience', 'menu_type', 'ui_placement']);

        if ($templates->isEmpty()) {
            $this->error('platform_menu_template 无启用数据。请先执行：');
            $this->line('  php artisan migrate');
            $this->line('  php artisan db:seed --class=Database\\Seeders\\PlatformMenuTemplateSeeder');

            return self::FAILURE;
        }

        $this->info('平台菜单模板（status=1）：'.$templates->count().' 行');
        $this->table(
            ['id', 'route_key', 'title', 'audience', 'menu_type', 'ui_placement'],
            $templates->map(static fn (PlatformMenuTemplate $row) => [
                $row->id,
                $row->route_key,
                $row->title,
                $row->audience,
                $row->menu_type,
                $row->ui_placement,
            ])->all()
        );

        $apply = (bool) $this->option('apply');
        $companyIds = array_values(array_filter(
            array_map(static fn ($id) => (int) $id, (array) $this->option('company')),
            static fn (int $id) => $id > 0
        ));

        if (! $apply) {
            $this->newLine();
            $this->comment('预览模式（未加 --apply）。阶段 1 创建 company_menu_enable 后可执行：');
            $this->line('  php artisan menu:sync-enable --company={id} --apply');

            return self::SUCCESS;
        }

        if ($companyIds === []) {
            $this->error('--apply 时必须指定至少一个 --company=');

            return self::FAILURE;
        }

        $defaultEnabled = (int) $this->option('default-enabled') === 0 ? 0 : 1;
        $insertedTotal = 0;

        foreach ($companyIds as $companyId) {
            $result = $this->syncCompany($companyId, $templates, $defaultEnabled);
            if ($result === null) {
                return self::FAILURE;
            }
            $insertedTotal += $result;
        }

        $this->info("完成：共插入 {$insertedTotal} 行 company_menu_enable");

        return self::SUCCESS;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, PlatformMenuTemplate>  $templates
     */
    private function syncCompany(int $companyId, $templates, int $defaultEnabled): ?int
    {
        $dbName = 'company_'.$companyId;
        $this->line("处理 company_id={$companyId} database={$dbName}");

        // 阶段 0：租户连接与表可能尚未就绪；用临时连接探测
        $base = config('database.connections.mysql');
        if (! is_array($base)) {
            $this->error('缺少 database.connections.mysql 配置');

            return null;
        }

        $connName = 'menu_sync_tenant_'.$companyId;
        config([
            "database.connections.{$connName}" => array_merge($base, [
                'database' => $dbName,
            ]),
        ]);
        DB::purge($connName);

        try {
            DB::connection($connName)->getPdo();
        } catch (\Throwable $e) {
            $this->error("  无法连接租户库 {$dbName}：".$e->getMessage());

            return null;
        }

        if (! Schema::connection($connName)->hasTable('company_menu_enable')) {
            $this->warn('  跳过：表 company_menu_enable 不存在（阶段 1 创建后再 --apply）');

            return 0;
        }

        $now = now();
        $inserted = 0;

        foreach ($templates as $tpl) {
            // header 类可不进侧栏 enable；仍写入便于统一管理（阶段 1 组装可过滤）
            $enabled = $tpl->audience === 'platform_operator' ? 0 : $defaultEnabled;

            $exists = DB::connection($connName)
                ->table('company_menu_enable')
                ->where('company_id', $companyId)
                ->where('route_key', $tpl->route_key)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::connection($connName)->table('company_menu_enable')->insert([
                'company_id' => $companyId,
                'route_key' => $tpl->route_key,
                'is_enabled' => $enabled,
                'updated_at' => $now,
            ]);
            $inserted++;
            $this->line("  + {$tpl->route_key} is_enabled={$enabled}");
        }

        $this->info("  company_id={$companyId} 新插入 {$inserted} 行");

        return $inserted;
    }
}

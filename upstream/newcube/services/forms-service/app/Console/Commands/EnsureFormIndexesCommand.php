<?php

namespace App\Console\Commands;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Console\Command;
use MongoDB\Driver\Manager;

/**
 * 为表单实例/子表行 Mongo 集合补齐查询索引。
 *
 * 背景：数据管理列表在 MySQL 索引表（form_instances_index）里分页，只按 _id 回查 Mongo，
 * 因此主单集合历史上没有按栏目扫描的需求，也就没建过索引。仪表盘展示态查询是第一个
 * 直接在 Mongo 上按 system_id + column_id 取整个栏目的路径，缺索引时每次都是全集合扫描。
 *
 * 目标集合靠「枚举库内实际集合 + 匹配命名规则」发现，不读 MySQL：
 * 旧命名（form_instances）与应用级命名（system_{appId}_form_instances）都认，
 * 迁移前后、以及混合状态的库都能覆盖。
 *
 * - 纯新增索引，不改文档结构、不改任何查询行为；
 * - 幂等：Mongo createIndexes 对同名同规格的索引直接忽略，可反复执行；
 * - 默认 dry-run（只报告差异、不写入），加 --apply 才实际建索引。
 *
 * 用法：
 *   php artisan tenant:ensure-form-indexes {companyId}           # 预演，报告缺什么
 *   php artisan tenant:ensure-form-indexes {companyId} --apply   # 实际建索引
 *   php artisan tenant:ensure-form-indexes {companyId} --app=15 --apply   # 只处理指定应用
 */
class EnsureFormIndexesCommand extends Command
{
    protected $signature = 'tenant:ensure-form-indexes
        {companyId : 公司 ID（对应租户库 company_{id}）}
        {--app=* : 只处理指定 system_id 的应用级集合，可多次传入；不传则处理库内全部表单集合}
        {--apply : 实际建索引（默认仅预演 dry-run）}';

    protected $description = '为表单实例/子表行 Mongo 集合创建查询索引（幂等，可重复执行）';

    public function handle(
        TenantConnectionManager $connections,
        TenantMongoWriter $mongo
    ): int {
        $companyId = (int) $this->argument('companyId');
        if ($companyId <= 0) {
            $this->error('companyId 必须为正整数');

            return self::FAILURE;
        }

        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            $this->error('mongodb 不可用（扩展未安装或 TENANT_MONGODB_ENABLED=false），无法建索引。');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $dbName = $connections->tenantMysqlDatabaseName($companyId);

        try {
            $collections = $mongo->listCollectionNames($dbName);
        } catch (\Throwable $e) {
            $this->error("无法读取 {$dbName} 的集合列表：".$e->getMessage());

            return self::FAILURE;
        }

        $targets = $this->resolveTargets($collections);

        if ($targets === []) {
            // 这里必须显式报空，否则「没找到任何集合」会被误读成「索引已齐全」
            $this->warn("{$dbName}：未发现任何表单实例集合（共 ".count($collections).' 个集合），跳过。');

            return self::SUCCESS;
        }

        $this->info(($apply ? '[APPLY] ' : '[DRY-RUN] ')."{$dbName}：匹配到 ".count($targets).' 个表单集合');

        $missingTotal = 0;
        foreach ($targets as $target) {
            $missingTotal += $this->ensureCollection($mongo, $dbName, $target, $apply);
        }

        if ($missingTotal === 0) {
            $this->info('索引齐全，无需变更。');
        } else {
            $this->info($apply
                ? "完成：共建立 {$missingTotal} 条索引。"
                : "预演完成：共缺 {$missingTotal} 条索引，加 --apply 实际建立。");
        }

        return self::SUCCESS;
    }

    /**
     * 报告并（在 apply 时）建立单个集合缺失的索引，返回缺失条数。
     *
     * @param  array{collection: string, indexes: list<array{key: array<string, int>, name: string}>}  $target
     */
    private function ensureCollection(
        TenantMongoWriter $mongo,
        string $dbName,
        array $target,
        bool $apply
    ): int {
        $collection = $target['collection'];
        $existing = $mongo->listIndexNames($dbName, $collection);
        $missing = array_values(array_filter(
            $target['indexes'],
            static fn (array $index): bool => ! in_array($index['name'], $existing, true)
        ));

        if ($missing === []) {
            $this->line("  [ok]   {$collection}");

            return 0;
        }

        $missingNames = implode(', ', array_column($missing, 'name'));
        if ($apply) {
            $mongo->createIndexes($dbName, $collection, $missing);
            $this->line("  [done] {$collection}: 已建立 {$missingNames}");
        } else {
            $this->line("  [miss] {$collection}: 缺 {$missingNames}");
        }

        return count($missing);
    }

    /**
     * 从库内实际集合里挑出表单实例/子表行集合，并配上对应索引清单。
     *
     * @param  list<string>  $collections
     * @return list<array{collection: string, indexes: list<array{key: array<string, int>, name: string}>}>
     */
    private function resolveTargets(array $collections): array
    {
        $onlyApps = array_values(array_filter(
            array_map('intval', (array) $this->option('app')),
            static fn (int $v): bool => $v > 0
        ));

        $targets = [];
        foreach ($collections as $name) {
            $kind = $this->classifyCollection($name, $onlyApps);
            if ($kind === null) {
                continue;
            }
            $targets[] = [
                'collection' => $name,
                'indexes' => $kind === 'lines' ? $this->lineIndexes() : $this->instanceIndexes(),
            ];
        }

        return $targets;
    }

    /**
     * 集合名 → 索引类型（instances / lines），不是表单集合返回 null。
     *
     * 同时认旧命名 form_instances 与应用级命名 system_{appId}_form_instances。
     * 必须先判子表行：form_instance_lines 若先过 form_instances 的规则会被误判。
     * 传了 --app 时只处理这些应用的集合，旧命名集合不属于任何应用，一并排除。
     *
     * @param  list<int>  $onlyApps
     */
    private function classifyCollection(string $name, array $onlyApps): ?string
    {
        $prefix = preg_quote((string) config('tenant.app_table_prefix', 'system_'), '/');

        foreach (['lines' => 'form_instance_lines', 'instances' => 'form_instances'] as $kind => $suffix) {
            if ($name === $suffix) {
                return $onlyApps === [] ? $kind : null;
            }
            if (preg_match('/^'.$prefix.'(\d+)_'.preg_quote($suffix, '/').'$/', $name, $matches) === 1) {
                $appId = (int) $matches[1];

                return ($onlyApps === [] || in_array($appId, $onlyApps, true)) ? $kind : null;
            }
        }

        return null;
    }

    /**
     * 主单集合索引。
     *
     * idx_form_inst_scope：仪表盘展示态查询按 system_id + column_id + status 取整个栏目的实例，
     * 默认排序为 _id 倒序，故把 _id 放在末位。这是目前唯一直接扫主单集合的查询路径。
     *
     * 注意：按表单字段排序/筛选走的是 root_values.{fieldId}，字段 ID 每张表单动态生成，
     * 无法也不应预建索引（数量无上限）；这类查询只能内存排序，已在 aggregate 上开 allowDiskUse 兜底。
     *
     * @return list<array{key: array<string, int>, name: string}>
     */
    private function instanceIndexes(): array
    {
        return [
            [
                'key' => ['system_id' => 1, 'column_id' => 1, 'status' => 1, '_id' => -1],
                'name' => 'idx_form_inst_scope',
            ],
        ];
    }

    /**
     * 子表行集合索引。
     *
     * idx_form_lines_instance：实例详情、子表行分页、仪表盘回填子表行都以 instance_id 起头，
     *   再按 subform_field_id、line_no 排序，一条复合索引全覆盖。
     * idx_form_lines_field：仪表盘的子表条件筛选与筛选项去重只按 subform_field_id 过滤，
     *   没有 instance_id 前缀，用不上上面那条，需要单独一条。
     *
     * @return list<array{key: array<string, int>, name: string}>
     */
    private function lineIndexes(): array
    {
        return [
            [
                'key' => ['instance_id' => 1, 'subform_field_id' => 1, 'line_no' => 1],
                'name' => 'idx_form_lines_instance',
            ],
            [
                'key' => ['subform_field_id' => 1],
                'name' => 'idx_form_lines_field',
            ],
        ];
    }
}

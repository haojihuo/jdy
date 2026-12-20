<?php

namespace App\Console\Commands;

use App\Domain\Workflow\ApprovalFlowService;
use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 清理审批数据（实例 / 任务 / 节点运行 / 操作日志，可选流程版本定义）。
 *
 * 背景：早期普通表单栏目只要配了审批流就会启流，留下一批本不该存在的审批记录。
 * 收紧为「只有流程表单栏目才启流」后，用本命令清掉这批历史数据。
 *
 * 只删审批侧记录，表单数据本身不受影响（已提交的表单仍是已提交）。
 * 默认只统计不删除，必须显式 --force 才真正执行。
 */
class ApprovalPurgeCommand extends Command
{
    private const SCOPE_ALL = 'all';

    private const SCOPE_LEGACY = 'legacy';

    private const NODE_TYPE_FLOW_FORM = 'flow_form';

    /** whereIn / whereNotIn 的分批大小，避免单条 SQL 参数过多 */
    private const CHUNK = 500;

    protected $signature = 'approval:purge
        {--company= : 租户公司 id（必填）}
        {--system=* : 只处理指定系统 id；缺省时扫描该租户库下所有存在审批数据的系统}
        {--scope=all : all=该系统全部审批数据；legacy=只清非流程表单栏目产生的数据}
        {--with-flows : 一并删除审批流版本定义（默认保留，只删运行时数据）}
        {--force : 真正执行删除；不加该参数只统计不删除}';

    protected $description = '清理审批运行时数据（默认干跑，--force 才实际删除）';

    public function handle(TenantConnectionManager $connections): int
    {
        $companyId = (int) $this->option('company');
        if ($companyId <= 0) {
            $this->error('必须指定 --company=<租户公司 id>');

            return self::FAILURE;
        }

        $scope = (string) $this->option('scope');
        if (! in_array($scope, [self::SCOPE_ALL, self::SCOPE_LEGACY], true)) {
            $this->error('--scope 只能是 all 或 legacy');

            return self::FAILURE;
        }

        $withFlows = (bool) $this->option('with-flows');
        $force = (bool) $this->option('force');

        $connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $connections->tenantMysqlDatabaseName($companyId);

        try {
            $systemIds = $this->resolveSystemIds($conn, $dbName);
        } catch (QueryException $e) {
            $this->error("无法访问租户库 {$dbName}：".$e->getMessage());

            return self::FAILURE;
        }

        if ($systemIds === []) {
            $this->info("租户库 {$dbName} 下没有找到任何审批运行时表，无需清理。");

            return self::SUCCESS;
        }

        $this->line("租户库：{$dbName}｜范围：{$scope}｜流程定义：".($withFlows ? '一并删除' : '保留'));
        $this->newLine();

        $rows = [];
        $plans = [];
        foreach ($systemIds as $systemId) {
            $plan = $this->buildPlan($conn, $systemId, $scope, $withFlows);
            if ($plan === null) {
                $this->warn("系统 {$systemId}：找不到栏目表，无法判定哪些栏目是流程表单，已跳过。");

                continue;
            }
            if ($plan['instance_ids'] === [] && $plan['flow_ids'] === []) {
                continue;
            }

            $plans[$systemId] = $plan;
            $rows[] = [
                $systemId,
                count($plan['instance_ids']),
                $plan['counts']['tasks'],
                $plan['counts']['node_runs'],
                $plan['counts']['actions'],
                $withFlows ? count($plan['flow_ids']) : '-',
            ];
        }

        if ($plans === []) {
            $this->info('没有需要清理的审批数据。');

            return self::SUCCESS;
        }

        $this->table(['系统', '实例', '任务', '节点运行', '操作日志', '流程版本'], $rows);

        if (! $force) {
            $this->newLine();
            $this->warn('以上为干跑结果，未删除任何数据。确认无误后加 --force 重新执行。');

            return self::SUCCESS;
        }

        foreach ($plans as $systemId => $plan) {
            $this->purgeSystem($conn, $systemId, $plan);
            $this->info("系统 {$systemId}：已清理。");
        }

        $this->newLine();
        $this->info('清理完成。表单数据未受影响，仅审批记录被删除。');

        return self::SUCCESS;
    }

    /**
     * 未显式指定 --system 时，从租户库表名反推出所有建过审批运行时表的系统。
     *
     * @return list<int>
     */
    private function resolveSystemIds(string $conn, string $dbName): array
    {
        $explicit = array_values(array_filter(
            array_map('intval', (array) $this->option('system')),
            static fn (int $id): bool => $id > 0
        ));
        if ($explicit !== []) {
            return $explicit;
        }

        $prefix = ApprovalRuntimeSchema::tablePrefix();
        $rows = DB::connection($conn)->select(
            'select TABLE_NAME as name from information_schema.TABLES where TABLE_SCHEMA = ? and TABLE_NAME like ?',
            [$dbName, $prefix.'%_approval_instances']
        );

        $ids = [];
        $pattern = '/^'.preg_quote($prefix, '/').'(\d+)_approval_instances$/';
        foreach ($rows as $row) {
            if (preg_match($pattern, (string) ($row->name ?? ''), $m) === 1) {
                $ids[] = (int) $m[1];
            }
        }

        sort($ids);

        return $ids;
    }

    /**
     * 统计某系统下待清理的数据；栏目表缺失导致无法判定 legacy 范围时返回 null。
     *
     * @return array{instance_ids: list<int>, flow_ids: list<int>, counts: array{tasks: int, node_runs: int, actions: int}}|null
     */
    private function buildPlan(string $conn, int $systemId, string $scope, bool $withFlows): ?array
    {
        $flowFormColumnIds = null;
        if ($scope === self::SCOPE_LEGACY) {
            $flowFormColumnIds = $this->flowFormColumnIds($conn, $systemId);
            if ($flowFormColumnIds === null) {
                return null;
            }
        }

        $instanceIds = $this->collectIds(
            $conn,
            ApprovalRuntimeSchema::instancesTable($systemId),
            $flowFormColumnIds
        );

        $flowIds = $withFlows
            ? $this->collectIds($conn, ApprovalFlowService::flowsTable($systemId), $flowFormColumnIds)
            : [];

        return [
            'instance_ids' => $instanceIds,
            'flow_ids' => $flowIds,
            'counts' => [
                'tasks' => $this->countByInstance($conn, ApprovalRuntimeSchema::tasksTable($systemId), $instanceIds),
                'node_runs' => $this->countByInstance($conn, ApprovalRuntimeSchema::nodeRunsTable($systemId), $instanceIds),
                'actions' => $this->countByInstance($conn, ApprovalRuntimeSchema::actionsTable($systemId), $instanceIds),
            ],
        ];
    }

    /**
     * 取表内待删除的主键。$flowFormColumnIds 为 null 表示全量，否则只取非流程表单栏目的行。
     *
     * @param  list<int>|null  $flowFormColumnIds
     * @return list<int>
     */
    private function collectIds(string $conn, string $table, ?array $flowFormColumnIds): array
    {
        if (! Schema::connection($conn)->hasTable($table)) {
            return [];
        }

        $q = DB::connection($conn)->table($table);
        if ($flowFormColumnIds !== null) {
            // 空数组时 whereNotIn 恒真，即「没有任何流程表单栏目」→ 全部都算历史数据，符合预期
            $q->whereNotIn('column_id', $flowFormColumnIds);
        }

        return $q->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    /**
     * 该系统下 node_type=flow_form 的栏目 id；栏目表不存在时返回 null。
     *
     * @return list<int>|null
     */
    private function flowFormColumnIds(string $conn, int $systemId): ?array
    {
        $table = ApprovalRuntimeSchema::tablePrefix().$systemId.'_columns';
        if (! Schema::connection($conn)->hasTable($table)) {
            return null;
        }

        return DB::connection($conn)->table($table)
            ->where('node_type', self::NODE_TYPE_FLOW_FORM)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @param  list<int>  $instanceIds
     */
    private function countByInstance(string $conn, string $table, array $instanceIds): int
    {
        if ($instanceIds === [] || ! Schema::connection($conn)->hasTable($table)) {
            return 0;
        }

        $total = 0;
        foreach (array_chunk($instanceIds, self::CHUNK) as $chunk) {
            $total += DB::connection($conn)->table($table)->whereIn('instance_id', $chunk)->count();
        }

        return $total;
    }

    /**
     * @param  array{instance_ids: list<int>, flow_ids: list<int>, counts: array<string, int>}  $plan
     */
    private function purgeSystem(string $conn, int $systemId, array $plan): void
    {
        DB::connection($conn)->transaction(function () use ($conn, $systemId, $plan): void {
            // 先删子表再删实例，避免中途失败时留下孤儿任务
            foreach (array_chunk($plan['instance_ids'], self::CHUNK) as $chunk) {
                $this->deleteWhereIn($conn, ApprovalRuntimeSchema::actionsTable($systemId), 'instance_id', $chunk);
                $this->deleteWhereIn($conn, ApprovalRuntimeSchema::nodeRunsTable($systemId), 'instance_id', $chunk);
                $this->deleteWhereIn($conn, ApprovalRuntimeSchema::tasksTable($systemId), 'instance_id', $chunk);
                $this->deleteWhereIn($conn, ApprovalRuntimeSchema::instancesTable($systemId), 'id', $chunk);
            }

            foreach (array_chunk($plan['flow_ids'], self::CHUNK) as $chunk) {
                $this->deleteWhereIn($conn, ApprovalFlowService::flowsTable($systemId), 'id', $chunk);
            }
        });
    }

    /**
     * @param  list<int>  $values
     */
    private function deleteWhereIn(string $conn, string $table, string $column, array $values): void
    {
        if ($values === [] || ! Schema::connection($conn)->hasTable($table)) {
            return;
        }

        DB::connection($conn)->table($table)->whereIn($column, $values)->delete();
    }
}

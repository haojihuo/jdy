<?php

namespace App\Domain\Workflow;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 审批流模板存储（租户库）。
 *
 * - 一个栏目（column_id）可有多个版本；每个版本一行。
 * - status：draft=设计中 / active=启用中 / history=历史；每个栏目至多一个 active。
 * - 流程结构存 MySQL JSON 列；表名按 system_id 分表，首次使用时懒建表（与表单设计器定义一致）。
 */
class ApprovalFlowService
{
    use \App\Jdy2\ActiveFlowSaveCheck; // jdy2-xe: an active version is checked like enabling

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_HISTORY = 'history';

    /**
     * 未完结的实例状态。这些实例仍会按发起时的流程快照继续流转，
     * 删除其所属版本会让流程失去定义参照（审批详情、版本追溯都会断链）。
     */
    private const UNFINISHED_INSTANCE_STATUSES = ['running', 'paused'];

    public function __construct(
        private readonly TenantConnectionManager $connections
    ) {}

    /**
     * 列出某栏目的全部版本（不含 flow_json，按版本号倒序）。
     *
     * 附带 running_instance_count，供前端在有未完结审批时禁用删除。
     */
    public function listVersions(int $companyId, int $systemId, int $columnId): array
    {
        return $this->withTenant($companyId, $systemId, function (string $conn, string $table) use ($systemId, $columnId): array {
            $rows = DB::connection($conn)->table($table)
                ->where('system_id', $systemId)
                ->where('column_id', $columnId)
                ->orderByDesc('version')
                ->get();

            $ids = $rows->map(static fn ($r) => (int) $r->id)->all();
            $counts = $this->unfinishedInstanceCounts($conn, $systemId, $ids);

            return $rows->map(function ($r) use ($counts): array {
                $data = $this->mapRow($r, false);
                $data['running_instance_count'] = $counts[(int) $r->id] ?? 0;

                return $data;
            })->all();
        });
    }

    /**
     * 取单个版本详情（含 flow_json）。
     */
    public function getVersion(int $companyId, int $systemId, int $id): ?array
    {
        return $this->withTenant($companyId, $systemId, function (string $conn, string $table) use ($systemId, $id): ?array {
            $row = DB::connection($conn)->table($table)
                ->where('system_id', $systemId)
                ->where('id', $id)
                ->first();

            return $row ? $this->mapRow($row, true) : null;
        });
    }

    /**
     * 取某栏目当前应打开的版本：优先启用中，其次设计中，再次最新版本。
     *
     * 打开栏目审批流时默认展示正在生效的版本；尚未启用过时回退到设计中/最新版本。
     */
    public function getCurrentVersion(int $companyId, int $systemId, int $columnId): ?array
    {
        return $this->withTenant($companyId, $systemId, function (string $conn, string $table) use ($systemId, $columnId): ?array {
            $base = fn () => DB::connection($conn)->table($table)
                ->where('system_id', $systemId)
                ->where('column_id', $columnId);

            $row = (clone $base())->where('status', self::STATUS_ACTIVE)->first()
                ?: (clone $base())->where('status', self::STATUS_DRAFT)->orderByDesc('version')->first()
                ?: (clone $base())->orderByDesc('version')->first();

            return $row ? $this->mapRow($row, true) : null;
        });
    }

    /**
     * 保存流程结构。
     *
     * - 指定 $id：更新该版本的流程结构。
     * - 未指定：更新该栏目现有的设计中版本；没有则新建版本（version = max+1）。
     */
    public function save(int $companyId, int $userId, int $systemId, int $columnId, array $flow, ?int $id = null): array
    {
        return $this->withTenant($companyId, $systemId, function (string $conn, string $table) use ($systemId, $columnId, $flow, $id, $userId): array {
            $jdy2Errors = \App\Jdy2\FlowNodeKinds::treeConfigErrors(is_array($flow['nodes'] ?? null) ? $flow['nodes'] : []); // jdy2-r4: save check
            if ($jdy2Errors !== []) {
                throw new \InvalidArgumentException('无法保存：'.implode('；', $jdy2Errors));
            }
            $nodeCount = $this->countNodes($flow['nodes'] ?? []);
            $payload = [
                'flow_json' => json_encode($flow, JSON_UNESCAPED_UNICODE),
                'node_count' => $nodeCount,
                'updated_at' => now(),
            ];

            $target = null;
            if ($id !== null && $id > 0) {
                $target = DB::connection($conn)->table($table)
                    ->where('system_id', $systemId)->where('id', $id)->first();
                if (! $target) {
                    throw new \InvalidArgumentException('approval flow version not found');
                }
            } else {
                $target = DB::connection($conn)->table($table)
                    ->where('system_id', $systemId)
                    ->where('column_id', $columnId)
                    ->where('status', self::STATUS_DRAFT)
                    ->orderByDesc('version')
                    ->first();
            }

            if ($target) {
                $this->jdy2SaveInto($conn, $table, $systemId, $columnId, (int) $target->id, $payload); // jdy2-xe: save into version
                $rowId = (int) $target->id;
            } else {
                $nextVersion = $this->nextVersion($conn, $table, $systemId, $columnId);
                $rowId = (int) DB::connection($conn)->table($table)->insertGetId($payload + [
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                    'version' => $nextVersion,
                    'status' => self::STATUS_DRAFT,
                    'created_by' => $userId,
                    'created_at' => now(),
                ]);
            }

            $row = DB::connection($conn)->table($table)->where('id', $rowId)->first();

            return $this->mapRow($row, true);
        });
    }

    /**
     * 新增版本（可从指定版本复制流程结构），状态为设计中。
     */
    public function createVersion(int $companyId, int $userId, int $systemId, int $columnId, ?int $copyFromId = null): array
    {
        return $this->withTenant($companyId, $systemId, function (string $conn, string $table) use ($systemId, $columnId, $copyFromId, $userId): array {
            $flowJson = json_encode(['nodes' => []], JSON_UNESCAPED_UNICODE);
            $nodeCount = 0;

            if ($copyFromId !== null && $copyFromId > 0) {
                $src = DB::connection($conn)->table($table)
                    ->where('system_id', $systemId)->where('id', $copyFromId)->first();
                if (! $src) {
                    throw new \InvalidArgumentException('source version not found');
                }
                $flowJson = (string) $src->flow_json;
                $nodeCount = (int) $src->node_count;
            }

            $nextVersion = $this->nextVersion($conn, $table, $systemId, $columnId);
            $rowId = (int) DB::connection($conn)->table($table)->insertGetId([
                'system_id' => $systemId,
                'column_id' => $columnId,
                'version' => $nextVersion,
                'status' => self::STATUS_DRAFT,
                'flow_json' => $flowJson,
                'node_count' => $nodeCount,
                'created_by' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $row = DB::connection($conn)->table($table)->where('id', $rowId)->first();

            return $this->mapRow($row, true);
        });
    }

    /**
     * 启用指定版本：同栏目原 active 降为 history，本版本置为 active。
     */
    public function enable(int $companyId, int $userId, int $systemId, int $id): array
    {
        return $this->withTenant($companyId, $systemId, function (string $conn, string $table) use ($systemId, $id, $userId): array {
            return DB::connection($conn)->transaction(function () use ($conn, $table, $systemId, $id, $userId): array {
                $row = DB::connection($conn)->table($table)
                    ->where('system_id', $systemId)->where('id', $id)
                    ->lockForUpdate()->first();
                if (! $row) {
                    throw new \InvalidArgumentException('approval flow version not found');
                }

                $this->assertPublishable($row);

                // 同栏目原启用版本降为历史
                DB::connection($conn)->table($table)
                    ->where('system_id', $systemId)
                    ->where('column_id', $row->column_id)
                    ->where('status', self::STATUS_ACTIVE)
                    ->update(['status' => self::STATUS_HISTORY]); // jdy2-audit: R3-06 demote keeps updated_at

                DB::connection($conn)->table($table)->where('id', $id)->update([
                    'status' => self::STATUS_ACTIVE,
                    'published_by' => $userId,
                    'published_at' => now(),
                    'updated_at' => now(),
                ]);

                $fresh = DB::connection($conn)->table($table)->where('id', $id)->first();

                return $this->mapRow($fresh, true);
            });
        });
    }

    /**
     * 删除指定版本。
     *
     * 两条保护：启用中的版本不可删除（需先启用其它版本）；
     * 版本下仍有未完结实例时不可删除（等审批走完再删）。
     */
    public function deleteVersion(int $companyId, int $systemId, int $id): void
    {
        $this->withTenant($companyId, $systemId, function (string $conn, string $table) use ($systemId, $id): void {
            $row = DB::connection($conn)->table($table)
                ->where('system_id', $systemId)->where('id', $id)->first();
            if (! $row) {
                throw new \InvalidArgumentException('approval flow version not found');
            }
            if ((string) $row->status === self::STATUS_ACTIVE) {
                throw new \InvalidArgumentException('启用中的版本不可删除，请先启用其它版本');
            }

            $unfinished = $this->unfinishedInstanceCounts($conn, $systemId, [$id])[$id] ?? 0;
            if ($unfinished > 0) {
                throw new \InvalidArgumentException(
                    "该版本下还有 {$unfinished} 条审批未完结，删除后这些审批将无法追溯流程定义；请等审批结束后再删除"
                );
            }

            DB::connection($conn)->table($table)->where('id', $id)->delete();
        });
    }

    // ---------------- 内部工具 ----------------

    /**
     * 统计各流程版本下未完结的审批实例数。
     *
     * @param  array<int, int>  $versionIds
     * @return array<int, int> 版本 id => 未完结实例数（无未完结的版本不出现在结果里）
     */
    private function unfinishedInstanceCounts(string $conn, int $systemId, array $versionIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($v) => (int) $v, $versionIds),
            static fn (int $v) => $v > 0
        )));
        if ($ids === []) {
            return [];
        }

        // 该系统从未发起过审批时运行时表尚未懒建，等同于没有未完结实例
        $instances = ApprovalRuntimeSchema::instancesTable($systemId);
        if (! Schema::connection($conn)->hasTable($instances)) {
            return [];
        }

        $rows = DB::connection($conn)->table($instances)
            ->selectRaw('flow_version_id, COUNT(*) AS total')
            ->whereIn('flow_version_id', $ids)
            ->whereIn('status', self::UNFINISHED_INSTANCE_STATUSES)
            ->groupBy('flow_version_id')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row->flow_version_id] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * 统一处理：租户校验 + 连接配置 + 懒建表 + 释放连接。
     */
    private function withTenant(int $companyId, int $systemId, \Closure $fn): mixed
    {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }
        if ($companyId <= 0) {
            throw new \InvalidArgumentException('company_id is required');
        }
        if ($systemId <= 0) {
            throw new \InvalidArgumentException('system_id is required');
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $table = $this->tableName($systemId);

        try {
            $this->ensureTable($conn, $table, $systemId);

            return $fn($conn, $table);
        } finally {
            DB::purge($conn);
        }
    }

    /** 表名：{前缀}{systemId}_approval_flows，与表单定义按系统分表一致。 */
    public static function flowsTable(int $systemId): string
    {
        $prefix = (string) config('tenant.app_table_prefix', 'system_');

        return $prefix.$systemId.'_approval_flows';
    }

    private function tableName(int $systemId): string
    {
        return self::flowsTable($systemId);
    }

    private function nextVersion(string $conn, string $table, int $systemId, int $columnId): int
    {
        $max = DB::connection($conn)->table($table)
            ->where('system_id', $systemId)
            ->where('column_id', $columnId)
            ->max('version');

        return ((int) $max) + 1;
    }

    /**
     * 启用前的可用性校验。
     *
     * 运行时解析不出审批人的节点会按 emptyPolicy 直接放行，所以一个「没配审批人」
     * 的流程上线后表现为审批秒过，事后极难察觉。把这类问题挡在启用这一步。
     */
    private function assertPublishable(object $row): void
    {
        $flow = json_decode((string) ($row->flow_json ?? ''), true);
        $nodes = is_array($flow['nodes'] ?? null) ? $flow['nodes'] : [];

        if ($nodes === []) {
            throw new \InvalidArgumentException('流程还没有任何节点，请先添加审批节点并保存后再启用');
        }

        $this->jdy2AssertFlowShape($nodes); // jdy2-xe: flow shape
        $errors = $this->collectNodeErrors($nodes);
        if ($errors !== []) {
            throw new \InvalidArgumentException('无法启用：'.implode('；', $errors));
        }
    }

    /**
     * 递归收集审批节点的配置问题（条件分支的子链一并检查）。
     *
     * @param  array<int, mixed>  $nodes
     * @return list<string>
     */
    private function collectNodeErrors(array $nodes): array
    {
        $errors = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $type = (string) ($node['type'] ?? '');

            if ($type === 'approval') { // jdy2-r4: node kinds check
                array_push($errors, ...\App\Jdy2\FlowNodeKinds::enableErrors($node));
            }
            if ($type === 'approval') {
                $reason = $this->approverConfigError($node['approver'] ?? null);
                if ($reason !== null) {
                    $name = trim((string) ($node['name'] ?? ''));
                    $errors[] = '节点「'.($name !== '' ? $name : '未命名节点').'」'.$reason;
                }

                continue;
            }

            if ($type === 'condition' && is_array($node['branches'] ?? null)) {
                array_push($errors, ...\App\Jdy2\BranchCoverage::enableErrors($node)); // jdy2-p4: branch coverage
                foreach ($node['branches'] as $branch) {
                    if (is_array($branch) && is_array($branch['children'] ?? null)) {
                        $errors = array_merge($errors, $this->collectNodeErrors($branch['children']));
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * 审批人来源可用时返回 null，否则返回不可用的原因。
     *
     * 只认 ApproverResolver 真正实现的来源：其余来源解析结果恒为空，放行等于让节点在运行时被跳过。
     * 部门负责人是否真的配了人属于运行时数据，这里只校验层级填了值。
     */
    private function approverConfigError(mixed $approver): ?string
    {
        if (! is_array($approver)) {
            return '还没有配置审批人';
        }

        return match ((string) ($approver['mode'] ?? '')) {
            'member' => is_array($approver['members'] ?? null) && $approver['members'] !== []
                ? null
                : '还没有选择审批成员',
            'memberField' => trim((string) ($approver['memberFieldId'] ?? '')) !== ''
                ? null
                : '还没有选择成员字段',
            'initiator' => null,
            'deptLeader' => (int) ($approver['deptLeaderLevel'] ?? 0) > 0
                ? null
                : '还没有选择部门负责人的层级',
            'subordinates', 'deptMembers' => \App\Jdy2\DownwardApprovers::configError($approver), // jdy2-r4: downward check
            'role' => '所选的审批人来源暂不支持，请改用「指定成员 / 成员字段 / 发起人本人 / 部门负责人」',
            default => '还没有配置审批人',
        };
    }

    /** 递归统计节点数（条件分支的子链一并计入）。 */
    private function countNodes(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $count++;
            if (($node['type'] ?? '') === 'condition' && is_array($node['branches'] ?? null)) {
                foreach ($node['branches'] as $branch) {
                    if (is_array($branch) && is_array($branch['children'] ?? null)) {
                        $count += $this->countNodes($branch['children']);
                    }
                }
            }
        }

        return $count;
    }

    private function mapRow(object $row, bool $withFlow): array
    {
        $data = [
            'id' => (int) $row->id,
            'system_id' => (int) $row->system_id,
            'column_id' => (int) $row->column_id,
            'version' => (int) $row->version,
            'status' => (string) $row->status,
            'node_count' => (int) $row->node_count,
            'created_by' => (int) $row->created_by,
            'published_by' => $row->published_by !== null ? (int) $row->published_by : null,
            'published_at' => $row->published_at,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];

        if ($withFlow) {
            $decoded = json_decode((string) $row->flow_json, true);
            $data['flow'] = is_array($decoded) ? $decoded : ['nodes' => []];
        }

        return $data;
    }

    private function ensureTable(string $conn, string $table, int $systemId): void
    {
        if (Schema::connection($conn)->hasTable($table)) {
            return;
        }

        $s = (string) $systemId;
        Schema::connection($conn)->create($table, function (Blueprint $t) use ($s): void {
            $t->id();
            $t->unsignedInteger('system_id');
            $t->unsignedInteger('column_id');
            $t->unsignedInteger('version')->default(1);
            $t->string('status', 32)->default(self::STATUS_DRAFT);
            $t->json('flow_json');
            $t->unsignedInteger('node_count')->default(0);
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('published_by')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->unique(['column_id', 'version'], 'uk_af_col_ver_'.$s);
            $t->index(['system_id', 'column_id', 'status'], 'idx_af_sys_col_st_'.$s);
        });
    }
}

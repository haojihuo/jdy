<?php

namespace App\Domain\SystemColumns;

use App\Models\Tenant\SystemApp;
use App\Models\Tenant\SystemColumn;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 系统应用栏目领域服务（统一管理分组与真实栏目）。
 *
 * 设计要点：
 * - parent_id + sort_no 表达树关系；sort_no 使用「中点法」减少全量重排；
 * - 真实栏目（form/dashboard/aggregate/...）在创建后写入 code=col_{id}，分组 code 为 NULL；
 * - 重命名/移动接口接收 version，做行级乐观锁；
 * - 删除策略：非空分组不允许直接删，由调用方传 cascade=true 才级联软删。
 */
class SystemColumnService
{
    private const SORT_STEP = 1000.0;

    private const MIN_GAP = 0.0001;

    public function __construct(
        private readonly AppObjectNames $appObjectNames
    ) {}

    /**
     * 方案 B1：返回绑定到「正确栏目表」的模型实例。
     *
     * - 开关关闭：使用模型默认表 system_columns（旧单表多应用，行为不变）；
     * - 开关开启：按应用 system_id 切到 system_{appId}_columns。
     *
     * 注意：Eloquent 的 newInstance() 会把源模型的 getTable() 传递给 hydrate 出来的实例，
     * 因此用该实例发起的查询、创建、读取行都会落到同一张表，save()/delete()/restore() 一致。
     */
    private function model(int $systemAppId): SystemColumn
    {
        $model = new SystemColumn;
        if ($this->appObjectNames->appDbEnabled()) {
            // 开关开启：必须显式提供 system_app_id，否则禁止回退默认表，避免写错表。
            if ($systemAppId <= 0) {
                throw new \InvalidArgumentException('system_app_id is required when per-app isolation is enabled');
            }
            $model->setTable($this->appObjectNames->columns($systemAppId));
        }

        return $model;
    }

    /**
     * 返回绑定到正确栏目表的查询构造器。appId<=0 或开关关闭时回退默认表。
     */
    private function q(int $systemAppId): Builder
    {
        return $this->model($systemAppId)->newQuery();
    }

    /**
     * 是否存在未软删除的栏目节点（含分组）。
     */
    public function hasAnyColumns(int $systemAppId): bool
    {
        if ($systemAppId <= 0) {
            return false;
        }

        return $this->q($systemAppId)
            ->where('system_app_id', $systemAppId)
            ->exists();
    }

    /**
     * 该系统下是否存在未删除的表单业务数据（draft/submitted）。
     * 表不存在时视为无数据。
     */
    public function hasAnyFormInstanceData(int $systemAppId): bool
    {
        if ($systemAppId <= 0) {
            return false;
        }

        $table = $this->appObjectNames->formInstancesIndex($systemAppId);
        $connection = TenantConnectionManager::MYSQL_CONNECTION;

        if (! Schema::connection($connection)->hasTable($table)) {
            return false;
        }

        return DB::connection($connection)
            ->table($table)
            ->where('system_id', $systemAppId)
            ->where('status', '!=', 'deleted')
            ->exists();
    }

    /**
     * 物理删除某系统下全部栏目（含已软删），用于系统删除且无业务数据时清理。
     */
    public function forceDeleteAllForApp(int $systemAppId): int
    {
        if ($systemAppId <= 0) {
            return 0;
        }

        return $this->q($systemAppId)
            ->withTrashed()
            ->where('system_app_id', $systemAppId)
            ->forceDelete();
    }

    /**
     * 删除整个系统前，取得其中表单栏目 ID，供推送任务停用回调使用。
     *
     * @return list<int>
     */
    public function formColumnIdsForApp(int $systemAppId): array
    {
        if ($systemAppId <= 0) {
            return [];
        }

        return $this->q($systemAppId)
            ->withTrashed()
            ->where('system_app_id', $systemAppId)
            ->whereIn('node_type', ['form', 'flow_form'])
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * 拉取整树（已排除软删除）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function tree(int $systemAppId): array
    {
        $all = $this->listFlat($systemAppId);

        return $this->buildTree($all);
    }

    /**
     * 按可见栏目 ID 裁剪树：保留命中叶子及其祖先分组，丢弃空分组与未授权叶子。
     *
     * @param  list<int>  $visibleColumnIds
     * @return array<int, array<string, mixed>>
     */
    public function treeKeepingColumnIds(int $systemAppId, array $visibleColumnIds): array
    {
        $visibleSet = [];
        foreach ($visibleColumnIds as $id) {
            $cid = (int) $id;
            if ($cid > 0) {
                $visibleSet[$cid] = true;
            }
        }
        if ($visibleSet === []) {
            return [];
        }

        $all = $this->listFlat($systemAppId);
        $byId = [];
        foreach ($all as $row) {
            $byId[(int) $row['id']] = $row;
        }

        $keep = [];
        foreach ($all as $row) {
            $id = (int) $row['id'];
            $nodeType = (string) ($row['node_type'] ?? '');
            if ($nodeType === SystemColumn::TYPE_GROUP) {
                continue;
            }
            if (! isset($visibleSet[$id])) {
                continue;
            }

            $keep[$id] = $row;
            $parentId = $row['parent_id'] ?? null;
            while ($parentId !== null && (int) $parentId > 0) {
                $pid = (int) $parentId;
                if (isset($keep[$pid])) {
                    break;
                }
                if (! isset($byId[$pid])) {
                    break;
                }
                $keep[$pid] = $byId[$pid];
                $parentId = $byId[$pid]['parent_id'] ?? null;
            }
        }

        if ($keep === []) {
            return [];
        }

        // 保持与 listFlat 一致的排序，避免 buildTree 同级乱序
        $keptRows = array_values(array_filter(
            $all,
            static fn (array $row): bool => isset($keep[(int) $row['id']])
        ));

        return $this->buildTree($keptRows);
    }

    /**
     * 扁平列表（按 parent_id, sort_no 升序）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function listFlat(int $systemAppId): array
    {
        /** @var Collection<int, SystemColumn> $rows */
        $rows = $this->q($systemAppId)
            ->where('system_app_id', $systemAppId)
            ->orderBy('parent_id')
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get();

        return $rows->map(fn (SystemColumn $r) => $this->toArray($r))->all();
    }

    /**
     * 创建节点（分组或真实栏目）。
     *
     * 当 client_node_id 命中已有记录时直接返回该记录（幂等）。
     *
     * @param  array{node_type:string,name?:string|null,parent_id?:int|null,client_node_id?:string|null}  $data
     */
    public function create(int $systemAppId, array $data, int $userId): SystemColumn
    {
        $this->assertSystemAppExists($systemAppId);

        $nodeType = $data['node_type'];
        $parentId = isset($data['parent_id']) && (int) $data['parent_id'] > 0 ? (int) $data['parent_id'] : null;
        $clientNodeId = isset($data['client_node_id']) ? (string) $data['client_node_id'] : null;

        if ($parentId !== null) {
            $this->assertParentValid($systemAppId, $parentId);
        }

        if ($clientNodeId !== null && $clientNodeId !== '') {
            $existing = $this->q($systemAppId)
                ->where('system_app_id', $systemAppId)
                ->where('client_node_id', $clientNodeId)
                ->first();
            if ($existing instanceof SystemColumn) {
                return $existing;
            }
        }

        $name = $this->resolveDefaultName(
            $systemAppId,
            $parentId,
            $nodeType,
            isset($data['name']) ? trim((string) $data['name']) : ''
        );

        $sortNo = $this->nextSortNo($systemAppId, $parentId);

        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use (
            $systemAppId,
            $parentId,
            $nodeType,
            $name,
            $sortNo,
            $clientNodeId,
            $userId
        ): SystemColumn {
            /** @var SystemColumn $row */
            $row = $this->q($systemAppId)->create([
                'system_app_id' => $systemAppId,
                'parent_id' => $parentId,
                'node_type' => $nodeType,
                'name' => $name,
                'sort_no' => $sortNo,
                'status' => SystemColumn::STATUS_DRAFT,
                'client_node_id' => $clientNodeId !== '' ? $clientNodeId : null,
                'created_by_user_id' => $userId,
                'updated_by_user_id' => $userId,
                'version' => 1,
            ]);

            if (SystemColumn::isRealColumn($nodeType)) {
                $row->forceFill(['code' => 'col_'.$row->id])->save();
            }

            return $row->fresh() ?? $row;
        });
    }

    /**
     * 重命名（带乐观锁）。
     */
    public function rename(int $id, string $name, ?int $expectedVersion, int $userId, int $systemAppId = 0): SystemColumn
    {
        $name = trim($name);
        if ($name === '') {
            throw new \InvalidArgumentException('name is required');
        }

        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use (
            $id,
            $name,
            $expectedVersion,
            $userId,
            $systemAppId
        ): SystemColumn {
            $row = $this->lockForUpdate($id, $systemAppId);
            $this->assertVersion($row, $expectedVersion);

            $row->name = $name;
            $row->status = SystemColumn::STATUS_ACTIVE;
            $row->updated_by_user_id = $userId;
            $row->version = (int) $row->version + 1;
            $row->save();

            return $row->fresh() ?? $row;
        });
    }

    /**
     * 移动节点（含跨父移动与排序）。
     *
     * 使用 prev_id / next_id 表达「相对位置」，服务端计算 sort_no：
     * - 仅有 prev：sort_no = prev.sort_no + STEP；
     * - 仅有 next：sort_no = next.sort_no - STEP；
     * - 两者都给：sort_no = (prev + next) / 2；
     * - 都没给：放到末尾。
     */
    public function move(
        int $id,
        ?int $parentId,
        ?int $prevId,
        ?int $nextId,
        ?int $expectedVersion,
        int $userId,
        int $systemAppId = 0
    ): SystemColumn {
        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use (
            $id,
            $parentId,
            $prevId,
            $nextId,
            $expectedVersion,
            $userId,
            $systemAppId
        ): SystemColumn {
            $row = $this->lockForUpdate($id, $systemAppId);
            $this->assertVersion($row, $expectedVersion);

            $targetParentId = $parentId !== null && $parentId > 0 ? $parentId : null;
            if ($targetParentId !== null) {
                $this->assertParentValid($row->system_app_id, $targetParentId, $row->id);
            }

            $sortNo = $this->computeSortNo(
                $row->system_app_id,
                $targetParentId,
                $prevId,
                $nextId,
                $row->id
            );

            $row->parent_id = $targetParentId;
            $row->sort_no = $sortNo;
            $row->updated_by_user_id = $userId;
            $row->version = (int) $row->version + 1;
            $row->save();

            return $row->fresh() ?? $row;
        });
    }

    /**
     * 软删除。非空分组默认不允许；cascade=true 时级联软删整棵子树。
     */
    public function softDelete(int $id, bool $cascade, int $userId, int $systemAppId = 0): SystemColumn
    {
        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use (
            $id,
            $cascade,
            $userId,
            $systemAppId
        ): SystemColumn {
            $row = $this->lockForUpdate($id, $systemAppId);

            $hasChildren = $this->q((int) $row->system_app_id)
                ->where('system_app_id', $row->system_app_id)
                ->where('parent_id', $row->id)
                ->exists();

            if ($hasChildren && ! $cascade) {
                throw new SystemColumnDeletionBlockedException('non-empty group requires cascade=true');
            }

            $deletedColumnIds = [(int) $row->id];
            $deletedFormColumnIds = in_array((string) $row->node_type, ['form', 'flow_form'], true)
                ? [(int) $row->id]
                : [];
            if ($hasChildren) {
                $deletedColumnIds = array_merge($deletedColumnIds, $this->collectDescendantIds($row->system_app_id, $row->id));
                $descendantFormIds = $this->q((int) $row->system_app_id)
                    ->whereIn('id', array_slice($deletedColumnIds, 1))
                    ->whereIn('node_type', ['form', 'flow_form'])
                    ->pluck('id')
                    ->all();
                $deletedFormColumnIds = array_merge($deletedFormColumnIds, array_map('intval', $descendantFormIds));
                foreach (array_slice($deletedColumnIds, 1) as $descendantId) {
                    $this->q((int) $row->system_app_id)->where('id', $descendantId)->update([
                        'updated_by_user_id' => $userId,
                        'deleted_at' => now(),
                    ]);
                }
            }

            $row->updated_by_user_id = $userId;
            $row->version = (int) $row->version + 1;
            $row->save();
            $row->delete();

            $deleted = $row->fresh() ?? $row;
            // 网关据此停用级联删除的子表单所关联的推送任务。
            $deleted->setAttribute('deleted_form_column_ids', $deletedFormColumnIds);

            return $deleted;
        });
    }

    public function restore(int $id, int $userId, int $systemAppId = 0): SystemColumn
    {
        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use ($id, $userId, $systemAppId): SystemColumn {
            /** @var SystemColumn|null $row */
            $row = $this->q($systemAppId)->withTrashed()->find($id);
            if ($row === null) {
                throw new \RuntimeException('column not found');
            }

            if ($row->deleted_at !== null) {
                $row->restore();
            }

            $row->updated_by_user_id = $userId;
            $row->version = (int) $row->version + 1;
            $row->save();

            return $row->fresh() ?? $row;
        });
    }

    public function find(int $id, int $systemAppId = 0): ?SystemColumn
    {
        /** @var SystemColumn|null */
        return $this->q($systemAppId)->find($id);
    }

    /**
     * 锁定栏目行。仪表盘保存靠它串行化 version：定义表首次保存还没有行，lockForUpdate 锁不住。
     */
    public function lock(int $id, int $systemAppId = 0): SystemColumn
    {
        return $this->lockForUpdate($id, $systemAppId);
    }

    private function lockForUpdate(int $id, int $systemAppId = 0): SystemColumn
    {
        /** @var SystemColumn|null $row */
        $row = $this->q($systemAppId)->whereKey($id)->lockForUpdate()->first();
        if ($row === null) {
            throw new \RuntimeException('column not found');
        }

        return $row;
    }

    private function assertVersion(SystemColumn $row, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && (int) $row->version !== $expectedVersion) {
            throw new SystemColumnVersionConflictException(
                sprintf('version conflict: server=%d, given=%d', (int) $row->version, $expectedVersion)
            );
        }
    }

    private function assertSystemAppExists(int $systemAppId): void
    {
        $exists = SystemApp::query()->whereKey($systemAppId)->exists();
        if (! $exists) {
            throw new \InvalidArgumentException('system_app_id not found');
        }
    }

    /**
     * 校验父节点：必须存在、属于同一 system_app、且不能是自身或自身后代（防环）。
     */
    private function assertParentValid(int $systemAppId, int $parentId, ?int $movingId = null): void
    {
        /** @var SystemColumn|null $parent */
        $parent = $this->q($systemAppId)->find($parentId);
        if ($parent === null) {
            throw new \InvalidArgumentException('parent_id not found');
        }
        if ((int) $parent->system_app_id !== $systemAppId) {
            throw new \InvalidArgumentException('parent_id belongs to another system app');
        }
        if ($parent->node_type !== SystemColumn::TYPE_GROUP) {
            throw new \InvalidArgumentException('parent must be a group node');
        }

        if ($movingId !== null) {
            if ($movingId === $parentId) {
                throw new \InvalidArgumentException('parent cannot be self');
            }
            $descendantIds = $this->collectDescendantIds($systemAppId, $movingId);
            if (in_array($parentId, $descendantIds, true)) {
                throw new \InvalidArgumentException('parent cannot be a descendant');
            }
        }
    }

    /**
     * 收集自身的全部后代 ID（不含自身），用于级联删除与防环。
     *
     * @return array<int, int>
     */
    private function collectDescendantIds(int $systemAppId, int $rootId): array
    {
        $result = [];
        $queue = [$rootId];
        while ($queue !== []) {
            /** @var array<int, int> $children */
            $children = $this->q($systemAppId)
                ->where('system_app_id', $systemAppId)
                ->whereIn('parent_id', $queue)
                ->pluck('id')
                ->map(static fn ($v): int => (int) $v)
                ->all();
            if ($children === []) {
                break;
            }
            foreach ($children as $id) {
                $result[] = $id;
            }
            $queue = $children;
        }

        return $result;
    }

    private function nextSortNo(int $systemAppId, ?int $parentId): float
    {
        /** @var float|null $max */
        $max = $this->q($systemAppId)
            ->where('system_app_id', $systemAppId)
            ->where(function ($q) use ($parentId): void {
                if ($parentId === null) {
                    $q->whereNull('parent_id');
                } else {
                    $q->where('parent_id', $parentId);
                }
            })
            ->max('sort_no');

        return ((float) ($max ?? 0)) + self::SORT_STEP;
    }

    private function computeSortNo(
        int $systemAppId,
        ?int $parentId,
        ?int $prevId,
        ?int $nextId,
        int $selfId
    ): float {
        $prev = $prevId !== null && $prevId > 0 ? $this->siblingOrFail($systemAppId, $parentId, $prevId, $selfId) : null;
        $next = $nextId !== null && $nextId > 0 ? $this->siblingOrFail($systemAppId, $parentId, $nextId, $selfId) : null;

        if ($prev === null && $next === null) {
            return $this->nextSortNo($systemAppId, $parentId);
        }
        if ($prev !== null && $next === null) {
            return ((float) $prev->sort_no) + self::SORT_STEP;
        }
        if ($prev === null && $next !== null) {
            $candidate = ((float) $next->sort_no) - self::SORT_STEP;
            if ($candidate <= 0) {
                $candidate = ((float) $next->sort_no) / 2.0;
            }

            return $candidate;
        }

        $gap = ((float) $next->sort_no) - ((float) $prev->sort_no);
        if ($gap < self::MIN_GAP) {
            $this->renumberSiblings($systemAppId, $parentId);
            /** @var SystemColumn $prevRefresh */
            $prevRefresh = $this->q($systemAppId)->whereKey($prev->id)->first();
            /** @var SystemColumn $nextRefresh */
            $nextRefresh = $this->q($systemAppId)->whereKey($next->id)->first();

            return (((float) $prevRefresh->sort_no) + ((float) $nextRefresh->sort_no)) / 2.0;
        }

        return (((float) $prev->sort_no) + ((float) $next->sort_no)) / 2.0;
    }

    private function siblingOrFail(int $systemAppId, ?int $parentId, int $siblingId, int $selfId): SystemColumn
    {
        if ($siblingId === $selfId) {
            throw new \InvalidArgumentException('prev_id/next_id must not equal self');
        }
        /** @var SystemColumn|null $row */
        $row = $this->q($systemAppId)->find($siblingId);
        if ($row === null) {
            throw new \InvalidArgumentException('sibling not found');
        }
        if ((int) $row->system_app_id !== $systemAppId) {
            throw new \InvalidArgumentException('sibling belongs to another system app');
        }
        $rowParent = $row->parent_id !== null ? (int) $row->parent_id : null;
        if ($rowParent !== $parentId) {
            throw new \InvalidArgumentException('sibling parent mismatch');
        }

        return $row;
    }

    /**
     * 同级 sort_no 不够分时整组重排（按当前顺序，每隔 STEP 一档）。
     */
    private function renumberSiblings(int $systemAppId, ?int $parentId): void
    {
        $rows = $this->q($systemAppId)
            ->where('system_app_id', $systemAppId)
            ->where(function ($q) use ($parentId): void {
                if ($parentId === null) {
                    $q->whereNull('parent_id');
                } else {
                    $q->where('parent_id', $parentId);
                }
            })
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get();

        $step = self::SORT_STEP;
        $i = 1;
        foreach ($rows as $r) {
            $r->sort_no = $step * $i++;
            $r->save();
        }
    }

    private function resolveDefaultName(int $systemAppId, ?int $parentId, string $nodeType, string $given): string
    {
        if ($given !== '') {
            return mb_substr($given, 0, 100);
        }
        $base = match ($nodeType) {
            SystemColumn::TYPE_GROUP => '未命名分组',
            SystemColumn::TYPE_FORM => '未命名表单',
            SystemColumn::TYPE_DASHBOARD => '未命名仪表盘',
            SystemColumn::TYPE_AGGREGATE => '未命名聚合页',
            SystemColumn::TYPE_FLOW_FORM => '未命名流程表单',
            default => '未命名',
        };
        $existing = $this->q($systemAppId)
            ->where('system_app_id', $systemAppId)
            ->where('node_type', $nodeType)
            ->where('name', 'like', $base.'%')
            ->pluck('name')
            ->all();
        $maxSeq = 0;
        foreach ($existing as $n) {
            if (preg_match('/^'.preg_quote($base, '/').'(\d+)$/u', (string) $n, $m) === 1) {
                $maxSeq = max($maxSeq, (int) $m[1]);
            }
        }

        return $base.($maxSeq + 1);
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(SystemColumn $row): array
    {
        return [
            'id' => (int) $row->id,
            'system_app_id' => (int) $row->system_app_id,
            'parent_id' => $row->parent_id !== null ? (int) $row->parent_id : null,
            'node_type' => (string) $row->node_type,
            'name' => (string) $row->name,
            'sort_no' => (float) $row->sort_no,
            'code' => $row->code !== null ? (string) $row->code : null,
            'status' => (string) $row->status,
            'client_node_id' => $row->client_node_id !== null ? (string) $row->client_node_id : null,
            'version' => (int) $row->version,
            'created_by_user_id' => (int) $row->created_by_user_id,
            'updated_by_user_id' => (int) $row->updated_by_user_id,
            'created_at' => optional($row->created_at)->toIso8601String(),
            'updated_at' => optional($row->updated_at)->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $flatRows
     * @return array<int, array<string, mixed>>
     */
    private function buildTree(array $flatRows): array
    {
        $byParent = [];
        foreach ($flatRows as $row) {
            $key = $row['parent_id'] === null ? 'root' : (string) $row['parent_id'];
            $byParent[$key][] = $row;
        }

        $attach = function (array &$node) use (&$byParent, &$attach): void {
            $key = (string) $node['id'];
            $children = $byParent[$key] ?? [];
            if ($children !== []) {
                foreach ($children as &$child) {
                    $attach($child);
                }
                unset($child);
                $node['children'] = $children;
            }
        };

        $roots = $byParent['root'] ?? [];
        foreach ($roots as &$root) {
            $attach($root);
        }
        unset($root);

        return $roots;
    }
}

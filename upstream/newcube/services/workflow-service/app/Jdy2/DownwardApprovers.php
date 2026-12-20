<?php

namespace App\Jdy2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（需求 4 向下发起，product/47 第 3.2 节）：往下找人的两种来源。
 *
 * 上游 ApproverResolver 只有指定成员 / 成员字段 / 发起人本人 / 部门负责人（只会往上数），
 * 不认识的 mode 原来一律解析为空。补丁把「不认识的 mode」交给这里：
 *
 *   subordinates  发起人的下属
 *       找发起人担任负责人的部门（org_user_dept.is_dept_head = 1）。
 *       subordinateScope = members      这些部门的在职成员（includeChildDepts 时含全部下级部门）
 *       subordinateScope = childLeaders 这些部门的直接下级部门的负责人（includeChildDepts 时含所有下级部门）
 *   deptMembers   指定部门的人
 *       depts = [{id, name}]（org_dept.id），deptPick = members 全部成员 / leaders 负责人，includeChildDepts 含下级部门
 *
 * 两种都去掉发起人自己（向下发起不发给自己）、只取在职成员；返回平台 user_id。
 * 组织表缺失或出错时返回空，交给节点的「为空时」策略，和 DeptLeaderResolver 口径一致。
 */
final class DownwardApprovers
{
    public const SUBORDINATES = 'subordinates';

    public const DEPT_MEMBERS = 'deptMembers';

    /** iam_user.employment_status：1=在职 */
    private const EMPLOYMENT_ACTIVE = 1;

    /** 下级部门最多追多少层（防 parent_id 成环） */
    private const MAX_DEPTH = 32;

    /** 一个节点最多解析出多少人，防止误选根部门把全公司都拉进来时建出几千条待办 */
    public const MAX_PEOPLE = 500;

    /**
     * ApproverResolver 的 match default 分支调这里：认识的 mode 解析，不认识的（含 role）照旧返回空。
     *
     * @param  array<string, mixed>  $cfg
     * @return list<int>
     */
    public static function resolveMode(string $mode, array $cfg, int $initiatorId, ?string $conn): array
    {
        if (! in_array($mode, [self::SUBORDINATES, self::DEPT_MEMBERS], true) || $conn === null || $conn === '') {
            return [];
        }

        try {
            $schema = Schema::connection($conn);
            if (! $schema->hasTable('iam_user') || ! $schema->hasTable('org_dept') || ! $schema->hasTable('org_user_dept')) {
                return [];
            }

            $self = new self($conn);
            $initiatorIam = $initiatorId > 0 ? $self->iamIdOf($initiatorId) : null;
            $includeChildren = ($cfg['includeChildDepts'] ?? false) === true;

            if ($mode === self::SUBORDINATES) {
                if ($initiatorIam === null) {
                    return [];
                }
                $headOf = $self->headDeptIds($initiatorIam);
                if ($headOf === []) {
                    return [];
                }
                if ((string) ($cfg['subordinateScope'] ?? 'members') === 'childLeaders') {
                    $targets = $includeChildren ? $self->descendants($headOf) : $self->directChildren($headOf);
                    $ids = $self->leadersOf($targets);
                } else {
                    $targets = $includeChildren ? array_merge($headOf, $self->descendants($headOf)) : $headOf;
                    $ids = $self->membersOf($targets);
                }
            } else {
                $roots = self::deptIdsOf($cfg['depts'] ?? []);
                if ($roots === []) {
                    return [];
                }
                $roots = $self->existing($roots);
                $targets = $includeChildren ? array_merge($roots, $self->descendants($roots)) : $roots;
                $ids = (string) ($cfg['deptPick'] ?? 'members') === 'leaders'
                    ? $self->leadersOf($targets)
                    : $self->membersOf($targets);
            }
        } catch (\Throwable) {
            return [];
        }

        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0 && $id !== $initiatorId)));

        return array_slice($ids, 0, self::MAX_PEOPLE);
    }

    /**
     * 启用前检查；没问题返回 null。
     *
     * @param  array<string, mixed>  $approver
     */
    public static function configError(array $approver): ?string
    {
        $mode = (string) ($approver['mode'] ?? '');
        if ($mode === self::DEPT_MEMBERS && self::deptIdsOf($approver['depts'] ?? []) === []) {
            return '还没有选择部门';
        }

        return null;
    }

    /** @return list<int> */
    private static function deptIdsOf(mixed $raw): array
    {
        $ids = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : $item;
            if (is_numeric($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function __construct(private readonly string $conn) {}

    private function iamIdOf(int $platformUserId): ?int
    {
        $id = DB::connection($this->conn)->table('iam_user')
            ->where('user_id', $platformUserId)
            ->whereNull('deleted_at')
            ->value('id');

        return $id !== null && (int) $id > 0 ? (int) $id : null;
    }

    /** @return list<int> 发起人担任负责人的部门 */
    private function headDeptIds(int $iamUserId): array
    {
        $ids = DB::connection($this->conn)->table('org_user_dept')
            ->where('iam_user_id', $iamUserId)
            ->where('is_dept_head', 1)
            ->orderBy('dept_id')
            ->pluck('dept_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return $this->existing($ids);
    }

    /**
     * 只留没删、没停用的部门，保持原顺序。
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function existing(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $alive = $this->aliveQuery()->whereIn('id', $ids)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $set = array_flip($alive);

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => isset($set[$id]))));
    }

    private function aliveQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::connection($this->conn)->table('org_dept')
            ->whereNull('deleted_at')
            ->where(function ($q): void {
                $q->whereNull('status')->orWhere('status', '!=', 0);
            });
    }

    /**
     * @param  list<int>  $parents
     * @return list<int>
     */
    private function directChildren(array $parents): array
    {
        if ($parents === []) {
            return [];
        }

        return $this->aliveQuery()
            ->whereIn('parent_id', $parents)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * 全部下级部门（不含自己），按层展开；用 parent_id 而不是 path，历史数据 path 可能为空。
     *
     * @param  list<int>  $roots
     * @return list<int>
     */
    private function descendants(array $roots): array
    {
        $seen = array_fill_keys($roots, true);
        $out = [];
        $frontier = $roots;
        for ($depth = 0; $depth < self::MAX_DEPTH && $frontier !== []; $depth++) {
            $next = [];
            foreach ($this->directChildren($frontier) as $id) {
                if (! isset($seen[$id])) {
                    $seen[$id] = true;
                    $out[] = $id;
                    $next[] = $id;
                }
            }
            $frontier = $next;
        }

        return $out;
    }

    /**
     * @param  list<int>  $deptIds
     * @return list<int> 平台 user_id
     */
    private function membersOf(array $deptIds): array
    {
        return $this->peopleIn($deptIds, false);
    }

    /**
     * @param  list<int>  $deptIds
     * @return list<int> 平台 user_id
     */
    private function leadersOf(array $deptIds): array
    {
        return $this->peopleIn($deptIds, true);
    }

    /**
     * @param  list<int>  $deptIds
     * @return list<int>
     */
    private function peopleIn(array $deptIds, bool $headsOnly): array
    {
        if ($deptIds === []) {
            return [];
        }

        $rows = DB::connection($this->conn)->table('org_user_dept as d')
            ->join('iam_user as u', 'u.id', '=', 'd.iam_user_id')
            ->whereIn('d.dept_id', $deptIds)
            ->when($headsOnly, fn ($q) => $q->where('d.is_dept_head', 1))
            ->where('u.employment_status', self::EMPLOYMENT_ACTIVE)
            ->whereNull('u.deleted_at')
            ->orderBy('u.id')
            ->limit(self::MAX_PEOPLE * 4)
            ->get(['d.dept_id', 'u.user_id']);

        // 按部门在 $deptIds 里的先后排，同部门按成员顺序：依次办理时顺序可预期
        $rank = array_flip($deptIds);
        $list = $rows->all();
        usort($list, static fn ($a, $b): int => [$rank[(int) $a->dept_id] ?? PHP_INT_MAX] <=> [$rank[(int) $b->dept_id] ?? PHP_INT_MAX]);

        return array_values(array_unique(array_map(static fn ($r): int => (int) $r->user_id, $list)));
    }
}

<?php

namespace App\Domain\Workflow\Runtime;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 部门负责人解析。
 *
 * 负责人由「组织权限 / 内部组织」维护，落在成员-部门关系表 org_user_dept.is_dept_head 上，
 * 因此同一部门可以有多个负责人，同一个人在不同部门也可以有不同身份。
 *
 * 层级从发起人的主部门向上追溯：1 级是主部门本身的负责人，2 级是其上级部门，依此类推。
 * 组织层级不够深时停在最顶层部门，而不是解析成空——空审批人会按节点的空人策略处理，
 * 默认策略是跳过，静默放行比让上级来审风险更大。
 */
final class DeptLeaderResolver
{
    /** iam_user.employment_status：1=在职 2=离职 */
    private const EMPLOYMENT_ACTIVE = 1;

    /** parent_id 万一成环时的追溯上限 */
    private const MAX_DEPTH = 32;

    /**
     * @param  int  $initiatorId  发起人平台 user_id
     * @param  int  $level  部门层级，1 起
     * @return list<int> platform user ids
     */
    public function resolve(int $initiatorId, int $level, ?string $conn): array
    {
        if ($initiatorId <= 0 || $conn === null || $conn === '') {
            return [];
        }

        try {
            if (! $this->hasOrgTables($conn)) {
                return [];
            }

            $iamUserId = $this->iamUserIdOf($conn, $initiatorId);
            if ($iamUserId === null) {
                return [];
            }

            $deptId = $this->primaryDeptIdOf($conn, $iamUserId);
            if ($deptId === null) {
                return [];
            }

            $chain = $this->ancestorChain($conn, $deptId);
            if ($chain === []) {
                return [];
            }

            $index = min(max(1, $level) - 1, count($chain) - 1);

            return $this->deptHeadUserIds($conn, $chain[$index]);
        } catch (\Throwable) {
            // 组织表缺失 / 租户库不可用时按解析不到处理，交给节点的空人策略
            return [];
        }
    }

    private function hasOrgTables(string $conn): bool
    {
        $schema = Schema::connection($conn);

        return $schema->hasTable('iam_user')
            && $schema->hasTable('org_dept')
            && $schema->hasTable('org_user_dept');
    }

    /** 实例里的发起人是平台 user_id，组织关系表用的是 iam_user.id。 */
    private function iamUserIdOf(string $conn, int $platformUserId): ?int
    {
        $id = DB::connection($conn)->table('iam_user')
            ->where('user_id', $platformUserId)
            ->whereNull('deleted_at')
            ->value('id');

        return $id !== null && (int) $id > 0 ? (int) $id : null;
    }

    /** 主部门优先取 iam_user 上的冗余字段，缺失时回退到成员-部门关系表。 */
    private function primaryDeptIdOf(string $conn, int $iamUserId): ?int
    {
        $primary = (int) DB::connection($conn)->table('iam_user')
            ->where('id', $iamUserId)
            ->value('primary_dept_id');
        if ($primary > 0) {
            return $primary;
        }

        $fallback = (int) DB::connection($conn)->table('org_user_dept')
            ->where('iam_user_id', $iamUserId)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->value('dept_id');

        return $fallback > 0 ? $fallback : null;
    }

    /**
     * 自下而上的部门链：[主部门, 上级部门, …, 顶层部门]。
     *
     * 优先用物化路径 path（形如 /1/3/8/）一次取出；历史数据 path 可能为空，回退到逐级追 parent_id。
     *
     * @return list<int>
     */
    private function ancestorChain(string $conn, int $deptId): array
    {
        $path = DB::connection($conn)->table('org_dept')->where('id', $deptId)->value('path');
        $path = is_string($path) ? trim($path, '/') : '';

        if ($path !== '') {
            $ids = array_values(array_filter(
                array_map(static fn ($s): int => (int) $s, explode('/', $path)),
                static fn (int $id): bool => $id > 0
            ));
            if ($ids !== []) {
                return array_reverse($ids);
            }
        }

        $chain = [];
        $seen = [];
        $currentId = $deptId;

        for ($i = 0; $i < self::MAX_DEPTH && $currentId > 0 && ! isset($seen[$currentId]); $i++) {
            $seen[$currentId] = true;
            $chain[] = $currentId;
            $currentId = (int) DB::connection($conn)->table('org_dept')
                ->where('id', $currentId)
                ->value('parent_id');
        }

        return $chain;
    }

    /**
     * 指定部门的全部在职负责人（平台 user_id）。
     *
     * @return list<int>
     */
    private function deptHeadUserIds(string $conn, int $deptId): array
    {
        $ids = DB::connection($conn)->table('org_user_dept as d')
            ->join('iam_user as u', 'u.id', '=', 'd.iam_user_id')
            ->where('d.dept_id', $deptId)
            ->where('d.is_dept_head', 1)
            ->where('u.employment_status', self::EMPLOYMENT_ACTIVE)
            ->whereNull('u.deleted_at')
            ->orderBy('u.id')
            ->pluck('u.user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }
}

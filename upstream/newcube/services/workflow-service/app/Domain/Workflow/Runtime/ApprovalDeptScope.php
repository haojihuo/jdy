<?php

namespace App\Domain\Workflow\Runtime;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 条件里「动态包含下级部门」：在求值前把选中的部门扩成自身 + 子孙。
 *
 * 展开发生在引擎侧，求值器仍只做集合比较，不碰组织表。
 */
final class ApprovalDeptScope
{
    /**
     * @param  array<string, mixed>  $conditionNode
     * @return array<string, mixed>
     */
    public function expandConditionNode(string $conn, array $conditionNode): array
    {
        $branches = $conditionNode['branches'] ?? null;
        if (! is_array($branches)) {
            return $conditionNode;
        }

        foreach ($branches as $i => $branch) {
            if (! is_array($branch)) {
                continue;
            }
            $rules = $branch['condition']['rules'] ?? null;
            if (! is_array($rules)) {
                continue;
            }
            foreach ($rules as $j => $rule) {
                if (! is_array($rule)) {
                    continue;
                }
                $conditionNode['branches'][$i]['condition']['rules'][$j] = $this->applyToRule($conn, $rule);
            }
        }

        return $conditionNode;
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return array<string, mixed>
     */
    public function applyToRule(string $conn, array $rule): array
    {
        if (empty($rule['includeSubDepts'])) {
            return $rule;
        }

        $type = (string) ($rule['fieldType'] ?? '');
        if ($type !== 'department_picker' && $type !== 'department_multi') {
            return $rule;
        }

        $ids = $this->splitList((string) ($rule['value'] ?? ''));
        if ($ids === []) {
            return $rule;
        }

        $operator = (string) ($rule['operator'] ?? '');
        if ($operator === 'containsAll') {
            $rule['subDeptGroups'] = array_map(
                fn (string $id): array => $this->expandIds($conn, [$id]),
                $ids
            );

            return $rule;
        }

        $rule['value'] = implode(',', $this->expandIds($conn, $ids));
        if ($operator === 'eq') {
            $rule['operator'] = 'in';
        }
        if ($operator === 'ne') {
            $rule['operator'] = 'notIn';
        }

        return $rule;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function expandIds(string $conn, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn ($id) => $id !== '')));
        if ($ids === [] || $conn === '') {
            return $ids;
        }

        try {
            if (! Schema::connection($conn)->hasTable('org_dept')) {
                return $ids;
            }

            $rows = DB::connection($conn)->table('org_dept')
                ->whereIn('id', $ids)
                ->get(['id', 'path']);

            $expanded = $ids;
            foreach ($rows as $row) {
                $expanded[] = (string) $row->id;
                $path = (string) ($row->path ?? '');
                if ($path === '') {
                    continue;
                }
                $childIds = DB::connection($conn)->table('org_dept')
                    ->where('path', 'like', $path.'%')
                    ->pluck('id');
                foreach ($childIds as $childId) {
                    $expanded[] = (string) $childId;
                }
            }

            return array_values(array_unique($expanded));
        } catch (\Throwable) {
            return $ids;
        }
    }

    /** @return list<string> */
    private function splitList(string $raw): array
    {
        if ($raw === '') {
            return [];
        }
        $parts = preg_split('/[,，]/u', $raw) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn ($s) => $s !== ''));
    }
}

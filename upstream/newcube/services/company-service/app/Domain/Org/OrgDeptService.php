<?php

namespace App\Domain\Org;

use App\Models\Tenant\OrgDept;
use App\Models\Tenant\OrgUserDept;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class OrgDeptService
{
    public const STATUS_ENABLED = 1;

    public const STATUS_DISABLED = 0;

    /**
     * @return list<array<string, mixed>>
     */
    public function tree(int $companyId, bool $includeMemberCount = false, bool $managementView = true): array
    {
        /** @var Collection<int, OrgDept> $rows */
        $rows = OrgDept::query()
            ->where('company_id', $companyId)
            ->orderBy('parent_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $memberCounts = [];
        if ($managementView && $includeMemberCount && $rows->isNotEmpty()) {
            $memberCounts = $this->subtreeMemberCounts($companyId, $rows);
        }

        $nodes = $rows
            ->map(fn (OrgDept $dept) => $this->toNodeArray($dept, $memberCounts, $managementView))
            ->all();

        return $this->buildTree($nodes);
    }

    public function create(
        int $companyId,
        ?int $parentId,
        string $name,
        int $sortOrder = 0
    ): OrgDept {
        $name = trim($name);
        if ($name === '') {
            throw new OrgDeptConflictException("\u{90e8}\u{95e8}\u{540d}\u{79f0}\u{4e0d}\u{80fd}\u{4e3a}\u{7a7a}");
        }

        $parentId = $parentId !== null && $parentId > 0 ? $parentId : null;
        $this->assertSiblingNameAvailable($companyId, $parentId, $name);

        if ($parentId === null) {
            $hasRoot = OrgDept::query()
                ->where('company_id', $companyId)
                ->whereNull('parent_id')
                ->exists();
            if ($hasRoot) {
                throw new OrgDeptConflictException("\u{6839}\u{90e8}\u{95e8}\u{5df2}\u{5b58}\u{5728}\uff0c\u{5fc5}\u{987b}\u{6307}\u{5b9a}\u{4e0a}\u{7ea7}\u{90e8}\u{95e8}");
            }
        } else {
            $this->findDept($companyId, $parentId);
        }

        return DB::connection(OrgDept::query()->getModel()->getConnectionName())->transaction(function () use (
            $companyId,
            $parentId,
            $name,
            $sortOrder
        ): OrgDept {
            /** @var OrgDept $dept */
            $dept = OrgDept::query()->create([
                'company_id' => $companyId,
                'parent_id' => $parentId,
                'name' => $name,
                'sort_order' => $sortOrder,
                'status' => self::STATUS_ENABLED,
                'path' => '/',
                'depth' => 0,
            ]);

            $this->applyPathAndDepth($dept);

            return $dept->fresh() ?? $dept;
        });
    }

    /**
     * @param  array{name?: string, sort_order?: int, status?: int}  $patch
     */
    public function update(int $companyId, int $deptId, array $patch): OrgDept
    {
        $dept = $this->findDept($companyId, $deptId);

        if (array_key_exists('name', $patch)) {
            $name = trim((string) $patch['name']);
            if ($name === '') {
                throw new OrgDeptConflictException("\u{90e8}\u{95e8}\u{540d}\u{79f0}\u{4e0d}\u{80fd}\u{4e3a}\u{7a7a}");
            }
            if ($name !== $dept->name) {
                $this->assertSiblingNameAvailable($companyId, $dept->parent_id, $name, $deptId);
                $dept->name = $name;
            }
        }

        if (array_key_exists('sort_order', $patch)) {
            $dept->sort_order = (int) $patch['sort_order'];
        }

        if (array_key_exists('status', $patch)) {
            $status = (int) $patch['status'];
            if (! in_array($status, [self::STATUS_ENABLED, self::STATUS_DISABLED], true)) {
                throw new OrgDeptConflictException("\u{65e0}\u{6548}\u{7684}\u{90e8}\u{95e8}\u{72b6}\u{6001}");
            }
            $dept->status = $status;
        }

        $dept->save();

        return $dept->fresh() ?? $dept;
    }

    public function move(
        int $companyId,
        int $deptId,
        array $patch
    ): OrgDept {
        $dept = $this->findDept($companyId, $deptId);

        if (array_key_exists('parent_id', $patch)) {
            $newParentId = $patch['parent_id'] !== null && (int) $patch['parent_id'] > 0
                ? (int) $patch['parent_id']
                : null;
        } else {
            $newParentId = $dept->parent_id;
        }

        $sortOrder = array_key_exists('sort_order', $patch) ? (int) $patch['sort_order'] : null;

        if ($newParentId === $dept->parent_id) {
            if ($sortOrder !== null) {
                $dept->sort_order = $sortOrder;
                $dept->save();
            }

            return $dept->fresh() ?? $dept;
        }

        if ($newParentId === $deptId) {
            throw new OrgDeptConflictException("\u{4e0d}\u{80fd}\u{5c06}\u{90e8}\u{95e8}\u{79fb}\u{52a8}\u{5230}\u{81ea}\u{8eab}\u{4e4b}\u{4e0b}");
        }

        if ($newParentId !== null) {
            $newParent = $this->findDept($companyId, $newParentId);
            if (str_starts_with($newParent->path, rtrim($dept->path, '/').'/')) {
                throw new OrgDeptConflictException("\u{4e0d}\u{80fd}\u{5c06}\u{90e8}\u{95e8}\u{79fb}\u{52a8}\u{5230}\u{5176}\u{5b50}\u{90e8}\u{95e8}\u{4e4b}\u{4e0b}");
            }
        } elseif ($dept->parent_id !== null) {
            $hasOtherRoot = OrgDept::query()
                ->where('company_id', $companyId)
                ->whereNull('parent_id')
                ->where('id', '!=', $deptId)
                ->exists();
            if ($hasOtherRoot) {
                throw new OrgDeptConflictException("\u{6839}\u{90e8}\u{95e8}\u{5df2}\u{5b58}\u{5728}");
            }
        }

        $this->assertSiblingNameAvailable($companyId, $newParentId, $dept->name, $deptId);

        return DB::connection(OrgDept::query()->getModel()->getConnectionName())->transaction(function () use (
            $dept,
            $newParentId,
            $sortOrder
        ): OrgDept {
            $dept->parent_id = $newParentId;
            if ($sortOrder !== null) {
                $dept->sort_order = $sortOrder;
            }
            $this->applyPathAndDepth($dept);
            $this->refreshDescendantPaths($dept);

            return $dept->fresh() ?? $dept;
        });
    }

    public function delete(int $companyId, int $deptId): void
    {
        $dept = $this->findDept($companyId, $deptId);
        $this->assertDeletable($companyId, $deptId);
        $dept->delete();
    }

    public function find(int $companyId, int $deptId): ?OrgDept
    {
        /** @var OrgDept|null */
        return OrgDept::query()
            ->where('company_id', $companyId)
            ->where('id', $deptId)
            ->first();
    }

    /**
     * 导入时解析部门：支持「部门名」或「父部门/子部门」路径（不要求从根写全）。
     *
     * @throws OrgDeptNotFoundException
     * @throws OrgDeptConflictException
     */
    public function resolveImportDepartmentId(int $companyId, string $label): int
    {
        $label = trim($label);
        if ($label === '') {
            throw new OrgDeptConflictException("\u{90E8}\u{95E8}\u{4E0D}\u{80FD}\u{4E3A}\u{7A7A}");
        }

        if (! str_contains($label, '/')) {
            return $this->resolveImportDepartmentByUniqueName($companyId, $label);
        }

        $parts = $this->parseImportDepartmentPathParts($label);
        if (count($parts) === 2) {
            return $this->resolveImportDepartmentByParentAndLeaf(
                $companyId,
                $parts[0],
                $parts[1],
                $label
            );
        }

        try {
            return $this->resolveImportDepartmentFromRootPath($companyId, $parts);
        } catch (OrgDeptNotFoundException) {
            $lastIndex = count($parts) - 1;

            return $this->resolveImportDepartmentByParentAndLeaf(
                $companyId,
                $parts[$lastIndex - 1],
                $parts[$lastIndex],
                $label
            );
        }
    }

    public function assertDeletable(int $companyId, int $deptId): void
    {
        $this->findDept($companyId, $deptId);

        $childExists = OrgDept::query()
            ->where('company_id', $companyId)
            ->where('parent_id', $deptId)
            ->exists();
        if ($childExists) {
            throw new OrgDeptConflictException("\u{8be5}\u{90e8}\u{95e8}\u{4e0b}\u{8fd8}\u{6709}\u{5b50}\u{90e8}\u{95e8}");
        }

        $memberExists = OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('dept_id', $deptId)
            ->exists();
        if ($memberExists) {
            throw new OrgDeptConflictException("\u{8be5}\u{90e8}\u{95e8}\u{4e0b}\u{8fd8}\u{6709}\u{6210}\u{5458}");
        }
    }

    public function countDirectMembers(int $companyId, int $deptId): int
    {
        return (int) OrgUserDept::query()
            ->where('company_id', $companyId)
            ->where('dept_id', $deptId)
            ->distinct('iam_user_id')
            ->count('iam_user_id');
    }

    /**
     * 当前部门及其所有子孙部门 ID（含自身）。
     *
     * @return list<int>
     */
    public function subtreeDeptIds(int $companyId, int $deptId): array
    {
        $dept = $this->findDept($companyId, $deptId);

        return OrgDept::query()
            ->where('company_id', $companyId)
            ->where('path', 'like', $dept->path.'%')
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  Collection<int, OrgDept>  $rows
     * @return array<int, int>
     */
    private function subtreeMemberCounts(int $companyId, Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        /** @var array<int, string> $pathsById */
        $pathsById = [];
        foreach ($rows as $dept) {
            $pathsById[(int) $dept->id] = (string) $dept->path;
        }

        /** @var array<int, list<int>> $usersByDept */
        $usersByDept = [];
        $memberships = OrgUserDept::query()
            ->where('company_id', $companyId)
            ->get(['iam_user_id', 'dept_id']);

        foreach ($memberships as $membership) {
            $deptId = (int) $membership->dept_id;
            $usersByDept[$deptId][] = (int) $membership->iam_user_id;
        }

        $counts = [];
        foreach ($pathsById as $deptId => $prefix) {
            $seen = [];
            foreach ($pathsById as $candidateId => $path) {
                if (! str_starts_with($path, $prefix)) {
                    continue;
                }
                foreach ($usersByDept[$candidateId] ?? [] as $userId) {
                    $seen[$userId] = true;
                }
            }
            $counts[$deptId] = count($seen);
        }

        return $counts;
    }

    /**
     * @return list<string>
     */
    private function parseImportDepartmentPathParts(string $label): array
    {
        $parts = array_values(array_filter(
            array_map('trim', explode('/', $label)),
            static fn (string $part) => $part !== ''
        ));

        if ($parts === []) {
            throw new OrgDeptConflictException("\u{90e8}\u{95e8}\u{8def}\u{5f84}\u{65e0}\u{6548}");
        }

        return $parts;
    }

    /**
     * @throws OrgDeptNotFoundException
     * @throws OrgDeptConflictException
     */
    private function resolveImportDepartmentByUniqueName(int $companyId, string $label): int
    {
        /** @var Collection<int, OrgDept> $matches */
        $matches = OrgDept::query()
            ->where('company_id', $companyId)
            ->where('name', $label)
            ->get();

        if ($matches->count() === 1) {
            return (int) $matches->first()->id;
        }

        if ($matches->isEmpty()) {
            throw new OrgDeptNotFoundException("\u{90E8}\u{95E8}\u{4E0D}\u{5B58}\u{5728}\u{FF1A}".$label);
        }

        throw new OrgDeptConflictException(
            "\u{90E8}\u{95E8}\u{540D}\u{79F0}\u{4E0D}\u{552F}\u{4E00}\u{FF0C}\u{8BF7}\u{4F7F}\u{7528}\u{8DEF}\u{5F84}\u{683C}\u{5F0F}\u{FF08}\u{5982}\u{7236}\u{90E8}\u{95E8}\u{2F}\u{5B50}\u{90E8}\u{95E8}\u{FF09}\u{FF1A}".$label
        );
    }

    /**
     * @param  list<string>  $parts
     *
     * @throws OrgDeptNotFoundException
     */
    private function resolveImportDepartmentFromRootPath(int $companyId, array $parts): int
    {
        $parentId = null;
        $dept = null;
        foreach ($parts as $part) {
            $query = OrgDept::query()
                ->where('company_id', $companyId)
                ->where('name', $part);
            if ($parentId === null) {
                $query->whereNull('parent_id');
            } else {
                $query->where('parent_id', $parentId);
            }
            /** @var OrgDept|null $dept */
            $dept = $query->first();
            if ($dept === null) {
                throw new OrgDeptNotFoundException(
                    "\u{90E8}\u{95E8}\u{8DEF}\u{5F84}\u{4E0D}\u{5B58}\u{5728}\u{FF1A}".implode('/', $parts)
                );
            }
            $parentId = (int) $dept->id;
        }

        return (int) $dept->id;
    }

    /**
     * @throws OrgDeptNotFoundException
     * @throws OrgDeptConflictException
     */
    private function resolveImportDepartmentByParentAndLeaf(
        int $companyId,
        string $parentName,
        string $leafName,
        string $label
    ): int {
        /** @var Collection<int, OrgDept> $matches */
        $matches = OrgDept::query()
            ->where('company_id', $companyId)
            ->where('name', $leafName)
            ->whereHas('parent', static function ($query) use ($companyId, $parentName): void {
                $query->where('company_id', $companyId)
                    ->where('name', $parentName);
            })
            ->get();

        if ($matches->count() === 1) {
            return (int) $matches->first()->id;
        }

        if ($matches->isEmpty()) {
            throw new OrgDeptNotFoundException("\u{90E8}\u{95E8}\u{8DEF}\u{5F84}\u{4E0D}\u{5B58}\u{5728}\u{FF1A}".$label);
        }

        throw new OrgDeptConflictException(
            "\u{90E8}\u{95E8}\u{8DEF}\u{5F84}\u{4E0D}\u{552F}\u{4E00}\u{FF0C}\u{8BF7}\u{4F7F}\u{7528}\u{66F4}\u{5177}\u{4F53}\u{7684}\u{8DEF}\u{5F84}\u{FF1A}".$label
        );
    }

    private function findDept(int $companyId, int $deptId): OrgDept
    {
        $dept = $this->find($companyId, $deptId);
        if ($dept === null) {
            throw new OrgDeptNotFoundException("\u{90e8}\u{95e8}\u{4e0d}\u{5b58}\u{5728}");
        }

        return $dept;
    }

    private function assertSiblingNameAvailable(
        int $companyId,
        ?int $parentId,
        string $name,
        ?int $excludeDeptId = null
    ): void {
        $q = OrgDept::query()
            ->where('company_id', $companyId)
            ->where('name', $name);

        if ($parentId === null) {
            $q->whereNull('parent_id');
        } else {
            $q->where('parent_id', $parentId);
        }

        if ($excludeDeptId !== null) {
            $q->where('id', '!=', $excludeDeptId);
        }

        if ($q->exists()) {
            throw new OrgDeptConflictException("\u{540c}\u{4e00}\u{4e0a}\u{7ea7}\u{4e0b}\u{90e8}\u{95e8}\u{540d}\u{79f0}\u{91cd}\u{590d}");
        }
    }

    private function applyPathAndDepth(OrgDept $dept): void
    {
        if ($dept->parent_id === null) {
            $dept->path = '/'.$dept->id.'/';
            $dept->depth = 0;
        } else {
            $parent = $this->findDept((int) $dept->company_id, (int) $dept->parent_id);
            $dept->path = rtrim($parent->path, '/').'/'.$dept->id.'/';
            $dept->depth = $parent->depth + 1;
        }

        $dept->save();
    }

    private function refreshDescendantPaths(OrgDept $root): void
    {
        /** @var Collection<int, OrgDept> $children */
        $children = OrgDept::query()
            ->where('company_id', $root->company_id)
            ->where('parent_id', $root->id)
            ->orderBy('id')
            ->get();

        foreach ($children as $child) {
            $this->applyPathAndDepth($child);
            $this->refreshDescendantPaths($child);
        }
    }

    /**
     * @param  array<int, int>  $memberCounts
     * @return array<string, mixed>
     */
    private function toNodeArray(OrgDept $dept, array $memberCounts, bool $managementView = true): array
    {
        if (! $managementView) {
            return [
                'id' => (int) $dept->id,
                'parent_id' => $dept->parent_id !== null ? (int) $dept->parent_id : null,
                'name' => $dept->name,
                'children' => [],
            ];
        }

        $node = [
            'id' => (int) $dept->id,
            'company_id' => (int) $dept->company_id,
            'parent_id' => $dept->parent_id !== null ? (int) $dept->parent_id : null,
            'name' => $dept->name,
            'sort_order' => (int) $dept->sort_order,
            'status' => (int) $dept->status,
            'path' => $dept->path,
            'depth' => (int) $dept->depth,
            'children' => [],
        ];

        if ($memberCounts !== []) {
            $node['member_count'] = $memberCounts[(int) $dept->id] ?? 0;
        }

        return $node;
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private function buildTree(array $nodes): array
    {
        $indexed = [];
        foreach ($nodes as $node) {
            $node['children'] = [];
            $indexed[(int) $node['id']] = $node;
        }

        $tree = [];
        foreach ($indexed as $id => $node) {
            $parentId = $node['parent_id'];
            if ($parentId !== null && isset($indexed[(int) $parentId])) {
                $indexed[(int) $parentId]['children'][] = &$indexed[$id];
            } else {
                $tree[] = &$indexed[$id];
            }
        }

        return $tree;
    }
}

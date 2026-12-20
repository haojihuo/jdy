<?php

namespace App\LowCode\UsersEngine;

use App\Models\Role;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class RoleService
{
    /**
     * @param array{name?:string|null,code?:string|null,status?:int|null} $filters
     */
    public function paginate(array $filters, int $page = 1, int $pageSize = 10): LengthAwarePaginator
    {
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));

        $name = $filters['name'] ?? null;
        $code = $filters['code'] ?? null;
        $status = $filters['status'] ?? null;

        return Role::query()
            ->when(is_string($name) && $name !== '', fn ($q) => $q->where('name', 'like', '%'.$name.'%'))
            ->when(is_string($code) && $code !== '', fn ($q) => $q->where('code', 'like', '%'.$code.'%'))
            ->when(is_int($status) && in_array($status, [0, 1], true), fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')
            ->paginate($pageSize, ['*'], 'page', $page);
    }

    public function getById(int $id): ?Role
    {
        return Role::query()->find($id);
    }

    public function create(array $data): Role
    {
        /** @var Role $role */
        $role = Role::query()->create($data);

        return $role->refresh();
    }

    public function update(Role $role, array $data): Role
    {
        $role->fill($data);
        $role->save();

        return $role->refresh();
    }

    public function delete(Role $role): bool
    {
        return (bool) $role->delete();
    }

    /**
     * @param list<int> $ids
     */
    public function batchDelete(array $ids): int
    {
        $ids = array_values(array_unique(array_filter($ids, fn ($v) => is_int($v) && $v > 0)));
        if ($ids === []) {
            return 0;
        }

        return Role::query()->whereIn('id', $ids)->delete();
    }
}


<?php

namespace App\Repositories\Eloquent;

use App\Repositories\Contracts\BaseRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

abstract class BaseEloquentRepository implements BaseRepositoryInterface
{
    abstract protected function model(): Model;

    public function findById(int $id): ?object
    {
        return $this->model()->newQuery()->find($id);
    }

    public function paginate(int $perPage = 20, array $filters = [])
    {
        $query = $this->model()->newQuery();
        foreach ($filters as $column => $value) {
            if ($value !== null && $value !== '') {
                $query->where($column, $value);
            }
        }

        return $query->paginate($perPage);
    }

    public function create(array $data): object
    {
        return $this->model()->newQuery()->create($data);
    }

    public function updateById(int $id, array $data): ?object
    {
        $row = $this->model()->newQuery()->find($id);
        if (! $row) {
            return null;
        }

        $row->fill($data);
        $row->save();

        return $row;
    }

    public function deleteById(int $id): bool
    {
        $row = $this->model()->newQuery()->find($id);
        if (! $row) {
            return false;
        }

        return (bool) $row->delete();
    }
}

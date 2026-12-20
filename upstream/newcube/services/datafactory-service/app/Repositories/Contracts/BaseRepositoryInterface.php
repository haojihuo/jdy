<?php

namespace App\Repositories\Contracts;

interface BaseRepositoryInterface
{
    public function findById(int $id): ?object;

    public function paginate(int $perPage = 20, array $filters = []);

    public function create(array $data): object;

    public function updateById(int $id, array $data): ?object;

    public function deleteById(int $id): bool;
}

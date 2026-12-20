<?php

namespace App\Repositories\Eloquent;

use App\Models\DfResultTable;
use App\Repositories\Contracts\DfResultTableRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfResultTableRepository extends BaseEloquentRepository implements DfResultTableRepositoryInterface
{
    protected function model(): Model
    {
        return new DfResultTable();
    }
}

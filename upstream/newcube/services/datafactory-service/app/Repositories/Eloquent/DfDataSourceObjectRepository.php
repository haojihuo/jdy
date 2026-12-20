<?php

namespace App\Repositories\Eloquent;

use App\Models\DfDataSourceObject;
use App\Repositories\Contracts\DfDataSourceObjectRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfDataSourceObjectRepository extends BaseEloquentRepository implements DfDataSourceObjectRepositoryInterface
{
    protected function model(): Model
    {
        return new DfDataSourceObject();
    }
}

<?php

namespace App\Repositories\Eloquent;

use App\Models\DfDataSource;
use App\Repositories\Contracts\DfDataSourceRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfDataSourceRepository extends BaseEloquentRepository implements DfDataSourceRepositoryInterface
{
    protected function model(): Model
    {
        return new DfDataSource();
    }
}

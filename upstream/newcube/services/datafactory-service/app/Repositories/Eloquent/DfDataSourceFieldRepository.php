<?php

namespace App\Repositories\Eloquent;

use App\Models\DfDataSourceField;
use App\Repositories\Contracts\DfDataSourceFieldRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfDataSourceFieldRepository extends BaseEloquentRepository implements DfDataSourceFieldRepositoryInterface
{
    protected function model(): Model
    {
        return new DfDataSourceField();
    }
}

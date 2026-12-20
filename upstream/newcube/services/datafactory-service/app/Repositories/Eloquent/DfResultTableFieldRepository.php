<?php

namespace App\Repositories\Eloquent;

use App\Models\DfResultTableField;
use App\Repositories\Contracts\DfResultTableFieldRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfResultTableFieldRepository extends BaseEloquentRepository implements DfResultTableFieldRepositoryInterface
{
    protected function model(): Model
    {
        return new DfResultTableField();
    }
}

<?php

namespace App\Repositories\Eloquent;

use App\Models\DfNodeAggregateConfig;
use App\Repositories\Contracts\DfNodeAggregateConfigRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfNodeAggregateConfigRepository extends BaseEloquentRepository implements DfNodeAggregateConfigRepositoryInterface
{
    protected function model(): Model
    {
        return new DfNodeAggregateConfig();
    }
}

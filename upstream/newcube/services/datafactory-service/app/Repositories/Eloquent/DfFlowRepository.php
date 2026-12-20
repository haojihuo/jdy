<?php

namespace App\Repositories\Eloquent;

use App\Models\DfFlow;
use App\Repositories\Contracts\DfFlowRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfFlowRepository extends BaseEloquentRepository implements DfFlowRepositoryInterface
{
    protected function model(): Model
    {
        return new DfFlow();
    }
}

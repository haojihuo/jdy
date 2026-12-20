<?php

namespace App\Repositories\Eloquent;

use App\Models\DfFlowNode;
use App\Repositories\Contracts\DfFlowNodeRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfFlowNodeRepository extends BaseEloquentRepository implements DfFlowNodeRepositoryInterface
{
    protected function model(): Model
    {
        return new DfFlowNode();
    }
}

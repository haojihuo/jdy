<?php

namespace App\Repositories\Eloquent;

use App\Models\DfFlowEdge;
use App\Repositories\Contracts\DfFlowEdgeRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfFlowEdgeRepository extends BaseEloquentRepository implements DfFlowEdgeRepositoryInterface
{
    protected function model(): Model
    {
        return new DfFlowEdge();
    }
}

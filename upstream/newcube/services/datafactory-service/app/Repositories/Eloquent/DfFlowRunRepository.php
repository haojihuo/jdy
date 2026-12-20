<?php

namespace App\Repositories\Eloquent;

use App\Models\DfFlowRun;
use App\Repositories\Contracts\DfFlowRunRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfFlowRunRepository extends BaseEloquentRepository implements DfFlowRunRepositoryInterface
{
    protected function model(): Model
    {
        return new DfFlowRun();
    }
}

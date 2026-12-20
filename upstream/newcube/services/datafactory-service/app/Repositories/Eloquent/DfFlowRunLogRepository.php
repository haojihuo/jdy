<?php

namespace App\Repositories\Eloquent;

use App\Models\DfFlowRunLog;
use App\Repositories\Contracts\DfFlowRunLogRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfFlowRunLogRepository extends BaseEloquentRepository implements DfFlowRunLogRepositoryInterface
{
    protected function model(): Model
    {
        return new DfFlowRunLog();
    }
}

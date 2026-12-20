<?php

namespace App\Repositories\Eloquent;

use App\Models\DfNodeInputConfig;
use App\Repositories\Contracts\DfNodeInputConfigRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfNodeInputConfigRepository extends BaseEloquentRepository implements DfNodeInputConfigRepositoryInterface
{
    protected function model(): Model
    {
        return new DfNodeInputConfig();
    }
}

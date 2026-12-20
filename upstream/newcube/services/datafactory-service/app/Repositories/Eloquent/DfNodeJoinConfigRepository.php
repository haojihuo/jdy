<?php

namespace App\Repositories\Eloquent;

use App\Models\DfNodeJoinConfig;
use App\Repositories\Contracts\DfNodeJoinConfigRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfNodeJoinConfigRepository extends BaseEloquentRepository implements DfNodeJoinConfigRepositoryInterface
{
    protected function model(): Model
    {
        return new DfNodeJoinConfig();
    }
}

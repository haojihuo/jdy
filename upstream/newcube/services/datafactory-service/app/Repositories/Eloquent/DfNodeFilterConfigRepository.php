<?php

namespace App\Repositories\Eloquent;

use App\Models\DfNodeFilterConfig;
use App\Repositories\Contracts\DfNodeFilterConfigRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfNodeFilterConfigRepository extends BaseEloquentRepository implements DfNodeFilterConfigRepositoryInterface
{
    protected function model(): Model
    {
        return new DfNodeFilterConfig();
    }
}

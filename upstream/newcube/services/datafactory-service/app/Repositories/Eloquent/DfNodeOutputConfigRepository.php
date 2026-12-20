<?php

namespace App\Repositories\Eloquent;

use App\Models\DfNodeOutputConfig;
use App\Repositories\Contracts\DfNodeOutputConfigRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class DfNodeOutputConfigRepository extends BaseEloquentRepository implements DfNodeOutputConfigRepositoryInterface
{
    protected function model(): Model
    {
        return new DfNodeOutputConfig();
    }
}

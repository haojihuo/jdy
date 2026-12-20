<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfNodeAggregateConfig extends Model
{
    protected $table = 'df_node_aggregate_config';

    protected $guarded = [];

    protected $casts = [
        'group_fields_json' => 'array',
        'aggregate_fields_json' => 'array',
        'having_json' => 'array',
        'extra_json' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

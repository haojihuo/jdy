<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfFlowEdge extends Model
{
    protected $table = 'df_flow_edges';

    protected $guarded = [];

    protected $casts = [
        'condition_json' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

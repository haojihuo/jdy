<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfNodeJoinConfig extends Model
{
    protected $table = 'df_node_join_config';

    protected $guarded = [];

    protected $casts = [
        'join_conditions_json' => 'array',
        'select_fields_json' => 'array',
        'post_filter_json' => 'array',
        'extra_json' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

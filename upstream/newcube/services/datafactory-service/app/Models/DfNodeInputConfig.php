<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfNodeInputConfig extends Model
{
    protected $table = 'df_node_input_config';

    protected $guarded = [];

    protected $casts = [
        'select_fields_json' => 'array',
        'filter_json' => 'array',
        'incremental_json' => 'array',
        'extra_json' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

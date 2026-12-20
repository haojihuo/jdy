<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfNodeOutputConfig extends Model
{
    protected $table = 'df_node_output_config';

    protected $guarded = [];

    protected $casts = [
        'partition_json' => 'array',
        'extra_json' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

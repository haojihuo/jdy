<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfNodeFilterConfig extends Model
{
    protected $table = 'df_node_filter_config';

    protected $guarded = [];

    protected $casts = [
        'filter_conditions_json' => 'array',
        'clean_rules_json' => 'array',
        'dedup_enabled' => 'boolean',
        'dedup_keys_json' => 'array',
        'extra_json' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

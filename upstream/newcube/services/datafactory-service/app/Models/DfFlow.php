<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfFlow extends Model
{
    protected $table = 'df_flows';

    protected $guarded = [];

    protected $casts = [
        'canvas_json' => 'array',
        'last_run_time' => 'datetime',
        'published_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

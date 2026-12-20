<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfFlowRunLog extends Model
{
    protected $table = 'df_flow_run_logs';

    protected $guarded = [];

    protected $casts = [
        'detail_json' => 'array',
        'log_time' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

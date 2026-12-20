<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfFlowRun extends Model
{
    protected $table = 'df_flow_runs';

    protected $guarded = [];

    protected $casts = [
        'input_summary_json' => 'array',
        'output_summary_json' => 'array',
        'start_time' => 'datetime',
        'end_time' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

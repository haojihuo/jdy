<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsPipelineStep extends Model
{
    protected $table = 'hs_pipeline_steps';

    protected $guarded = [];

    protected $casts = [
        'run_id' => 'int', 'seq' => 'int', 'duration_ms' => 'int', 'tokens' => 'int', 'retries' => 'int',
        'input' => 'array', 'output' => 'array',
        'started_at' => 'datetime', 'finished_at' => 'datetime',
    ];
}

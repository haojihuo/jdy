<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsSandbox extends Model
{
    protected $table = 'hs_sandboxes';

    protected $guarded = [];

    protected $casts = [
        'spec' => 'array',
        'last_stats' => 'array',
        'cpus' => 'float',
        'memory_mb' => 'int',
        'pids_limit' => 'int',
        'host_port' => 'int',
        'container_port' => 'int',
        'system_id' => 'int',
    ];

    public const ACTIVE_STATUSES = ['requested', 'running'];
}

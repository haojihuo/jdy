<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BridgeEvent extends Model
{
    protected $table = 'bridge_event';

    protected $guarded = [];

    protected $casts = [
        'company_id' => 'integer',
        'received_at' => 'datetime',
        'response_json' => 'array',
        'http_status' => 'integer',
        'member_count' => 'integer',
        'dept_count' => 'integer',
        'duration_ms' => 'integer',
    ];
}

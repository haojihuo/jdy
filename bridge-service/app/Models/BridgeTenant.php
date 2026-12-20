<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BridgeTenant extends Model
{
    protected $table = 'bridge_tenant';

    protected $guarded = [];

    protected $casts = [
        'company_id' => 'integer',
        'operator_user_id' => 'integer',
        'root_dept_id' => 'integer',
        'role_map_json' => 'array',
        'profile_json' => 'array',
        'last_event_at' => 'datetime',
        'profile_updated_at' => 'datetime',
    ];
}

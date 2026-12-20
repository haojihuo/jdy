<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BridgeMemberMap extends Model
{
    protected $table = 'bridge_member_map';

    protected $guarded = [];

    protected $casts = [
        'company_id' => 'integer',
        'jdy_user_id' => 'integer',
        'jdy_iam_id' => 'integer',
        'pin_identity' => 'boolean',
        'last_synced_at' => 'datetime',
    ];
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BridgeTicket extends Model
{
    protected $table = 'bridge_ticket';

    protected $guarded = [];

    protected $hidden = ['token_plain_enc'];

    protected $casts = [
        'user_id' => 'integer',
        'company_id' => 'integer',
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];
}

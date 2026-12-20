<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BridgeJti extends Model
{
    protected $table = 'bridge_jti';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'expires_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsEvent extends Model
{
    protected $table = 'hs_events';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['session_id' => 'int', 'payload' => 'array', 'created_at' => 'datetime'];
}

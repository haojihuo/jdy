<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsSearchLog extends Model
{
    protected $table = 'hs_search_log';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['session_id' => 'int', 'card_id' => 'int', 'per_provider' => 'array', 'results' => 'int', 'scrubbed' => 'bool', 'created_at' => 'datetime'];
}

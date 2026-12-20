<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsPlan extends Model
{
    protected $table = 'hs_plans';

    protected $guarded = [];

    protected $casts = ['system_id' => 'int', 'session_id' => 'int', 'version' => 'int', 'data' => 'array', 'review' => 'array', 'conflicts' => 'array', 'approved_by' => 'int', 'approved_at' => 'datetime'];
}

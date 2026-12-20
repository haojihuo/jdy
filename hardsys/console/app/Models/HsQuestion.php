<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsQuestion extends Model
{
    protected $table = 'hs_questions';

    protected $guarded = [];

    protected $casts = ['session_id' => 'int', 'options' => 'array', 'round' => 'int', 'answered_at' => 'datetime'];
}

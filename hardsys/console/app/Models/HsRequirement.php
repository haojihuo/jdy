<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsRequirement extends Model
{
    protected $table = 'hs_requirements';

    protected $guarded = [];

    protected $casts = ['session_id' => 'int', 'version' => 'int', 'items' => 'array', 'checklist' => 'array', 'completeness' => 'float'];
}

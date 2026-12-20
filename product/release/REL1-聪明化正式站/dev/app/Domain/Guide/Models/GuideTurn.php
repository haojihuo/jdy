<?php

namespace App\Domain\Guide\Models;

use Illuminate\Database\Eloquent\Model;

class GuideTurn extends Model
{
    protected $table = 'ai_guide_turns';

    protected $guarded = ['id'];

    protected $casts = [
        'verdict' => 'array',
        'steps' => 'array',
        'check' => 'array',
        'token_usage' => 'array',
        'duration_ms' => 'integer',
    ];
}

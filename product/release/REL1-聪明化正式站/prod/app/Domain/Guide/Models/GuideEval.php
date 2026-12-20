<?php

namespace App\Domain\Guide\Models;

use Illuminate\Database\Eloquent\Model;

class GuideEval extends Model
{
    protected $table = 'ai_guide_evals';

    protected $guarded = ['id'];

    protected $casts = [
        'summary' => 'array',
        'results' => 'array',
    ];
}

<?php

namespace App\Domain\Guide\Models;

use Illuminate\Database\Eloquent\Model;

class GuideGap extends Model
{
    protected $table = 'ai_guide_gaps';

    protected $guarded = ['id'];

    protected $casts = [
        'times' => 'integer',
    ];
}

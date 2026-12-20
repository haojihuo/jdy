<?php

namespace App\Domain\Guide\Models;

use Illuminate\Database\Eloquent\Model;

class GuideBuild extends Model
{
    protected $table = 'ai_guide_builds';

    protected $guarded = ['id'];

    protected $casts = [
        'stats' => 'array',
    ];
}

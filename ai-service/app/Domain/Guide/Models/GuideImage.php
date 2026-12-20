<?php

namespace App\Domain\Guide\Models;

use Illuminate\Database\Eloquent\Model;

class GuideImage extends Model
{
    protected $table = 'ai_guide_images';

    protected $guarded = ['id'];

    protected $casts = [
        'bytes' => 'integer',
    ];

    protected $hidden = ['data'];
}

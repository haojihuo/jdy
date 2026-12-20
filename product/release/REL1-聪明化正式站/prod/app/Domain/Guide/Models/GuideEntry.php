<?php

namespace App\Domain\Guide\Models;

use Illuminate\Database\Eloquent\Model;

class GuideEntry extends Model
{
    protected $table = 'ai_guide_entries';

    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array',
        'pending' => 'array',
        'edited' => 'boolean',
        'hits' => 'integer',
    ];

    protected $hidden = ['vectors', 'embed_hash', 'source_hash'];
}

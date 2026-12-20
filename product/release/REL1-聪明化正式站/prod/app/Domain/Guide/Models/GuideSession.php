<?php

namespace App\Domain\Guide\Models;

use Illuminate\Database\Eloquent\Model;

class GuideSession extends Model
{
    protected $table = 'ai_guide_sessions';

    protected $guarded = ['id'];

    protected $casts = [
        'turn_count' => 'integer',
        'last_active_at' => 'datetime',
    ];

    public function turns(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(GuideTurn::class, 'session_id');
    }
}

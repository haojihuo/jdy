<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiInsightSession extends Model
{
    protected $table = 'ai_insight_sessions';

    protected $fillable = [
        'company_id',
        'user_id',
        'system_app_id',
        'title',
        'turn_count',
        'last_active_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
        'system_app_id' => 'integer',
        'turn_count' => 'integer',
        'last_active_at' => 'datetime',
    ];

    public function turns(): HasMany
    {
        return $this->hasMany(AiInsightTurn::class, 'session_id');
    }
}

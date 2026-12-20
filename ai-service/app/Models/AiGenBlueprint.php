<?php

namespace App\Models;

use App\Domain\Generation\Stage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiGenBlueprint extends Model
{
    protected $table = 'ai_gen_blueprints';

    protected $fillable = [
        'session_id',
        'stage',
        'version',
        'source',
        'blueprint_json',
        'diff_json',
        'confirmed',
        'created_by',
    ];

    protected $casts = [
        'session_id' => 'integer',
        'stage' => Stage::class,
        'version' => 'integer',
        'blueprint_json' => 'array',
        'diff_json' => 'array',
        'confirmed' => 'boolean',
        'created_by' => 'integer',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(AiGenSession::class, 'session_id');
    }
}

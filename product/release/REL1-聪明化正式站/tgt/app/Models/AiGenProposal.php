<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiGenProposal extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_REJECTED = 'rejected';

    protected $table = 'ai_gen_proposals';

    protected $fillable = [
        'session_id',
        'version',
        'status',
        'instruction',
        'selection_json',
        'analysis_json',
        'plan_json',
        'ops_json',
        'questions_json',
        'answers_json',
        'applied_blueprint_id',
        'created_by',
    ];

    protected $casts = [
        'session_id' => 'integer',
        'version' => 'integer',
        'selection_json' => 'array',
        'analysis_json' => 'array',
        'plan_json' => 'array',
        'ops_json' => 'array',
        'questions_json' => 'array',
        'answers_json' => 'array',
        'applied_blueprint_id' => 'integer',
        'created_by' => 'integer',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(AiGenSession::class, 'session_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /** 还没回答的问题 */
    public function openQuestions(): array
    {
        $answers = $this->answers_json ?? [];

        return array_values(array_filter(
            $this->questions_json ?? [],
            static fn (array $q): bool => ! array_key_exists((string) ($q['id'] ?? ''), $answers),
        ));
    }
}

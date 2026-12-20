<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HsPmSession extends Model
{
    protected $table = 'hs_pm_sessions';

    protected $guarded = [];

    protected $casts = [
        'system_id' => 'int',
        'company_id' => 'int',
        'stats' => 'array',
        'budget' => 'array',
        'context' => 'array',
        'loop_count' => 'int',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public const STATUSES = ['idle', 'researching', 'thinking', 'asking', 'reporting', 'planning', 'plan_ready', 'approved', 'failed', 'stopped'];

    /** 正在后台跑（不能再投一个 Job） */
    public const BUSY = ['researching', 'thinking', 'reporting', 'planning'];

    public function system(): BelongsTo
    {
        return $this->belongsTo(HsSystem::class, 'system_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(HsMessage::class, 'session_id');
    }

    public function cards(): HasMany
    {
        return $this->hasMany(HsResearchCard::class, 'session_id');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(HsQuestion::class, 'session_id');
    }

    public function isBusy(): bool
    {
        return in_array($this->status, self::BUSY, true);
    }

    /** @return array<string, int|float> */
    public function statsArray(): array
    {
        return array_merge([
            'sources' => 0, 'standards' => 0, 'competitors' => 0, 'practices' => 0,
            'searches' => 0, 'reads' => 0, 'questions' => 0, 'answered' => 0,
            'thinking_ms' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0, 'completeness' => 0,
        ], (array) ($this->stats ?? []));
    }

    /** @param array<string, int|float> $delta */
    public function bumpStats(array $delta): void
    {
        $s = $this->statsArray();
        foreach ($delta as $k => $v) {
            $s[$k] = ($s[$k] ?? 0) + $v;
        }
        $this->stats = $s;
        $this->save();
    }

    /** @param array<string, int|float> $set */
    public function setStats(array $set): void
    {
        $this->stats = array_merge($this->statsArray(), $set);
        $this->save();
    }
}

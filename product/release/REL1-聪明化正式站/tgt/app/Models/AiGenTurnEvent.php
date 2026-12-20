<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 回合事件流里的一行。只追加、不修改；delta 类事件在回合结束后由 TurnStream 清理。
 */
class AiGenTurnEvent extends Model
{
    protected $table = 'ai_gen_turn_events';

    public $timestamps = false;

    protected $fillable = [
        'session_id',
        'turn_id',
        'seq',
        'event',
        'payload_json',
        'created_at',
    ];

    protected $casts = [
        'session_id' => 'integer',
        'seq' => 'integer',
        'payload_json' => 'array',
        'created_at' => 'datetime',
    ];

    /** @return array<string, mixed> */
    public function toFrame(): array
    {
        return [
            'id' => $this->id,
            'turn_id' => $this->turn_id,
            'seq' => $this->seq,
            'event' => $this->event,
            'payload' => $this->payload_json ?? [],
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Domain\Actions;

use Illuminate\Database\Eloquent\Model;

/**
 * 一次等人确认的操作（契约 30 · 2.5）。
 *
 * @property int $id
 * @property int $company_id
 * @property int $session_id
 * @property int $user_id
 * @property int|null $message_id
 * @property string $kind
 * @property string $title
 * @property string $summary
 * @property string $risk
 * @property array $payload_json
 * @property array $preview_json
 * @property string $status
 * @property array|null $result_json
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $executed_at
 */
class PendingAction extends Model
{
    public const PENDING = 'pending';

    public const EXECUTING = 'executing';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const REJECTED = 'rejected';

    public const EXPIRED = 'expired';

    public const STATUSES = [self::PENDING, self::EXECUTING, self::DONE, self::FAILED, self::REJECTED, self::EXPIRED];

    public const RULE_CREATE = 'rule_create';

    public const RULE_UPDATE = 'rule_update';

    public const RULE_TOGGLE = 'rule_toggle';

    public const RULE_DELETE = 'rule_delete';

    public const DEMO_SEED = 'demo_seed';

    public const DEMO_CLEAR = 'demo_clear';

    public const RECORD_CREATE = 'record_create';

    public const RECORD_UPDATE = 'record_update';

    public const RECORD_DELETE = 'record_delete';

    public const MEMORY_CREATE = 'memory_create';

    public const MEMORY_DELETE = 'memory_delete';

    protected $table = 'ai_pending_actions';

    protected $fillable = [
        'company_id', 'session_id', 'user_id', 'message_id', 'kind', 'title', 'summary', 'risk',
        'payload_json', 'preview_json', 'status', 'result_json', 'expires_at', 'executed_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'session_id' => 'integer',
        'user_id' => 'integer',
        'message_id' => 'integer',
        'payload_json' => 'array',
        'preview_json' => 'array',
        'result_json' => 'array',
        'expires_at' => 'datetime',
        'executed_at' => 'datetime',
    ];

    /** @return array<string, mixed> */
    public function toView(): array
    {
        $preview = is_array($this->preview_json) ? $this->preview_json : [];

        return [
            'id' => (int) $this->id,
            'kind' => $this->kind,
            'title' => $this->title,
            'summary' => $this->summary,
            'risk' => $this->risk,
            'preview' => [
                'columns' => $preview['columns'] ?? [],
                'rows' => $preview['rows'] ?? [],
                'total' => (int) ($preview['total'] ?? 0),
                'notes' => $preview['notes'] ?? [],
            ],
            'status' => $this->status,
            'result' => $this->result_json,
            'message_id' => $this->message_id,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'executed_at' => $this->executed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

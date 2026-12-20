<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $kind
 * @property string $status
 * @property array $payload
 * @property array|null $result
 */
class Task extends Model
{
    /** 第一批 G 的 4 种 + W1 的残留清理；全部任务类型以 TaskRegistry::kinds() 为准（市场会注册自己的） */
    public const KINDS = ['sandbox_clone', 'delegation_snapshot', 'delegation_publish', 'delegation_rollback', 'residual_cleanup'];

    public const FINAL = ['SUCCEEDED', 'FAILED', 'COMPENSATED', 'COMPENSATE_INCOMPLETE', 'CANCELLED'];

    protected $table = 'installer_tasks';

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'result' => 'array',
        'heartbeat_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /** @return list<array<string, mixed>> */
    public function journal(): array
    {
        $j = json_decode((string) $this->journal_json, true);

        return is_array($j) ? $j : [];
    }

    public function brief(): array
    {
        return [
            'id' => (int) $this->id,
            'kind' => $this->kind,
            'lane' => (string) ($this->lane ?? 'sandbox'),
            'status' => $this->status,
            'progress' => (int) $this->progress,
            'error' => $this->error,
            'delegation_id' => (int) $this->delegation_id,
            'created_at' => optional($this->created_at)->toIso8601String(),
            'finished_at' => optional($this->finished_at)->toIso8601String(),
        ];
    }
}

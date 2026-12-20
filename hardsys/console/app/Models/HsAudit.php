<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsAudit extends Model
{
    protected $table = 'hs_audit';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'system_id' => 'int',
        'company_id' => 'int',
        'user_id' => 'int',
        'detail' => 'array',
        'created_at' => 'datetime',
    ];

    /** @param array<string, mixed> $detail */
    public static function record(string $actor, string $action, array $ctx = [], string $result = 'ok', ?string $resource = null, array $detail = []): void
    {
        try {
            self::query()->create([
                'system_id' => $ctx['system_id'] ?? null,
                'company_id' => $ctx['company_id'] ?? null,
                'user_id' => $ctx['user_id'] ?? null,
                'actor' => $actor,
                'action' => $action,
                'resource' => $resource !== null ? mb_substr($resource, 0, 191) : null,
                'result' => $result,
                'detail' => $detail === [] ? null : $detail,
                'ip' => $ctx['ip'] ?? null,
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // 审计失败不影响主流程，但要能在日志里看到
            logger()->warning('hs_audit.write_failed', ['action' => $action]);
        }
    }
}

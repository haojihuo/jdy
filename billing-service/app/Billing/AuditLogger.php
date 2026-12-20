<?php

namespace App\Billing;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 审计（§6）：平台端所有写操作、财务设置变更、调账、退款都记一条：操作人、前后值、IP。
 * 只有插入，没有任何修改 / 删除 audit_logs 的代码路径和接口。
 */
class AuditLogger
{
    public function log(?Request $request, string $action, ?string $targetType, string|int|null $targetId, mixed $before, mixed $after, int $actorUserId = 0, int $actorCompanyId = 0): void
    {
        if ($request !== null) {
            $actorUserId = $actorUserId ?: (int) $request->attributes->get('user_id', 0);
            $actorCompanyId = $actorCompanyId ?: (int) $request->attributes->get('company_id', 0);
        }
        DB::table('audit_logs')->insert([
            'actor_user_id' => $actorUserId,
            'actor_company_id' => $actorCompanyId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId === null ? null : (string) $targetId,
            'before' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
            'after' => $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE),
            'ip' => $request?->ip(),
            'created_at' => now(),
        ]);
    }
}

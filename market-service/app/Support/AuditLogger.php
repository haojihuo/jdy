<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 审计（mkt_audit_logs）：平台端写操作、手工补发 / 撤销授权、双人审核、先行赔付都记一条：操作人、前后值、IP。
 * 只有插入，没有任何修改 / 删除的代码路径和接口。其他模块直接 app(AuditLogger::class)->log(...)。
 */
class AuditLogger
{
    public function log(?Request $request, string $action, ?string $targetType, string|int|null $targetId, mixed $before, mixed $after, int $actorUserId = 0, int $actorCompanyId = 0, ?string $reason = null): void
    {
        if ($request !== null) {
            $actorUserId = $actorUserId ?: (int) ($request->attributes->get('real_user_id') ?: $request->attributes->get('user_id', 0));
            $actorCompanyId = $actorCompanyId ?: (int) $request->attributes->get('company_id', 0);
        }
        DB::table('mkt_audit_logs')->insert([
            'actor_user_id' => $actorUserId,
            'actor_company_id' => $actorCompanyId,
            'action' => mb_substr($action, 0, 64),
            'target_type' => $targetType,
            'target_id' => $targetId === null ? null : (string) $targetId,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 500),
            'before' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
            'after' => $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE),
            'ip' => $request?->ip(),
            'created_at' => now(),
        ]);
    }
}

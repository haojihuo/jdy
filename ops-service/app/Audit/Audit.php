<?php

namespace App\Audit;

use Illuminate\Http\Request;
use Jdy2\LogClient\LogClient;
use Throwable;

/**
 * 审计一律走 log-service（F6 / E1）：jdy-log-client 写本地 outbox，jdy-log:flush 每分钟投递。永不抛异常。
 * module=system（员工与角色属于「系统设置」组）；action 前缀 ops.*；level 1–4（L1 普通 … L3 → 3）。
 * diff / detail 只放 id、角色名、权限点 key 这类摘要；不放 TOTP 密钥、验证码、凭证。
 */
final class Audit
{
    /** @param array<string, mixed> $diff */
    public static function log(Request $request, string $action, int $level, ?string $targetType = null, int|string|null $targetId = null,
        array $diff = [], string $result = 'success', ?string $errorCode = null): void
    {
        try {
            $staff = $request->attributes->get('ops_actor_staff_id');
            $fields = [
                'side' => 'platform',
                'module' => 'system',
                'action' => $action,
                'level' => max(1, min(4, $level)),
                'target_type' => $targetType,
                'target_id' => $targetId === null ? null : (string) $targetId,
                'result' => $result,
            ];
            if ($errorCode !== null) {
                $fields['error_code'] = $errorCode;
            }
            if (is_int($staff) && $staff > 0) {
                $diff = ['actor_staff_id' => $staff] + $diff;
            }
            if ($diff !== []) {
                $fields['diff'] = $diff;
            }
            LogClient::auditRequest($request, $fields);
        } catch (Throwable) {
            // 审计写不进不影响业务
        }
    }
}

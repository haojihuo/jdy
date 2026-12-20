<?php

namespace App\SupportView;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Jdy2\LogClient\LogClient;
use Throwable;

/**
 * Y3 代查看的业务审计（F6：一律 log-service；走 jdy-log-client 的 outbox，不阻塞请求、不抛异常）。
 * 授权 / 撤销是企业超管的动作（side=tenant）；申请 / 复核 / 进入 / 结束是平台员工的动作（side=platform）。
 * 会话里的每个请求由网关逐条记（side=support），不在这里。
 */
final class SupportViewAudit
{
    /** @param array<string, mixed> $fields */
    public static function record(Request $request, string $side, string $action, int $level, array $fields = []): void
    {
        try {
            LogClient::auditRequest($request, $fields + [
                'side' => $side,
                'module' => 'support',
                'action' => 'support.'.$action,
                'level' => $level,
            ]);
        } catch (Throwable $e) {
            Log::warning('custops.support_audit_failed', ['action' => $action, 'error' => class_basename($e)]);
        }
    }
}

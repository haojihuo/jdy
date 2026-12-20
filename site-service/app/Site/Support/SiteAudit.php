<?php

namespace App\Site\Support;

use App\Site\Models\Site;
use Illuminate\Support\Facades\Log;
use Jdy2\LogClient\LogClient;
use Throwable;

/**
 * 审计一律进 log-service（H9）：发布、回滚、撤回、下线 / 恢复、维护、改 slug、代客调整、开通。
 * jdy-log-client 只写本地 outbox，不发网络、不抛异常；detail 只放 id / 版本号 / 摘要，不放客户正文。
 */
final class SiteAudit
{
    /** @param  array<string, mixed>  $detail */
    public static function record(SiteActor $actor, string $action, ?Site $site, array $detail = [], string $result = 'success', int $level = 1): bool
    {
        try {
            if (! class_exists(LogClient::class)) {
                return false;
            }
            $rec = [
                'module' => 'website',
                'action' => 'website.'.$action,
                'result' => $result,
                'side' => $actor->side(),
                'level' => $actor->isOperator() ? max(3, $level) : $level,
                'company_id' => $site?->company_id,
                'actor_user_id' => $actor->userId ?: null,
                'actor_company_id' => $actor->companyId ?: null,
                'target_type' => 'site',
                'target_id' => $site !== null ? (string) $site->id : null,
                'target_name' => $site?->slug,
                'ip' => $actor->ip !== '' ? $actor->ip : null,
                'diff' => $detail === [] ? null : $detail + array_filter(['staff_id' => $actor->staffId, 'partner_id' => $actor->partnerId]),
            ];
            if ($actor->requestId !== '') {
                $rec['request_id'] = $actor->requestId;
            }

            return LogClient::audit(array_filter($rec, static fn ($v): bool => $v !== null));
        } catch (Throwable $e) {
            Log::warning('site.audit_failed', ['action' => $action, 'error' => class_basename($e)]);

            return false;
        }
    }
}

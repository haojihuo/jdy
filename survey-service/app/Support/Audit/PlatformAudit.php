<?php

namespace App\Support\Audit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 平台后台的写操作审计（契约 23 E1：一律走 jdy-log-client → log-service）。
 *
 * jdy-log-client 只写本地 outbox（jdy_log_outbox，一次 INSERT，永不抛异常），每分钟 jdy-log:flush 批量投给 log-service。
 * 客户端由 composer.json 的 autoload 指向 ../packages/jdy-log-client/src、bootstrap/providers.php 按 class_exists 登记；
 * 万一服务器上没有 packages/（没跑 sync-src.sh packages），退到本服务的 laravel.log 记一行（不带 diff 原文），业务照常。
 */
final class PlatformAudit
{
    /**
     * @param  array<string, mixed>  $diff  前后摘要（不放密钥；jdy-log-client 还会再脱敏一遍）
     * @param  string  $side  platform = 平台后台；tenant = 企业自己的操作（问卷导入导出）
     */
    public static function record(Request $request, string $action, string $targetType, string $targetId, array $diff = [], ?string $reason = null, int $level = 3, string $side = 'platform'): bool
    {
        $fields = [
            'side' => $side,
            'module' => 'survey',
            'action' => $action,
            'level' => $level,
            'company_id' => (int) $request->attributes->get('company_id', 0) ?: null,
            'actor_user_id' => (int) $request->attributes->get('user_id', 0) ?: null,
            'actor_company_id' => (int) $request->attributes->get('company_id', 0) ?: null,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'diff' => $diff,
            'reason' => $reason,
            'result' => 'success',
        ];
        $fields = array_filter($fields, static fn ($v) => $v !== null);
        try {
            if (class_exists(\Jdy2\LogClient\LogClient::class)) {
                return \Jdy2\LogClient\LogClient::auditRequest($request, $fields);
            }
        } catch (Throwable $e) {
            // 落到下面的本地日志
        }
        Log::info('survey.platform_audit', ['action' => $action, 'target_type' => $targetType, 'target_id' => $targetId, 'user_id' => $fields['actor_user_id'] ?? null]);

        return false;
    }
}

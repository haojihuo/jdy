<?php

namespace App\Support\Jdy2;

use App\Http\Middleware\Jdy2AuditTap;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Y3 只读代查看：逐请求审计（side=support，F6 一律 log-service）。写网关日志 spool（Jdy2LogSpool，jdy2:log-flush 每分钟投 log-service）。
 * 与普通日志 spool 的区别：**fail-closed** —— 转发前先探 writable()，写不了就不放行（留不下痕迹就不让员工看客户的数据），
 * 同委托审计（Jdy2DelegationAuditSpool::writable）的做法。
 * 每条：员工（actor_user_id / actor_name）、以谁的身份只读（acting_as）、哪家企业、会话号（target_id）、申请单（approval_id）、
 * 方法 + 路径（不记 query：可能含搜索词等业务内容）、状态、结果、错误码、IP、UA、耗时。
 */
final class Jdy2SupportViewAudit
{
    public static function writable(): bool
    {
        try {
            if (! (bool) config('jdy2_log.enabled', true)) {
                return false;
            }
            $dir = Jdy2LogSpool::dir();
            if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
                return false;
            }
            $fh = @fopen($dir.'/'.Jdy2LogSpool::PREFIX.'-'.gmdate('YmdHi').'.jsonl', 'ab');
            if ($fh === false) {
                return false;
            }
            fclose($fh);
            $minMb = (int) config('jdy2_support_view.spool_min_free_mb', 20);
            $free = @disk_free_space($dir);

            return ! ($minMb > 0 && $free !== false && $free < $minMb * 1024 * 1024);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>|null  $s  introspect 的会话信息（拿不到时 null）
     */
    public static function record(Request $request, ?array $s, string $path, int $status, ?string $errorCode, float $started, string $action = 'support.view'): bool
    {
        $rid = $request->attributes->get(Jdy2AuditTap::ATTR_REQUEST_ID);
        $platform = (array) config('jdy2_support_view.platform_company_ids', [1]);
        $rec = array_filter([
            'kind' => 'audit',
            'source_id' => Jdy2LogSpool::newId(),
            'at' => Jdy2LogSpool::now(),
            'request_id' => is_string($rid) && $rid !== '' ? $rid : null,
            'side' => 'support',
            'company_id' => isset($s['company_id']) && (int) $s['company_id'] > 0 ? (int) $s['company_id'] : null,
            'actor_user_id' => isset($s['staff_user_id']) && (int) $s['staff_user_id'] > 0 ? (int) $s['staff_user_id'] : null,
            'actor_company_id' => isset($s['staff_user_id']) ? (int) ($platform[0] ?? 1) : null,
            'actor_name' => isset($s['staff_name']) ? mb_substr((string) $s['staff_name'], 0, 64) : null,
            'acting_as' => isset($s['acting_user_id']) ? (string) (int) $s['acting_user_id'] : null,
            'module' => 'support',
            'action' => $action,
            'target_type' => 'support_session',
            'target_id' => isset($s['session_id']) ? (string) (int) $s['session_id'] : null,
            'target_name' => isset($s['session_no']) ? (string) $s['session_no'] : null,
            'approval_id' => isset($s['request_id']) ? (string) (int) $s['request_id'] : null,
            'method' => strtoupper($request->getRealMethod()),
            'route' => mb_substr('/api/v1/'.$path, 0, 255),
            'status' => $status,
            'result' => $status < 400 ? 'success' : (in_array($status, [401, 403], true) ? 'denied' : 'fail'),
            'error_code' => $errorCode,
            'level' => 2,
            'ip' => $request->ip(),
            'ua' => mb_substr((string) $request->userAgent(), 0, 255),
            'duration_ms' => max(0, (int) round((microtime(true) - $started) * 1000)),
        ], static fn ($v) => $v !== null && $v !== '');
        $ok = Jdy2LogSpool::append($rec);
        if (! $ok) {
            Log::critical('jdy2_support_view.audit_write_failed', ['path' => $path, 'status' => $status]);
        }

        return $ok;
    }
}

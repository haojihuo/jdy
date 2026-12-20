<?php

namespace App\Audit;

use App\Support\Sanitizer;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Jdy2\LogClient\LogClient;
use Throwable;

/**
 * 审计（契约 D2、C0 §5；X3 起按契约 23 E1 走 jdy-log-client）：
 *   1. 先写一行本地 cs_audit_outbox（「平台操作记录」页签读它，也是 source_id 的来源，保证幂等）；
 *   2. 再交给 jdy-log-client（LogClient::audit 只写它自己的 jdy_log_outbox，由 jdy-log:flush 每分钟投 log-service，失败退避）；
 *      交出去了就把本地行标 sent_at。交不出去（日志中心关了、库写失败）留着，custops:audit-flush 每分钟再交一次。
 * 任何情况下都不抛异常、不阻塞业务请求（写不进只记一行 warning）。
 * detail 只放已脱敏的摘要：筛选条件（关键词截 20 字）、行数、diff 的 id 列表；不放手机号 / 正文 / 口令。
 */
final class AuditLogger
{
    /** @param array<string, mixed> $detail */
    public function record(Request $request, string $action, string $level, ?int $companyId, ?string $targetType = null, ?string $targetId = null,
        string $result = 'success', ?string $errorCode = null, array $detail = []): void
    {
        try {
            $started = $request->attributes->get('cs_started_at');
            $duration = is_float($started) ? (int) round((microtime(true) - $started) * 1000) : null;
            $row = [
                'at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
                'request_id' => self::requestId($request),
                'company_id' => $companyId,
                'actor_user_id' => (int) $request->attributes->get('user_id', 0),
                'actor_company_id' => (int) $request->attributes->get('company_id', 0),
                'action' => $action,
                'level' => $level,
                'target_type' => $targetType,
                'target_id' => $targetId === null ? null : mb_substr($targetId, 0, 128),
                'method' => strtoupper($request->method()),
                'route' => mb_substr('/'.ltrim($request->path(), '/'), 0, 200),
                'result' => $result,
                'error_code' => $errorCode,
                'ip' => mb_substr((string) $request->ip(), 0, 64),
                'duration_ms' => $duration,
                'detail' => $detail === [] ? null : json_encode(Sanitizer::clean($detail), JSON_UNESCAPED_UNICODE),
                'attempts' => 0,
                'next_attempt_at' => null,
                'sent_at' => null,
                'created_at' => now()->format('Y-m-d H:i:s'),
                'updated_at' => now()->format('Y-m-d H:i:s'),
            ];
            $id = (int) DB::table('cs_audit_outbox')->insertGetId($row);
            if (self::handOff(['id' => $id] + $row)) {
                DB::table('cs_audit_outbox')->where('id', $id)->update(['sent_at' => now()->format('Y-m-d H:i:s')]);
            }
        } catch (Throwable $e) {
            Log::warning('custops.audit_outbox_failed', ['action' => $action, 'error' => class_basename($e)]);
        }
    }

    /** 本地 outbox 行 → jdy-log-client（source_id = 本地行号，重复交不会重复入库）；返回是否交出去了 */
    public static function handOff(array $row): bool
    {
        try {
            $rec = self::toRecord($row);
            unset($rec['kind']);

            return LogClient::audit($rec);
        } catch (Throwable $e) {
            Log::warning('custops.audit_handoff_failed', ['error' => class_basename($e)]);

            return false;
        }
    }

    /** outbox 行 → W1 写入口的 audit 记录（product/admin-handoff/W1-ingest接口.md §2）；level：C0 的 L0–L3 → W1 的 1–4 */
    public static function toRecord(array $r): array
    {
        $detail = is_string($r['detail'] ?? null) ? json_decode($r['detail'], true) : null;

        return [
            'kind' => 'audit',
            'source_id' => (string) $r['id'],
            'at' => CarbonImmutable::parse((string) $r['at'], 'UTC')->toIso8601ZuluString(),
            'request_id' => $r['request_id'],
            'side' => 'platform',
            'company_id' => $r['company_id'] === null ? null : (int) $r['company_id'],
            'actor_user_id' => (int) $r['actor_user_id'],
            'actor_company_id' => (int) $r['actor_company_id'],
            'module' => 'customer-center',
            'action' => $r['action'],
            'target_type' => $r['target_type'],
            'target_id' => $r['target_id'],
            'method' => $r['method'],
            'route' => $r['route'],
            'result' => $r['result'],
            'error_code' => $r['error_code'],
            'level' => self::level((string) $r['level']),
            'ip' => $r['ip'],
            'duration_ms' => $r['duration_ms'] === null ? null : (int) $r['duration_ms'],
            'diff' => is_array($detail) ? $detail : null,
        ];
    }

    /** 'L0'→1、'L1'→2、'L2'→3、'L3'→4；认不出按 1 */
    public static function level(string $l): int
    {
        return preg_match('/^L([0-3])$/', $l, $m) === 1 ? (int) $m[1] + 1 : 1;
    }

    /** 网关带来的 X-Request-Id（只收安全字符）；没有就生成一个，同一请求内复用 */
    public static function requestId(Request $request): string
    {
        $id = $request->attributes->get('cs_request_id');
        if (is_string($id) && $id !== '') {
            return $id;
        }
        $given = (string) $request->headers->get('X-Request-Id', '');
        $id = preg_match('/^[A-Za-z0-9._-]{8,64}$/', $given) === 1 ? $given : 'cs-'.Str::lower((string) Str::ulid());
        $request->attributes->set('cs_request_id', $id);

        return $id;
    }
}

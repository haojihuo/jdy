<?php

namespace App\Log;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * 把一条 ingest 记录校验 / 规整成表行（字段见 product/admin-handoff/W1-ingest接口.md；源自 A3 §2.3）。
 * 不认识的字段直接忽略（向前兼容）；必填缺了、枚举不对、source_id 不合法 → 抛 InvalidRecord（这一条被拒，同批其他照收）。
 * 所有文本字段都过 Sanitizer（D4）；时间一律转成 UTC（D5）。
 */
final class RecordNormalizer
{
    public const KINDS = [
        'login' => 'login_logs', 'audit' => 'audit_logs', 'event' => 'event_index', 'security' => 'security_events',
        // X1（LG5）：系统运行类，只收 logcenter.system_sources 里的来源（root 的 log-digest）
        'digest' => 'sys_digest', 'job' => 'job_runs', 'health' => 'health_checks',
    ];

    /** 只有系统来源能写的类别 */
    public const SYSTEM_KINDS = ['digest', 'job', 'health'];

    public const HEALTH_KINDS = ['http', 'disk', 'cert', 'spool', 'archive', 'sync', 'other'];

    public const LOGIN_EVENTS = ['login', 'logout', 'verify', 'change_password', 'reset_password', 'register', 'token_exchange'];

    public const LOGIN_METHODS = ['password', 'sms', 'wechat_oa', 'wechat_open', 'wechat_mp', 'sso', 'delegate', 'token', 'other'];

    // Y3：support = 平台员工只读代查看会话里的逐请求审计（网关写）
    public const SIDES = ['tenant', 'platform', 'delegate', 'system', 'support'];

    public const SEVERITIES = ['low', 'medium', 'high', 'critical'];

    public const HTTP_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS', 'CLI', 'JOB'];

    /**
     * @param  array<string, mixed>  $r
     * @return array{table: string, source_id: string, row: array<string, mixed>}
     */
    public static function normalize(array $r, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $kind = is_string($r['kind'] ?? null) ? $r['kind'] : '';
        if (! isset(self::KINDS[$kind])) {
            throw new InvalidRecord('kind_invalid');
        }
        $sourceId = is_scalar($r['source_id'] ?? null) ? trim((string) $r['source_id']) : '';
        if (! preg_match('/^[A-Za-z0-9._:@\/-]{1,128}$/', $sourceId)) {
            throw new InvalidRecord('source_id_invalid');
        }
        $row = [
            'at' => self::at($r['at'] ?? null, $now),
            'source_id' => $sourceId,
            'request_id' => self::slug($r['request_id'] ?? null, 64, '/^[A-Za-z0-9._:-]+$/'),
            'company_id' => self::int($r['company_id'] ?? null),
        ];

        $extra = match ($kind) {
            'login' => self::login($r),
            'audit' => self::audit($r),
            'event' => self::event($r),
            'security' => self::security($r),
            'digest' => self::digest($r),
            'job' => self::job($r, $now),
            'health' => self::health($r),
        };
        if (in_array($kind, self::SYSTEM_KINDS, true)) {
            // 系统运行类的表没有 request_id / company_id；job 的 at 用 started_at
            unset($row['request_id'], $row['company_id']);
            $row = $extra + $row;
        } else {
            $row += $extra;
        }

        return ['table' => self::KINDS[$kind], 'source_id' => $sourceId, 'row' => $row];
    }

    /** @return array<string, mixed> */
    private static function login(array $r): array
    {
        $result = self::enum($r['result'] ?? null, ['success', 'fail']);
        if ($result === null) {
            throw new InvalidRecord('result_invalid');
        }
        $hash = is_string($r['account_hash'] ?? null) && preg_match('/^[a-f0-9]{64}$/', $r['account_hash']) ? $r['account_hash'] : null;
        $masked = Sanitizer::text($r['account_masked'] ?? null, 64);

        return [
            'user_id' => self::int($r['user_id'] ?? null),
            'account_masked' => $masked,
            'account_hash' => $hash,
            'event' => self::enum($r['event'] ?? 'login', self::LOGIN_EVENTS) ?? throw new InvalidRecord('event_invalid'),
            'method' => self::enum($r['method'] ?? 'other', self::LOGIN_METHODS) ?? 'other',
            'client' => self::slug($r['client'] ?? null, 16, '/^[a-z0-9_-]+$/'),
            'result' => $result,
            'fail_reason' => $result === 'fail' ? (self::slug(isset($r['fail_reason']) ? strtolower((string) $r['fail_reason']) : null, 48, '/^[a-z0-9_.-]+$/') ?? 'unknown') : null,
            'ip' => self::ip($r['ip'] ?? null),
            'ip_region' => Sanitizer::text($r['ip_region'] ?? null, 64),
            'ua' => Sanitizer::text($r['ua'] ?? null, 255),
            'device' => Sanitizer::text($r['device'] ?? null, 32),
        ];
    }

    /** @return array<string, mixed> */
    private static function audit(array $r): array
    {
        $module = self::slug($r['module'] ?? null, 48, '/^[a-z0-9_.-]+$/');
        $action = Sanitizer::text($r['action'] ?? null, 96);
        $result = self::enum($r['result'] ?? null, ['success', 'fail', 'denied']);
        if ($module === null || $action === null) {
            throw new InvalidRecord('module_action_required');
        }
        if ($result === null) {
            throw new InvalidRecord('result_invalid');
        }
        $level = self::int($r['level'] ?? null);

        return [
            'side' => self::enum($r['side'] ?? 'tenant', self::SIDES) ?? throw new InvalidRecord('side_invalid'),
            'actor_user_id' => self::int($r['actor_user_id'] ?? null),
            'actor_name' => Sanitizer::text($r['actor_name'] ?? null, 64),
            'actor_company_id' => self::int($r['actor_company_id'] ?? null),
            'acting_as' => Sanitizer::text($r['acting_as'] ?? null, 32),
            'module' => $module,
            'action' => $action,
            'target_type' => self::slug($r['target_type'] ?? null, 48, '/^[A-Za-z0-9_.-]+$/'),
            'target_id' => Sanitizer::text($r['target_id'] ?? null, 64),
            'target_name' => Sanitizer::text($r['target_name'] ?? null, 128),
            'method' => self::enum(isset($r['method']) ? strtoupper((string) $r['method']) : null, self::HTTP_METHODS),
            'route' => Sanitizer::text($r['route'] ?? null, 255),
            'status' => self::int($r['status'] ?? null, 999),
            'result' => $result,
            'error_code' => Sanitizer::text($r['error_code'] ?? null, 64),
            'level' => $level !== null ? max(1, min(4, $level)) : 1,
            'reason' => Sanitizer::text($r['reason'] ?? null, 255),
            'approval_id' => Sanitizer::text($r['approval_id'] ?? null, 64),
            'diff_json' => Sanitizer::json($r['diff'] ?? null),
            'ip' => self::ip($r['ip'] ?? null),
            'ua' => Sanitizer::text($r['ua'] ?? null, 255),
            'duration_ms' => self::int($r['duration_ms'] ?? null, 86400000),
        ];
    }

    /** @return array<string, mixed> */
    private static function event(array $r): array
    {
        $type = self::slug($r['type'] ?? null, 64, '/^[a-z0-9_.-]+$/');
        if ($type === null) {
            throw new InvalidRecord('type_required');
        }

        return [
            'type' => $type,
            'user_id' => self::int($r['user_id'] ?? null),
            'ref_service' => self::slug($r['ref_service'] ?? null, 48, '/^[a-z0-9._-]+$/'),
            'ref_table' => self::slug($r['ref_table'] ?? null, 64, '/^[A-Za-z0-9_.-]+$/'),
            'ref_id' => Sanitizer::text($r['ref_id'] ?? null, 64),
            'summary' => Sanitizer::text($r['summary'] ?? null, 200),
            'amount' => self::bigint($r['amount'] ?? null),
            'qty' => self::bigint($r['qty'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private static function security(array $r): array
    {
        $type = self::slug($r['type'] ?? null, 48, '/^[a-z0-9_.-]+$/');
        if ($type === null) {
            throw new InvalidRecord('type_required');
        }

        return [
            'type' => $type,
            'severity' => self::enum($r['severity'] ?? 'medium', self::SEVERITIES) ?? 'medium',
            'ip' => self::ip($r['ip'] ?? null),
            'user_id' => self::int($r['user_id'] ?? null),
            'detail_json' => Sanitizer::json($r['detail'] ?? null),
        ];
    }

    /** @return array<string, mixed> 文件日志摘要（sys_digest） */
    private static function digest(array $r): array
    {
        $service = self::slug($r['service'] ?? null, 48, '/^[a-z0-9_.-]+$/');
        $level = self::slug($r['level'] ?? null, 16, '/^[a-z0-9_]+$/');
        $sig = is_string($r['signature'] ?? null) && preg_match('/^[a-f0-9]{40}$/', $r['signature']) ? $r['signature'] : null;
        $count = self::int($r['count'] ?? null, 100000000);
        if ($service === null || $level === null || $sig === null) {
            throw new InvalidRecord('digest_fields_required');
        }
        if ($count === null || $count < 1) {
            throw new InvalidRecord('count_invalid');
        }

        return [
            'service' => $service,
            'file_key' => self::slug($r['file_key'] ?? null, 64, '/^[a-z0-9_.-]+$/'),
            'level' => $level,
            'signature' => $sig,
            'count' => $count,
            'sample' => Sanitizer::text($r['sample'] ?? null, 500),
        ];
    }

    /** @return array<string, mixed> 定时任务结果（job_runs）；at = started_at */
    private static function job(array $r, CarbonImmutable $now): array
    {
        $job = self::slug($r['job'] ?? null, 64, '/^[a-z0-9][a-z0-9._-]*$/');
        if ($job === null) {
            throw new InvalidRecord('job_required');
        }
        $code = is_numeric($r['exit_code'] ?? null) ? (int) $r['exit_code'] : null;
        if ($code === null || $code < -1 || $code > 255) {
            throw new InvalidRecord('exit_code_invalid');
        }
        $started = self::at($r['started_at'] ?? ($r['at'] ?? null), $now);
        $runs = self::int($r['runs'] ?? 1, 1000000) ?? 1;

        return [
            'at' => $started,
            'job' => $job,
            'run_user' => self::slug($r['run_user'] ?? null, 16, '/^[a-z0-9_-]+$/'),
            'started_at' => $started,
            'ended_at' => isset($r['ended_at']) ? self::at($r['ended_at'], $now) : null,
            'exit_code' => $code,
            'duration_ms' => self::int($r['duration_ms'] ?? null, 86400000 * 7),
            'runs' => max(1, $runs),
            'fails' => self::int($r['fails'] ?? null, 1000000) ?? ($code === 0 ? 0 : 1),
            'error_sample' => Sanitizer::text($r['error_sample'] ?? null, 1000),
        ];
    }

    /** @return array<string, mixed> 健康 / 磁盘 / 证书 / 积压 / 归档（health_checks） */
    private static function health(array $r): array
    {
        $target = self::slug($r['target'] ?? null, 96, '/^[A-Za-z0-9_.:\/-]+$/');
        if ($target === null) {
            throw new InvalidRecord('target_required');
        }
        if (! array_key_exists('ok', $r) || ! (is_bool($r['ok']) || in_array($r['ok'], [0, 1, '0', '1'], true))) {
            throw new InvalidRecord('ok_invalid');
        }

        return [
            'target' => $target,
            'check_kind' => self::enum($r['check_kind'] ?? 'other', self::HEALTH_KINDS) ?? 'other',
            'ok' => (bool) $r['ok'],
            'latency_ms' => self::int($r['latency_ms'] ?? null, 3600000),
            'value' => self::bigint($r['value'] ?? null),
            'detail' => Sanitizer::text($r['detail'] ?? null, 500),
        ];
    }

    // ---------------- 小工具 ----------------

    private static function at(mixed $v, CarbonImmutable $now): string
    {
        if ($v === null || $v === '') {
            return $now->format('Y-m-d H:i:s.v');
        }
        try {
            if (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^\d{9,13}(\.\d+)?$/', $v))) {
                $n = (float) $v;
                $t = $n >= 1e12 ? CarbonImmutable::createFromTimestampMs((int) $n, 'UTC') : CarbonImmutable::createFromTimestamp($n, 'UTC');
            } elseif (is_string($v) && strlen($v) <= 40) {
                $t = CarbonImmutable::parse($v, 'UTC')->setTimezone('UTC');
            } else {
                throw new InvalidRecord('at_invalid');
            }
        } catch (InvalidRecord $e) {
            throw $e;
        } catch (Throwable) {
            throw new InvalidRecord('at_invalid');
        }
        if ($t->greaterThan($now->addSeconds((int) config('logcenter.max_future_seconds', 86400)))) {
            throw new InvalidRecord('at_in_future');
        }
        if ($t->year < 2020) {
            throw new InvalidRecord('at_invalid');
        }

        return $t->format('Y-m-d H:i:s.v');
    }

    private static function int(mixed $v, int $max = PHP_INT_MAX): ?int
    {
        if ($v === null || $v === '' || is_bool($v) || ! is_numeric($v)) {
            return null;
        }
        $n = (int) $v;

        return $n < 0 || $n > $max ? null : $n;
    }

    private static function bigint(mixed $v): ?int
    {
        if ($v === null || $v === '' || is_bool($v) || ! is_numeric($v)) {
            return null;
        }

        return (int) $v;
    }

    private static function enum(mixed $v, array $allowed): ?string
    {
        return is_string($v) && in_array($v, $allowed, true) ? $v : null;
    }

    private static function slug(mixed $v, int $max, string $re): ?string
    {
        if (! is_scalar($v)) {
            return null;
        }
        $s = trim((string) $v);
        if ($s === '' || strlen($s) > $max || ! preg_match($re, $s)) {
            return null;
        }

        return $s;
    }

    private static function ip(mixed $v): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        $v = trim($v);

        return filter_var($v, FILTER_VALIDATE_IP) !== false ? $v : null;
    }
}

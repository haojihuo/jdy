<?php

namespace App\Http\Controllers;

use App\Log\LogException;
use App\Log\Sanitizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 平台端只读查询（A3 §2.5「查询维度」）：GET /api/v1/log/admin/{login|audit|events|security|access}
 *
 * 公共参数：from / to（ISO8601，或 "Y-m-d H:i:s" 按北京时间理解；默认最近 7 天，最多跨 90 天）、page、per_page（≤100）。
 * 各类筛选见 FILTERS。ip 支持精确或前缀（"10.0.*"）；action / type 支持前缀（"form.*"）。
 * 返回 {code: OK, data: {items, page, per_page, total, from, to}}；时间按 +08:00 展示（at），另给 at_utc（D5）。
 * 每次查询（条件 + 返回行数）都写 log_access_audit（谁看过日志）；/access 本身也记。
 */
class AdminQueryController extends Controller
{
    /** 参数名 => [列名, 方式]；方式：int / eq / ip / prefix / enum:<a|b> / account / min */
    private const FILTERS = [
        'login' => [
            'company_id' => ['company_id', 'int'], 'user_id' => ['user_id', 'int'], 'ip' => ['ip', 'ip'],
            'result' => ['result', 'enum:success|fail'], 'method' => ['method', 'eq'], 'event' => ['event', 'eq'],
            'request_id' => ['request_id', 'eq'], 'source' => ['source', 'eq'], 'account' => ['account_hash', 'account'],
            'fail_reason' => ['fail_reason', 'eq'],
        ],
        'audit' => [
            'company_id' => ['company_id', 'int'], 'user_id' => ['actor_user_id', 'int'], 'actor_company_id' => ['actor_company_id', 'int'],
            'side' => ['side', 'enum:tenant|platform|delegate|system|support'], 'module' => ['module', 'eq'], 'action' => ['action', 'prefix'],
            'result' => ['result', 'enum:success|fail|denied'], 'ip' => ['ip', 'ip'], 'request_id' => ['request_id', 'eq'],
            'source' => ['source', 'eq'], 'target_type' => ['target_type', 'eq'], 'target_id' => ['target_id', 'eq'], 'level' => ['level', 'min'],
        ],
        'events' => [
            'company_id' => ['company_id', 'int'], 'user_id' => ['user_id', 'int'], 'type' => ['type', 'prefix'],
            'source' => ['source', 'eq'], 'ref_service' => ['ref_service', 'eq'], 'request_id' => ['request_id', 'eq'],
        ],
        'security' => [
            'company_id' => ['company_id', 'int'], 'user_id' => ['user_id', 'int'], 'type' => ['type', 'prefix'],
            'severity' => ['severity', 'enum:low|medium|high|critical'], 'ip' => ['ip', 'ip'], 'source' => ['source', 'eq'],
            'request_id' => ['request_id', 'eq'],
        ],
        'access' => [
            'user_id' => ['user_id', 'int'], 'endpoint' => ['endpoint', 'eq'],
        ],
    ];

    private const TABLES = ['login' => 'login_logs', 'audit' => 'audit_logs', 'events' => 'event_index', 'security' => 'security_events', 'access' => 'log_access_audit'];

    /** 返回的列（不含 source_id、created_at 之类的内部列） */
    private const COLUMNS = [
        'login' => ['id', 'at', 'request_id', 'source', 'user_id', 'company_id', 'account_masked', 'event', 'method', 'client', 'result', 'fail_reason', 'ip', 'ip_region', 'ua', 'device'],
        'audit' => ['id', 'at', 'request_id', 'source', 'side', 'company_id', 'actor_user_id', 'actor_name', 'actor_company_id', 'acting_as', 'module', 'action', 'target_type', 'target_id', 'target_name', 'method', 'route', 'status', 'result', 'error_code', 'level', 'reason', 'approval_id', 'diff_json', 'ip', 'ua', 'duration_ms'],
        'events' => ['id', 'at', 'request_id', 'source', 'company_id', 'user_id', 'type', 'ref_service', 'ref_table', 'ref_id', 'summary', 'amount', 'qty'],
        'security' => ['id', 'at', 'request_id', 'source', 'company_id', 'type', 'severity', 'ip', 'user_id', 'detail_json', 'handled_by', 'handled_at'],
        'access' => ['id', 'at', 'user_id', 'company_id', 'endpoint', 'filters_json', 'rows', 'total', 'ip', 'request_id'],
    ];

    public function login(Request $r): JsonResponse
    {
        return $this->run('login', $r);
    }

    public function audit(Request $r): JsonResponse
    {
        return $this->run('audit', $r);
    }

    public function events(Request $r): JsonResponse
    {
        return $this->run('events', $r);
    }

    public function security(Request $r): JsonResponse
    {
        return $this->run('security', $r);
    }

    public function access(Request $r): JsonResponse
    {
        return $this->run('access', $r);
    }

    private function run(string $kind, Request $r): JsonResponse
    {
        $tz = (string) config('logcenter.display_timezone', 'Asia/Shanghai');
        [$from, $to] = $this->range($r, $tz);
        $perPage = max(1, min((int) config('logcenter.query.max_per_page', 100), (int) ($r->query('per_page', 20) ?: 20)));
        $page = max(1, min(1000, (int) ($r->query('page', 1) ?: 1)));   // FD3：上限 10000 → 1000（深翻页走时间范围收窄）

        $q = DB::table(self::TABLES[$kind])
            ->where('at', '>=', $from->format('Y-m-d H:i:s.v'))
            ->where('at', '<=', $to->format('Y-m-d H:i:s.v'));
        $applied = $this->filters($kind, $r, $q);

        $total = (clone $q)->count();
        $rows = $q->orderByDesc('at')->orderByDesc('id')
            ->offset(($page - 1) * $perPage)->limit($perPage)
            ->get(self::COLUMNS[$kind]);

        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->present((array) $row, $tz);
        }

        $this->recordAccess($r, $kind, $applied + ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'page' => $page, 'per_page' => $perPage], count($items), $total);

        return response()->json(['code' => 'OK', 'message' => '', 'data' => [
            'items' => $items,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'from' => $from->setTimezone($tz)->format('Y-m-d\TH:i:sP'),
            'to' => $to->setTimezone($tz)->format('Y-m-d\TH:i:sP'),
        ]], 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} UTC */
    private function range(Request $r, string $tz): array
    {
        $now = CarbonImmutable::now('UTC');
        $to = $this->time($r->query('to'), $tz) ?? $now;
        $from = $this->time($r->query('from'), $tz) ?? $to->subDays((int) config('logcenter.query.default_days', 7));
        if ($from->greaterThan($to)) {
            throw new LogException('LOG_RANGE_INVALID', '开始时间晚于结束时间', 422);
        }
        $maxDays = (int) config('logcenter.query.max_days', 90);
        if ($from->diffInSeconds($to) > $maxDays * 86400) {
            throw new LogException('LOG_RANGE_TOO_WIDE', "单次最多查 {$maxDays} 天", 422);
        }

        return [$from, $to];
    }

    private function time(mixed $v, string $tz): ?CarbonImmutable
    {
        if (! is_string($v) || trim($v) === '') {
            return null;
        }
        $v = trim($v);
        if (strlen($v) > 40) {
            throw new LogException('LOG_TIME_INVALID', '时间格式不对', 422);
        }
        try {
            // 不带时区的按展示时区（北京时间）理解
            return CarbonImmutable::parse($v, $tz)->setTimezone('UTC');
        } catch (Throwable) {
            throw new LogException('LOG_TIME_INVALID', '时间格式不对', 422);
        }
    }

    /** @return array<string, mixed> 实际生效的筛选（记访问审计用；账号只记掩码） */
    private function filters(string $kind, Request $r, Builder $q): array
    {
        $applied = [];
        foreach (self::FILTERS[$kind] as $param => [$col, $mode]) {
            $v = $r->query($param);
            if (! is_scalar($v) || trim((string) $v) === '') {
                continue;
            }
            $v = trim((string) $v);
            if (mb_strlen($v) > 128) {
                throw new LogException('LOG_FILTER_INVALID', "筛选条件 {$param} 太长", 422);
            }
            switch (true) {
                case $mode === 'int':
                case $mode === 'min':
                    if (! ctype_digit($v)) {
                        throw new LogException('LOG_FILTER_INVALID', "筛选条件 {$param} 必须是数字", 422);
                    }
                    $q->where($col, $mode === 'min' ? '>=' : '=', (int) $v);
                    $applied[$param] = (int) $v;
                    break;
                case str_starts_with($mode, 'enum:'):
                    if (! in_array($v, explode('|', substr($mode, 5)), true)) {
                        throw new LogException('LOG_FILTER_INVALID', "筛选条件 {$param} 取值不对", 422);
                    }
                    $q->where($col, $v);
                    $applied[$param] = $v;
                    break;
                case $mode === 'ip':
                    if (str_ends_with($v, '*')) {
                        $p = rtrim($v, '*');
                        if ($p === '' || ! preg_match('/^[0-9a-fA-F:.]+$/', $p)) {
                            throw new LogException('LOG_FILTER_INVALID', 'IP 前缀格式不对', 422);
                        }
                        $q->where($col, 'like', $p.'%');
                    } else {
                        if (filter_var($v, FILTER_VALIDATE_IP) === false) {
                            throw new LogException('LOG_FILTER_INVALID', 'IP 格式不对', 422);
                        }
                        $q->where($col, $v);
                    }
                    $applied[$param] = $v;
                    break;
                case $mode === 'prefix':
                    if (str_ends_with($v, '*')) {
                        $p = rtrim($v, '*');
                        $q->where($col, 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $p).'%');
                    } else {
                        $q->where($col, $v);
                    }
                    $applied[$param] = $v;
                    break;
                case $mode === 'account':
                    $key = (string) config('logcenter.hash_key', '');
                    if ($key === '') {
                        throw new LogException('LOG_ACCOUNT_SEARCH_DISABLED', '没有配置账号检索密钥，不能按账号查', 422);
                    }
                    $q->where($col, Sanitizer::accountHash($v, $key));
                    $applied[$param] = Sanitizer::maskAccount($v);
                    break;
                default:
                    $q->where($col, $v);
                    $applied[$param] = Sanitizer::text($v, 128);
            }
        }

        return $applied;
    }

    /** @param array<string, mixed> $row */
    private function present(array $row, string $tz): array
    {
        if (isset($row['at'])) {
            $utc = CarbonImmutable::parse((string) $row['at'], 'UTC');
            $row['at_utc'] = $utc->format('Y-m-d\TH:i:s.v\Z');
            $row['at'] = $utc->setTimezone($tz)->format('Y-m-d\TH:i:s.vP');
        }
        if (isset($row['handled_at'])) {
            $row['handled_at'] = CarbonImmutable::parse((string) $row['handled_at'], 'UTC')->setTimezone($tz)->format('Y-m-d\TH:i:sP');
        }
        foreach (['diff_json' => 'diff', 'detail_json' => 'detail', 'filters_json' => 'filters'] as $src => $dst) {
            if (array_key_exists($src, $row)) {
                $row[$dst] = is_string($row[$src]) ? json_decode($row[$src], true) : null;
                unset($row[$src]);
            }
        }

        return $row;
    }

    private function recordAccess(Request $r, string $kind, array $filters, int $rows, ?int $total): void
    {
        DB::table('log_access_audit')->insert([
            'at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v'),
            'user_id' => (int) $r->attributes->get('user_id'),
            'company_id' => ((int) $r->attributes->get('company_id', 0)) ?: null,
            'endpoint' => $kind,
            'filters_json' => Sanitizer::json($filters, 4096),
            'rows' => $rows,
            'total' => $total,
            'ip' => filter_var((string) $r->headers->get('X-Real-Ip', ''), FILTER_VALIDATE_IP) !== false ? (string) $r->headers->get('X-Real-Ip') : null,
            'request_id' => preg_match('/^[A-Za-z0-9._:-]{1,64}$/', (string) $r->headers->get('X-Request-Id', '')) ? (string) $r->headers->get('X-Request-Id') : null,
        ]);
    }
}

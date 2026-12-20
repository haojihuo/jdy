<?php

namespace App\Support\Jdy2;

use App\Http\Middleware\EnforceBillingFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 平台后台 X2（overlay 新增文件）：日志中心网关桥的公共逻辑 —— 调 log-service 查询 API、企业端范围与权益（E5）、结果裁剪。
 *
 * log-service 现在只有平台端查询 GET /api/v1/log/admin/{login|audit|events|security|access}
 * （X-Log-Gateway-Token + X-Platform-Admin: 1 + X-User-Id，每次查询记 log_access_audit）。
 * 企业端没有单独的接口（第一波只做了平台端），本类按「网关强制过滤」复用它：
 *   - company_id / user_id / side / level 一律由网关按登录态写死，前端传来的同名参数直接丢弃；
 *   - 额外带 X-Log-Scope: tenant（log-service 现在不认，X1 以后可据此区分来源；访问审计里的 company_id 已是该企业）。
 *
 * 企业端权限（A3 §2.6、契约 E5）：
 *   登录日志     超管 / 管理员看全企业；员工强制只看自己。免费 basic_days（7）天，完整版 full_days（90）天
 *   我的登录记录 所有成员，只看自己（user_id = 本人，不限企业）；回看天数同上
 *   操作日志     完整版；超管 / 管理员看全企业 side=tenant；员工强制只看自己
 *   平台操作记录 完整版 + 超管；side=platform、level ≥ 2；操作人只显示「平台客服 张*」
 *   导出         完整版 + 超管 / 管理员（平台操作记录只超管）
 * 「完整版」= operationLog 权益：平台企业 → 完整；计费不强制 / 豁免 / 拿不到快照 → 完整（同 D11 fail-open）；
 *  快照 features 里有 f_operation_log 以它为准；否则按版本（full_editions）。
 */
final class LogCenterGateway
{
    /** 平台端可转发的 GET 路径（相对 /api/v1/log/admin/）：小写段，最多 4 段；具体有没有由 log-service 决定（X1 新接口自动可用） */
    public const PLATFORM_PATH = '#^[a-z0-9][a-z0-9_-]{0,40}(/[a-z0-9][a-z0-9_.-]{0,80}){0,3}$#';

    public const TENANT_KINDS = ['login', 'my-login', 'audit', 'platform-ops'];

    /** 企业端各类允许透传的筛选参数（其余一律丢弃）；admin_only 里的只对超管 / 管理员生效 */
    private const TENANT_PARAMS = [
        'login' => ['allow' => ['result', 'ip', 'method', 'event', 'fail_reason', 'request_id'], 'admin_only' => ['user_id', 'account']],
        'my-login' => ['allow' => ['result', 'method', 'event'], 'admin_only' => []],
        'audit' => ['allow' => ['result', 'module', 'action', 'ip', 'request_id', 'target_type', 'target_id'], 'admin_only' => ['user_id']],
        'platform-ops' => ['allow' => ['module', 'action', 'result'], 'admin_only' => []],
    ];

    /** 企业端各类返回里去掉的列 */
    private const TENANT_DROP = [
        'login' => ['source'],
        'my-login' => ['source'],
        'audit' => ['source', 'actor_company_id', 'acting_as'],
    ];

    public static function enabled(): bool
    {
        return (bool) config('jdy2_log_center.enabled', true);
    }

    public static function configured(): bool
    {
        return (string) config('jdy2_log_center.url', '') !== '' && (string) config('jdy2_log_center.gateway_token', '') !== '';
    }

    /**
     * 调 log-service 查询 API。
     *
     * @param  array<string, mixed>  $query
     * @param  array{user_id: int, company_id: int, ip?: string, request_id?: string, scope: string, export_job?: string}  $actor
     * @return array{ok: bool, status: int, body: mixed, raw: string, headers: array<string, string>}
     */
    public static function fetch(string $endpoint, array $query, array $actor, ?string $rawQuery = null): array
    {
        $base = rtrim((string) config('jdy2_log_center.url', ''), '/');
        $token = (string) config('jdy2_log_center.gateway_token', '');
        if ($base === '' || $token === '') {
            return ['ok' => false, 'status' => 503, 'body' => null, 'raw' => '', 'headers' => []];
        }
        $headers = [
            'Accept' => 'application/json',
            'X-Log-Gateway-Token' => $token,
            'X-Platform-Admin' => '1',
            'X-User-Id' => (string) $actor['user_id'],
            'X-Company-Id' => (string) $actor['company_id'],
            'X-Log-Scope' => $actor['scope'],
        ];
        $ip = (string) ($actor['ip'] ?? '');
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            $headers['X-Real-Ip'] = $ip;
            $headers['X-Forwarded-For'] = $ip;
        }
        $rid = (string) ($actor['request_id'] ?? '');
        if ($rid !== '' && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $rid) === 1) {
            $headers['X-Request-Id'] = $rid;
        }
        if (isset($actor['export_job']) && is_string($actor['export_job'])) {
            $headers['X-Log-Export-Job'] = $actor['export_job'];
        }
        $url = $base.'/api/v1/log/admin/'.$endpoint;
        if ($rawQuery !== null && $rawQuery !== '') {
            $url .= '?'.$rawQuery;
        } elseif ($query !== []) {
            $url .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        try {
            $r = Http::withHeaders($headers)->timeout((int) config('jdy2_log_center.timeout', 15))->connectTimeout(3)->get($url);
        } catch (Throwable $e) {
            Log::warning('jdy2_log_center.unavailable', ['endpoint' => $endpoint, 'reason' => mb_substr($e->getMessage(), 0, 300)]);

            return ['ok' => false, 'status' => 503, 'body' => null, 'raw' => '', 'headers' => []];
        }
        $out = [];
        foreach (['Content-Type', 'Retry-After', 'Cache-Control'] as $h) {
            $v = $r->header($h);
            if (is_string($v) && $v !== '') {
                $out[$h] = $v;
            }
        }

        return ['ok' => $r->successful(), 'status' => $r->status(), 'body' => $r->json(), 'raw' => $r->body(), 'headers' => $out];
    }

    // ------------------------------------------------------------------ 企业端范围

    /**
     * 当前登录人的企业端日志能力（前端 context 接口也返回它）。
     *
     * @return array{company_id: int, user_id: int, role: string, is_admin: bool, is_super: bool, tier: string, days: int,
     *               can: array{login_all: bool, operation: bool, platform_ops: bool, delegation: bool, export: bool}}
     */
    public static function tenantPlan(Request $request): array
    {
        $cid = GatewayIdentity::companyId($request);
        $uid = GatewayIdentity::userId($request);
        $role = BillingContext::companyRole($request);
        $isSuper = $role === BillingContext::ROLE_SUPER_ADMIN;
        $isAdmin = $isSuper || $role === BillingContext::ROLE_ADMIN;
        $full = self::fullTier($cid, $uid);
        $t = (array) config('jdy2_log_center.tenant', []);

        return [
            'company_id' => $cid,
            'user_id' => $uid,
            'role' => $role,
            'is_admin' => $isAdmin,
            'is_super' => $isSuper,
            'tier' => $full ? 'full' : 'basic',
            'days' => $full ? (int) ($t['full_days'] ?? 90) : (int) ($t['basic_days'] ?? 7),
            'can' => [
                'login_all' => $isAdmin,
                'operation' => $full,
                'platform_ops' => $full && $isSuper,
                'delegation' => $isSuper,
                'export' => $full && $isAdmin,
            ],
        ];
    }

    /** operationLog 权益（E5）；见类注释 */
    public static function fullTier(int $companyId, int $userId): bool
    {
        if ($companyId <= 0) {
            return false;
        }
        if (GatewayIdentity::isPlatformCompany($companyId, $userId) === true) {
            return true;
        }
        if (! (bool) config('atomic.billing_enforce', true)) {
            return true;
        }
        $snap = EnforceBillingFeatures::snapshot($companyId);
        if ($snap === null) {
            return true;
        }
        if (($snap['exempt'] ?? false) === true || ($snap['enforce'] ?? true) === false) {
            return true;
        }
        $key = (string) config('jdy2_log_center.tenant.feature_key', 'f_operation_log');
        $features = $snap['features'] ?? null;
        if (is_array($features) && array_key_exists($key, $features)) {
            $on = $features[$key];

            return ! ($on === 0 || $on === '0' || $on === false || $on === null);
        }
        $edition = strtoupper((string) ($snap['edition'] ?? ''));

        return $edition !== '' && in_array($edition, (array) config('jdy2_log_center.tenant.full_editions', []), true);
    }

    /**
     * 企业端某类查询要发给 log-service 的 [endpoint, query]；不允许时返回错误 [status, code, message, data]。
     *
     * @param  array<string, mixed>  $plan  tenantPlan()
     * @param  array<string, mixed>  $input  前端参数（query string）
     * @return array{0: string, 1: array<string, mixed>}|array{error: array{0: int, 1: string, 2: string, 3: mixed}}
     */
    public static function tenantQuery(string $kind, array $plan, array $input): array
    {
        if (! in_array($kind, self::TENANT_KINDS, true)) {
            return ['error' => [404, 'HTTP_404', '资源不存在', null]];
        }
        $needFull = in_array($kind, ['audit', 'platform-ops'], true);
        if ($needFull && $plan['tier'] !== 'full') {
            return ['error' => [403, EnforceBillingFeatures::CODE, '当前套餐未开通「操作日志」，升级套餐后可查看操作日志与平台操作记录。',
                ['feature' => 'operationLog', 'name' => '操作日志', 'upgrade_to' => 'BASIC']]];
        }
        if ($kind === 'platform-ops' && ! $plan['is_super']) {
            return ['error' => [403, 'TENANT_LOG_FORBIDDEN', '只有企业超级管理员可以查看平台操作记录。', null]];
        }

        $spec = self::TENANT_PARAMS[$kind];
        $q = [];
        foreach ($spec['allow'] as $p) {
            if (isset($input[$p]) && is_scalar($input[$p]) && trim((string) $input[$p]) !== '') {
                $q[$p] = mb_substr(trim((string) $input[$p]), 0, 128);
            }
        }
        if ($plan['is_admin']) {
            foreach ($spec['admin_only'] as $p) {
                if (isset($input[$p]) && is_scalar($input[$p]) && trim((string) $input[$p]) !== '') {
                    $q[$p] = mb_substr(trim((string) $input[$p]), 0, 128);
                }
            }
        }

        $range = self::tenantRange($input, (int) $plan['days']);
        if (isset($range['error'])) {
            return $range;
        }
        [$from, $to] = $range;
        $q['from'] = $from;
        $q['to'] = $to;
        $q['page'] = max(1, min(10000, (int) ($input['page'] ?? 1) ?: 1));
        $q['per_page'] = max(1, min(100, (int) ($input['per_page'] ?? 20) ?: 20));

        // 强制范围：放最后写，覆盖任何同名参数
        switch ($kind) {
            case 'login':
                $q['company_id'] = $plan['company_id'];
                if (! $plan['is_admin']) {
                    $q['user_id'] = $plan['user_id'];
                }

                return ['login', $q];
            case 'my-login':
                $q['user_id'] = $plan['user_id'];

                return ['login', $q];
            case 'audit':
                $q['company_id'] = $plan['company_id'];
                $q['side'] = 'tenant';
                if (! $plan['is_admin']) {
                    $q['user_id'] = $plan['user_id'];
                }

                return ['audit', $q];
            default: // platform-ops
                $q['company_id'] = $plan['company_id'];
                $q['side'] = 'platform';
                $q['level'] = 2;

                return ['audit', $q];
        }
    }

    /**
     * 企业端时间范围：不早于「现在 − days」，不晚于现在。不带时区的按北京时间理解。返回 ISO8601（+08:00）。
     *
     * @param  array<string, mixed>  $input
     * @return array{0: string, 1: string}|array{error: array{0: int, 1: string, 2: string, 3: mixed}}
     */
    public static function tenantRange(array $input, int $days): array
    {
        $tz = 'Asia/Shanghai';
        $now = CarbonImmutable::now($tz);
        $floor = $now->subDays(max(1, $days));
        try {
            $to = self::parseTime($input['to'] ?? null, $tz) ?? $now;
            $from = self::parseTime($input['from'] ?? null, $tz) ?? $floor;
        } catch (Throwable) {
            return ['error' => [422, 'LOG_TIME_INVALID', '时间格式不对', null]];
        }
        if ($to->greaterThan($now)) {
            $to = $now;
        }
        if ($from->lessThan($floor)) {
            $from = $floor;
        }
        if ($to->lessThan($from)) {
            // 整段都在可查范围之外（或起止颠倒）：查一个空窗口，前端照常显示「没有记录」
            $to = $from;
        }

        return [$from->format('Y-m-d\TH:i:sP'), $to->format('Y-m-d\TH:i:sP')];
    }

    private static function parseTime(mixed $v, string $tz): ?CarbonImmutable
    {
        if (! is_string($v) || trim($v) === '') {
            return null;
        }
        $v = trim($v);
        if (strlen($v) > 40) {
            throw new \InvalidArgumentException('time too long');
        }

        return CarbonImmutable::parse($v, $tz)->setTimezone($tz);
    }

    /**
     * 企业端返回裁剪：去内部列；平台操作记录的操作人只显示「平台客服 张*」，不给 id / IP / UA / diff。
     *
     * @param  array<int, mixed>  $items
     * @return list<array<string, mixed>>
     */
    public static function tenantItems(string $kind, array $items): array
    {
        $out = [];
        foreach ($items as $row) {
            if (! is_array($row)) {
                continue;
            }
            if ($kind === 'platform-ops') {
                $out[] = [
                    'id' => $row['id'] ?? null,
                    'at' => $row['at'] ?? null,
                    'at_utc' => $row['at_utc'] ?? null,
                    'actor_display' => self::platformActor($row['actor_name'] ?? null),
                    'module' => $row['module'] ?? null,
                    'action' => $row['action'] ?? null,
                    'target_type' => $row['target_type'] ?? null,
                    'target_id' => $row['target_id'] ?? null,
                    'target_name' => $row['target_name'] ?? null,
                    'result' => $row['result'] ?? null,
                    'level' => $row['level'] ?? null,
                    'reason' => $row['reason'] ?? null,
                    'request_id' => $row['request_id'] ?? null,
                ];

                continue;
            }
            foreach (self::TENANT_DROP[$kind] ?? [] as $k) {
                unset($row[$k]);
            }
            $out[] = $row;
        }

        return $out;
    }

    public static function platformActor(mixed $name): string
    {
        $name = is_string($name) ? trim($name) : '';
        if ($name === '') {
            return '平台客服';
        }

        return '平台客服 '.mb_substr($name, 0, 1).'*';
    }
}

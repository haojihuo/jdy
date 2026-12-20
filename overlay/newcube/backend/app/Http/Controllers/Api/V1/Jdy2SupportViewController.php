<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Jdy2SupportViewGuard;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2OpsActor;
use App\Support\Jdy2\Jdy2SupportViewClient;
use App\Support\Jdy2\Jdy2SupportViewTwoFactor;
use App\Support\Jdy2\LogCenterGateway;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Y3 只读代查看·网关桥（overlay 新增文件；契约 product/24 Y3；交接单 product/admin-handoff/Y3.md）。
 *
 * 平台端 /api/v1/platform/customer-center/support/{path} → custops /api/v1/platform/support-view/{path'}
 *   （守卫 customer_center 规则 = 平台企业超管 / 管理员；Y1 预登记的权限点 ops:customer:support:view / sensitive / approve）
 *   GET  grants?company_id=            某企业的授权
 *   POST requests                       发起（2FA）
 *   GET  changes?status=&limit=         X4 同形审单列表（前端 createReviewApi('/platform/customer-center/support')）
 *   POST changes/{id}/approve           复核通过（2FA，另一位员工）      → custops requests/changes/{id}/approve
 *   POST changes/{id}/reject            拒绝（写原因；2FA，与 Y1 表 stepup always 一致）
 *   POST changes/{id}/withdraw          撤回（本人）
 *   POST requests/{id}/enter            申请人进入 → 一次性进入码（2FA）
 *   POST sessions/{id}/reenter          support 标签页刷新恢复 → 新进入码（本人、会话进行中）
 *   POST exchange {code}                进入码换只读 token（本人）
 *   POST sessions/{id}/end              结束会话（作废网关校验缓存）
 *   GET  sessions?scope=mine|live|all   会话列表
 * 企业端 /api/v1/tenant/support-grants（企业超管；平台企业、委托会话、代查看会话不行）
 *   GET  /                 生效与最近授权（含申请 / 会话，员工只显示「平台客服 张*」）
 *   POST /                 生成授权 {minutes 15–240, ticket_no?, note?}（范围固定只读）
 *   POST /{id}/revoke      撤销（进行中的会话立即失效）
 *   GET  /access-log       每一次访问记录（log-service side=support、本企业；只给时间 / 员工打码 / 方法 / 路径 / 结果）
 * 代查看标签页 /api/v1/support-view/{session|exit}：由 Jdy2SupportViewGuard 回答；没带只读 token 走到这里 = 404。
 *
 * 下游头全部重拼（浏览器发来的 X-Ops-2fa-* / X-Ops-Staff-Id 等一律不带）。开关关 → 404 SUPPORT_VIEW_DISABLED。
 */
class Jdy2SupportViewController extends Controller
{
    private const ID = '[1-9][0-9]{0,17}';

    /** 平台端：[方法, 网关路径正则, custops 路径模板, 是否要 2FA] */
    private const PLATFORM_ROUTES = [
        ['GET', '#^grants$#', 'grants', false],
        ['POST', '#^requests$#', 'requests', true],
        ['GET', '#^changes$#', 'requests/changes', false],
        ['POST', '#^changes/([1-9][0-9]{0,17})/approve$#', 'requests/changes/{1}/approve', true],
        ['POST', '#^changes/([1-9][0-9]{0,17})/reject$#', 'requests/changes/{1}/reject', true], // Y1 表 approve|reject = stepup always
        ['POST', '#^changes/([1-9][0-9]{0,17})/withdraw$#', 'requests/changes/{1}/withdraw', false],
        ['POST', '#^requests/([1-9][0-9]{0,17})/enter$#', 'requests/{1}/enter', true],
        ['POST', '#^sessions/([1-9][0-9]{0,17})/reenter$#', 'sessions/{1}/reenter', false],
        ['POST', '#^sessions/([1-9][0-9]{0,17})/end$#', 'sessions/{1}/end', false],
        ['GET', '#^sessions$#', 'sessions', false],
        ['POST', '#^exchange$#', 'exchange', false],
    ];

    public function platform(Request $request, ?string $path = null): Response
    {
        if (! self::enabled()) {
            return self::error(404, 'SUPPORT_VIEW_DISABLED', '代查看功能未开启');
        }
        $uid = GatewayIdentity::userId($request);
        if (GatewayIdentity::companyId($request) <= 0 || $uid <= 0) {
            return self::error(401, 'MISSING_AUTH_CONTEXT', '未登录或没有选择企业。');
        }
        if ($request->attributes->get('jdy2_delegate') !== null || $request->attributes->get(Jdy2SupportViewGuard::ATTR) !== null
            || ! BillingContext::isPlatformAdmin($request)) {
            Log::warning('jdy2_support_view.platform_denied', ['user_id' => $uid, 'path' => $request->path()]);

            return self::error(403, 'PLATFORM_ONLY', '只有平台企业的管理员可以操作。');
        }
        $path = trim((string) $path, '/');
        $method = strtoupper($request->getRealMethod());
        $target = null;
        $needs2fa = false;
        foreach (self::PLATFORM_ROUTES as [$m, $re, $tpl, $tfa]) {
            if (preg_match($re, $path, $mm) === 1) {
                if ($m !== $method) {
                    return self::error(405, 'HTTP_405', '不支持的请求方式');
                }
                $target = isset($mm[1]) ? str_replace('{1}', $mm[1], $tpl) : $tpl;
                $needs2fa = $tfa;
                break;
            }
        }
        if ($target === null) {
            return self::error(404, 'HTTP_404', '资源不存在');
        }
        $actor = Jdy2OpsActor::of($request);
        $headers = [
            'X-Company-Id' => (string) GatewayIdentity::companyId($request),
            'X-User-Id' => (string) $uid,
            'X-Company-Role' => BillingContext::companyRole($request),
            'X-Platform-Admin' => '1',
            'X-User-Name' => rawurlencode($actor['name']),
        ];
        $staff = $request->attributes->get('jdy2_ops_staff');
        $staffId = is_array($staff) ? (int) ($staff['staff_id'] ?? 0) : 0;
        if ($needs2fa) {
            $v = Jdy2SupportViewTwoFactor::verify($request, $uid);
            if (! $v['ok']) {
                return self::error((int) $v['status'], (string) $v['code'], (string) $v['message'], $v['code'] === Jdy2SupportViewTwoFactor::STEP_UP ? ['step_up' => true] : null);
            }
            $headers['X-Ops-2fa-User'] = (string) $uid;
            $headers['X-Ops-2fa-At'] = (string) (int) $v['at'];
            if ($staffId <= 0 && (int) ($v['staff_id'] ?? 0) > 0) {
                $staffId = (int) $v['staff_id'];
            }
        }
        if ($staffId > 0) {
            $headers['X-Ops-Staff-Id'] = (string) $staffId;
        }
        $qs = $method === 'GET' ? (string) $request->getQueryString() : '';
        $res = self::custops($request, $method, '/api/v1/platform/support-view/'.$target.($qs !== '' ? '?'.$qs : ''), $headers);
        if ($res->getStatusCode() < 300 && preg_match('#^(sessions/[0-9]+/end|changes/[0-9]+/(reject|withdraw))$#', $path) === 1) {
            Jdy2SupportViewClient::bump();
        }

        return $res;
    }

    public function tenant(Request $request, ?string $path = null): Response
    {
        if (! self::enabled()) {
            return self::error(404, 'SUPPORT_VIEW_DISABLED', '代查看功能未开启');
        }
        $cid = GatewayIdentity::companyId($request);
        $uid = GatewayIdentity::userId($request);
        if ($cid <= 0 || $uid <= 0) {
            return self::error(401, 'MISSING_AUTH_CONTEXT', '未登录或没有选择企业。');
        }
        if ($request->attributes->get('jdy2_delegate') !== null || $request->attributes->get(Jdy2SupportViewGuard::ATTR) !== null) {
            return self::error(403, 'SUPPORT_SELF_ONLY', '委托或代查看会话不能管理平台协助授权');
        }
        if (in_array($cid, (array) config('jdy2_support_view.platform_company_ids', [1]), true)) {
            return self::error(403, 'SUPPORT_PLATFORM_COMPANY', '平台企业不能授权代查看');
        }
        if (BillingContext::companyRole($request) !== BillingContext::ROLE_SUPER_ADMIN) {
            return self::error(403, 'SUPER_ADMIN_ONLY', '只有企业超级管理员能管理平台协助授权');
        }
        $path = trim((string) $path, '/');
        $method = strtoupper($request->getRealMethod());
        if ($path === 'access-log') {
            return $method === 'GET' ? $this->accessLog($request, $cid, $uid) : self::error(405, 'HTTP_405', '不支持的请求方式');
        }
        if ($path === '' && in_array($method, ['GET', 'POST'], true)) {
            $target = '';
        } elseif ($method === 'POST' && preg_match('#^('.self::ID.')/revoke$#', $path, $m) === 1) {
            $target = '/'.$m[1].'/revoke';
        } else {
            return self::error($path === '' ? 405 : 404, $path === '' ? 'HTTP_405' : 'HTTP_404', $path === '' ? '不支持的请求方式' : '资源不存在');
        }
        $me = $request->attributes->get('jdy2_me');
        $name = is_array($me) ? (string) ($me['display_name'] ?? $me['username'] ?? '') : '';
        $res = self::custops($request, $method, '/api/v1/tenant/support-grants'.$target, [
            'X-Company-Id' => (string) $cid,
            'X-User-Id' => (string) $uid,
            'X-Company-Role' => BillingContext::ROLE_SUPER_ADMIN,
            'X-User-Name' => rawurlencode(mb_substr(trim($name), 0, 64)),
        ]);
        if ($target !== '' && $res->getStatusCode() < 300) {
            Jdy2SupportViewClient::bump(); // 撤销即失效：网关校验缓存全部作废
        }

        return $res;
    }

    /** 代查看标签页接口：只读 token 由 Jdy2SupportViewGuard 回答；走到这里说明没带只读 token */
    public function session(): JsonResponse
    {
        return self::error(404, 'SUPPORT_SESSION_NOT_FOUND', '当前不在代查看会话中');
    }

    /** 企业端：每一次访问记录（log-service audit side=support，本企业） */
    private function accessLog(Request $request, int $cid, int $uid): Response
    {
        if (! LogCenterGateway::configured()) {
            return self::error(503, 'LOG_UNAVAILABLE', '访问记录暂时查不到（日志服务未配置）');
        }
        $days = max(1, min(90, (int) config('jdy2_support_view.access_log_days', 90)));
        $query = [
            'side' => 'support',
            'company_id' => $cid,
            'from' => CarbonImmutable::now('UTC')->subDays($days)->format('Y-m-d\TH:i:s\Z'),
            'to' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'page' => max(1, min(1000, (int) $request->query('page', 1))),
            'per_page' => max(1, min(100, (int) $request->query('per_page', 50))),
        ];
        $sid = (string) $request->query('session_id', '');
        if ($sid !== '' && ctype_digit($sid)) {
            $query['target_type'] = 'support_session';
            $query['target_id'] = $sid;
        }
        $rid = $request->attributes->get('jdy2_request_id');
        $r = LogCenterGateway::fetch('audit', $query, [
            'user_id' => $uid, 'company_id' => $cid, 'ip' => (string) $request->ip(),
            'request_id' => is_string($rid) ? $rid : '', 'scope' => 'tenant',
        ]);
        if (! $r['ok'] || ! is_array($r['body']) || ! is_array($r['body']['data'] ?? null)) {
            return self::error(in_array($r['status'], [400, 422], true) ? 422 : 503, 'LOG_UNAVAILABLE', '访问记录暂时查不到，请稍后再试');
        }
        $data = $r['body']['data'];
        $items = [];
        foreach ((array) ($data['items'] ?? []) as $row) {
            if (! is_array($row) || ($row['side'] ?? null) !== 'support' || (int) ($row['company_id'] ?? 0) !== $cid) {
                continue;
            }
            $items[] = [
                'at' => $row['at'] ?? null,
                'staff' => LogCenterGateway::platformActor($row['actor_name'] ?? null),
                'session_id' => isset($row['target_id']) ? (int) $row['target_id'] : null,
                'session_no' => $row['target_name'] ?? null,
                'action' => $row['action'] ?? null,
                'method' => $row['method'] ?? null,
                'route' => $row['route'] ?? null,
                'status' => isset($row['status']) ? (int) $row['status'] : null,
                'result' => $row['result'] ?? null,
                'error_code' => $row['error_code'] ?? null,
            ];
        }

        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => [
            'items' => $items, 'page' => (int) ($data['page'] ?? 1), 'per_page' => (int) ($data['per_page'] ?? 50), 'total' => (int) ($data['total'] ?? count($items)),
        ]]);
    }

    private static function enabled(): bool
    {
        return (bool) config('jdy2_support_view.enabled', false) && Jdy2SupportViewClient::configured();
    }

    /** @param array<string, string> $headers */
    private static function custops(Request $request, string $method, string $pathAndQuery, array $headers): Response
    {
        $base = rtrim((string) config('jdy2_custops.url', ''), '/');
        $headers += [
            'Accept' => 'application/json',
            'X-Custops-Gateway-Token' => (string) config('jdy2_custops.gateway_token', ''),
            'X-Forwarded-For' => (string) $request->ip(),
        ];
        $rid = $request->attributes->get('jdy2_request_id');
        if (is_string($rid) && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $rid) === 1) {
            $headers['X-Request-Id'] = $rid;
        }
        try {
            $client = Http::withHeaders($headers)->timeout((int) config('jdy2_custops.timeout', 15))->connectTimeout(3);
            if ($method !== 'GET') {
                $raw = $request->getContent();
                $client = $client->withBody($raw !== '' ? $raw : '{}', 'application/json');
            }
            $r = $client->send($method, $base.$pathAndQuery);
        } catch (Throwable $e) {
            Log::warning('jdy2_support_view.custops_unreachable', ['error' => class_basename($e)]);

            return self::error(503, 'CUSTOPS_UNAVAILABLE', '客户中心服务暂时不可用，请稍后再试。');
        }
        $json = $r->json();
        if (! is_array($json)) {
            return self::error(503, 'CUSTOPS_UNAVAILABLE', '客户中心服务暂时不可用，请稍后再试。');
        }
        if (in_array($r->status(), [401, 403], true) && ($json['code'] ?? '') === 'CUSTOPS_FORBIDDEN') {
            // 网关口令配错：别让前端以为是「没权限」
            Log::warning('jdy2_support_view.custops_token_rejected');

            return self::error(503, 'CUSTOPS_UNAVAILABLE', '客户中心服务暂时不可用，请稍后再试。');
        }

        return response()->json($json, $r->status())->header('Cache-Control', 'no-store, private');
    }

    /** @param array<string, mixed>|null $data */
    private static function error(int $status, string $code, string $message, ?array $data = null): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status);
    }
}

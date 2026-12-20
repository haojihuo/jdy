<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 客户中心（custops-service）转发（overlay 新增文件，平台后台 W2；方案 A2 C4，契约 product/admin-handoff/C0 §4）。
 *
 *   /api/v1/platform/customer-center/{path}  →  custops /api/v1/platform/customer-center/{path}
 *
 * 只有平台企业的超管 / 管理员（BillingContext::isPlatformAdmin，与守卫 customer_center 规则同一判断），否则 403 PLATFORM_ONLY。
 * 请求头全部由网关重新拼，浏览器发来的同名头一个都不带过去：
 *   X-Custops-Gateway-Token（网关 .env CUSTOPS_GATEWAY_TOKEN）、X-Company-Id / X-User-Id / X-Company-Role（登录状态）、
 *   X-Platform-Admin: 1、X-Forwarded-For（网关看到的客户端地址）、X-Request-Id（网关 Jdy2AuditTap 签发的那个，客户端带来的已被它覆盖；custops 审计用它对上网关日志）。
 * 只转 JSON（custops 没有上传接口）；响应状态码和 body 原样回去；custops 连不上 / 没配置 → 503 CUSTOPS_UNAVAILABLE。
 * CUSTOMER_CENTER_ENABLED=false → 404。
 */
class CustopsBridgeController extends Controller
{
    private const PREFIX = '/api/v1/platform/customer-center';

    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'DELETE'];

    private const PASS_RESPONSE_HEADERS = ['Content-Type', 'Retry-After', 'Cache-Control'];

    public function forward(Request $request, ?string $path = null): Response
    {
        if (! (bool) config('jdy2_custops.enabled', true)) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        $path = $this->normalizePath($path);
        if ($path === null) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        if ($companyId <= 0 || $userId <= 0) {
            return $this->error(401, 'MISSING_AUTH_CONTEXT', '未登录或没有选择企业。');
        }
        if (! BillingContext::isPlatformAdmin($request)) {
            Log::warning('jdy2_custops.denied', ['company_id' => $companyId, 'user_id' => $userId, 'path' => $request->path()]);

            return $this->error(403, 'PLATFORM_ONLY', '只有平台企业的管理员可以操作。');
        }
        $method = strtoupper($request->method());
        if (! in_array($method, self::METHODS, true)) {
            return $this->error(405, 'HTTP_405', '不支持的请求方式');
        }

        $base = rtrim((string) config('jdy2_custops.url', ''), '/');
        $token = (string) config('jdy2_custops.gateway_token', '');
        if ($base === '' || $token === '') {
            return $this->unavailable('custops 未配置');
        }

        $url = $base.self::PREFIX.($path === '' ? '' : '/'.$path);
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $headers = [
            'Accept' => 'application/json',
            'X-Custops-Gateway-Token' => $token,
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => BillingContext::companyRole($request),
            'X-Platform-Admin' => '1',
            'X-Forwarded-For' => (string) $request->ip(),
        ];
        $rid = (string) $request->headers->get('X-Request-Id', '');
        if ($rid !== '' && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $rid) === 1) {
            $headers['X-Request-Id'] = $rid;
        }
        // 平台后台 Y1：ops.perm 解析到的员工 / 本人 2FA 凭证已验 / 数据范围（base64 JSON：{module: {type, ids, expires_at}}，没登记的模块 = all）；浏览器同名头不透传，这里只用网关属性重拼
        $opsStaff = $request->attributes->get('jdy2_ops_staff');
        if (is_array($opsStaff) && (int) ($opsStaff['staff_id'] ?? 0) > 0) {
            $headers['X-Ops-Staff-Id'] = (string) (int) $opsStaff['staff_id'];
            $headers['X-Ops-Scope'] = base64_encode((string) json_encode((object) (array) ($opsStaff['scopes'] ?? []), JSON_UNESCAPED_UNICODE));
        }
        if ((int) $request->attributes->get('jdy2_ops_verified', 0) > 0) {
            $headers['X-Ops-Verified'] = '1';
            // 只在网关已验过（OpsStepUp：签名 / 时效 / 本人）时才转凭证，custops 可再交 ops-service 复核；没验过的浏览器头一律不转
            $vt = trim((string) $request->headers->get((string) config('jdy2_ops.verify_header', 'X-Ops-Verify-Token'), ''));
            if ($vt !== '' && strlen($vt) <= 512 && preg_match('/^ovt1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $vt) === 1) {
                $headers['X-Ops-Verify-Token'] = $vt;
            }
        }

        try {
            $client = Http::withHeaders($headers)->timeout((int) config('jdy2_custops.timeout', 15))->connectTimeout(3);
            $options = [];
            if (! in_array($method, ['GET', 'HEAD'], true)) {
                $raw = $request->getContent();
                if ($raw !== '') {
                    $client = $client->withBody($raw, 'application/json');
                }
            }
            $response = $client->send($method, $url, $options);
        } catch (Throwable $e) {
            return $this->unavailable($e->getMessage());
        }

        return $this->relay($response);
    }

    private function relay(ClientResponse $response): Response
    {
        $status = $response->status();
        $body = $response->body();
        if (in_array($status, [502, 503, 504], true) && ! is_array(json_decode($body, true))) {
            return $this->unavailable('upstream '.$status);
        }
        $out = response($body, $status);
        foreach (self::PASS_RESPONSE_HEADERS as $h) {
            $v = $response->header($h);
            if (is_string($v) && $v !== '') {
                $out->headers->set($h, $v);
            }
        }
        if (! $out->headers->has('Content-Type')) {
            $out->headers->set('Content-Type', 'application/json');
        }

        return $out;
    }

    /** 去首尾斜杠、合并重复斜杠；带 ..、反斜杠、%、控制字符的一律当不存在 */
    private function normalizePath(?string $path): ?string
    {
        $path = trim((string) $path);
        if ($path === '') {
            return '';
        }
        if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, '%') || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return null;
        }

        return (string) preg_replace('#/+#', '/', trim($path, '/'));
    }

    private function unavailable(string $reason): Response
    {
        Log::warning('jdy2_custops.unavailable', ['reason' => mb_substr($reason, 0, 300)]);

        return $this->error(503, 'CUSTOPS_UNAVAILABLE', '客户中心服务暂时不可用，请稍后再试。');
    }

    private function error(int $status, string $code, string $message): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status);
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\OpsDirectory;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 平台员工与权限（ops-service）转发（overlay 新增文件，平台后台 Y1；发布稿 product/admin-handoff/Y1-权限点.md §7）。
 *
 *   /api/v1/ops/{me|2fa|staff|roles|permissions|sod|scopes}[/{path}]  →  ops-service 同路径
 *
 * 只有平台企业的超管 / 管理员（与守卫 ops_staff 规则同一判断），否则 403 PLATFORM_ONLY；ops-service 再按员工与权限点判。
 * 头全部由网关重拼：X-Ops-Gateway-Token、X-Company-Id / X-User-Id / X-Company-Role、X-User-Name（rawurlencode）、X-Platform-Admin: 1、
 * X-Forwarded-For、X-Request-Id；只透传 X-Ops-Verify-Token（格式校验过的）。浏览器发来的其他同名头、Authorization 一律不带。
 * 写请求成功后清掉本人与目标员工在网关的画像缓存（变更立即对自己可见；别人最长 30 秒）。
 * ops-service 没配置 / 连不上 / 非 JSON 5xx → 503 OPS_UNAVAILABLE。
 */
class OpsBridgeController extends Controller
{
    public const SECTIONS = 'me|2fa|staff|roles|permissions|sod|scopes';

    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'DELETE'];

    private const PASS_RESPONSE_HEADERS = ['Content-Type', 'Retry-After', 'Cache-Control'];

    public function forward(Request $request, string $section, ?string $path = null): Response
    {
        $path = $this->normalizePath($path);
        if ($path === null || preg_match('#^('.self::SECTIONS.')$#', $section) !== 1) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        if ($companyId <= 0 || $userId <= 0) {
            return $this->error(401, 'MISSING_AUTH_CONTEXT', '未登录或没有选择企业。');
        }
        if (! BillingContext::isPlatformAdmin($request)) {
            Log::warning('jdy2_ops_bridge.denied', ['company_id' => $companyId, 'user_id' => $userId, 'path' => $request->path()]);

            return $this->error(403, 'PLATFORM_ONLY', '只有平台企业的管理员可以操作。');
        }
        $method = strtoupper($request->method());
        if (! in_array($method, self::METHODS, true)) {
            return $this->error(405, 'HTTP_405', '不支持的请求方式');
        }
        if (! OpsDirectory::configured()) {
            return $this->unavailable('ops-service 未配置');
        }

        $url = rtrim((string) config('jdy2_ops.url'), '/').'/api/v1/ops/'.$section.($path === '' ? '' : '/'.$path);
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }
        $me = $request->attributes->get('jdy2_me');
        $name = is_array($me) ? (string) ($me['nickname'] ?? $me['name'] ?? $me['username'] ?? '') : '';
        $headers = [
            'Accept' => 'application/json',
            'X-Ops-Gateway-Token' => (string) config('jdy2_ops.gateway_token'),
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => BillingContext::companyRole($request),
            'X-User-Name' => rawurlencode(mb_substr($name, 0, 64)),
            'X-Platform-Admin' => '1',
            'X-Forwarded-For' => (string) $request->ip(),
        ];
        $rid = (string) $request->headers->get('X-Request-Id', '');
        if ($rid !== '' && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $rid) === 1) {
            $headers['X-Request-Id'] = $rid;
        }
        $vt = trim((string) $request->headers->get('X-Ops-Verify-Token', ''));
        if ($vt !== '' && strlen($vt) <= 512 && preg_match('/^ovt1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $vt) === 1) {
            $headers['X-Ops-Verify-Token'] = $vt;
        }

        try {
            $client = Http::withHeaders($headers)->timeout(15)->connectTimeout(3);
            if (! in_array($method, ['GET', 'HEAD'], true)) {
                $raw = $request->getContent();
                $client = $client->withBody($raw !== '' ? $raw : '{}', 'application/json');
            }
            $response = $client->send($method, $url);
        } catch (Throwable $e) {
            return $this->unavailable(class_basename($e));
        }
        if (! in_array($method, ['GET', 'HEAD'], true) && $response->successful()) {
            OpsDirectory::forget($userId); // 目标员工的缓存由 30 秒 TTL 兜底（网关不知道目标的 user_id）
        }

        return $this->relay($response);
    }

    private function relay(ClientResponse $response): Response
    {
        $status = $response->status();
        $body = $response->body();
        if ($status >= 500 && ! is_array(json_decode($body, true))) {
            return $this->unavailable('upstream '.$status);
        }
        if ($status === 403 && str_contains($body, 'OPS_GATEWAY_ONLY')) {
            return $this->unavailable('gateway token mismatch');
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
        Log::warning('jdy2_ops_bridge.unavailable', ['reason' => mb_substr($reason, 0, 200)]);

        return $this->error(503, 'OPS_UNAVAILABLE', '权限服务暂时不可用，请稍后再试。');
    }

    private function error(int $status, string $code, string $message): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status);
    }
}

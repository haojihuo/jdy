<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 企业官网（site-service）转发（overlay 新增文件；契约 product/28 S1，接口 product/site-handoff/S1-接口.md §1.2 / §9）。
 *
 *   /api/v1/website/{path}        →  site /api/v1/website/{path}        企业端（登录 + 企业有效；管理员 / f_website 由 site-service 判）
 *   /api/v1/website-admin/{path}  →  site /api/v1/website-admin/{path}  平台端（守卫 website_admin 规则先拦，这里再判 isPlatformAdmin）
 *
 * 请求头全部由网关重新拼，浏览器发来的同名头一个都不带：X-Site-Gateway-Token、X-Company-Id / X-User-Id / X-Company-Role、
 * X-User-Name（rawurlencode）、X-Forwarded-For、X-Request-Id（网关签发的那个）；平台端另加 X-Platform-Admin: 1 与 ops 员工 / 2FA 凭证（同 Custops 桥）。
 * 请求体：JSON 原样；multipart/form-data（素材上传）按字段与文件重拼（≤ 12MB）。
 * 响应：状态码与 body 原样；只回 Content-Type / Retry-After / Cache-Control / Content-Disposition，
 * text/html（编辑器预览）另回 site 发的 CSP（sandbox）与 nosniff。site 连不上 / 没配置 → 503 SITE_UNAVAILABLE；SITE_ENABLED=false → 404。
 */
class WebsiteBridgeController extends Controller
{
    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'];

    private const PASS_RESPONSE_HEADERS = ['Content-Type', 'Retry-After', 'Cache-Control', 'Content-Disposition'];

    private const HTML_HEADERS = ['Content-Security-Policy', 'X-Content-Type-Options', 'Referrer-Policy'];

    private const MAX_UPLOAD = 12 * 1024 * 1024;

    public function tenant(Request $request, ?string $path = null): Response
    {
        return $this->forward($request, '/api/v1/website', $path, false);
    }

    public function platform(Request $request, ?string $path = null): Response
    {
        return $this->forward($request, '/api/v1/website-admin', $path, true);
    }

    private function forward(Request $request, string $prefix, ?string $path, bool $platform): Response
    {
        if (! (bool) config('jdy2_website.enabled', true)) {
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
        if ($platform && ! BillingContext::isPlatformAdmin($request)) {
            Log::warning('jdy2_website.denied', ['company_id' => $companyId, 'user_id' => $userId, 'path' => $request->path()]);

            return $this->error(403, 'PLATFORM_ONLY', '只有平台企业的管理员可以操作。');
        }
        $method = strtoupper($request->method());
        if (! in_array($method, self::METHODS, true)) {
            return $this->error(405, 'HTTP_405', '不支持的请求方式');
        }

        $base = rtrim((string) config('jdy2_website.url', ''), '/');
        $token = (string) config('jdy2_website.gateway_token', '');
        if ($base === '' || $token === '') {
            return $this->unavailable('site 未配置');
        }
        $url = $base.$prefix.($path === '' ? '' : '/'.$path);
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $headers = [
            'Accept' => (string) ($request->headers->get('Accept') ?: 'application/json'),
            'X-Site-Gateway-Token' => $token,
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => BillingContext::companyRole($request),
            'X-Forwarded-For' => (string) $request->ip(),
        ];
        if (! preg_match('#^[A-Za-z0-9*/+.,;= -]{1,200}$#', $headers['Accept'])) {
            $headers['Accept'] = 'application/json';
        }
        $me = $request->attributes->get('jdy2_me');
        $name = is_array($me) ? trim((string) ($me['nickname'] ?? $me['name'] ?? $me['username'] ?? '')) : '';
        if ($name !== '') {
            $headers['X-User-Name'] = rawurlencode(mb_substr($name, 0, 64)); // 审核 / 留痕显示用（S5）；rawurlencode 同 Ops 桥
        }
        $rid = (string) $request->headers->get('X-Request-Id', '');
        if ($rid !== '' && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $rid) === 1) {
            $headers['X-Request-Id'] = $rid;
        }
        if ($platform) {
            $headers['X-Platform-Admin'] = '1';
            $opsStaff = $request->attributes->get('jdy2_ops_staff');
            if (is_array($opsStaff) && (int) ($opsStaff['staff_id'] ?? 0) > 0) {
                $headers['X-Ops-Staff-Id'] = (string) (int) $opsStaff['staff_id'];
                $headers['X-Ops-Scope'] = base64_encode((string) json_encode((object) (array) ($opsStaff['scopes'] ?? []), JSON_UNESCAPED_UNICODE));
            }
            if ((int) $request->attributes->get('jdy2_ops_verified', 0) > 0) {
                $headers['X-Ops-Verified'] = '1';
                $vt = trim((string) $request->headers->get((string) config('jdy2_ops.verify_header', 'X-Ops-Verify-Token'), ''));
                if ($vt !== '' && strlen($vt) <= 512 && preg_match('/^ovt1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $vt) === 1) {
                    $headers['X-Ops-Verify-Token'] = $vt;
                }
            }
        }

        try {
            $client = Http::withHeaders($headers)->timeout((int) config('jdy2_website.timeout', 120))->connectTimeout(3)->withoutRedirecting();
            $options = [];
            if (! in_array($method, ['GET', 'HEAD'], true)) {
                $ctype = strtolower((string) $request->headers->get('Content-Type', ''));
                if (str_starts_with($ctype, 'multipart/form-data') || $request->allFiles() !== []) {
                    $parts = $this->multipart($client, $request);
                    if ($parts === null) {
                        return $this->error(413, 'PAYLOAD_TOO_LARGE', '文件太大（单个不超过 10MB）。');
                    }
                    [$client, $fields] = $parts;
                    $options = ['multipart' => $fields]; // PendingRequest::send 会把 attach 的文件并进来
                } else {
                    $raw = $request->getContent();
                    if ($raw !== '') {
                        $client = $client->withBody($raw, 'application/json');
                    }
                }
            }
            $response = $client->send($method, $url, $options);
        } catch (Throwable $e) {
            return $this->unavailable($e->getMessage());
        }

        return $this->relay($response);
    }

    /**
     * multipart：只转普通字段（标量）和上传文件；总大小超限返回 null。
     *
     * @return array{0: \Illuminate\Http\Client\PendingRequest, 1: array<string, string>}|null
     */
    private function multipart(\Illuminate\Http\Client\PendingRequest $client, Request $request): ?array
    {
        $client = $client->asMultipart();
        $total = 0;
        foreach ($request->allFiles() as $name => $file) {
            foreach (is_array($file) ? $file : [$file] as $f) {
                if (! $f instanceof UploadedFile || ! $f->isValid()) {
                    continue;
                }
                $total += (int) $f->getSize();
                if ($total > self::MAX_UPLOAD) {
                    return null;
                }
                $fname = preg_replace('/[\x00-\x1f\x7f"\\\\\/]/u', '', (string) $f->getClientOriginalName()) ?: 'file';
                $client = $client->attach((string) $name, (string) file_get_contents($f->getRealPath()), mb_substr($fname, 0, 120));
            }
        }
        $fields = [];
        foreach ($request->request->all() as $k => $v) {
            if (is_scalar($v) && is_string($k) && preg_match('/^[A-Za-z0-9_]{1,40}$/', $k) === 1) {
                $fields[$k] = (string) $v;
            }
        }

        return [$client, $fields];
    }

    private function relay(ClientResponse $response): Response
    {
        $status = $response->status();
        $body = $response->body();
        $ctype = strtolower((string) $response->header('Content-Type'));
        if (in_array($status, [502, 503, 504], true) && ! is_array(json_decode($body, true))) {
            return $this->unavailable('upstream '.$status);
        }
        if ($status >= 300 && $status < 400) {
            return $this->error(502, 'SITE_BAD_RESPONSE', '官网服务返回了跳转。');
        }
        $out = response($body, $status);
        foreach (self::PASS_RESPONSE_HEADERS as $h) {
            $v = $response->header($h);
            if (is_string($v) && $v !== '') {
                $out->headers->set($h, $v);
            }
        }
        if (str_starts_with($ctype, 'text/html')) {
            foreach (self::HTML_HEADERS as $h) {
                $v = $response->header($h);
                if (is_string($v) && $v !== '') {
                    $out->headers->set($h, $v);
                }
            }
            if (! $out->headers->has('Content-Security-Policy')) {
                $out->headers->set('Content-Security-Policy', 'sandbox; default-src \'none\'');
            }
            $out->headers->set('X-Content-Type-Options', 'nosniff');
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
        Log::warning('jdy2_website.unavailable', ['reason' => mb_substr($reason, 0, 300)]);

        return $this->error(503, 'SITE_UNAVAILABLE', '企业官网服务暂时不可用，请稍后再试。');
    }

    private function error(int $status, string $code, string $message): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status);
    }
}

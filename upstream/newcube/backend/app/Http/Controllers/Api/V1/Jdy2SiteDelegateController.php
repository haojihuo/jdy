<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 官网代建授权 Q3：网关转发（overlay 新增文件；契约 product/29 J5 / J7，交接单 product/site-handoff/Q3.md）。
 *
 * editor()  /api/v1/website-delegate/{grant}/{path}
 *   1. SITE_DELEGATE_ENABLED（不看 PARTNER_DELEGATION_ENABLED）；委托会话（影子 token，jdy2_delegate）不许走这里；
 *   2. 问 site-service GET /api/v1/site-delegate/internal/resolve?grant=（带服务商自己的企业 / 用户 / 角色）：
 *      授权存在、发给这家服务商企业、生效（撤销 / 过期立即失效）、本人可用、服务商仍是正常伙伴 → 拿到客户企业 id；否则原样回错误；
 *   3. 转 site-service /api/v1/website/{path}：X-Company-Id = 客户企业，X-User-Id = 服务商员工，X-Company-Role = site_delegate（标记，
 *      site-service 的 DelegateIdentity 认出后才换成 admin；它不在时 S1 的 site.admin 直接 403），再加授权号、服务商企业、服务商角色、
 *      时间戳和 HMAC 签名（与 site-service App\SiteDelegate\Services\DelegateSignature 同一算法，绑死授权 / 人 / 方法 / 路径）；
 *   4. 回包原样（JSON、预览 text/html），只带白名单响应头。
 * partner() /api/v1/site-delegate/{path} → site-service 同路径，服务商自己的企业身份；internal/* 一律 404。
 *
 * 浏览器带来的同名头一个都不转（全部由这里重拼）。site-service 侧还会按 PathPolicy 再收一层（授权管理、撤回、改 slug、AI、
 * 没「直接发布」权限的发布 → 待客户确认），这里不重复那张表，避免两边口径漂移。
 */
class Jdy2SiteDelegateController extends Controller
{
    private const CONNECT_TIMEOUT = 3;

    private const ROLE_MARKER = 'site_delegate';

    private const PASS_RESPONSE_HEADERS = ['Content-Type', 'Content-Disposition', 'Retry-After', 'Cache-Control', 'Content-Security-Policy', 'X-Robots-Tag'];

    public function editor(Request $request, string $grant, ?string $path = null): Response
    {
        if (($deny = $this->precheck($request)) !== null) {
            return $deny;
        }
        if (preg_match('/^SD[0-9A-Z]{8,30}$/', $grant) !== 1) {
            return $this->error(404, 'SITE_DELEGATE_NOT_FOUND', '代建项目不存在');
        }
        $path = $this->normalizePath($path);
        if ($path === null) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        $partnerCompanyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        $role = BillingContext::companyRole($request);

        // 2. 解析授权（每个请求都问：撤销 / 过期要立即生效，不缓存）
        try {
            $res = Http::withHeaders($this->identityHeaders($request, $partnerCompanyId, $userId, $role))
                ->connectTimeout(self::CONNECT_TIMEOUT)->timeout((int) config('jdy2_site_delegate.resolve_timeout', 5))
                ->acceptJson()->get($this->base().'/api/v1/site-delegate/internal/resolve', ['grant' => $grant]);
        } catch (Throwable $e) {
            return $this->unavailable($e->getMessage());
        }
        if (! $res->successful()) {
            return $this->relay($res);
        }
        $targetCompanyId = (int) $res->json('data.company_id', 0);
        if ($targetCompanyId <= 0 || $targetCompanyId === $partnerCompanyId || (string) $res->json('data.grant_no', '') !== $grant) {
            Log::warning('jdy2_site_delegate.bad_resolve', ['grant' => $grant]);

            return $this->unavailable('bad resolve');
        }

        // 3. 转发（签名绑定方法 + 路径）
        $method = strtoupper($request->method());
        $target = 'api/v1/website'.($path === '' ? '' : '/'.$path);
        $ts = time();
        $token = (string) config('jdy2_site_delegate.gateway_token', '');
        $sig = self::sign($token, $grant, $targetCompanyId, $userId, $partnerCompanyId, $role, $ts, $method, $target);
        $headers = [
            'Accept' => (string) ($request->headers->get('Accept') ?: 'application/json'),
            'X-Site-Gateway-Token' => $token,
            'X-Company-Id' => (string) $targetCompanyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => self::ROLE_MARKER,
            'X-Request-Id' => $this->requestId($request),
            'X-Forwarded-For' => (string) $request->ip(),
            'X-Site-Delegate-Grant' => $grant,
            'X-Site-Delegate-Partner-Company' => (string) $partnerCompanyId,
            'X-Site-Delegate-Role' => $role,
            'X-Site-Delegate-Ts' => (string) $ts,
            'X-Site-Delegate-Sig' => $sig,
        ];

        return $this->forward($request, $target, $headers, (int) config('jdy2_site_delegate.timeout', 60));
    }

    public function partner(Request $request, ?string $path = null): Response
    {
        if (($deny = $this->precheck($request)) !== null) {
            return $deny;
        }
        $path = $this->normalizePath($path);
        if ($path === null || strtolower(explode('/', $path, 2)[0]) === 'internal') {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        $headers = $this->identityHeaders($request, GatewayIdentity::companyId($request), GatewayIdentity::userId($request), BillingContext::companyRole($request));
        $headers['Accept'] = 'application/json';

        return $this->forward($request, 'api/v1/site-delegate'.($path === '' ? '' : '/'.$path), $headers, 30);
    }

    /**
     * 与 site-service DelegateSignature::sign 同一算法（改一边必须改另一边；两边测试各自锁定一组向量）。
     */
    public static function sign(string $gatewayToken, string $grantNo, int $companyId, int $userId, int $partnerCompanyId, string $role, int $ts, string $method, string $path): string
    {
        $key = hash_hmac('sha256', 'jdy2-site-delegate-v1', $gatewayToken);
        $path = trim(explode('?', (string) preg_replace('#/{2,}#', '/', $path), 2)[0], '/');
        $payload = implode("\n", ['v1', $grantNo, (string) $companyId, (string) $userId, (string) $partnerCompanyId, $role, (string) $ts, strtoupper($method), $path]);

        return hash_hmac('sha256', $payload, $key);
    }

    // ───────────────────────── 内部 ─────────────────────────

    private function precheck(Request $request): ?Response
    {
        if (! (bool) config('jdy2_site_delegate.enabled', true)) {
            return $this->error(404, 'SITE_DELEGATE_DISABLED', '代建授权功能未开启');
        }
        if ($this->base() === '' || (string) config('jdy2_site_delegate.gateway_token', '') === '') {
            return $this->unavailable('site-service 未配置');
        }
        if (GatewayIdentity::companyId($request) <= 0 || GatewayIdentity::userId($request) <= 0) {
            return $this->error(401, 'MISSING_AUTH_CONTEXT', '未登录或没有选择企业。');
        }
        // 合作伙伴委托会话（影子成员 token，F 包 jdy2_delegate）代表的是客户企业里的影子身份，不许再借道代建
        if (is_array($request->attributes->get('jdy2_delegate'))) {
            return $this->error(403, 'SITE_DELEGATE_IN_DELEGATION', '委托会话里不能使用官网代建，请回到伙伴中心操作');
        }

        return null;
    }

    /** @return array<string, string> */
    private function identityHeaders(Request $request, int $companyId, int $userId, string $role): array
    {
        return [
            'X-Site-Gateway-Token' => (string) config('jdy2_site_delegate.gateway_token', ''),
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => $role,
            'X-Request-Id' => $this->requestId($request),
            'X-Forwarded-For' => (string) $request->ip(),
        ];
    }

    /** @param  array<string, string>  $headers */
    private function forward(Request $request, string $target, array $headers, int $timeout): Response
    {
        $method = strtoupper($request->method());
        if (! in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $this->error(405, 'HTTP_405', '不支持的请求方式');
        }
        $url = $this->base().'/'.$target;
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }
        $client = Http::withHeaders($headers)->connectTimeout(self::CONNECT_TIMEOUT)->timeout($timeout);
        try {
            [$client, $options] = $this->withRequestBody($client, $request, $method);
            $response = $client->send($method, $url, $options);
        } catch (Throwable $e) {
            return $this->unavailable($e->getMessage());
        }

        return $this->relay($response);
    }

    /** @return array{0: PendingRequest, 1: array<string, mixed>} */
    private function withRequestBody(PendingRequest $client, Request $request, string $method): array
    {
        if (in_array($method, ['GET', 'HEAD'], true)) {
            return [$client, []];
        }
        $contentType = (string) $request->headers->get('Content-Type', '');
        if (stripos($contentType, 'multipart/form-data') !== false || $request->allFiles() !== []) {
            $parts = [];
            foreach ($this->flatten($request->request->all()) as $name => $value) {
                $parts[] = ['name' => $name, 'contents' => $value];
            }
            foreach ($this->flattenFiles($request->allFiles()) as $name => $file) {
                $parts[] = [
                    'name' => $name,
                    'contents' => (string) file_get_contents($file->getRealPath()),
                    'filename' => $file->getClientOriginalName(),
                    'headers' => ['Content-Type' => $file->getClientMimeType() ?: 'application/octet-stream'],
                ];
            }

            return [$client->asMultipart(), ['multipart' => $parts]];
        }
        $raw = $request->getContent();
        if ($raw === '' && $method === 'DELETE') {
            return [$client, []];
        }

        return [$client->withBody($raw, $contentType !== '' ? $contentType : 'application/json'), []];
    }

    /** @return array<string, string> */
    private function flatten(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $name = $prefix === '' ? (string) $k : $prefix.'['.$k.']';
            if (is_array($v)) {
                $out += $this->flatten($v, $name);
            } elseif ($v !== null) {
                $out[$name] = is_bool($v) ? ($v ? '1' : '0') : (string) $v;
            }
        }

        return $out;
    }

    /** @return array<string, UploadedFile> */
    private function flattenFiles(array $files, string $prefix = ''): array
    {
        $out = [];
        foreach ($files as $k => $f) {
            $name = $prefix === '' ? (string) $k : $prefix.'['.$k.']';
            if (is_array($f)) {
                $out += $this->flattenFiles($f, $name);
            } elseif ($f instanceof UploadedFile && $f->isValid()) {
                $out[$name] = $f;
            }
        }

        return $out;
    }

    private function relay(ClientResponse $response): Response
    {
        $status = $response->status();
        $body = $response->body();
        if (in_array($status, [502, 503, 504], true) && ! is_array(json_decode($body, true))) {
            return $this->unavailable('upstream '.$status);
        }
        $out = response($body, $status);
        $hasType = false;
        foreach (self::PASS_RESPONSE_HEADERS as $h) {
            $v = $response->header($h);
            if (is_string($v) && $v !== '') {
                $out->headers->set($h, $v);
                $hasType = $hasType || $h === 'Content-Type';
            }
        }
        if (! $hasType) {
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

    private function requestId(Request $request): string
    {
        $rid = (string) $request->headers->get('X-Request-Id', '');

        return preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $rid) === 1 ? $rid : (string) Str::uuid();
    }

    private function base(): string
    {
        return rtrim((string) config('jdy2_site_delegate.site_url', ''), '/');
    }

    private function unavailable(string $reason): Response
    {
        Log::warning('jdy2_site_delegate.unavailable', ['reason' => mb_substr($reason, 0, 300)]);

        return response()->json(['code' => 'UPSTREAM_UNAVAILABLE', 'message' => '企业官网服务暂时不可用，请稍后再试。', 'data' => ['service' => 'site-service']], 503);
    }

    private function error(int $status, string $code, string $message): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status);
    }
}

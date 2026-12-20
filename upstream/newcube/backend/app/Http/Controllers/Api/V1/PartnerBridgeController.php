<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 合作伙伴（partner-service）转发（overlay 新增文件，合作伙伴 I 包；契约 product/13 §2、§3、§6.1）。
 * 写法照 BillingBridgeController（同一套请求体重拼、响应头白名单、路径规整）。
 *
 *   /api/v1/partner/*         → partner /api/v1/partner/*          登录用户（企业端 / 伙伴端）
 *   /api/v1/partner/admin/*   → partner /api/v1/partner/admin/*    只有平台企业的管理员，否则网关直接 403 PLATFORM_ONLY
 *   内部前缀 /api/v1/internal/partner/* 不经过这里（网关没有这条路由）；/api/v1/partner/internal/* 这种变体直接 404。
 *
 * 请求头全部由网关重新拼（契约 §2），浏览器发来的同名头一个都不带过去：
 *   X-Partner-Gateway-Token、X-Company-Id、X-User-Id、X-Company-Role（super_admin/admin/member）、X-Platform-Admin（1/0）、X-Forwarded-For；
 *   委托会话（F 包的鉴权中间件在 request attributes 里写了 jdy2_delegate）再带 X-Delegate-Id、X-Real-User-Id。
 * 角色与平台管理员的判断和 billing 共用 BillingContext（同一个口径：菜单能看到的，点进去就不会 403）。
 * 响应的状态码和 body 原样回给前端（§2 的错误码由前端 usePartnerError 统一认）；连不上 / 超时 / 没配置 → 503 UPSTREAM_UNAVAILABLE。
 */
class PartnerBridgeController extends Controller
{
    private const TIMEOUT = 30;

    private const CONNECT_TIMEOUT = 3;

    public const SERVICE = 'partner-service';

    /** 回给浏览器时从 partner 响应里带回的头（文件代理要 Content-Disposition；其余一律不带） */
    private const PASS_RESPONSE_HEADERS = ['Content-Type', 'Content-Disposition', 'Content-Length', 'Retry-After', 'Cache-Control'];

    /** 企业端 / 伙伴端：/api/v1/partner/{path} */
    public function enterprise(Request $request, ?string $path = null): Response
    {
        $path = $this->normalizePath($path);
        if ($path === null) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        $first = strtolower(explode('/', $path, 2)[0]);
        // 路由上 admin 在前面先匹配；这里再兜一道（大小写、重复斜杠之类的变体不许绕进平台端）
        if ($first === 'admin') {
            return $this->admin($request, substr($path, 5));
        }
        // 内部接口只在 /api/v1/internal/partner/*，这里不会转到那儿；partner/internal/* 这种写法也不给转（防 partner-service 将来在这个前缀下放内部路由）
        if ($first === 'internal') {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }

        return $this->forward($request, '/api/v1/partner'.($path === '' ? '' : '/'.$path), BillingContext::isPlatformAdmin($request));
    }

    /** 平台端：/api/v1/partner/admin/{path} */
    public function admin(Request $request, ?string $path = null): Response
    {
        $path = $this->normalizePath($path);
        if ($path === null) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        if (! BillingContext::isPlatformAdmin($request)) {
            Log::warning('jdy2_partner.admin_denied', [
                'company_id' => GatewayIdentity::companyId($request),
                'user_id' => GatewayIdentity::userId($request),
                'path' => $request->path(),
            ]);

            return $this->error(403, 'PLATFORM_ONLY', '只有平台企业的管理员可以操作。');
        }

        return $this->forward($request, '/api/v1/partner/admin'.($path === '' ? '' : '/'.$path), true);
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * 委托会话的两个头。F 包在鉴权中间件里把委托上下文写进 request attributes 的 jdy2_delegate：
     *   ['delegate_id' => 委托单 id（也接受 delegation_id / id）, 'real_user_id' => 伙伴员工本人的 user_id]
     * 不存在、或 id 不是正整数 → 不加（普通会话）。
     *
     * @return array<string, string>
     */
    public static function delegateHeaders(Request $request): array
    {
        $d = $request->attributes->get('jdy2_delegate');
        if (! is_array($d)) {
            return [];
        }
        $id = (int) ($d['delegate_id'] ?? $d['delegation_id'] ?? $d['id'] ?? 0);
        $real = (int) ($d['real_user_id'] ?? 0);
        if ($id <= 0) {
            return [];
        }
        $out = ['X-Delegate-Id' => (string) $id];
        if ($real > 0) {
            $out['X-Real-User-Id'] = (string) $real;
        }

        return $out;
    }

    private function forward(Request $request, string $targetPath, bool $platformAdmin): Response
    {
        $base = rtrim((string) config('atomic.partner_url', ''), '/');
        $token = (string) config('atomic.partner_gateway_token', '');
        if ($base === '' || $token === '') {
            return $this->unavailable('partner 未配置');
        }
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        // 自然人主体（契约 Z3）也要先登录一个企业上下文才能进来：网关的会话总是绑企业的
        if ($companyId <= 0 || $userId <= 0) {
            return $this->error(401, 'MISSING_AUTH_CONTEXT', '未登录或没有选择企业。');
        }

        $url = $base.$targetPath;
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $client = Http::withHeaders(array_merge([
            'Accept' => 'application/json',
            'X-Partner-Gateway-Token' => $token,
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => BillingContext::companyRole($request),
            'X-Platform-Admin' => $platformAdmin ? '1' : '0',
            'X-Forwarded-For' => (string) $request->ip(),
        ], self::delegateHeaders($request)))->connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT);

        $method = strtoupper($request->method());
        if (! in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $this->error(405, 'HTTP_405', '不支持的请求方式');
        }

        try {
            [$client, $options] = $this->withRequestBody($client, $request, $method);
            $response = $client->send($method, $url, $options);
        } catch (ConnectionException $e) {
            return $this->unavailable($e->getMessage());
        } catch (Throwable $e) {
            return $this->unavailable($e->getMessage());
        }

        return $this->relay($response);
    }

    /**
     * 请求体：JSON 等原样（逐字节）转发并保留 Content-Type；multipart（资质、案例附件直传）按字段 + 文件重新拼。
     *
     * @return array{0: PendingRequest, 1: array<string, mixed>}
     */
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

    /** partner 的响应原样回去；nginx / fpm 层的 502、503、504（不是 partner 自己的 JSON）视为不可用 */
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
                if ($h === 'Content-Length') {
                    continue; // 由框架按实际 body 重算，透传反而可能和压缩后的长度对不上
                }
                $out->headers->set($h, $v);
                $hasType = $hasType || $h === 'Content-Type';
            }
        }
        if (! $hasType) {
            $out->headers->set('Content-Type', 'application/json');
        }

        return $out;
    }

    /** 相对路径规整：去首尾斜杠、合并重复斜杠；带 ..、反斜杠、%、控制字符的一律当不存在 */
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
        Log::warning('jdy2_partner.unavailable', ['reason' => mb_substr($reason, 0, 300)]);

        return response()->json([
            'code' => 'UPSTREAM_UNAVAILABLE',
            'message' => '合作伙伴服务暂时不可用，请稍后再试。',
            'data' => ['service' => self::SERVICE],
        ], 503);
    }

    private function error(int $status, string $code, string $message): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status);
    }
}

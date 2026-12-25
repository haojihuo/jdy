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
 * 套餐 · 钱包 · 支付（billing-service）转发（overlay 新增文件，套餐钱包 D 包；契约 product/10 §2、§5.3、§5.4）。
 *
 *   /api/v1/billing/*              → billing /api/v1/billing/*          登录用户（企业端）
 *   /api/v1/billing/admin/*        → billing /api/v1/billing/admin/*    只有平台企业的管理员，否则网关直接 403
 *   POST /api/v1/pay/notify/{ch}   → billing /api/v1/pay/notify/{ch}    不鉴权，请求体原样（逐字节）转发，靠渠道验签
 *
 * 请求头全部由网关重新拼，浏览器发来的 X-Company-Id / X-User-Id / X-Company-Role / X-Platform-Admin / X-Billing-* 一个都不带过去：
 *   - 身份四项取网关鉴权中间件算出来的登录状态（BillingContext）；
 *   - X-Billing-Gateway-Token 取网关 .env 的 BILLING_GATEWAY_TOKEN；
 *   - X-Forwarded-For 是网关看到的客户端地址（只信任本机反代，见 bootstrap/app.php 的 trustProxies）；
 *   - 不带 Authorization / Cookie：billing 用不着用户的登录令牌。
 * 响应的状态码和 body 原样回给前端（§5.1 的错误码由前端统一认）；billing 连不上 / 没配置 → 503 BILLING_UNAVAILABLE。
 */
class BillingBridgeController extends Controller
{
    private const TIMEOUT = 30;

    /** 回调转发时不带过去的请求头（小写）：身份、口令、逐跳头、网关自己会重写的头 */
    private const NOTIFY_DROP_HEADERS = [
        'host', 'content-length', 'connection', 'keep-alive', 'transfer-encoding', 'te', 'trailer', 'upgrade', 'expect',
        'authorization', 'cookie', 'proxy-authorization', 'accept-encoding',
        'x-real-ip', 'x-company-id', 'x-user-id', 'x-company-role', 'x-platform-admin', 'x-service-name',
    ];

    /** 回调转发时按前缀丢掉的请求头 */
    private const NOTIFY_DROP_PREFIXES = ['x-forwarded-', 'x-billing-', 'x-internal-', 'x-gateway-', 'x-jdy2-'];

    /** 回给浏览器时从 billing 响应里带回的头（其余一律不带，免得 billing 的 Set-Cookie 之类漏出去） */
    private const PASS_RESPONSE_HEADERS = ['Content-Type', 'Content-Disposition', 'Retry-After', 'Cache-Control'];

    /** 企业端：/api/v1/billing/{path} */
    public function enterprise(Request $request, ?string $path = null): Response
    {
        $path = $this->normalizePath($path);
        if ($path === null) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        if (Jdy2ReleaseExportController::isPartPath($path)) {
            return $this->error(404, 'HTTP_404', '资源不存在'); // 整包导出的下载只走专用的分段转发
        }
        // 路由上 admin 在前面先匹配；这里再兜一道（大小写、重复斜杠之类的变体不许绕进平台端）
        if (strtolower(explode('/', $path, 2)[0]) === 'admin') {
            return $this->admin($request, substr($path, 5));
        }

        return $this->forward($request, '/api/v1/billing'.($path === '' ? '' : '/'.$path), BillingContext::isPlatformAdmin($request));
    }

    /** 平台端：/api/v1/billing/admin/{path} */
    public function admin(Request $request, ?string $path = null): Response
    {
        $path = $this->normalizePath($path);
        if ($path === null) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        if (! BillingContext::isPlatformAdmin($request)) {
            Log::warning('jdy2_billing.admin_denied', [
                'company_id' => GatewayIdentity::companyId($request),
                'user_id' => GatewayIdentity::userId($request),
                'path' => $request->path(),
            ]);

            return $this->error(403, 'PLATFORM_ONLY', '只有平台企业的管理员可以操作。');
        }

        return $this->forward($request, '/api/v1/billing/admin'.($path === '' ? '' : '/'.$path), true);
    }

    /** 支付回调：POST /api/v1/pay/notify/{channel}，不鉴权，请求体逐字节原样转发 */
    public function notify(Request $request, string $channel): Response
    {
        [$base, $token] = $this->target();
        if ($base === '' || $token === '') {
            return $this->unavailable('billing 未配置');
        }

        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $lname = strtolower((string) $name);
            if (in_array($lname, self::NOTIFY_DROP_HEADERS, true) || $this->hasPrefix($lname, self::NOTIFY_DROP_PREFIXES)) {
                continue;
            }
            if ($lname === 'content-type') {
                continue; // 由 withBody 单独设置，保持原值
            }
            // Symfony 把头名转成了小写；按常见写法还原大小写（Wechatpay-Signature），HTTP 头本身不分大小写，只是日志里好认
            $headers[implode('-', array_map('ucfirst', explode('-', $lname)))] = implode(', ', (array) $values);
        }
        // 身份头一律盖成「无人」：回调没有登录态，浏览器 / 渠道自己写的同名头不起作用
        $headers['X-Company-Id'] = '0';
        $headers['X-User-Id'] = '0';
        $headers['X-Company-Role'] = BillingContext::ROLE_MEMBER;
        $headers['X-Platform-Admin'] = '0';
        $headers['X-Billing-Gateway-Token'] = $token;
        $headers['X-Forwarded-For'] = (string) $request->ip();

        $url = $base.'/api/v1/pay/notify/'.rawurlencode($channel);
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }
        $contentType = (string) $request->headers->get('Content-Type', '');

        try {
            $response = Http::withHeaders($headers)
                ->timeout(self::TIMEOUT)
                ->withBody($request->getContent(), $contentType !== '' ? $contentType : 'application/octet-stream')
                ->post($url);
        } catch (ConnectionException $e) {
            return $this->unavailable($e->getMessage());
        } catch (Throwable $e) {
            return $this->unavailable($e->getMessage());
        }

        return $this->relay($response);
    }

    // ---------------------------------------------------------------------------------------------

    /** @return array{0: string, 1: string} [billing 根地址, 网关口令] */
    private function target(): array
    {
        return [
            rtrim((string) config('atomic.billing_url', ''), '/'),
            (string) config('atomic.billing_gateway_token', ''),
        ];
    }

    private function forward(Request $request, string $targetPath, bool $platformAdmin): Response
    {
        [$base, $token] = $this->target();
        if ($base === '' || $token === '') {
            return $this->unavailable('billing 未配置');
        }
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        if ($companyId <= 0 || $userId <= 0) {
            return $this->error(401, 'MISSING_AUTH_CONTEXT', '未登录或没有选择企业。');
        }

        $url = $base.$targetPath;
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $client = Http::withHeaders([
            'Accept' => 'application/json',
            'X-Billing-Gateway-Token' => $token,
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => BillingContext::companyRole($request),
            'X-Platform-Admin' => $platformAdmin ? '1' : '0',
            'X-Forwarded-For' => (string) $request->ip(),
        ])->timeout(self::TIMEOUT);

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
     * 请求体：JSON 等原样（逐字节）转发并保留 Content-Type；multipart（转账回单直传，契约允许也可以传 oss 文件 id）
     * 在 PHP 里已经被拆成字段和文件，读不到原文，按字段 + 文件重新拼一份 multipart。
     *
     * @return array{0: PendingRequest, 1: array<string, mixed>} [client, send() 的选项]
     */
    private function withRequestBody(PendingRequest $client, Request $request, string $method): array
    {
        if (in_array($method, ['GET', 'HEAD'], true)) {
            return [$client, []];
        }
        $contentType = (string) $request->headers->get('Content-Type', '');
        if (stripos($contentType, 'multipart/form-data') !== false || $request->allFiles() !== []) {
            // 直接给 send() 一份 multipart 段落表（attach() 只在 post() 这类便捷方法里才会被并进去）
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

    /** @return array<string, string> 嵌套字段拍平成 a[b][c] 形式 */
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

    /** billing 的响应原样回去；nginx / fpm 层的 502、503、504（不是 billing 自己的 JSON）视为 billing 不可用 */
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

    /** 相对路径规整：去首尾斜杠、合并重复斜杠；带 ..、反斜杠、% 、控制字符的一律当不存在（转发目标只能在指定前缀下面） */
    private function normalizePath(?string $path): ?string
    {
        $path = trim((string) $path);
        if ($path === '') {
            return '';
        }
        if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, '%') || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return null;
        }
        $path = (string) preg_replace('#/+#', '/', trim($path, '/'));

        return $path;
    }

    /** @param list<string> $prefixes */
    private function hasPrefix(string $name, array $prefixes): bool
    {
        foreach ($prefixes as $p) {
            if (str_starts_with($name, $p)) {
                return true;
            }
        }

        return false;
    }

    private function unavailable(string $reason): Response
    {
        Log::warning('jdy2_billing.unavailable', ['reason' => mb_substr($reason, 0, 300)]);

        return $this->error(503, 'BILLING_UNAVAILABLE', '计费服务暂时不可用，请稍后再试。');
    }

    private function error(int $status, string $code, string $message): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status);
    }
}

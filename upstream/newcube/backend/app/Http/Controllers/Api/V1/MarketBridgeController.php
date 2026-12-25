<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\MarketClient;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 应用市场（market-service，127.0.0.1:9226）转发与网关自答接口（overlay 新增文件，市场 MG 包；契约 product/15 §2、§3、§6.1、MZ14、MZ15）。
 * 转发部分照 PartnerBridgeController（请求体重拼、响应头白名单、路径规整、503 口径都一样）。
 *
 *   /api/v1/market/admin/*       平台端：只有平台企业的管理员（否则 403 PLATFORM_ONLY），带 X-Platform-Admin: 1
 *   /api/v1/market/*             企业端 / 伙伴端：登录用户
 *   /api/v1/market/internal/*    一律 404（内部口只在 /api/v1/internal/market/*，网关不对外转发）
 *   委托会话（request attribute jdy2_delegate）访问 /api/v1/market/** 一律 403 DELEGATE_FORBIDDEN（MZ15：不能替客户买、装、退）
 *   安装 / 升级进度走 market 的 /market/tasks/{id}（MZ14），网关不直通 installer。
 *
 *   GET  /api/v1/market/platform-info            登录用户：平台版本、schema 版本（包兼容检查）
 *   GET  /api/v1/internal/market/platform-info   同上，给 installer：认 X-Market-Internal-Token
 *   GET  /api/v1/internal/market/platform-staff  market → 网关：?company_id&user_id 这个人此刻还是不是平台企业的有效管理员（双人审批执行前重查）
 *   POST /api/v1/internal/market/cache-bust      market → 网关：{company_id} 作废该企业的运行时快照与市场菜单缓存
 * 两个内部口：口令没配置 / 不对、或带反代头（从 nginx 进来的）一律 404，与 /internal/jdy2/* 一致。
 *
 * 请求头由网关重拼（契约 §2）：X-Market-Gateway-Token、X-Company-Id、X-User-Id、X-Company-Role、X-Platform-Admin、X-Forwarded-For、
 * X-User-Name（rawurlencode，只给审批单、留痕显示用，不作身份依据）；
 * 浏览器带来的同名头一个都不带过去。
 */
class MarketBridgeController extends Controller
{
    private const TIMEOUT = 30;

    private const CONNECT_TIMEOUT = 3;

    public const SERVICE = 'market-service';

    private const PASS_RESPONSE_HEADERS = ['Content-Type', 'Content-Disposition', 'Content-Length', 'Retry-After', 'Cache-Control'];

    public function enterprise(Request $request, ?string $path = null): Response
    {
        $path = $this->normalizePath($path);
        if ($path === null) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        $first = strtolower(explode('/', $path, 2)[0]);
        if ($first === 'admin') {
            return $this->admin($request, substr($path, 5));
        }
        if ($this->isDelegate($request)) {
            return $this->delegateForbidden();
        }
        if ($first === 'internal') {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        if ($path === 'platform-info') {
            return $this->platformInfo();
        }

        return $this->forward($request, '/api/v1/market'.($path === '' ? '' : '/'.$path), BillingContext::isPlatformAdmin($request));
    }

    public function admin(Request $request, ?string $path = null): Response
    {
        $path = $this->normalizePath($path);
        if ($path === null) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        if ($this->isDelegate($request)) {
            return $this->delegateForbidden();
        }
        if (! BillingContext::isPlatformAdmin($request)) {
            Log::warning('jdy2_market.admin_denied', [
                'company_id' => GatewayIdentity::companyId($request),
                'user_id' => GatewayIdentity::userId($request),
                'path' => $request->path(),
            ]);

            return $this->error(403, 'PLATFORM_ONLY', '只有平台企业的管理员可以操作。');
        }

        return $this->forward($request, '/api/v1/market/admin'.($path === '' ? '' : '/'.$path), true);
    }

    /** 登录用户、installer 都能问：平台版本与 schema 版本（M3 §4.2 兼容检查） */
    public function platformInfo(): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => [
            'platform' => 'jdy2',
            'platform_version' => (string) config('jdy2_market.platform_version', '1.0.0'),
            'schema_version' => (string) config('jdy2_market.schema_version', '1'),
            'license_enforce' => \App\Http\Middleware\EnforceMarketLicense::mode(),
        ]]);
    }

    public function internalPlatformInfo(Request $request): JsonResponse
    {
        if (! $this->internalAuthorized($request)) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        return $this->platformInfo();
    }

    /**
     * 双人审批执行前重查（契约 product/61 §3）：此刻还是平台企业的 super_admin / admin，且员工名单里没有明确停用、离职、过期。
     * 每次现查，不用缓存。查不到一律 503，绝不回 active=false：调用方会把单子标成失效。还没登记成员工的不算停用。
     */
    public function platformStaff(Request $request): JsonResponse
    {
        if (! $this->internalAuthorized($request)) {
            return response()->json(['message' => 'Not Found'], 404);
        }
        $cid = (int) $request->query('company_id', 0);
        $uid = (int) $request->query('user_id', 0);
        if ($cid <= 0 || $uid <= 0) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => 'company_id、user_id 必填', 'data' => null], 422);
        }
        $platform = GatewayIdentity::isPlatformCompany($cid);
        if ($platform === false) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => 'company_id 不是平台企业', 'data' => null], 422);
        }
        try {
            $r = $platform === null ? null : Http::acceptJson()->withHeaders(['X-Company-Id' => (string) $cid])->connectTimeout(self::CONNECT_TIMEOUT)->timeout(5)
                ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/internal/admin-perm/effective', ['user_id' => $uid]);
            $body = $r?->json();
            if ($r === null || ! $r->successful() || ! is_array($body) || ! array_key_exists('permission_level', $body)) {
                return $this->staffUnavailable($uid, 'company');
            }
            $level = is_string($body['permission_level']) ? $body['permission_level'] : '';
            $reason = $level === '' ? 'NOT_MEMBER' : (in_array($level, ['super_admin', 'admin'], true) ? null : 'NOT_ADMIN');
            if ($reason === null) {
                // 不带 role：带 super_admin 会让 ops-service 顺手把这个人登记成员工，这里只查不写
                $r = Http::acceptJson()->withHeaders(['X-Ops-Gateway-Token' => (string) config('jdy2_ops.gateway_token')])->connectTimeout(self::CONNECT_TIMEOUT)->timeout(5)
                    ->get(rtrim((string) config('jdy2_ops.url'), '/').'/api/v1/internal/ops/staff/resolve', ['user_id' => $uid, 'company_id' => $cid]);
                $staff = $r->json('data');
                if (! $r->successful() || ! is_array($staff) || ! array_key_exists('is_staff', $staff)) {
                    return $this->staffUnavailable($uid, 'ops');
                }
                $reason = $staff['is_staff'] === true && ($staff['active'] ?? false) !== true ? 'DISABLED' : null;
            }
        } catch (Throwable $e) {
            return $this->staffUnavailable($uid, class_basename($e));
        }

        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => ['user_id' => $uid, 'active' => $reason === null, 'level' => $level !== '' ? $level : null, 'reason' => $reason]]);
    }

    private function staffUnavailable(int $uid, string $why): JsonResponse
    {
        Log::warning('jdy2_market.platform_staff_unavailable', ['user_id' => $uid, 'why' => $why]);

        return response()->json(['code' => 'UPSTREAM_UNAVAILABLE', 'message' => '暂时查不到这个人的平台身份', 'data' => null], 503);
    }

    public function cacheBust(Request $request): JsonResponse
    {
        if (! $this->internalAuthorized($request)) {
            return response()->json(['message' => 'Not Found'], 404);
        }
        $ids = $request->input('company_ids');
        $ids = is_array($ids) ? $ids : [$request->input('company_id')];
        $ids = array_values(array_unique(array_filter(array_map(static fn ($v): int => is_numeric($v) ? (int) $v : 0, $ids), static fn (int $v): bool => $v > 0)));
        if ($ids === [] || count($ids) > 500) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => 'company_id 必填（或 company_ids 1~500 个）', 'data' => null], 422);
        }
        $out = [];
        foreach ($ids as $id) {
            $out[] = ['company_id' => $id, 'version' => MarketClient::bust($id)];
        }

        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => ['busted' => $out]]);
    }

    // ---------------------------------------------------------------------------------------------

    private function internalAuthorized(Request $request): bool
    {
        $token = MarketClient::token();
        $given = (string) $request->headers->get('X-Market-Internal-Token', '');
        if ($token === '' || $given === '' || ! hash_equals($token, $given)) {
            return false;
        }
        // 内部口只给本机服务直连 8081；从 nginx 进来的请求一定带反代头
        foreach (['X-Forwarded-For', 'X-Real-IP', 'Forwarded', 'X-Forwarded-Host'] as $h) {
            if ($request->headers->has($h)) {
                return false;
            }
        }

        return true;
    }

    private function isDelegate(Request $request): bool
    {
        return is_array($request->attributes->get('jdy2_delegate'));
    }

    private function delegateForbidden(): Response
    {
        return $this->error(403, 'DELEGATE_FORBIDDEN', '委托会话不能在应用市场下单、安装或退款，请由企业自己的账号操作。');
    }

    private function forward(Request $request, string $targetPath, bool $platformAdmin): Response
    {
        if ($this->isDelegate($request)) {
            return $this->delegateForbidden();
        }
        $base = rtrim((string) config('jdy2_market.url', ''), '/');
        $token = (string) config('jdy2_market.gateway_token', '');
        if ($base === '' || $token === '') {
            return $this->unavailable('market 未配置');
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
        $me = $request->attributes->get('jdy2_me');
        $name = is_array($me) ? (string) ($me['nickname'] ?? $me['name'] ?? $me['username'] ?? '') : '';
        $client = Http::withHeaders([
            'Accept' => 'application/json',
            'X-Market-Gateway-Token' => $token,
            'X-User-Name' => rawurlencode(mb_substr($name, 0, 64)),
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => BillingContext::companyRole($request),
            'X-Platform-Admin' => $platformAdmin ? '1' : '0',
            'X-Forwarded-For' => (string) $request->ip(),
        ] + ($request->isMethodSafe() ? [] : ['X-Jdy2-Shut-Systems' => \App\Support\Jdy2\ClosedSystems::header($companyId)] /* jdy2-close: market */))->connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT);

        $method = strtoupper($request->method());
        if (! in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $this->error(405, 'HTTP_405', '不支持的请求方式');
        }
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
            if (is_string($v) && $v !== '' && $h !== 'Content-Length') {
                $out->headers->set($h, $v);
                $hasType = $hasType || $h === 'Content-Type';
            }
        }
        if (! $hasType) {
            $out->headers->set('Content-Type', 'application/json');
        }

        return $out;
    }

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

        // 单独的「.」段会在发出时被合并掉（a/./b → a/b），网关按原样判的权限就对不上了
        return in_array('.', explode('/', $path), true) ? null : $path;
    }

    private function unavailable(string $reason): Response
    {
        Log::warning('jdy2_market.unavailable', ['reason' => mb_substr($reason, 0, 300)]);

        return response()->json([
            'code' => 'UPSTREAM_UNAVAILABLE',
            'message' => '应用市场服务暂时不可用，请稍后再试。',
            'data' => ['service' => self::SERVICE],
        ], 503);
    }

    private function error(int $status, string $code, string $message): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status);
    }
}

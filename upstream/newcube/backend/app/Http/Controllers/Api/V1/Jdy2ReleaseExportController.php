<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Jdy2ReleaseExportFreshIdentity;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * 整包导出里网关必须自己做的三件事（overlay 新增文件；契约 product/67 §18.4、§18.9、§18.10）。
 * 其余 billing/release/exports* 接口（列表、进度、取消）仍走 BillingBridgeController 的普通转发。
 *
 *   POST billing/release/exports/code              先问 billing 能不能发起，再让 users-service 给本人发验证码（不收手机号）
 *   POST billing/release/exports                   去 users-service 核对验证码，通过后才带「已验证」标记和 Idempotency-Key 转给 billing
 *   GET  billing/release/exports/{id}/parts/{no}   分段下载：只收一段、最多 8 MB 的 Range，边收边发，不整段读进内存，不许缓存
 *
 * 每一段都重新核对登录和身份（不用缓存），权限收回后下一段就拒绝。没有免登录的下载地址。
 * 只有企业超级管理员本人；代管会话、代查看会话更早就被各自的守卫挡掉了。
 * 发给下游的头全部重新拼，浏览器自己带来的身份头和「已验证」标记一个都不会过去。
 */
class Jdy2ReleaseExportController extends Controller
{
    public const CHUNK = 8388608;

    private const PER_MINUTE = 120;

    private const PARALLEL = 2;

    private const SLOT_TTL = 180;

    /** billing 说不能发起时的状态码和给客户看的话 */
    private const REASONS = [
        'EXPORT_FORBIDDEN' => [403, '只有企业超级管理员本人可以导出全部数据。'],
        'EXPORT_RUNNING' => [409, '已经有一个导出在进行，请等它做完。'],
        'EXPORT_LIMIT' => [429, '最近发起的次数已经用完，请过几天再试。'],
        'EXPORT_NOT_NEEDED' => [409, '套餐正常使用中，不需要整包导出；已经做好的仍可下载。'],
        'COMPANY_RELEASED' => [410, '数据已经在清除或清除完毕，不能再导出。'],
    ];

    /** 必须在 billing/{path} 通配之前调用 */
    public static function routes(): void
    {
        // 重新核对身份的那个排最前，鉴权才拿不到旧缓存
        Route::middleware([Jdy2ReleaseExportFreshIdentity::class, 'api', 'users.service.token.auth'])->prefix('api/v1/billing/release/exports')->group(static function (): void {
            Route::post('/code', [self::class, 'code']);
            Route::post('/', [self::class, 'start']);
            Route::get('/{id}/parts/{no}', [self::class, 'part'])->where(['id' => '[1-9][0-9]{0,17}', 'no' => '[1-9][0-9]{0,5}']);
        });
    }

    /** 下载地址的变体（大小写、重复斜杠）不许掉进普通转发：那边会把整卷读进内存 */
    public static function isPartPath(string $path): bool
    {
        return preg_match('#^release/+exports/+[^/]+/+parts(/|$)#i', $path) === 1;
    }

    public function code(Request $request): Response
    {
        if ($no = $this->deny($request)) {
            return $no;
        }
        $r = $this->call(fn () => $this->billing($request)->get($this->billingUrl('')));
        if ($r === null) {
            return $this->billingDown();
        }
        if (! $r->successful()) {
            return $this->relay($r);
        }
        if ($r->json('data.can') !== true) {
            $reason = (string) $r->json('data.reason', '');
            [$status, $message] = self::REASONS[$reason] ?? [409, '现在不能发起导出，请稍后再试。'];

            return $this->error($status, isset(self::REASONS[$reason]) ? $reason : 'EXPORT_NOT_AVAILABLE', $message);
        }

        $u = $this->users($request, 'code');
        if ($u !== null && ($u->successful() || in_array($u->status(), [403, 429, 503], true)) && is_array($u->json())) {
            return $this->relay($u);
        }

        return $this->verifyDown($u);
    }

    public function start(Request $request): Response
    {
        if ($no = $this->deny($request)) {
            return $no;
        }
        $key = (string) $request->headers->get('Idempotency-Key', '');
        if (preg_match('/^[A-Za-z0-9_-]{8,80}$/', $key) !== 1) {
            return $this->error(422, 'IDEMPOTENCY_KEY_REQUIRED', '请求不完整，请刷新页面后重试。');
        }
        $code = $request->json('verify_code');
        if (! is_string($code) || preg_match('/^[0-9]{4,8}$/', $code) !== 1) {
            return $this->error(428, 'EXPORT_VERIFY_REQUIRED', '请输入短信验证码。');
        }

        $u = $this->users($request, 'verify', ['code' => $code, 'idempotency_key' => $key]);
        if ($u !== null && $u->status() === 422) {
            return $this->error(428, 'EXPORT_VERIFY_REQUIRED', (string) ($u->json('message') ?: '验证码不对或已过期，请重新输入。'));
        }
        if ($u !== null && in_array($u->status(), [403, 429, 503], true) && is_array($u->json())) {
            return $this->relay($u);
        }
        if ($u === null || $u->status() !== 200 || $u->json('data.verified') !== true) {
            return $this->verifyDown($u); // 问不到、看不懂都不算通过
        }

        $r = $this->call(fn () => $this->billing($request)->withHeaders(['X-Release-Export-Verified' => '1', 'Idempotency-Key' => $key])
            ->withBody('{}', 'application/json')->post($this->billingUrl('')));

        return $r === null ? $this->billingDown() : $this->relay($r);
    }

    public function part(Request $request, string $id, string $no): Response
    {
        if ($request->getRealMethod() !== 'GET') {
            return $this->error(405, 'HTTP_405', '不支持的请求方式');
        }
        if ($deny = $this->deny($request)) {
            return $deny;
        }
        $range = trim((string) $request->headers->get('Range', ''));
        if (preg_match('/^bytes=(\d{1,15})-(\d{1,15})$/', $range, $m) !== 1 || (int) $m[2] < (int) $m[1] || (int) $m[2] - (int) $m[1] >= self::CHUNK) {
            return $this->error(416, 'RANGE_NOT_SATISFIABLE', '下载要分段取，每段最多 8 MB。');
        }
        $want = (int) $m[2] - (int) $m[1] + 1;
        $who = GatewayIdentity::companyId($request).':'.GatewayIdentity::userId($request);
        $limit = 'jdy2:rel_dl:rate:'.$who;
        try {
            if (RateLimiter::tooManyAttempts($limit, self::PER_MINUTE)) {
                return $this->busy(max(1, RateLimiter::availableIn($limit)));
            }
            RateLimiter::hit($limit, 60);
        } catch (Throwable) {
            // 缓存坏了就不限
        }
        $slot = $this->slot($who);
        if ($slot === false) {
            return $this->busy(3);
        }

        $keep = false;
        try {
            // 单段最多 8 MB：连接、两次收到数据之间各有时限，不设总时限
            $r = $this->call(fn () => $this->billing($request)->withHeaders(['Accept' => '*/*', 'Accept-Encoding' => 'identity', 'Range' => $range])
                ->withOptions(['stream' => true, 'decode_content' => false, 'read_timeout' => 30])
                ->get($this->billingUrl('/'.$id.'/parts/'.$no)));
            if ($r === null) {
                return $this->billingDown();
            }
            if ($r->status() !== 206) {
                return $r->status() >= 400 ? $this->relay($r) : $this->broken('status '.$r->status());
            }
            if (preg_match('#^bytes (\d+)-(\d+)/\d+$#', $r->header('Content-Range'), $c) !== 1 || $c[1] !== (string) (int) $m[1] || (int) $c[2] < (int) $c[1] || (int) $c[2] > (int) $m[2]) {
                return $this->broken('content-range');
            }
            $len = (int) $c[2] - (int) $c[1] + 1;
            $body = $r->toPsrResponse()->getBody();
            $out = new StreamedResponse(function () use ($body, $slot, $len): void {
                try {
                    // 只发说好的长度；中途断了就少发，页面按长度和校验值发现后重取这一段
                    for ($left = $len; $left > 0 && ! $body->eof() && connection_aborted() === 0; $left -= strlen($buf)) {
                        $buf = $body->read(min(65536, $left));
                        if ($buf === '') {
                            break;
                        }
                        echo $buf;
                        if (! app()->runningUnitTests()) {
                            @ob_flush();
                            flush();
                        }
                    }
                } catch (Throwable $e) {
                    Log::warning('jdy2_release_export.stream_broken', ['error' => mb_substr($e->getMessage(), 0, 200)]);
                } finally {
                    $body->close();
                    $this->free($slot);
                }
            }, 206);
            foreach (['Content-Type', 'Content-Disposition', 'Content-Range', 'ETag'] as $h) {
                if ($r->header($h) !== '') {
                    $out->headers->set($h, $r->header($h));
                }
            }
            $out->headers->set('Content-Length', (string) $len);
            $out->headers->set('Accept-Ranges', 'bytes');
            $out->headers->set('Cache-Control', 'no-store, no-transform, private');
            $out->headers->set('X-Content-Type-Options', 'nosniff');
            $keep = true;

            return $out;
        } finally {
            if (! $keep) {
                $this->free($slot);
            }
        }
    }

    // ---------------------------------------------------------------------------------------------

    private function deny(Request $request): ?JsonResponse
    {
        if (GatewayIdentity::companyId($request) <= 0 || GatewayIdentity::userId($request) <= 0) {
            return $this->error(401, 'MISSING_AUTH_CONTEXT', '未登录或没有选择企业。');
        }
        if (BillingContext::companyRole($request) !== BillingContext::ROLE_SUPER_ADMIN) {
            return $this->error(403, 'EXPORT_FORBIDDEN', self::REASONS['EXPORT_FORBIDDEN'][1]);
        }

        return null;
    }

    private function billingUrl(string $path): string
    {
        return rtrim((string) config('atomic.billing_url', ''), '/').'/api/v1/billing/release/exports'.$path;
    }

    private function billing(Request $request): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withHeaders([
            'Accept' => 'application/json',
            'X-Billing-Gateway-Token' => (string) config('atomic.billing_gateway_token', ''),
            'X-Company-Id' => (string) GatewayIdentity::companyId($request),
            'X-User-Id' => (string) GatewayIdentity::userId($request),
            'X-Company-Role' => BillingContext::companyRole($request),
            'X-Platform-Admin' => '0',
            'X-Forwarded-For' => (string) $request->ip(),
        ])->connectTimeout(5)->timeout(30);
    }

    /** @param array<string, string> $more */
    private function users(Request $request, string $op, array $more = []): ?ClientResponse
    {
        $token = (string) config('jdy2_guard.internal_service_token', '');
        if ($token === '') {
            return null;
        }

        return $this->call(fn () => Http::withHeaders(['X-Internal-Service-Token' => $token])->acceptJson()->connectTimeout(5)->timeout(30)
            ->post(rtrim((string) config('atomic.users_url', ''), '/').'/api/v1/internal/jdy2/release-export/'.$op, [
                'user_id' => GatewayIdentity::userId($request),
                'company_id' => GatewayIdentity::companyId($request),
                'client_ip' => (string) $request->ip(),
            ] + $more));
    }

    /** 连不上、超时返回 null。日志里不写请求内容（有验证码） */
    private function call(callable $send): ?ClientResponse
    {
        try {
            return $send();
        } catch (Throwable $e) {
            Log::warning('jdy2_release_export.unreachable', ['error' => (new \ReflectionClass($e))->getShortName()]);

            return null;
        }
    }

    /** 下游的 JSON 原样回；不是 JSON（nginx 的 502 页面之类）按不可用算 */
    private function relay(ClientResponse $r): Response
    {
        $json = json_decode($r->body(), true);
        if (! is_array($json)) {
            return $this->billingDown();
        }
        $out = response()->json($json, $r->status());
        foreach (['Retry-After', 'Content-Range'] as $h) {
            if ($r->header($h) !== '') {
                $out->headers->set($h, $r->header($h));
            }
        }
        $out->headers->set('Cache-Control', 'no-store, private');

        return $out;
    }

    /** 占一个下载位；null = 缓存坏了，不限（保护措施不能让人下载不了） */
    private function slot(string $who): string|false|null
    {
        try {
            for ($i = 0; $i < self::PARALLEL; $i++) {
                if (Cache::add('jdy2:rel_dl:slot:'.$who.':'.$i, 1, self::SLOT_TTL)) {
                    return 'jdy2:rel_dl:slot:'.$who.':'.$i;
                }
            }
        } catch (Throwable) {
            return null;
        }

        return false;
    }

    private function free(string|false|null $slot): void
    {
        try {
            is_string($slot) && Cache::forget($slot);
        } catch (Throwable) {
        }
    }

    private function busy(int $seconds): JsonResponse
    {
        return $this->error(429, 'EXPORT_DOWNLOAD_BUSY', '下载太频繁了，请稍后再试。', ['retry_after' => $seconds])->header('Retry-After', (string) $seconds);
    }

    private function broken(string $why): JsonResponse
    {
        Log::warning('jdy2_release_export.bad_part', ['why' => $why]);

        return $this->error(502, 'EXPORT_PART_BROKEN', '这一段没取到，请重试。');
    }

    private function billingDown(): JsonResponse
    {
        return $this->error(503, 'BILLING_UNAVAILABLE', '导出服务暂时不可用，请稍后再试。');
    }

    private function verifyDown(?ClientResponse $r): JsonResponse
    {
        Log::warning('jdy2_release_export.verify_unavailable', ['status' => $r?->status()]);

        return $this->error(503, 'EXPORT_VERIFY_UNAVAILABLE', '短信验证暂时不可用，请稍后再试。');
    }

    /** @param array<string, mixed>|null $data */
    private function error(int $status, string $code, string $message, ?array $data = null): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status)->header('Cache-Control', 'no-store, private');
    }
}

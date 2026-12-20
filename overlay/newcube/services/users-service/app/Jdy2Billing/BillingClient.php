<?php

namespace App\Jdy2Billing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：调 billing-service 的内部接口（契约 product/10 §2、§5.2）。
 *
 * 这个文件（连同同目录的 BillingDenied / BillingGate / PendingUsage 和 config/jdy2_billing.php）
 * 在 company / forms / oss / datafactory / users 五个服务里是同一份，改一处要同步改五处。
 *
 * 两种「拿不到 billing」的情况都返回 null，由调用方回落到上游原有逻辑：
 *   - 没配置：BILLING_INTERNAL_TOKEN 为空，或 BILLING_ENABLED=false（billing 还没部署时就是这样，行为与改造前完全一致）；
 *   - 不可用：连不上、超时、5xx、返回不是 JSON。不可用时记一个短时「熔断」标记，
 *     避免每个请求都在锁着成员表的事务里白等一次超时（同 Z-118 的顾虑）。
 */
final class BillingClient
{
    /** 契约 §5.1 里「业务拒绝」的错误码：带这些码的 402 / 403 / 409 原样透给前端 */
    public const DENY_CODES = [
        'QUOTA_EXCEEDED',
        'INSUFFICIENT_BALANCE',
        'FEATURE_NOT_IN_PLAN',
        'CONCURRENCY_LIMIT',
    ];

    private const PREFIX = '/api/v1/internal/billing';

    public static function configured(): bool
    {
        return (bool) config('jdy2_billing.enabled', true)
            && trim((string) config('jdy2_billing.url', '')) !== ''
            && trim((string) config('jdy2_billing.token', '')) !== '';
    }

    /**
     * 权益快照（契约 §5.2 GET /entitlements/{companyId}），缓存 jdy2_billing.cache_ttl 秒（默认 60）。
     * 只缓存成功的结果；拿不到返回 null。
     *
     * @return array<string, mixed>|null
     */
    public static function entitlements(int $companyId): ?array
    {
        if ($companyId <= 0 || ! self::configured()) {
            return null;
        }

        $key = 'jdy2_billing:ent:'.$companyId;
        try {
            $cached = Cache::get($key);
        } catch (Throwable) {
            $cached = null;
        }
        if (is_array($cached)) {
            return $cached;
        }

        $res = self::request('GET', '/entitlements/'.$companyId, $companyId, 0, null);
        if ($res === null || $res['status'] !== 200) {
            return null;
        }
        $data = self::unwrap($res['body']);
        // 至少要有 meters 或 exempt，才认为是契约里的快照；形状不对按不可用处理，不拿半截数据去拦人
        if (! is_array($data) || (! isset($data['meters']) && ! array_key_exists('exempt', $data))) {
            Log::warning('jdy2_billing.entitlements_bad_shape', ['company_id' => $companyId]);

            return null;
        }

        $ttl = max(0, (int) config('jdy2_billing.cache_ttl', 60));
        if ($ttl > 0) {
            try {
                Cache::put($key, $data, $ttl);
            } catch (Throwable) {
                // 缓存坏了不影响本次判断
            }
        }

        return $data;
    }

    /** 本服务刚改过存量（比如刚拒绝 / 刚放行一次）后不需要清缓存：存量由调用方自己数，快照里只用 limit。保留给测试和手工排查。 */
    public static function forget(int $companyId): void
    {
        try {
            Cache::forget('jdy2_billing:ent:'.$companyId);
        } catch (Throwable) {
        }
    }

    /**
     * POST 内部接口（/check、/commit、/stock-report……）。
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: int, body: array<string, mixed>}|null  null = 没配置 / 不可用
     */
    public static function post(string $path, int $companyId, int $userId, array $payload): ?array
    {
        return self::request('POST', $path, $companyId, $userId, $payload);
    }

    /**
     * billing 统一返回 {code, message, data}；取 data。不是这个形状就原样返回。
     *
     * @param  array<string, mixed>  $body
     */
    public static function unwrap(array $body): mixed
    {
        if (array_key_exists('data', $body) && array_key_exists('code', $body)) {
            return $body['data'];
        }

        return $body;
    }

    /**
     * 是不是契约 §5.1 的业务拒绝（要原样透给前端的那种）。
     * 只认「状态码 + 错误码」都对上的；口令不对之类的 403（没有这些码）不算，按不可用处理，不能因为配置错把用户拦住。
     *
     * @param  array<string, mixed>  $body
     */
    public static function isDenial(int $status, array $body): bool
    {
        return in_array($status, [402, 403, 409], true)
            && in_array((string) ($body['code'] ?? ''), self::DENY_CODES, true);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array{status: int, body: array<string, mixed>}|null
     */
    private static function request(string $method, string $path, int $companyId, int $userId, ?array $payload): ?array
    {
        if (! self::configured() || self::tripped()) {
            return null;
        }

        $url = rtrim((string) config('jdy2_billing.url'), '/').self::PREFIX.$path;
        try {
            $req = Http::timeout(max(0.2, (float) config('jdy2_billing.timeout', 2)))
                ->connectTimeout(max(0.2, (float) config('jdy2_billing.connect_timeout', 1)))
                ->acceptJson()
                ->withHeaders([
                    'X-Billing-Internal-Token' => (string) config('jdy2_billing.token'),
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => (string) max(0, $userId),
                    'X-Service-Name' => (string) config('jdy2_billing.service_name', 'upstream'),
                ]);
            $resp = $method === 'GET' ? $req->get($url) : $req->post($url, $payload ?? []);
        } catch (Throwable $e) {
            self::trip();
            Log::warning('jdy2_billing.unreachable', ['path' => $path, 'company_id' => $companyId, 'error' => $e->getMessage()]);

            return null;
        }

        $status = $resp->status();
        if ($status >= 500) {
            self::trip();
            Log::warning('jdy2_billing.server_error', ['path' => $path, 'company_id' => $companyId, 'status' => $status]);

            return null;
        }

        $body = $resp->json();
        if (! is_array($body)) {
            Log::warning('jdy2_billing.non_json', ['path' => $path, 'company_id' => $companyId, 'status' => $status]);

            return null;
        }

        return ['status' => $status, 'body' => $body];
    }

    private static function tripped(): bool
    {
        try {
            return Cache::get('jdy2_billing:down') === true;
        } catch (Throwable) {
            return false;
        }
    }

    private static function trip(): void
    {
        $seconds = max(0, (int) config('jdy2_billing.down_seconds', 10));
        if ($seconds <= 0) {
            return;
        }
        try {
            Cache::put('jdy2_billing:down', true, $seconds);
        } catch (Throwable) {
        }
    }
}

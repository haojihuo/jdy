<?php

namespace App\Ops;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * custops → billing / company / partner 的「客户运维内部接口」（Y2 在各服务新增的最小接口，见 Y2.md §1）。
 *   口令：X-Custops-Ops-Token（custops_ops.token，jdy2.conf JDY2_CUSTOPS_OPS_TOKEN）；company 另带 X-Internal-Service-Token（过上游全局守卫）。
 *   幂等：Idempotency-Key = cs-ops-<运维单号>（billing 记回执、company / partner 按状态天然幂等），所以「结果未知」时可以安全重试。
 * 返回统一形状：ok / http / code / message / data / unknown（网络错误、超时、5xx、非 JSON = 结果未知）。
 */
final class OpsDownstream
{
    public const PATHS = [
        'billing' => '/api/v1/internal/billing/customer-ops',
        'billing_release' => '/api/v1/internal/billing/release',
        'company' => '/api/v1/internal/customer-ops',
        'partner' => '/api/v1/internal/partner/customer-ops',
    ];

    public function configured(string $service): bool
    {
        return (string) config('custops_ops.token', '') !== '' && (string) config('custops_ops.downstream.'.$service, '') !== ''
            && ($service !== 'company' || (string) config('custops_ops.downstream.company_internal_token', '') !== '');
    }

    /**
     * @param array<string, mixed> $body
     * @return array{ok: bool, http: int, code: string, message: string, data: mixed, unknown: bool}
     */
    public function call(string $service, string $method, string $rel, array $body = [], ?string $idemKey = null, ?string $requestId = null, ?int $timeout = null): array
    {
        if (! $this->configured($service)) {
            return ['ok' => false, 'http' => 0, 'code' => 'OPS_DOWNSTREAM_NOT_CONFIGURED', 'message' => '下游服务未接入（地址或口令没配）', 'data' => null, 'unknown' => false];
        }
        $headers = [(string) config('custops_ops.token_header', 'X-Custops-Ops-Token') => (string) config('custops_ops.token'), 'X-Service-Name' => 'custops-service'];
        if ($service === 'company') {
            $headers['X-Internal-Service-Token'] = (string) config('custops_ops.downstream.company_internal_token');
        }
        if ($idemKey !== null) {
            $headers['Idempotency-Key'] = $idemKey;
        }
        if ($requestId !== null) {
            $headers['X-Request-Id'] = $requestId;
        }
        $url = config('custops_ops.downstream.'.$service).self::PATHS[$service].$rel;
        try {
            $pending = Http::timeout($timeout ?? (int) config('custops_ops.downstream.timeout', 15))->connectTimeout(2)->acceptJson()->withHeaders($headers)
                ->withOptions(['allow_redirects' => false]);
            $res = strtoupper($method) === 'GET' ? $pending->get($url, $body) : $pending->post($url, $body);
        } catch (Throwable $e) {
            Log::warning('custops.ops.downstream_failed', ['service' => $service, 'rel' => $rel, 'error' => class_basename($e)]);

            return ['ok' => false, 'http' => 0, 'code' => 'OPS_DOWNSTREAM_UNREACHABLE', 'message' => '下游服务连不上或超时，结果未知', 'data' => null, 'unknown' => true];
        }
        $json = $res->json();
        if (! is_array($json)) {
            return ['ok' => false, 'http' => $res->status(), 'code' => 'OPS_DOWNSTREAM_BAD_RESPONSE', 'message' => '下游服务返回格式不对，结果未知', 'data' => null, 'unknown' => true];
        }
        $code = (string) ($json['code'] ?? ($res->successful() ? 'OK' : 'HTTP_'.$res->status()));
        $ok = $res->successful() && $code === 'OK';
        $message = mb_substr((string) ($json['message'] ?? ''), 0, 300);

        return ['ok' => $ok, 'http' => $res->status(), 'code' => $ok ? 'OK' : mb_substr($code, 0, 64), 'message' => $message,
            'data' => $json['data'] ?? null, 'unknown' => ! $ok && $res->status() >= 500];
    }
}

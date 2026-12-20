<?php

namespace App\Modules\Core\Support;

use App\Support\MarketException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 各服务内部接口的公共调用：{code, message, data} 约定。
 *   - 成功返回 data（数组）；
 *   - 404 → UPSTREAM_NOT_SUPPORTED（501，接口还没实现 / 对象不存在，调用方据此降级）；
 *   - 连不上 / 5xx / 非约定格式 → 503 UPSTREAM_UNAVAILABLE {service}（安装、发授权、签名等 fail-closed，M3 §5.4）；
 *   - 其他业务错误原样透传（契约 §2：billing、partner 的错误码原样透传）。
 */
final class HttpJson
{
    public static function send(string $service, string $method, string $url, array $headers, array $body = [], int $timeout = 8): array
    {
        $req = Http::timeout($timeout)->acceptJson()->withHeaders($headers);
        try {
            $res = match ($method) {
                'GET' => $req->get($url, $body ?: null),
                'DELETE' => $req->delete($url, $body),
                'PUT' => $req->put($url, $body),
                default => $req->post($url, $body),
            };
        } catch (ConnectionException $e) {
            Log::warning('market.upstream_unreachable', ['service' => $service, 'url' => strtok($url, '?'), 'error' => $e->getMessage()]);
            throw MarketException::upstream($service);
        }
        $json = $res->json();
        if ($res->successful() && is_array($json) && ($json['code'] ?? 'OK') === 'OK') {
            $data = $json['data'] ?? [];

            return is_array($data) ? $data : ['value' => $data];
        }
        if ($res->status() === 404) {
            throw new MarketException('UPSTREAM_NOT_SUPPORTED', $service.' 没有这个接口或对象', 501, ['service' => $service, 'upstream_code' => is_array($json) ? ($json['code'] ?? null) : null]);
        }
        if ($res->serverError() || ! is_array($json) || ! isset($json['code'])) {
            Log::warning('market.upstream_error', ['service' => $service, 'url' => strtok($url, '?'), 'status' => $res->status()]);
            throw MarketException::upstream($service);
        }

        throw new MarketException((string) $json['code'], (string) ($json['message'] ?? $service.' 拒绝'), $res->status(), is_array($json['data'] ?? null) ? $json['data'] : null);
    }
}

<?php

namespace App\Market\Support;

use App\Support\InstallerException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * installer → 各服务市场内部口的 HTTP 封装（MG 交付的口统一 {code,message,data}；上游 datafactory 是 {ok,message,data}）。
 * 直连 127.0.0.1，**不带任何反代头**（各口见到 X-Forwarded-For 等一律 404）。连不上 / 5xx → 503 UPSTREAM_UNAVAILABLE（安装 fail-closed）；
 * 4xx 原样抛出对方的 code，调用方据此判断（如 404 → 不存在、409 → 被引用）。
 */
final class ServiceHttp
{
    /**
     * @param  array<string, string>  $headers
     * @return array<string, mixed>|list<mixed> data 段
     */
    public static function send(string $service, string $method, string $url, array $headers, ?array $body = null, int $okStatusFloor = 0): array
    {
        $timeout = (int) config('installer_market.services.timeout', 30);
        if (in_array(strtoupper($method), ['GET', 'DELETE'], true) && ($q = parse_url($url, PHP_URL_QUERY))) {
            // K1：Laravel get($url, [...]) 会给 Guzzle 传 query 选项，它整个替换 URL 里的查询串（crontab ?action=、ai ?purpose=mirror 会丢）。
            // 把 URL 上的查询参数并进 $body，显式参数优先。
            parse_str($q, $inUrl);
            $body = ($body ?? []) + $inUrl;
            $url = substr($url, 0, (int) strpos($url, '?'));
        }
        try {
            $req = Http::timeout($timeout)->acceptJson()->withHeaders($headers + ['X-Service-Name' => 'installer-service']);
            $resp = match (strtoupper($method)) {
                'GET' => $req->get($url, $body ?? []),
                'DELETE' => $req->delete($url, $body ?? []),
                'PUT' => $req->put($url, $body ?? []),
                default => $req->post($url, $body ?? (object) []),
            };
        } catch (ConnectionException $e) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', $service.' 连不上：'.mb_substr($e->getMessage(), 0, 200), 503, ['service' => $service]);
        }
        $json = $resp->json();
        if ($resp->status() >= 500 || ! is_array($json)) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', $service.' 返回 '.$resp->status(), 503, ['service' => $service, 'status' => $resp->status()]);
        }
        $ok = ($json['code'] ?? null) === 'OK' || ($json['ok'] ?? null) === true || (! isset($json['code']) && ! isset($json['ok']) && $resp->successful());
        if (! $resp->successful() || ! $ok) {
            $code = (string) ($json['code'] ?? ($resp->status() === 404 ? 'NOT_FOUND' : 'UPSTREAM_ERROR'));
            throw new InstallerException($code, $service.'：'.mb_substr((string) ($json['message'] ?? $code), 0, 300), $resp->status() >= 400 ? $resp->status() : 409,
                ['service' => $service, 'upstream' => $json['data'] ?? null]);
        }
        $data = $json['data'] ?? [];

        return is_array($data) ? $data : ['value' => $data];
    }

    /** MG 各口的统一头：市场口令 + 可信企业头（+ 可选操作人） */
    public static function marketHeaders(string $service, int $companyId, int $userId = 0): array
    {
        $token = (string) config('installer_market.services.'.$service.'.token', '');
        if ($token === '') {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', $service.' 的市场内部口令没有配置', 503, ['service' => $service]);
        }
        $h = ['X-Market-Internal-Token' => $token, 'X-Company-Id' => (string) $companyId];
        if ($userId > 0) {
            $h['X-User-Id'] = (string) $userId;
        }

        return $h;
    }

    public static function url(string $service, string $path): string
    {
        return config('installer_market.services.'.$service.'.url').$path;
    }
}

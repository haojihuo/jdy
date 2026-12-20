<?php

namespace App\Sources;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 并发扇出（C0 §1、§4.5）：一组请求用 Http::pool（Guzzle 并发）一次发出，每个请求独立的连接 / 总超时；
 * 单个源失败只影响自己那一项，整体从不抛异常。熔断（CircuitBreaker）在发请求前查、拿到结果后记。
 *
 * 请求：key => ['service' => 'forms', 'rel' => '/12/inventory', 'query' => [...]]
 * 结果：key => ['status' => ok|timeout|error|circuit_open|not_configured, 'data' => array|null, 'http' => int, 'error' => string|null]
 *   ok 时 data = 源响应的 data 段（去掉 code / message 外壳）。
 */
final class Fanout
{
    public const OK = 'ok';
    public const TIMEOUT = 'timeout';
    public const ERROR = 'error';
    public const CIRCUIT_OPEN = 'circuit_open';
    public const NOT_CONFIGURED = 'not_configured';

    public function __construct(private readonly SourceRegistry $sources, private readonly CircuitBreaker $breaker)
    {
    }

    /**
     * @param array<string, array{service: string, rel?: string, query?: array<string, mixed>}> $calls
     * @param list<int> $neutralStatuses 这些 HTTP 状态不算源故障（定义查看的 404）
     * @return array<string, array{status: string, data: array<string, mixed>|null, http: int, error: string|null}>
     */
    public function fetch(array $calls, ?float $timeout = null, array $neutralStatuses = []): array
    {
        $timeout ??= (float) config('custops.http.timeout', 2.0);
        $connect = min($timeout, (float) config('custops.http.connect_timeout', 0.5));
        $out = [];
        $send = [];
        foreach ($calls as $key => $c) {
            $svc = $c['service'];
            if (! $this->sources->configured($svc)) {
                $out[$key] = $this->result(self::NOT_CONFIGURED);
            } elseif (! $this->breaker->allows($svc)) {
                $out[$key] = $this->result(self::CIRCUIT_OPEN);
            } else {
                $send[$key] = $c;
            }
        }
        if ($send === []) {
            return $out;
        }

        try {
            $responses = Http::pool(function (Pool $pool) use ($send, $timeout, $connect): array {
                $reqs = [];
                foreach ($send as $key => $c) {
                    $reqs[] = $pool->as((string) $key)
                        ->withHeaders($this->sources->headers($c['service']))
                        ->withOptions(['timeout' => $timeout, 'connect_timeout' => $connect, 'http_errors' => false, 'allow_redirects' => false])
                        ->get($this->sources->url($c['service'], $c['rel'] ?? ''), $c['query'] ?? []);
                }

                return $reqs;
            });
        } catch (Throwable $e) {
            // pool 本身出错（极少见）：这一批全部按 error
            Log::warning('custops.fanout.pool_failed', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            $responses = [];
        }

        foreach ($send as $key => $c) {
            $svc = $c['service'];
            $r = $responses[(string) $key] ?? null;
            $res = $this->classify($r);
            if ($res['status'] === self::OK || in_array($res['http'], $neutralStatuses, true)) {
                $this->breaker->success($svc);
            } else {
                $this->breaker->failure($svc, $res['error'] ?? $res['status']);
                Log::notice('custops.source_failed', ['service' => $svc, 'status' => $res['status'], 'http' => $res['http'], 'error' => $res['error']]);
            }
            $out[$key] = $res;
        }

        return $out;
    }

    /** @return array{status: string, data: array<string, mixed>|null, http: int, error: string|null} */
    private function classify(mixed $r): array
    {
        if ($r instanceof Response) {
            $http = $r->status();
            if ($http !== 200) {
                return $this->result(self::ERROR, null, $http, 'HTTP_'.$http);
            }
            $json = json_decode($r->body(), true);
            if (! is_array($json) || ! isset($json['data']) || ! is_array($json['data'])) {
                return $this->result(self::ERROR, null, $http, 'BAD_JSON');
            }

            return $this->result(self::OK, $json['data'], $http);
        }
        if ($r instanceof Throwable) {
            $m = $r->getMessage();
            $isTimeout = str_contains($m, 'cURL error 28') || stripos($m, 'timed out') !== false || stripos($m, 'timeout') !== false;

            return $this->result($isTimeout ? self::TIMEOUT : self::ERROR, null, 0, $isTimeout ? 'TIMEOUT' : 'CONNECT_FAILED');
        }

        return $this->result(self::ERROR, null, 0, 'NO_RESPONSE');
    }

    /** @return array{status: string, data: array<string, mixed>|null, http: int, error: string|null} */
    private function result(string $status, ?array $data = null, int $http = 0, ?string $error = null): array
    {
        return ['status' => $status, 'data' => $data, 'http' => $http, 'error' => $error];
    }
}

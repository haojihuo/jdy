<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Y3 只读代查看：网关 → custops 内部口（/api/v1/internal/support/*，只认 X-Custops-Gateway-Token）。
 *
 * introspect：只发 token 的 sha256（token 原文不出网关）；结果缓存 introspect_ttl 秒，键里带「代数」——
 * 企业撤销授权、员工结束会话、support 标签页退出都经过网关，成功后 bump() 让全部缓存立刻作废（撤销即失效，不等 TTL）。
 * custops 不可用 / 没配置 → UNAVAILABLE（调用方 fail-closed 503，绝不在不知道会话状态时放行）。
 */
final class Jdy2SupportViewClient
{
    public const UNAVAILABLE = 'unavailable';

    private const GEN_KEY = 'jdy2:sv:gen';

    public static function configured(): bool
    {
        return (string) config('jdy2_custops.url', '') !== '' && (string) config('jdy2_custops.gateway_token', '') !== '';
    }

    /** @return array<string, mixed>|string  custops 的 data（含 valid），或 UNAVAILABLE */
    public static function introspect(string $tokenHash): array|string
    {
        $ttl = (int) config('jdy2_support_view.introspect_ttl', 5);
        $key = 'jdy2:sv:intro:'.self::generation().':'.$tokenHash;
        if ($ttl > 0) {
            try {
                $hit = Cache::get($key);
                if (is_array($hit)) {
                    return $hit;
                }
            } catch (Throwable) {
            }
        }
        $data = self::call('introspect', ['token_hash' => $tokenHash]);
        if (! is_array($data)) {
            return self::UNAVAILABLE;
        }
        if ($ttl > 0) {
            try {
                Cache::put($key, $data, $ttl);
            } catch (Throwable) {
            }
        }

        return $data;
    }

    /** support 标签页「结束代查看」；返回是否成功（custops 找不到会话也算结束） */
    public static function exit(string $tokenHash): bool
    {
        $r = self::call('exit', ['token_hash' => $tokenHash], true);
        self::bump();

        return $r !== null;
    }

    /** 作废全部 introspect 缓存 */
    public static function bump(): void
    {
        try {
            Cache::forever(self::GEN_KEY, bin2hex(random_bytes(6)));
        } catch (Throwable) {
        }
    }

    private static function generation(): string
    {
        try {
            $g = Cache::get(self::GEN_KEY);

            return is_string($g) && $g !== '' ? $g : '0';
        } catch (Throwable) {
            return '0';
        }
    }

    /** @return array<string, mixed>|null */
    private static function call(string $endpoint, array $body, bool $notFoundOk = false): ?array
    {
        if (! self::configured()) {
            return null;
        }
        try {
            $r = Http::withHeaders([
                'Accept' => 'application/json',
                'X-Custops-Gateway-Token' => (string) config('jdy2_custops.gateway_token'),
            ])->timeout((int) config('jdy2_support_view.timeout', 5))->connectTimeout(2)
                ->post(rtrim((string) config('jdy2_custops.url'), '/').'/api/v1/internal/support/'.$endpoint, $body);
        } catch (Throwable $e) {
            Log::warning('jdy2_support_view.custops_unreachable', ['endpoint' => $endpoint, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
        $json = $r->json();
        if ($r->successful() && is_array($json) && is_array($json['data'] ?? null)) {
            return $json['data'];
        }
        if ($notFoundOk && $r->status() === 404) {
            return [];
        }
        Log::warning('jdy2_support_view.custops_failed', ['endpoint' => $endpoint, 'status' => $r->status()]);

        return null;
    }
}

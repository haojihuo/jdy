<?php

declare(strict_types=1);

namespace Jdy2\Release;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 企业停用过哪几段时间（契约 67 §8）：恢复以后，审批限时要扣掉停用的时长。给没有计费口令的服务用（workflow），
 * 用的是计费和它之间已经有的那个口令（release_holds.token）。没配 = 当没有这回事。
 */
final class FrozenTime
{
    private const TTL = 60;

    private const KEEP = 30 * 86400;

    /** @return array{data_hold: ?string, frozen: list<array{0: int, 1: ?int}>} */
    public static function ask(int $companyId): array
    {
        $none = ['data_hold' => null, 'frozen' => []];
        $token = trim((string) config('release_holds.token', ''));
        $url = rtrim((string) config('release_holds.billing_url', ''), '/');
        if ($companyId <= 0 || $token === '' || $url === '') {
            return $none;
        }
        $key = 'jdy2_release:frozen:'.$companyId;
        $last = null;
        try {
            $last = Cache::get($key);
        } catch (Throwable) {
        }
        $last = is_array($last) ? $last : null;
        if ($last !== null && $last['at'] > time() - self::TTL) {
            return $last['got'];
        }
        $got = null;
        try {
            $r = Http::connectTimeout(1)->timeout(3)->withoutRedirecting()->acceptJson()->withHeaders(['X-Release-Holds-Token' => $token])
                ->get($url.'/api/v1/internal/billing/release/hold/'.$companyId);
            $d = $r->status() === 200 ? $r->json('data') : null;
            if (is_array($d) && ($d['company_id'] ?? null) === $companyId && is_array($d['frozen'] ?? null)) {
                $hold = $d['data_hold'] ?? null;
                $got = ['data_hold' => is_string($hold) && $hold !== '' ? $hold : null, 'frozen' => array_values(array_filter($d['frozen'], static fn (mixed $p): bool => is_array($p) && is_int($p[0] ?? null)))];
            }
        } catch (Throwable) {
        }
        // 没问到：用上一次的，没有就当没停；30 秒内不再问，免得计费断线时每个请求都等一次超时
        $put = $got === null ? ['at' => time() - self::TTL + 30, 'got' => $last['got'] ?? $none] : ['at' => time(), 'got' => $got];
        try {
            Cache::put($key, $put, self::KEEP);
        } catch (Throwable) {
        }

        return $put['got'];
    }

    /** $from 到 $to 之间有多少秒是停用的 @param list<array{0: int, 1: ?int}> $periods */
    public static function seconds(array $periods, int $from, int $to): int
    {
        $sum = 0;
        $end = $from;
        usort($periods, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($periods as $p) {
            $a = max($p[0], $end);             // 有重叠的只算一次
            $b = min($p[1] ?? $to, $to);
            if ($b > $a) {
                $sum += $b - $a;
                $end = $b;
            }
        }

        return $sum;
    }
}

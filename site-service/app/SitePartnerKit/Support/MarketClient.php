<?php

namespace App\SitePartnerKit\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Q2 → Q1（market-service）提交上架：POST {MARKET_URL}/api/v1/internal/market/site-items/submit（X-Market-Internal-Token）。
 * Q1 未就绪 / 口令没配 / 不通 → 返回 null，版本停在 submitted，Q1 就绪后可自己来拉（Q2-包格式 §7.3）。
 */
class MarketClient
{
    /** @return array{product_id?: int, review_id?: int}|null */
    public function submit(array $body): ?array
    {
        $token = (string) config('site_kit.market_token', '');
        if ($token === '') {
            return null;
        }
        try {
            $r = Http::timeout((int) config('site_kit.http_timeout', 8))
                ->withHeaders(['X-Market-Internal-Token' => $token, 'X-Service-Name' => 'site-service', 'Accept' => 'application/json'])
                ->post(config('site_kit.market_url').'/api/v1/internal/market/site-items/submit', $body);
            if (! $r->successful()) {
                Log::warning('site_kit.market_submit_failed', ['status' => $r->status(), 'code' => (string) $r->json('code')]);

                return null;
            }
            $d = $r->json('data');

            return is_array($d) ? self::shape($d) : [];
        } catch (Throwable $e) {
            Log::warning('site_kit.market_submit_error', ['error' => class_basename($e)]);

            return null;
        }
    }

    /**
     * Q1 兜底查询 GET …/internal/market/site-items/kit-status?kit_version_ids=1,2 → [kit_version_id => 快照]。
     * 只用于工作台展示（状态以 Q1 回写 7.2 status 为准）；不通 / 没配 → []。
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public function status(array $ids): array
    {
        $token = (string) config('site_kit.market_token', '');
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($token === '' || $ids === []) {
            return [];
        }
        try {
            $r = Http::timeout((int) config('site_kit.http_timeout', 8))
                ->withHeaders(['X-Market-Internal-Token' => $token, 'X-Service-Name' => 'site-service', 'Accept' => 'application/json'])
                ->get(config('site_kit.market_url').'/api/v1/internal/market/site-items/kit-status', ['kit_version_ids' => implode(',', array_slice($ids, 0, 100))]);
            $d = $r->successful() ? $r->json('data') : null;
            $out = [];
            foreach (is_array($d) ? $d : [] as $id => $row) {
                if (is_array($row)) {
                    $out[(int) $id] = self::shape($row);
                }
            }

            return $out;
        } catch (Throwable $e) {
            Log::warning('site_kit.market_status_error', ['error' => class_basename($e)]);

            return [];
        }
    }

    /** Q1 回包里工作台要的字段（白名单，字符串截断） */
    private static function shape(array $d): array
    {
        $str = static fn ($v, int $n): ?string => is_scalar($v) && (string) $v !== '' ? mb_substr((string) $v, 0, $n) : null;
        $blocked = [];
        foreach (array_slice(is_array($d['blocked'] ?? null) ? $d['blocked'] : [], 0, 10) as $b) {
            $t = is_array($b) ? ($b['message'] ?? $b['reason'] ?? $b['code'] ?? null) : $b;
            if (($t = $str($t, 120)) !== null) {
                $blocked[] = $t;
            }
        }

        return array_filter([
            'product_id' => (int) ($d['product_id'] ?? 0) ?: null,
            'product_code' => $str($d['product_code'] ?? null, 80),
            'version_id' => (int) ($d['version_id'] ?? 0) ?: null,
            'review_id' => (int) ($d['review_id'] ?? 0) ?: null,
            // submit 回 IN_REVIEW / NEEDS_LISTING / RELEASED / REJECTED；kit-status 回 review / listed / rejected / offline
            'status' => $str($d['status'] ?? null, 20),
            'review_status' => $str($d['review_status'] ?? null, 20),
            'product_status' => $str($d['product_status'] ?? null, 20),
            'reason' => $str($d['reason'] ?? null, 300),
            'blocked' => $blocked,
        ], static fn ($v): bool => $v !== null && $v !== []);
    }
}

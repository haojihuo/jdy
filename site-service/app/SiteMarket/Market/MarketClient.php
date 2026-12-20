<?php

namespace App\SiteMarket\Market;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 调 market-service 的内部口（契约 product/29 Q1；Q1 交付前按本类注释的口径自拟，联调时以 Q1 交接单为准，改动只在本类）。
 *
 *   GET /api/v1/internal/market/site-licenses?company_id=     某企业的主题 / 区块授权（Q1 契约写明的口）
 *       回包 {code:'OK', data:{items:[{license_id, product_id, product_code, subtype: site_theme|site_section, item_key,
 *             version, state: ACTIVE|EXPIRED|REVOKED|SUSPENDED, expires_at, title, owner: platform|partner:<id>, owner_name}]}}
 *   GET /api/v1/internal/market/site-items?subtype=&q=&page=&size=   上架中的主题 / 区块商品（浏览用；Q1 没给就只展示站点目录里已有的）
 *       回包 {code:'OK', data:{items:[{product_id, product_code, subtype, item_key, title, summary, cover, screenshots[], owner, owner_name,
 *             price_mode: free|paid, price_from_cents, pricing_mode, category, industry[], rating, sales, distribution_rate}], total}}
 *
 * 字段名做了宽松归一（id / product_id、code / product_code、key / item_key …）；问不到一律返回 null（调用方决定 fail-closed）。
 */
class MarketClient
{
    /** @return list<array<string, mixed>>|null null = 问不到 */
    public function siteLicenses(int $companyId): ?array
    {
        if ($companyId <= 0) {
            return [];
        }
        $data = $this->get('/api/v1/internal/market/site-licenses', ['company_id' => $companyId]);
        if ($data === null) {
            return null;
        }
        $out = [];
        foreach (self::listOf($data) as $row) {
            $n = self::normalizeLicense($row);
            if ($n !== null) {
                $out[] = $n;
            }
        }

        return $out;
    }

    /** @return array{items: list<array<string, mixed>>, total: int}|null */
    public function siteItems(string $kind, string $q = '', int $page = 1, int $size = 60): ?array
    {
        $data = $this->get('/api/v1/internal/market/site-items', array_filter([
            'subtype' => $kind === 'section' ? 'site_section' : 'site_theme',
            'q' => $q !== '' ? $q : null,
            'page' => max(1, $page),
            'size' => min(100, max(1, $size)),
        ], static fn ($v): bool => $v !== null));
        if ($data === null) {
            return null;
        }
        $items = [];
        foreach (self::listOf($data) as $row) {
            $n = self::normalizeItem($row);
            if ($n !== null && $n['kind'] === $kind) {
                $items[] = $n;
            }
        }

        return ['items' => $items, 'total' => is_array($data) && isset($data['total']) ? (int) $data['total'] : count($items)];
    }

    /** @return array<string, mixed>|list<mixed>|null */
    protected function get(string $path, array $query): ?array
    {
        $base = (string) config('site_market.market_url', '');
        $token = (string) config('site_market.market_token', '');
        if ($base === '' || $token === '') {
            return null;
        }
        try {
            $resp = Http::timeout((int) config('site_market.timeout', 5))
                ->acceptJson()
                ->withHeaders(['X-Market-Internal-Token' => $token, 'X-Service-Name' => 'site-service'])
                ->get($base.$path, $query);
            if (! $resp->successful()) {
                Log::warning('site_market.market_http', ['path' => $path, 'status' => $resp->status()]);

                return null;
            }
            $body = $resp->json();
            if (is_array($body) && array_key_exists('code', $body)) {
                if (! in_array((string) $body['code'], ['OK', 'ok', '0000'], true)) {
                    return null;
                }
                $body = $body['data'] ?? [];
            }

            return is_array($body) ? $body : null;
        } catch (Throwable $e) {
            Log::warning('site_market.market_failed', ['path' => $path, 'error' => class_basename($e)]);

            return null;
        }
    }

    /** @return list<array<string, mixed>> */
    private static function listOf(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }
        $list = array_is_list($data) ? $data : ($data['items'] ?? $data['data'] ?? $data['list'] ?? []);

        return array_values(array_filter(is_array($list) ? $list : [], 'is_array'));
    }

    public static function kindOf(mixed $subtype): ?string
    {
        $s = strtolower((string) $subtype);

        return match ($s) {
            'site_theme', 'theme' => 'theme',
            'site_section', 'section' => 'section',
            default => null,
        };
    }

    /** @return array<string, mixed>|null */
    public static function normalizeLicense(array $r): ?array
    {
        $kind = self::kindOf($r['subtype'] ?? $r['kind'] ?? null);
        $key = (string) ($r['item_key'] ?? $r['key'] ?? '');
        if ($kind === null || ! ItemKey::valid($kind, $key)) {
            return null;
        }
        $state = strtoupper((string) ($r['state'] ?? $r['status'] ?? ''));
        $expires = $r['expires_at'] ?? $r['valid_to'] ?? null;

        return [
            'kind' => $kind,
            'key' => $key,
            'license_id' => isset($r['license_id']) || isset($r['id']) ? (int) ($r['license_id'] ?? $r['id']) : null,
            'product_id' => isset($r['product_id']) ? (int) $r['product_id'] : null,
            'product_code' => self::code($r['product_code'] ?? $r['code'] ?? null),
            'version' => mb_substr((string) ($r['version'] ?? ''), 0, 32),
            'state' => in_array($state, ['ACTIVE', 'EXPIRED', 'REVOKED', 'SUSPENDED'], true) ? $state : 'EXPIRED',
            'expires_at' => is_string($expires) && $expires !== '' ? $expires : null,
            'title' => mb_substr((string) ($r['title'] ?? $key), 0, 120),
            'owner' => self::owner($r['owner'] ?? null),
            'owner_name' => mb_substr((string) ($r['owner_name'] ?? ''), 0, 80),
        ];
    }

    /** @return array<string, mixed>|null */
    public static function normalizeItem(array $r): ?array
    {
        $kind = self::kindOf($r['subtype'] ?? $r['kind'] ?? null);
        $key = (string) ($r['item_key'] ?? $r['key'] ?? '');
        $code = self::code($r['product_code'] ?? $r['code'] ?? null);
        if ($kind === null || ! ItemKey::valid($kind, $key) || $code === null) {
            return null;
        }
        $shots = [];
        foreach ((array) ($r['screenshots'] ?? []) as $s) {
            $u = is_array($s) ? ($s['url'] ?? null) : $s;
            if (is_string($u) && self::safeUrl($u)) {
                $shots[] = $u;
            }
        }
        $cover = is_string($r['cover'] ?? null) && self::safeUrl($r['cover']) ? $r['cover'] : ($shots[0] ?? null);
        $priceMode = strtolower((string) ($r['price_mode'] ?? '')) === 'free' || (isset($r['price_from_cents']) && (int) $r['price_from_cents'] === 0) ? 'free' : 'paid';

        return [
            'kind' => $kind,
            'key' => $key,
            'product_id' => isset($r['product_id']) || isset($r['id']) ? (int) ($r['product_id'] ?? $r['id']) : null,
            'product_code' => $code,
            'title' => mb_substr((string) ($r['title'] ?? $key), 0, 120),
            'summary' => mb_substr((string) ($r['summary'] ?? $r['description'] ?? ''), 0, 300),
            'cover' => $cover,
            'screenshots' => array_slice($shots, 0, 8),
            'owner' => self::owner($r['owner'] ?? null),
            'owner_name' => mb_substr((string) ($r['owner_name'] ?? $r['publisher_name'] ?? ''), 0, 80),
            'price_mode' => $priceMode,
            'price_from_cents' => isset($r['price_from_cents']) ? (int) $r['price_from_cents'] : null,
            'pricing_mode' => isset($r['pricing_mode']) ? mb_substr((string) $r['pricing_mode'], 0, 24) : null,
            'category' => mb_substr((string) ($r['category'] ?? ''), 0, 40),
            'industry' => array_values(array_slice(array_filter(array_map(static fn ($v) => is_string($v) ? mb_substr($v, 0, 40) : null, (array) ($r['industry'] ?? []))), 0, 10)),
            'rating' => isset($r['rating']) ? round((float) $r['rating'], 1) : null,
            'sales' => isset($r['sales']) ? (int) $r['sales'] : null,
            'version' => mb_substr((string) ($r['version'] ?? ''), 0, 32),
        ];
    }

    private static function code(mixed $v): ?string
    {
        $s = is_scalar($v) ? (string) $v : '';

        return preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $s) === 1 ? $s : null;
    }

    private static function owner(mixed $v): string
    {
        $s = is_scalar($v) ? (string) $v : '';
        if (preg_match('/^partner:(\d{1,18})$/', $s) === 1) {
            return $s;
        }

        return 'platform';
    }

    /** 只放 https 或站内相对地址（截图 / 封面；防 javascript: / data:） */
    public static function safeUrl(string $u): bool
    {
        if (strlen($u) > 1000) {
            return false;
        }

        return str_starts_with($u, 'https://') || (str_starts_with($u, '/') && ! str_starts_with($u, '//'));
    }
}

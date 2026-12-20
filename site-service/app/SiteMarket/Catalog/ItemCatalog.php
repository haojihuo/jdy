<?php

namespace App\SiteMarket\Catalog;

use App\SiteMarket\Market\LicenseBook;
use App\SiteMarket\Market\MarketClient;

/**
 * 客户端「主题与区块市场」的目录 = 站点目录里已有的（平台官方 + 已同步到渲染器的服务商素材）∪ market 上架中的商品，
 * 按 kind:key 合并；再给每条标上本企业的授权状态、是否正在用 / 是否已放进编辑器。
 *
 * 卡片字段（前端 service/api/site-market.ts 的 MarketItem）：
 *   kind key title summary cover screenshots[] owner owner_name official price_mode price_from_cents pricing_mode
 *   category industry[] rating sales version product_code product_id variants[] previewable
 *   license{need, state, expires_at} applied in_editor
 */
class ItemCatalog
{
    public function __construct(private Ownership $ownership, private MarketClient $client, private LicenseBook $licenses) {}

    /**
     * @param  array{kind?: string, q?: string, price?: string, owner?: string, industry?: string, category?: string}  $f
     * @return array{items: list<array<string, mixed>>, total: int, market_live: bool}
     */
    public function browse(int $companyId, array $f, ?string $currentTheme, array $usedSections): array
    {
        $kind = ($f['kind'] ?? 'theme') === 'section' ? 'section' : 'theme';
        $partnerOn = (bool) config('site_market.enabled', true);

        $byKey = [];
        foreach ($this->registryItems($kind) as $it) {
            if (! $partnerOn && $it['owner'] !== 'platform') {
                continue;
            }
            $byKey[$it['key']] = $it;
        }
        $live = false;
        if ($partnerOn) {
            $res = $this->client->siteItems($kind, (string) ($f['q'] ?? ''));
            if ($res !== null) {
                $live = true;
                foreach ($res['items'] as $m) {
                    $base = $byKey[$m['key']] ?? null;
                    // 同键：market 的商品信息为准，目录里的预览能力 / 变体保留；归属以目录为准（防 market 回包把服务商素材标成官方免授权）
                    $byKey[$m['key']] = array_merge($base ?? ['previewable' => false, 'variants' => []], array_filter($m, static fn ($v) => $v !== null && $v !== '' && $v !== []), [
                        'owner' => $base['owner'] ?? $m['owner'],
                        'official' => ($base['owner'] ?? $m['owner']) === 'platform',
                    ]);
                }
            }
        }

        $book = $this->licenses->all($companyId);
        $items = [];
        foreach ($byKey as $key => $it) {
            $lic = $this->licenses->check($companyId, $kind, $key);
            $row = $book[$kind.':'.$key] ?? null;
            $it['license'] = ['need' => $lic['need'], 'state' => $lic['state'], 'expires_at' => $lic['expires_at']];
            $it['product_code'] = $it['product_code'] ?? $lic['product_code'];
            $it['applied'] = $kind === 'theme' ? $currentTheme === $key : in_array($key, $usedSections, true);
            // 官方免费区块本来就在「添加区块」里；其余要领取 / 购买后「放进编辑器」
            $it['in_editor'] = $kind === 'section' && ((! $lic['need'] && $it['official']) || (bool) ($row['in_editor'] ?? false));
            $items[] = $it;
        }

        $items = array_values(array_filter($items, fn (array $it): bool => $this->match($it, $f)));
        usort($items, static function (array $a, array $b): int {
            // 正在用的 → 已拥有 → 官方 → 其他；同组按标题
            $rank = static fn (array $x): int => ($x['applied'] ? 0 : 4) + (in_array($x['license']['state'], ['ACTIVE', 'FREE'], true) ? 0 : 2) + ($x['official'] ? 0 : 1);

            return [$rank($a), $a['title']] <=> [$rank($b), $b['title']];
        });

        return ['items' => array_slice($items, 0, 200), 'total' => count($items), 'market_live' => $live];
    }

    /** 已拥有（有过授权的 + 官方免费正在用的） */
    public function mine(int $companyId): array
    {
        $out = [];
        foreach ($this->licenses->all($companyId) as $row) {
            if ($row['license_state'] === 'NONE' && $row['license_id'] === null) {
                continue;
            }
            $kind = (string) $row['kind'];
            $key = (string) $row['item_key'];
            $lic = $this->licenses->check($companyId, $kind, $key);
            $meta = $this->ownership->meta($kind, $key);
            $out[] = [
                'kind' => $kind,
                'key' => $key,
                'title' => (string) ($row['title'] ?: $key),
                'owner' => (string) $row['owner'],
                'official' => $row['owner'] === 'platform',
                'product_code' => $row['product_code'],
                'license_id' => $row['license_id'] !== null ? (int) $row['license_id'] : null,
                'version' => (string) $row['version'],
                'license' => ['need' => $lic['need'], 'state' => $lic['state'], 'expires_at' => $lic['expires_at']],
                'in_editor' => (bool) $row['in_editor'],
                'installable' => $meta['known'] && $meta['status'] !== 'offline',
                'checked_at' => $row['checked_at'] !== null ? (string) $row['checked_at'] : null,
            ];
        }

        // Q1：同一商品每个过审版本的键各出一行（latest 在前）。「我的」每个商品只列一行：
        // 优先已应用 / 已进编辑器的那个键（客户站点在用的版本），否则取先入库的（最新版本）。
        $picked = [];
        foreach ($out as $i => $row) {
            $g = $row['product_code'] !== null && $row['product_code'] !== '' ? $row['kind'].'|'.$row['product_code'] : $row['kind'].'|key:'.$row['key'];
            if (! isset($picked[$g]) || ($row['in_editor'] && ! $out[$picked[$g]]['in_editor'])) {
                $picked[$g] = $i;
            }
        }

        return array_values(array_map(static fn (int $i) => $out[$i], array_values($picked)));
    }

    /** @return list<array<string, mixed>> */
    private function registryItems(string $kind): array
    {
        $out = [];
        if ($kind === 'theme') {
            foreach ($this->ownership->themes() as $key => $t) {
                if (! in_array((string) ($t['status'] ?? 'listed'), ['listed'], true)) {
                    continue;
                }
                $preview = is_array($t['preview'] ?? null) ? $t['preview'] : [];
                $shots = array_values(array_filter(array_map(static fn ($v) => is_string($v) ? $v : null, (array) ($preview['screenshots'] ?? [])), static fn ($u) => $u !== null && MarketClient::safeUrl($u)));
                $owner = (string) ($t['owner'] ?? 'platform');
                $out[] = $this->card('theme', (string) $key, [
                    'title' => (string) ($t['name'] ?? $key),
                    'summary' => (string) ($t['description'] ?? ''),
                    'owner' => $owner,
                    'price_mode' => (string) ($t['price_mode'] ?? 'free') === 'free' ? 'free' : 'paid',
                    'industry' => array_values((array) ($t['industry'] ?? [])),
                    'version' => (string) ($t['version'] ?? ''),
                    'screenshots' => $shots,
                    'cover' => $shots[0] ?? null,
                    'tokens' => self::publicTokens((array) ($t['tokens'] ?? [])),
                    'dark' => (bool) ($t['dark'] ?? false),
                ]);
            }
        } else {
            foreach ($this->ownership->sections() as $key => $s) {
                $m = (array) ($s['meta'] ?? []);
                if ((string) ($m['status'] ?? 'listed') !== 'listed' || ! empty($s['site_level'])) {
                    continue;
                }
                $variants = [];
                foreach ((array) ($s['variants'] ?? []) as $i => $v) {
                    $variants[] = ['key' => (string) $v, 'title' => (string) ($s['variant_names'][$i] ?? $v)];
                }
                $out[] = $this->card('section', (string) $key, [
                    'title' => (string) ($s['title'] ?? $key),
                    'summary' => (string) ($s['description'] ?? ''),
                    'owner' => (string) ($m['owner'] ?? 'platform'),
                    'price_mode' => (string) ($m['price_mode'] ?? 'free') === 'free' ? 'free' : 'paid',
                    'category' => (string) ($m['category'] ?? ''),
                    'version' => (string) ($m['version'] ?? ''),
                    'variants' => $variants,
                ]);
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $v */
    private function card(string $kind, string $key, array $v): array
    {
        $owner = preg_match('/^(platform|partner:\d{1,18})$/', (string) ($v['owner'] ?? '')) === 1 ? (string) $v['owner'] : 'platform';

        return array_merge([
            'kind' => $kind, 'key' => $key, 'title' => $key, 'summary' => '', 'cover' => null, 'screenshots' => [],
            'owner_name' => $owner === 'platform' ? '平台官方' : '', 'price_from_cents' => null, 'pricing_mode' => null,
            'category' => '', 'industry' => [], 'rating' => null, 'sales' => null, 'version' => '', 'product_code' => null,
            'product_id' => null, 'variants' => [], 'previewable' => true,
        ], $v, ['owner' => $owner, 'official' => $owner === 'platform']);
    }

    /** 只回颜色类 token（卡片色块用），不回任意字符串 */
    private static function publicTokens(array $tokens): array
    {
        $out = [];
        foreach ($tokens as $k => $v) {
            if (is_string($k) && is_string($v) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $v) === 1 && count($out) < 8) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    private function match(array $it, array $f): bool
    {
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '' && mb_stripos($it['title'].' '.$it['summary'].' '.$it['owner_name'], $q) === false) {
            return false;
        }
        $price = (string) ($f['price'] ?? '');
        if ($price === 'free' && $it['price_mode'] !== 'free') {
            return false;
        }
        if ($price === 'paid' && $it['price_mode'] !== 'paid') {
            return false;
        }
        if ($price === 'owned' && ! in_array($it['license']['state'], ['ACTIVE', 'FREE'], true)) {
            return false;
        }
        $owner = (string) ($f['owner'] ?? '');
        if ($owner === 'official' && ! $it['official']) {
            return false;
        }
        if ($owner === 'partner' && $it['official']) {
            return false;
        }
        $ind = (string) ($f['industry'] ?? '');
        if ($ind !== '' && ! in_array($ind, (array) $it['industry'], true)) {
            return false;
        }
        $cat = (string) ($f['category'] ?? '');

        return $cat === '' || $it['category'] === $cat;
    }
}

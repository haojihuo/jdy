<?php

namespace App\SiteMarket\Catalog;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use Throwable;

/**
 * 主题 / 区块归属与价格口径（H10 元数据：owner = platform | partner:<id>，price_mode = free | paid，status）。
 * 读 S1 的 ThemeRegistry / SectionRegistry（服务商包由 Q2 包成区块后也在这两个目录里，带 owner = partner:<id>）。
 *
 * 要授权的：服务商的（任何价格——免费的也要「领取」得到授权，J4）、平台官方收费的（OFFICIAL_SITE_THEME）。
 * 不要授权的：平台官方免费的（有 f_website 即可）。
 * 目录里没有的键：按「要授权」处理（fail-closed；校验器本来也会拒）。
 */
class Ownership
{
    /** @var array<string, array<string, mixed>>|null */
    private ?array $themes = null;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $sections = null;

    /** @return array<string, array<string, mixed>> */
    public function themes(): array
    {
        if ($this->themes === null) {
            try {
                $this->themes = app(ThemeRegistry::class)->all();
            } catch (Throwable) {
                $this->themes = [];
            }
        }

        return $this->themes;
    }

    /** @return array<string, array<string, mixed>> */
    public function sections(): array
    {
        if ($this->sections === null) {
            try {
                $this->sections = app(SectionRegistry::class)->all();
            } catch (Throwable) {
                $this->sections = [];
            }
        }

        return $this->sections;
    }

    /** @return array{owner: string, price_mode: string, status: string, known: bool, product_code: ?string} */
    public function meta(string $kind, string $key): array
    {
        $d = $kind === 'theme' ? ($this->themes()[$key] ?? null) : ($this->sections()[$key] ?? null);
        if ($d === null) {
            return ['owner' => 'unknown', 'price_mode' => 'paid', 'status' => 'offline', 'known' => false, 'product_code' => null];
        }
        $m = $kind === 'theme' ? $d : (array) ($d['meta'] ?? []);
        $owner = (string) ($m['owner'] ?? 'platform');
        $code = $m['product_code'] ?? null;

        return [
            'owner' => preg_match('/^(platform|partner:\d{1,18})$/', $owner) === 1 ? $owner : 'unknown',
            'price_mode' => (string) ($m['price_mode'] ?? 'free') === 'free' ? 'free' : 'paid',
            'status' => (string) ($m['status'] ?? 'listed'),
            'known' => true,
            'product_code' => is_string($code) && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $code) === 1 ? $code : null,
        ];
    }

    public function requiresLicense(string $kind, string $key): bool
    {
        $m = $this->meta($kind, $key);

        return ! ($m['owner'] === 'platform' && $m['price_mode'] === 'free');
    }

    public function isPartner(string $kind, string $key): bool
    {
        return str_starts_with($this->meta($kind, $key)['owner'], 'partner:');
    }

    public function productCode(string $kind, string $key): ?string
    {
        return $this->meta($kind, $key)['product_code'];
    }

    public function forget(): void
    {
        $this->themes = null;
        $this->sections = null;
    }
}

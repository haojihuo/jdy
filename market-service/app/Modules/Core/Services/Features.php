<?php

namespace App\Modules\Core\Services;

use App\Support\MarketException;

/**
 * 契约 §0.2 功能开关。键用 config/market.php features 下的短名（market、subscription、cart、coupon…），
 * 也认 .env 全名（MARKET_CART_ENABLED → cart），方便其他包照契约原文写。
 * 测试里可以 Features::override(['cart' => true]) 临时打开。
 */
final class Features
{
    /** @var array<string, bool> */
    private static array $overrides = [];

    public static function override(array $map): void
    {
        foreach ($map as $k => $v) {
            self::$overrides[self::key((string) $k)] = (bool) $v;
        }
    }

    public static function reset(): void
    {
        self::$overrides = [];
    }

    public static function key(string $key): string
    {
        $k = strtolower(trim($key));
        if (str_starts_with($k, 'market_')) {
            $k = substr($k, 7);
            $k = (string) preg_replace('/_enabled$/', '', $k);
            if ($k === 'enabled' || $k === '') {
                $k = 'market';
            }
        }

        return $k;
    }

    public function on(string $key): bool
    {
        $k = self::key($key);
        if (array_key_exists($k, self::$overrides)) {
            return self::$overrides[$k];
        }

        return (bool) config('market.features.'.$k, false);
    }

    /** 关闭时抛 403 FEATURE_DISABLED {feature} */
    public function assert(string $key): void
    {
        if (! $this->on($key)) {
            throw MarketException::featureDisabled(self::key($key));
        }
    }

    /** @return array<string, bool|string> 全部开关（menu-context、/health 用）；license_enforce 是三档字符串 */
    public function all(): array
    {
        $out = [];
        foreach (array_keys((array) config('market.features', [])) as $k) {
            $out[$k] = $this->on($k);
        }
        $out['license_enforce'] = (string) config('market.license_enforce', 'off');

        return $out;
    }
}

<?php

namespace App\Modules\Catalog\Support;

/**
 * 商品类型与枚举（M1 §1.1、契约 MZ4 C1 C4）。硬件、软硬一体、写死系统不在枚举里（MZ4）。
 */
final class Types
{
    public const PRODUCT_TYPES = ['APP_SYSTEM', 'TEMPLATE', 'AI_TOOL', 'BUNDLE', 'SERVICE', 'ADDON'];

    public const TEMPLATE_SUBTYPES = ['form', 'section', 'approval', 'print', 'dataflow', 'dashboard', 'site_theme', 'site_section'];

    /** Q1（契约 29 J1）：官网主题 / 区块——只发授权（履约 SITE_ITEM），不进 installer；订阅可用托管模式 */
    public const SITE_SUBTYPES = ['site_theme', 'site_section'];

    public const BUNDLE_KINDS = ['SAME_OWNER', 'CURATED', 'JOINT', 'SOLUTION', 'ADD_ON'];

    public const SERVICE_KINDS = ['IMPLEMENT', 'TRAINING', 'CUSTOM', 'MIGRATION', 'SUPPORT'];

    public const PRICING_MODES = ['FREE', 'ONE_TIME', 'SUBSCRIPTION', 'PER_SEAT', 'FIXED_SERVICE', 'PER_MANDAY', 'MILESTONE', 'QUOTE'];

    public const LICENSE_TYPES = ['FREE', 'PERPETUAL', 'SUBSCRIPTION', 'TRIAL', 'GIFT', 'BUNDLED'];

    /** 履约方式（M1 §1.4） */
    public static function fulfillType(string $productType, ?string $subtype = null): string
    {
        return match ($productType) {
            'SERVICE' => 'SERVICE',
            'ADDON' => 'ENTITLE',
            'TEMPLATE' => in_array($subtype, self::SITE_SUBTYPES, true) ? 'SITE_ITEM' : 'INSTALL', // Q1
            default => 'INSTALL',
        };
    }

    /** 定价模式 → 授权类型 */
    public static function licenseType(string $pricingMode): string
    {
        return match ($pricingMode) {
            'FREE' => 'FREE',
            'SUBSCRIPTION', 'PER_SEAT' => 'SUBSCRIPTION',
            default => 'PERPETUAL',
        };
    }

    /**
     * C4：订阅、试用只能托管；免费、买断、全部模板只能副本。返回 null = 合法，否则返回错误说明。
     */
    public static function modeError(string $productType, string $pricingMode, string $installMode, ?string $subtype = null): ?string
    {
        if (in_array($productType, ['SERVICE', 'ADDON'], true)) {
            return null;
        }
        $subscription = in_array($pricingMode, ['SUBSCRIPTION', 'PER_SEAT'], true);
        if ($subscription && $installMode !== 'MANAGED') {
            return '订阅商品只能用托管模式（MANAGED）';
        }
        if (! $subscription && $installMode !== 'COPY') {
            return '免费、买断商品只能用副本模式（COPY）';
        }
        if ($productType === 'TEMPLATE' && in_array($subtype, self::SITE_SUBTYPES, true)) {
            return null; // Q1：官网素材不安装，订阅（托管）/ 买断（副本）只是授权口径
        }
        if ($productType === 'TEMPLATE' && $installMode !== 'COPY') {
            return '模板只能用副本模式';
        }

        return null;
    }

    /** 默认税目（类目没配时） */
    public static function defaultTaxCode(string $productType): string
    {
        return in_array($productType, ['SERVICE'], true) ? 'IT_SERVICE' : 'SOFTWARE';
    }

    /** 需要哪个开关才能卖（契约 §0.2） */
    public static function saleFeature(string $productType, string $pricingMode, ?string $bundleKind = null): ?string
    {
        if (in_array($pricingMode, ['SUBSCRIPTION', 'PER_SEAT'], true)) {
            return 'subscription';
        }
        if ($productType === 'SERVICE') {
            return 'service_products';
        }
        if ($pricingMode === 'QUOTE') {
            return 'quote';
        }

        return match ($bundleKind) {
            'SOLUTION' => 'solution_bundle',
            'JOINT' => 'joint_bundle',
            'ADD_ON' => 'addon_bundle',
            default => null,
        };
    }
}

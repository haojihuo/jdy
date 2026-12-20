<?php

namespace App\Modules\SiteItems\Support;

use Illuminate\Support\Facades\DB;

/**
 * Q1 · 官网素材的类型口径（契约 29 J1）：
 *   TEMPLATE + template_subtype site_theme（整站主题）/ site_section（单个区块，可多变体）
 *   SERVICE  + 后台类目 back.site_build（官网代建 / 代运维，Q3 做里程碑模板）
 * 履约类型 SITE_ITEM：只发授权（不进 installer），见 Fulfillers\SiteItemFulfiller。
 */
final class SiteTypes
{
    public const THEME = 'site_theme';

    public const SECTION = 'site_section';

    public const SUBTYPES = [self::THEME, self::SECTION];

    public const FULFILL = 'SITE_ITEM';

    /** 版本 package_kind：服务商素材包 / 平台内置（S2 的 Blade 主题，没有包） */
    public const PKG_KIND = 'site';

    public const PKG_BUILTIN = 'site_builtin';

    /** 类目编码（迁移 2026_12_14_100002 建） */
    public const CAT_BACK_ITEM = 'back.site_item';

    public const CAT_BACK_BUILD = 'back.site_build';

    public const CAT_FRONT = 'front.website';

    public const CAT_FRONT_THEME = 'front.website.theme';

    public const CAT_FRONT_SECTION = 'front.website.section';

    public const CAT_FRONT_BUILD = 'front.website.build';

    public static function isSiteSubtype(?string $subtype): bool
    {
        return in_array((string) $subtype, self::SUBTYPES, true);
    }

    /** 商品（Catalog::product 形状或 DB 行）是不是官网素材 */
    public static function handles(array|object|null $p): bool
    {
        if ($p === null) {
            return false;
        }
        $p = (array) $p;

        return ($p['product_type'] ?? '') === 'TEMPLATE' && self::isSiteSubtype($p['template_subtype'] ?? null);
    }

    public static function handlesProduct(int $productId): bool
    {
        return self::handles(DB::table('mkt_products')->where('id', $productId)->first(['product_type', 'template_subtype']));
    }

    public static function kindOf(string $subtype): string
    {
        return $subtype === self::THEME ? 'theme' : 'section';
    }

    /**
     * site-service 里用的键 = Q2 的 installed_key（Q2-包格式 §1「最终键名」）：
     *   平台官方 = manifest key 原样（S2 内置目录名，不经 Q2 安装）；
     *   服务商   区块 pk<partnerId>_<key>_<n>、主题 pk<partnerId>-<key>-<n>，n = 该素材的提交序号（1,2,3…），版本之间互不覆盖。
     */
    public static function siteKey(string $kind, string $key, int $ownerPartnerId, int $seq = 1): string
    {
        if ($ownerPartnerId <= 0) {
            return $key;
        }
        $seq = max(1, $seq);

        return $kind === 'theme' ? 'pk'.$ownerPartnerId.'-'.$key.'-'.$seq : 'pk'.$ownerPartnerId.'_'.str_replace('-', '_', $key).'_'.$seq;
    }

    /** 校验 Q2 给的 installed_key 是不是这个伙伴 / 这个 key 的，是则返回序号 n，否则 null */
    public static function parseInstalledKey(string $kind, string $key, int $ownerPartnerId, string $installedKey): ?int
    {
        if ($ownerPartnerId <= 0) {
            return null;
        }
        $k = preg_quote($kind === 'theme' ? $key : str_replace('-', '_', $key), '/');
        $re = $kind === 'theme' ? '/^pk'.$ownerPartnerId.'-'.$k.'-(\d{1,6})$/' : '/^pk'.$ownerPartnerId.'_'.$k.'_(\d{1,6})$/';

        return preg_match($re, $installedKey, $m) === 1 && (int) $m[1] > 0 ? (int) $m[1] : null;
    }

    public static function owner(int $ownerPartnerId): string
    {
        return $ownerPartnerId > 0 ? 'partner:'.$ownerPartnerId : 'platform';
    }
}

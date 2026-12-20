<?php

/*
 * 官网 Q4 · 商品分销（product/29 J6 / J7）。DistributionServiceProvider mergeConfigFrom 成 config('market_distribution.*')。
 *   MARKET_DISTRIBUTION_ENABLED             总开关（默认开）：关时设置 / 选品 / 链接 / 落地接口 403 FEATURE_DISABLED，下单不再写分销人
 *   MARKET_DISTRIBUTION_SCOPE               site（默认：官网主题 / 区块 / 官网建设服务）| all（全部伙伴商品，预留）
 *   MARKET_DISTRIBUTION_SERVICE_CATEGORIES  「官网建设」服务类目 code（逗号分隔）；类目名 = 「官网建设」也算
 *   MARKET_DISTRIBUTION_LINK_BASE           分销链接前缀（缺省 APP_URL）
 *   MARKET_DISTRIBUTION_SIGN_KEY            分销码 / 签名令牌的 HMAC 密钥（缺省由 APP_KEY 派生；不落库、不出接口、不写日志）
 */
return [
    'enabled' => filter_var(env('MARKET_DISTRIBUTION_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'scope' => strtolower(trim((string) env('MARKET_DISTRIBUTION_SCOPE', 'site'))),
    'template_subtypes' => ['site_theme', 'site_section'],
    'service_categories' => array_values(array_filter(array_map('trim', explode(',', (string) env('MARKET_DISTRIBUTION_SERVICE_CATEGORIES', 'back.site_build,front.website.build,website_build,site_build'))))),
    'service_category_name' => '官网建设',
    'link_base' => rtrim((string) env('MARKET_DISTRIBUTION_LINK_BASE', (string) env('APP_URL', '')), '/'),
    'sign_key' => (string) env('MARKET_DISTRIBUTION_SIGN_KEY', ''),
    'attribution_days' => 30,
    'max_rate_pct' => 30,
    'click_dedupe_minutes' => 10,
];

<?php

/*
 * Q5 主题与区块市场（site-service 侧）配置（契约 product/29 §1 Q5、J4、J7）。
 * 由 SiteMarketServiceProvider::register() 用 mergeConfigFrom 合并成 config('site_market')，
 * config:cache 时随 provider 一起被固化，所以这里可以用 env()（同 Laravel 包的写法）。
 */
return [
    // J7：主题 / 区块 / 建站服务商品与审核总开关。关掉 → 市场里只剩平台官方免费主题与区块，服务商条目不能再「应用」；
    // 已用在站点里的服务商条目照样按授权校验（发布闸门不随开关关掉）。
    'enabled' => filter_var(env('MARKET_SITE_ITEMS_ENABLED', true), FILTER_VALIDATE_BOOL),

    // market-service 内部口（契约 Q1）：GET /api/v1/internal/market/site-licenses?company_id=、GET /api/v1/internal/market/site-items
    // 口令走 market 的公共内部口令（X-Market-Internal-Token = MARKET_INTERNAL_TOKEN，X-Service-Name: site-service）。
    'market_url' => rtrim((string) env('MARKET_SERVICE_URL', 'http://127.0.0.1:9226'), '/'),
    'market_token' => trim((string) env('MARKET_INTERNAL_TOKEN', '')),
    'timeout' => max(1, (int) env('SITE_MARKET_TIMEOUT', 5)),

    // 授权快照缓存（秒）。问不到 market 时用库里上次的快照（site_market_items.license_*），快照也没有 → 按「无授权」处理（fail-closed）。
    'license_cache_seconds' => max(0, (int) env('SITE_MARKET_LICENSE_CACHE', 60)),

    // 授权过期后宽限（小时）：0 = 到期即失效（J4：已发布的静态页不动，只拦下一次发布）
    'grace_hours' => max(0, (int) env('SITE_MARKET_GRACE_HOURS', 0)),
];

<?php

/*
 * MB · MarketListing（应用市场伙伴上架，契约 product/15 §5.1 P1–P6）的部署级配置，ServiceProvider 合并为 config('market_listing')。
 * 只写键名与默认地址，不写任何口令值（契约 §10.6）。
 *   MARKET_URL             出站：partner → market（伙伴状态联动 POST /api/v1/internal/market/partner-events）
 *   MARKET_INTERNAL_TOKEN  出站口令（X-Market-Internal-Token），与 market-service 的 MARKET_INTERNAL_TOKEN 同值；为空 = 不外发（只记日志）
 */
return [
    'market' => [
        'url' => rtrim((string) env('MARKET_URL', 'http://127.0.0.1:9226'), '/'),
        'token' => trim((string) env('MARKET_INTERNAL_TOKEN', '')),
        'timeout' => max(1, (int) env('MARKET_TIMEOUT', 5)),
    ],
    // 上架用到的计数类权益（STOCK）。只认这几个键，防止内部口被拿去占别的权益
    'quota_keys' => ['p_market_listings', 'p_market_bundles', 'p_market_joint_bundles'],
    // 企业端「作品复用同意」页（C10：企业端隐藏页，链接经通知下发）
    'consent_link' => '/app-market/work-consent?work=',
    // 套餐档位 → 定价引擎用的伙伴等级（L4 PARTNER_LEVEL 的 scope 值）
    'levels' => [1 => 'STANDARD', 2 => 'CERTIFIED', 3 => 'GOLD'],
];

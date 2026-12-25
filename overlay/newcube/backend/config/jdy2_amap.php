<?php

/**
 * 高德地图转发（overlay 新增文件）。这里没有任何密钥：Key 和安全密钥由平台管理员在
 * 「平台管理 → 系统设置 → 功能开关与接入状态 → 高德地图」里填，存网关库 jdy2_amap_settings（安全密钥加密）。
 *
 *  - allow：放行的高德地址 => 允许带过去的参数。不在表里的一律 404，表外的参数丢掉；key 和 jscode 永远由服务端写。
 *    v3/geocode/geo 地址查坐标，「微信配置」选地址用；v3/log/init 是高德脚本自己加载时的登记请求
 *    （官方文档没有写这一条，2026-12-24 查过 guide/abc/jscode；以真脚本实际请求为准，多了少了都改这里）。
 *    以后地图控件要用别的高德地址，在这里加一行。上游域名写死在 AmapProxy，不能配置。
 *  - ticket_ttl：登录后发的通行 Cookie 有效秒数。
 *  - per_user_minute / per_company_day：限频。
 */
return [
    'allow' => [
        'v3/geocode/geo' => ['address', 'city', 'batch', 'output', 's', 'platform', 'logversion', 'sdkversion', 'csid'],
        'v3/log/init' => ['product', 'm', 'ec', 'output', 's', 'platform', 'logversion', 'sdkversion', 'csid'],
    ],
    'ticket_ttl' => 900,
    'per_user_minute' => 60,
    'per_company_day' => 3000,
    'test_per_minute' => 6,
    'timeout' => 8,
    'max_bytes' => 524288,
];

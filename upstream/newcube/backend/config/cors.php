<?php

/*
| CORS（overlay 新增文件，审计 Z-141）。
|
| 上游没有这个文件，走的是框架默认 allowed_origins = *。这里改成白名单：
|   CORS_ALLOWED_ORIGINS=https://a.example.com,https://b.example.com   （apply-overlay.sh 从 jdy2.conf 的 JDY2_CORS_ORIGINS 写入）
| 没配置时保持 *（与现状一致，避免叠上 overlay 的那一刻把还没登记域名的 H5 / 第三方页面全部打断）；
| 配了之后只放行名单里的来源。鉴权用的是 Authorization 头不是 cookie，所以 supports_credentials 保持 false。
| 小程序不走浏览器同源策略，不受影响。
*/

$origins = array_values(array_filter(
    array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))),
    static fn ($s) => $s !== ''
));

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $origins === [] ? ['*'] : $origins,
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['Content-Disposition', 'X-Report-Fingerprint'],
    'max_age' => 600,
    'supports_credentials' => false,
];

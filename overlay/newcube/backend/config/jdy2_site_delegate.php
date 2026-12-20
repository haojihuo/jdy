<?php

/*
 * 官网代建授权 Q3（契约 product/29 J5 / J7；交接单 product/site-handoff/Q3.md）：网关侧配置（overlay 新增文件，config('jdy2_site_delegate.*')）。
 * 放配置文件而不是在 Provider 里读 env()：网关会 config:cache。
 *
 * site-service 的地址与口令与 S1 的 WebsiteBridge 读同一组 .env 键（S1-接口 §9：ATOMIC_SITE_URL、SITE_GATEWAY_TOKEN），不另起新键；
 * 开关 SITE_DELEGATE_ENABLED（默认 true）——**与 PARTNER_DELEGATION_ENABLED 无关**：代建授权不走影子成员 / 委托 token。
 */
return [
    'enabled' => filter_var(env('SITE_DELEGATE_ENABLED', true), FILTER_VALIDATE_BOOL),
    'site_url' => rtrim(trim((string) env('ATOMIC_SITE_URL', 'http://127.0.0.1:9233')), '/'),
    'gateway_token' => trim((string) env('SITE_GATEWAY_TOKEN', '')),
    'timeout' => max(5, (int) env('SITE_DELEGATE_TIMEOUT', 60)),
    'resolve_timeout' => max(1, (int) env('SITE_DELEGATE_RESOLVE_TIMEOUT', 5)),
];

<?php

/**
 * 企业官网（site-service）网关转发配置（overlay 新增文件，企业官网 S1；接口 product/site-handoff/S1-接口.md §9）。
 * 放配置文件而不是在 Provider 里读 env()：网关会 config:cache。
 *
 *  - url：ATOMIC_SITE_URL，缺省 http://127.0.0.1:9233（多机时 40-site-service.sh 写提供官网那台）。
 *  - gateway_token：SITE_GATEWAY_TOKEN（40-site-service.sh 写，与 site-service 的同名键成对）。没配 → 503 SITE_UNAVAILABLE。
 *  - enabled：SITE_ENABLED，缺省 true。false = /api/v1/website*、/api/v1/website-admin* 一律 404。
 */
return [
    'url' => rtrim(trim((string) env('ATOMIC_SITE_URL', 'http://127.0.0.1:9233')), '/'),
    'gateway_token' => trim((string) env('SITE_GATEWAY_TOKEN', '')),
    'enabled' => filter_var(env('SITE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'timeout' => 120, // AI 起稿（S4）走这条转发，要 ≥ 90 秒
];

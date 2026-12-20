<?php

/*
 * 写死系统运行时约定（ai-locked）。值全部来自控制面部署时写的 env-file。
 */
return [
    'slug' => (string) env('HS_SLUG', 'dev'),
    'system_id' => (int) env('HS_SYSTEM_ID', 0),
    'company_id' => (int) env('HS_COMPANY_ID', 0),
    // 网关挂载前缀，如 /hs/safety（路由器脚本据此设置 SCRIPT_NAME，Laravel 自己算 baseUrl）
    'base_path' => rtrim((string) env('HS_BASE_PATH', ''), '/'),

    // 网关签名身份头（控制面 IdentitySigner 同一套算法）
    'identity' => [
        'secret' => (string) env('HS_IDENTITY_SECRET', ''),
        'ttl' => (int) env('HS_SIGN_TTL', 300),
        // 为 true 时（仅本地开发 / 单测）允许用 HS_DEV_USER 伪造身份；生产 env 不会有这个键
        'dev_user' => env('HS_DEV_USER') ? json_decode((string) env('HS_DEV_USER'), true) : null,
    ],

    // 平台 SDK：沙箱里唯一的对外通道（unix socket，nginx → 控制面 /internal/v1/*）
    'platform' => [
        'socket' => (string) env('HS_PLATFORM_SOCKET', '/run/hs/gw/gateway.sock'),
        'base_url' => 'http://hs-gw/internal/v1',
        'token' => (string) env('HS_SERVICE_TOKEN', ''),
        'timeout' => 8,
        // 权限解析结果本地缓存秒数（控制面也返回 ttl，取两者较小）
        'perm_cache_ttl' => 60,
    ],

    // 数据范围的默认列名；模型可用 $scopeUserColumn / $scopeDeptColumn 覆盖
    'data_scope' => [
        'user_column' => 'created_by',
        'dept_column' => 'dept_id',
    ],

    // 幂等键保留时长（小时）
    'idempotency_hours' => 24,

    // 前端入口文件（相对 public/），由装配脚本 vite build 产出
    'web_index' => 'index.html',
];

<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Tenant Database Guard Switch
    |--------------------------------------------------------------------------
    |
    | 仅控制 backend 的“租户库就绪检测”流程：
    | - true  : 命中业务路由时执行 company_id 解析与库就绪检查
    | - false : 完全跳过，不影响现有请求链路
    |
    */
    'enabled' => (bool) env('TENANT_DB_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Auto Provision Toggle
    |--------------------------------------------------------------------------
    |
    | 当租户库未就绪时，是否由 backend 自动调用 company-service 的
    | provision 接口触发建库流程。backend 本身不执行 CREATE DATABASE。
    |
    */
    'auto_provision' => (bool) env('TENANT_DB_AUTO_PROVISION', true),

    /*
    |--------------------------------------------------------------------------
    | Tenant Database Naming Rule
    |--------------------------------------------------------------------------
    |
    | 统一命名规则：company_{company_id}
    | 例如 company_1001。该规则会同时用于 mysql/mongodb 的目标库名推导。
    |
    */
    'db_prefix' => env('TENANT_DB_PREFIX', 'company_'),

    /*
    |--------------------------------------------------------------------------
    | State Cache TTL (seconds)
    |--------------------------------------------------------------------------
    |
    | 就绪状态缓存，减少每次请求都去调用 company-service。
    | 建议范围：60 ~ 600 秒。
    |
    */
    'state_cache_ttl' => (int) env('TENANT_DB_STATE_CACHE_TTL', 300),

    /*
    |--------------------------------------------------------------------------
    | Provision HTTP Timeout (seconds)
    |--------------------------------------------------------------------------
    |
    | backend 调用 company-service provision 接口的超时时间。
    |
    */
    'provision_timeout' => (int) env('TENANT_DB_PROVISION_TIMEOUT', 5),

    /*
    |--------------------------------------------------------------------------
    | Company Id Source
    |--------------------------------------------------------------------------
    |
    | company_id 提取策略：
    | - auth   : 仅从登录态用户读取（request->user()->company_id）
    | - header : 仅从请求头读取（X-Company-Id）
    | - both   : 先 auth 后 header（推荐，兼容多场景）
    |
    */
    'company_id_source' => env('TENANT_COMPANY_ID_SOURCE', 'both'),

    /*
    |--------------------------------------------------------------------------
    | Header Name For Company Id
    |--------------------------------------------------------------------------
    |
    | 当 company_id_source 包含 header 时使用该请求头。
    |
    */
    'company_id_header' => env('TENANT_COMPANY_ID_HEADER', 'X-Company-Id'),

    /*
    |--------------------------------------------------------------------------
    | Mock designer user (local / explicit opt-in only)
    |--------------------------------------------------------------------------
    |
    | 为「表单设计器保存」等接口提供固定登录态，避免尚未接入真实认证时无法解析 company_id。
    | 生产环境务必保持 false。
    |
    */
    'mock_designer_user_enabled' => (bool) env('MOCK_DESIGNER_USER_ENABLED', false),

    'mock_designer_user_id' => (int) env('MOCK_DESIGNER_USER_ID', 5),

    'mock_designer_company_id' => (int) env('MOCK_DESIGNER_COMPANY_ID', 1),
];

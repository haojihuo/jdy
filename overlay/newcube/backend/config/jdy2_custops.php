<?php

/**
 * 客户中心（custops-service）转发配置（overlay 新增文件，平台后台第一波 W2；方案 product/admin-plan/A2 C4，契约 product/admin-handoff/C0 §4）。
 *
 *  - url：ATOMIC_CUSTOPS_URL，缺省 http://127.0.0.1:9232。
 *  - gateway_token：CUSTOPS_GATEWAY_TOKEN（server/32-custops-service.sh 写进网关 .env，与 custops 的 CUSTOPS_GATEWAY_TOKEN 成对）。
 *    没配 → 接口 503 CUSTOPS_UNAVAILABLE（不会不带口令去调）。
 *  - enabled：CUSTOMER_CENTER_ENABLED，缺省 true。false = 接口 404、菜单不下发。
 *  - direct_edit_lock：CUSTOMER_DIRECT_EDIT_LOCK，缺省 true。上游客户管理的改套餐 / 延期 / 暂停 / 恢复接口停用，只走客户中心双人复核。
 */
return [
    'url' => (string) env('ATOMIC_CUSTOPS_URL', 'http://127.0.0.1:9232'),
    'gateway_token' => (string) env('CUSTOPS_GATEWAY_TOKEN', ''),
    'enabled' => filter_var(env('CUSTOMER_CENTER_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'direct_edit_lock' => filter_var(env('CUSTOMER_DIRECT_EDIT_LOCK', true), FILTER_VALIDATE_BOOLEAN),
    'timeout' => 15,
];

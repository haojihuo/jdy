<?php

/*
 * jdy2 overlay 新增文件（W3 客户统计，product/22 §1 W3；口径 product/admin-handoff/C0-customer-stats契约.md）。
 * JDY2_CUSTOMER_STATS_TOKEN 由 apply-overlay.sh 从 jdy2.conf 统一写入（X3 / 契约 23 E4：customer-stats 的独立口令，网关不持有）。
 */
return [
    // 统计独立口令（X-Customer-Stats-Token）；为空时 customer-stats 接口一律 403
    'stats_token' => trim((string) env('JDY2_CUSTOMER_STATS_TOKEN', '')),
    // 读租户库用的连接名；空 = tenant.mysql_template_connection（与 TenantConnectionManager 同账号）
    'connection' => (string) env('JDY2_CUSTOMER_STATS_CONNECTION', ''),
    // 批量接口单次最多企业数
    'max_ids' => (int) env('JDY2_CUSTOMER_STATS_MAX_IDS', 200),
    // 清单接口每段最多条数；不配 = 用各接口按 C0 定的缺省（多数 500，users 2000，print 1000）
    'inventory_limit' => env('JDY2_CUSTOMER_STATS_INVENTORY_LIMIT') !== null ? (int) env('JDY2_CUSTOMER_STATS_INVENTORY_LIMIT') : null,
    // 只读定义单个响应上限（C0 §1.3：2 MB，超出 413）
    'definition_max_bytes' => (int) env('JDY2_CUSTOMER_STATS_DEFINITION_MAX_BYTES', 2097152),
];

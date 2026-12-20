<?php

/*
 * X3 / 契约 23 E4：customer-stats 内部统计接口的独立口令（X-Customer-Stats-Token）。
 * 值只从 .env JDY2_CUSTOMER_STATS_TOKEN 读（apply-overlay.sh / 本服务部署脚本从 jdy2.conf 写入）；只有 custops 与各源服务持有，网关不持有。
 * 为空 = customer-stats 一律 403（fail-closed）。
 */
return [
    'token' => trim((string) env('JDY2_CUSTOMER_STATS_TOKEN', '')),
];

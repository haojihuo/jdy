<?php

/*
 * Y2 客户运维动作（契约 product/24 Y2）：custops-service → billing 的「客户运维内部接口」专用口令（X-Custops-Ops-Token）。
 * 值只从 .env JDY2_CUSTOPS_OPS_TOKEN 读（部署脚本从 jdy2.conf 写入）；只有 custops 与 billing / company / partner 持有，网关不持有。
 * 为空 = 这组接口一律 403（fail-closed）。
 */
return [
    'token' => trim((string) env('JDY2_CUSTOPS_OPS_TOKEN', '')),
];

<?php

/*
 * jdy2 overlay 新增文件（Y2 客户运维动作，契约 product/24 Y2）：custops-service → company 的「客户运维内部接口」专用口令。
 * JDY2_CUSTOPS_OPS_TOKEN 由部署脚本从 jdy2.conf 写入（见 product/admin-handoff/Y2.md §4）；只有 custops 与 billing / company / partner 持有，网关不持有。
 * 为空 = 这组接口一律 403（fail-closed）。
 */
return [
    'token' => trim((string) env('JDY2_CUSTOPS_OPS_TOKEN', '')),
];

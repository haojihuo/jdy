<?php

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：partner-service → forms-service 内部口的口令（.env：PARTNER_INTERNAL_TOKEN）；
 * 回滚票据兑换地址（.env：PARTNER_SERVICE_URL）。
 * 口令为空 = 入口关闭（一律 403）。全局 INTERNAL_TOKEN_ENFORCE 打开后，调用方还要同时带 X-Internal-Service-Token。
 */
return [
    'partner_internal_token' => trim((string) env('PARTNER_INTERNAL_TOKEN', '')),
    // X2：回滚口要回 partner-service 兑换票据。没写 PARTNER_SERVICE_URL 时用 partner 的默认监听地址（契约 §1，127.0.0.1:9229）
    'partner_url' => rtrim(trim((string) env('PARTNER_SERVICE_URL', 'http://127.0.0.1:9229')), '/'),
    // XB2（RB2 P1-2）：沙箱撤销口（删表单定义）只认 installer 专用口令；为空 = 撤销口关闭
    'installer_undo_token' => trim((string) env('INSTALLER_UNDO_TOKEN', '')),
];

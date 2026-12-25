<?php

/*
 * 到期缓冲与数据释放（契约 product/67）。三个开关默认全关：全关时行为和没有这个功能完全一样。
 *   enabled   规则、提醒、横幅、待释放清单（不冻结、不删数据）
 *   freeze    到日自动冻结（数据不动，续费即恢复）
 *   purge     彻底清除（还要命令参数 + 已批准的批次 + 各项前提都满足）
 */
$on = static fn (string $k): bool => filter_var(env($k, false), FILTER_VALIDATE_BOOLEAN);

return [
    'enabled' => $on('JDY2_RELEASE_ENABLED'),
    'freeze' => $on('JDY2_RELEASE_FREEZE'),
    'purge' => $on('JDY2_RELEASE_PURGE'),
    // dev / prod；没配、配错、和本机地址对不上 = 认不出环境，拒绝冻结和清除
    'site' => (string) env('JDY2_RELEASE_SITE', ''),
    // 短信模板报备好才能打开（没打开 = 不发短信，也不放行清除）
    'sms_ready' => $on('JDY2_RELEASE_SMS_READY'),
    'sms_url' => trim((string) env('JDY2_RELEASE_SMS_URL', '')),
    // 验证码短信能不能发出去，去问 users-service（它的内部地址）；空 = 没问到 = 不停用
    'verify_url' => trim((string) env('JDY2_RELEASE_VERIFY_URL', '')),
    // 备份回执：备份脚本每晚写；没有、过期、少一项 = 不放行清除
    'backup_receipt' => (string) env('JDY2_RELEASE_BACKUP_RECEIPT', '/opt/jdy2/run/file-backup.json'),
    // 网关的内部地址，多台用逗号隔开；全部明确回「闸门开着」才能停用企业。空 = 没问到 = 不停用
    'gateway_urls' => array_values(array_filter(array_map('trim', explode(',', (string) env('JDY2_RELEASE_GATEWAY_URLS', ''))))),
    // 客户整包导出（契约 67 §18）
    'export' => [
        // 放导出包的目录；空 = 没有这个功能。只给程序账号，不能在网站目录下
        'dir' => rtrim(trim((string) env('JDY2_RELEASE_EXPORT_DIR', '')), '/'),
        'apps' => (string) env('JDY2_RELEASE_EXPORT_APPS', '/opt/jdy2'),
        // 附件不在本机时去哪拿（文件服务的内部地址，逗号隔开）；空 = 只读本机
        'oss_urls' => array_values(array_filter(array_map('trim', explode(',', (string) env('JDY2_RELEASE_EXPORT_OSS_URLS', ''))))),
        // 二维码的对外网址，和二维码服务的 QR_PUBLIC_BASE_URL 一样；没配就不能导出
        'qr_base' => rtrim(trim((string) env('JDY2_RELEASE_EXPORT_QR_BASE', '')), '/'),
        'part_mb' => (int) env('JDY2_RELEASE_EXPORT_PART_MB', 200),
        'min_free_gb' => max(1, (int) env('JDY2_RELEASE_EXPORT_MIN_FREE_GB', 20)),
        'keep_days' => 7,
        'batch' => 200,
        'sleep_ms' => 200,
        'child_env' => [],         // 只给测试用
        'test_part_bytes' => null, // 只给测试用
    ],
    // 各服务的只读检查口；空 = 没接 = 没查到 = 挡住
    'holds' => [
        'token' => trim((string) env('JDY2_RELEASE_HOLDS_TOKEN', '')),
        'timeout' => 5,
        'urls' => [
            'market' => trim((string) env('JDY2_RELEASE_HOLDS_MARKET_URL', '')),
            'partner' => trim((string) env('JDY2_RELEASE_HOLDS_PARTNER_URL', '')),
            'workflow' => trim((string) env('JDY2_RELEASE_HOLDS_WORKFLOW_URL', '')),
            'installer' => trim((string) env('JDY2_RELEASE_HOLDS_INSTALLER_URL', '')),
        ],
    ],
];

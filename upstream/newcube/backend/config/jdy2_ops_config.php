<?php

/**
 * 功能配置总览（overlay 新增文件，平台后台第一波 W4；方案 product/admin-plan/A4 §2.3 C2，契约 product/22 W4）。
 *
 * 网关读不到 jdy2.conf：数据来自 root 定时任务（server/33-config-status.sh 装的 /opt/jdy2/bin/config-status.sh）生成的脱敏快照，
 * 网关只读这一个文件；「立即探测」只在触发目录里建一个空文件，由 root 的 cron 每分钟检查。
 *
 *  - enabled：OPS_CONFIG_STATUS_ENABLED，缺省 true（D8）。false = 接口 404、菜单不下发。
 *  - status_file：快照（640 root:nginx）。
 *  - probe_dir：触发目录（2770 root:nginx），网关只在里面建 request 空文件。
 *  - stale_seconds：快照超过这么久没更新按「状态未知」（A4 §2.6 fail-closed，15 分钟）。
 *  - probe_min_interval：两次「立即探测」最短间隔（秒，全平台共用）。
 */
return [
    'enabled' => filter_var(env('OPS_CONFIG_STATUS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'status_file' => (string) env('OPS_CONFIG_STATUS_FILE', '/opt/jdy2/run/config-status.json'),
    'probe_dir' => (string) env('OPS_CONFIG_PROBE_DIR', '/opt/jdy2/run/config-probe'),
    'stale_seconds' => max(60, (int) env('OPS_CONFIG_STALE_SECONDS', 900)),
    'probe_min_interval' => max(10, (int) env('OPS_CONFIG_PROBE_MIN_INTERVAL', 60)),
    'max_bytes' => 2 * 1024 * 1024,
];

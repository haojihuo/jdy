<?php

/* jdy2 overlay 新增文件（系统关闭与删除，契约 product/60）。都有缺省值，不配也能用。 */
return [
    // 附件服务地址（同机）
    'oss_url' => rtrim((string) env('OSS_SERVICE_URL', 'http://127.0.0.1:9209'), '/'),
    // 没有在平台页面设过保留期时用的月数
    'trash_months' => (int) env('JDY2_SYSTEM_TRASH_MONTHS', 6),
    // 到期清理总开关：关着时清理命令只能演练，不能真清
    'purge_enabled' => filter_var(env('JDY2_SYSTEM_TRASH_PURGE', false), FILTER_VALIDATE_BOOL),
];

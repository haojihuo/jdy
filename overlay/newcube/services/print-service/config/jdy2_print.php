<?php

/*
 * jdy2 审计修复（D 包）：print-service 的 overlay 配置（新增文件，框架按文件名自动加载为 config('jdy2_print.*')）。
 * 放成配置文件而不是在 Provider 里读 env()：这样 config:cache 之后这些键仍然有效。
 * 量级按「一张 A4 报表模板」放得很宽，正常模板碰不到；各项含义见 App\Providers\Jdy2PrintGuardServiceProvider 的头注释。
 */

return [
    // 契约 2.1：调 forms / company 时带的服务间口令；为空就不带（先带后验，验的一方各有强制开关）
    'internal_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
    // XB2（RB2 P1-2）：沙箱撤销口（恢复打印模板）只认 installer 专用口令；为空 = 撤销口关闭
    'installer_undo_token' => trim((string) env('INSTALLER_UNDO_TOKEN', '')),

    // 导出 / 保存请求体上限（KB）。模板可能内嵌压缩图片，所以给到 20MB
    'max_body_kb' => max(1, (int) env('PRINT_EXPORT_MAX_BODY_KB', 20480)),
    'max_rows' => max(1, (int) env('PRINT_MAX_ROWS', 2000)),
    'max_cols' => max(1, (int) env('PRINT_MAX_COLS', 200)),
    'max_merges' => max(1, (int) env('PRINT_MAX_MERGES', 5000)),
    // 单个子表的行数；多子表联接（笛卡尔积）展开后的行数
    'max_subform_rows' => max(1, (int) env('PRINT_MAX_SUBFORM_ROWS', 5000)),
    'max_join_rows' => max(1, (int) env('PRINT_MAX_JOIN_ROWS', 50000)),
    // true = 模板 data 里不认识的顶层键直接丢弃；false = 只记日志（保留）
    'strict_keys' => filter_var(env('PRINT_TEMPLATE_STRICT_KEYS', false), FILTER_VALIDATE_BOOL),
];

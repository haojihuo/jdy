<?php

/**
 * jdy2 overlay 新增文件（低代码第四波 Z1：Excel 导入导出，契约 product/26 §1 Z1）。
 *
 * 开关默认打开（G5：用户要直接用）；关了以后导入 / 导出接口整块回 404，前端按 io-settings 的结果隐藏按钮。
 * 部署脚本只补默认值（apply-overlay.sh），不写口令。
 */
$flag = static fn (string $key): bool => filter_var(env($key, true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;

return [
    'import_enabled' => $flag('FORMS_IMPORT_ENABLED'),
    'export_enabled' => $flag('FORMS_EXPORT_ENABLED'),

    // 一个文件最多几行、几列（前端解析时先拦一次，服务端按任务登记的行数再拦一次）
    'max_import_rows' => 5000,
    'max_import_columns' => 100,
    // 预览每批最多几行、确认导入每批最多几行（前端按这个切批）
    'preview_batch' => 500,
    'commit_batch' => 200,
    // 导出最多几行
    'max_export_rows' => 10000,
    // 单元格文字最长多少字（超出这一行报错；单行文本另按字段自己的最大长度）
    'max_cell_chars' => 5000,
    // 「导入导出记录」每页最多几条
    'jobs_per_page_max' => 50,
    // 「导入导出记录」里的时间按这个时区显示（库里按服务时区 UTC 存；FD8 E04 P-02）。空 = 原样
    'display_timezone' => trim((string) env('BUSINESS_TIMEZONE', 'Asia/Shanghai')),
];

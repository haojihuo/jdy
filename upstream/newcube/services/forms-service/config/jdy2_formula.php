<?php

/**
 * 公式服务端核对（S05-02，XI 包）。
 *
 *   off      不算、不记，和以前完全一样
 *   log      照算，和提交值不一致只记日志，不改写、不拒绝（默认）
 *   enforce  新增以服务端结果为准；编辑时既不是库里原值、也不是按当前数据算出的新值就拒绝；审批条件用服务端算的值
 *
 * 转 enforce 的判断标准和步骤见 product/fix-handoff/XI-公式核对.md。改完 .env 要重新生成配置缓存。
 */
return [
    'mode' => env('JDY2_FORMULA_CHECK', 'log'),

    // 先给个别企业开拦截：逗号分隔的企业编号。总开关是 off 时不起作用
    'enforce_companies' => env('JDY2_FORMULA_ENFORCE_COMPANIES', ''),

    // 审批人改了字段后，用到它的公式由服务端重算一起存；false = 不重算（合计会停在旧值）
    'approver_refresh' => filter_var(env('JDY2_FORMULA_APPROVER_REFRESH', true), FILTER_VALIDATE_BOOL),

    // 浏览器所在时区。企业在别的时区办公时，只有日期的文字会差一天，改这里
    'timezone' => env('JDY2_FORMULA_TIMEZONE', 'Asia/Shanghai'),

    // 一次保存最多算多少秒，超过的公式记为「未核对」
    'budget_seconds' => (float) env('JDY2_FORMULA_BUDGET', 3),

    // 日志：一行一条 JSON，按天分文件，只记差多少，不记字段值
    'log_path' => env('JDY2_FORMULA_LOG', storage_path('logs/jdy2-formula')),
    'log_days' => 30,
];

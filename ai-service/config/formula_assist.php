<?php

/*
 * 表单设计器「用一句话设置」（product/54 第二节，E2）。
 * 一句话 → 公式：先用固定规则认（不调模型、不扣点），认不出再由用户点一下交给模型。
 *
 * 函数的名字和写法集中放在这里：公式引擎以后改名或补函数，改这一处，规则、解释、提示词一起跟着变。
 * 写法模板里 {d} = 日期，{n} = 数量，{a}/{b} = 开始 / 结束日期。
 */
return [
    'enabled' => filter_var(env('FORMULA_ASSIST_ENABLED', true), FILTER_VALIDATE_BOOL),

    'templates' => [
        // 往后推：{n} 前面的正负号由规则算好
        'add_months' => 'EDATE({d},{n})',
        'add_days' => 'DATEDELTA({d},{n})',
        'add_workdays' => 'WORKDAY({d},{n})',
        // 相差
        'diff_days' => 'DATEDIF({a},{b},"D")',
        'diff_months' => 'DATEDIF({a},{b},"M")',
        'diff_years' => 'DATEDIF({a},{b},"Y")',
        'diff_workdays' => 'NETWORKDAYS({a},{b})',
        // 期初 / 期末
        'month_start' => 'DATE_FORMAT({d},"%Y-%m-01")',
        'month_end' => 'DATEDELTA(DATE_FORMAT(EDATE({d},1),"%Y-%m-01"),-1)',
        'quarter_start' => 'DATE_FORMAT(EDATE({d},CEIL(MONTH({d})/3)*3-2-MONTH({d})),"%Y-%m-01")',
        'quarter_end' => 'DATEDELTA(DATE_FORMAT(EDATE({d},CEIL(MONTH({d})/3)*3-MONTH({d})+1),"%Y-%m-01"),-1)',
        'year_start' => 'YEARBEGIN({d})',
        'year_end' => 'YEAREND({d})',
        // 只留年月日
        'date_only' => 'DATE({d})',
    ],

    'max_sentence' => 200,
    'max_formula' => 800,
    'max_fields' => 400,

    // 频率：固定规则按人每分钟；模型没给出能用的公式时不收点，但每人每天最多白用这么多次，防止拿它聊天
    'parse_per_minute' => (int) env('FORMULA_ASSIST_PARSE_PER_MINUTE', 60),
    'free_misses_per_day' => (int) env('FORMULA_ASSIST_FREE_MISSES_PER_DAY', 30),

    'model' => (string) env('FORMULA_ASSIST_MODEL', ''),
    'max_tokens' => 600,
];

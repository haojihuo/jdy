<?php

/*
 * 统一点数（product/44；交接单 product/billing-handoff/PT-统一点数.md）。
 *
 * 开关 AI_POINTS_MODE 打开后，PlanGate 不再按「算力点」判额 / 预占，而是按「动作」向 billing 冻结点数（PointsGate）：
 *   问一个问题 1 点、改一处 2 点、生成报告 5 点、搭系统按表单数报价……做成了结算，失败全退，重试只扣一次。
 * 模型调用照旧记 ai_usage_ledger、照旧交给 billing（billing 在点数模式下把 ai_points 当成本账，只记不限）。
 * 要和 billing-service 的 BILLING_POINTS_MODE 一起开。
 */
return [
    'enabled' => filter_var(env('AI_POINTS_MODE', false), FILTER_VALIDATE_BOOL),

    // 场景 → 动作（价目表 point_prices.action）。null = 不扣点（规划、演示数据、自动修错都算在搭系统的报价里）
    'scene_actions' => [
        'insight' => 'ai_ask',
        'tool' => 'ai_ask',
        'expert' => 'ai_ask',
        'chat' => 'ai_modify',
        'modify' => 'ai_modify',
        'report' => 'ai_report',
        'generate' => null,
        'demo' => null,
    ],

    // 搭系统前的规划 / 澄清 / 空白会话第一句话（scene=generate）每家企业每月免费次数；超过后每次按 ai_ask 扣点。0 = 不限
    // 理由：正常搭一套系统的规划 + 澄清在 10–30 次之间，300 次够十来套；超出基本是只聊不搭，按问答收合理（复测 M7）
    'generate_free_monthly' => (int) env('AI_POINTS_GENERATE_FREE_MONTHLY', 300),

    // 路由模板 → 动作（比场景优先）。流水线开工按表单数报价冻结，跑完结算（RunPipelineJob）
    'route_actions' => [
        '#^sessions/\*/pipeline/(start|advance|stream)$#' => 'ai_build',
        '#^cube-build/runs$#' => 'ai_build',
        // 平台出错后的自动修复、补缺：不收钱
        '#^sessions/\*/pipeline/(autofix|fill-missing)$#' => null,
    ],

    // 问答类先冻结几点（结算时按实际：基本 1 点，超长才多扣，多退少补）
    'hold_points' => ['ai_ask' => 2, 'ai_modify' => 4],

    // 冻结有效期（秒）；搭系统要跑几分钟到几十分钟，冻结一天，跑完结算
    'hold_ttl' => (int) env('AI_POINTS_HOLD_TTL', 1800),
    'build_hold_ttl' => (int) env('AI_POINTS_BUILD_HOLD_TTL', 86400),

    // 超长加点按「这次请求读写的 token 数」估字数（1 token ≈ 1 字）
    'chars_per_token' => 1,

    // 搭系统报价拿不到表单数时按多少张算（起步价兜底）
    'build_default_forms' => 0,
];

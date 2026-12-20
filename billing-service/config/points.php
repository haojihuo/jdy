<?php

/*
 * 统一点数（product/44 统一点数收费方案；交接单 product/billing-handoff/PT-统一点数.md）。
 *
 * 一个企业一个点数余额：计量项 points（FLOW）。扣减顺序沿用 FLOW 的老规矩：本月套餐赠送（月底清零）→ 加购点数包（先到期先用）。
 * 开关 BILLING_POINTS_MODE：关着时一切照旧（老的 14 个计量项各算各的）；开着时：
 *   - translate 里的老计量项（各服务原样报的 ocr_calls、asr_minutes……）在 billing 里按价目表折成点数，扣 points；
 *   - cost_only 里的老计量项（ai_points：按模型调用记的 token 点）只记账、不限额，当成本账；
 *   - free_caps 里的老计量项不扣点，只按这里的防滥用上限拦（客户看不到）。
 */
return [
    'enabled' => (bool) env('BILLING_POINTS_MODE', false),

    'meter' => 'points',

    // 冻结（预留）默认有效期（秒）；大任务由调用方自己传，最长 billing.reservation_ttl_max
    'hold_ttl' => (int) env('BILLING_POINTS_HOLD_TTL', 1800),

    // 老计量项 → 价目表动作（每 1 个老单位 = 1 个动作单位）
    'translate' => [
        'ocr_calls' => 'ocr',
        'ai_vision_images' => 'ai_vision',
        'asr_minutes' => 'asr_minute',
        'page_assist_runs' => 'page_assist',
        'sms' => 'sms',
        'wps_sessions' => 'wps_open',
    ],

    // ai_points 里按「关联类型 / 模型」认出来的定额动作（官网 AI、隐患识别走 ai-service 的 /internal/usage 记一笔定额点）
    // 第二轮起官网 AI（site-service SITE_AI_POINTS_MODE）和隐患识别（ai-service HazardStep）都自己先冻结后结算，
    // 不再靠这里从算力点账事后另扣；映射机制留着（要临时恢复事后扣点就把映射填回来），默认空。
    'ai_points_actions' => [
        'ref_type' => [],
        'model' => [],
    ],

    // 老计量项里不折点的 ref_type（价目表「发一条短信（验证码除外）」）：照老计量项记条数，不扣点
    'free_ref_types' => [
        'sms' => ['sms_verification'],
    ],

    // 成本核算器专用口令（拉流水 feed、回填成本 costs）：请求头 X-Billing-Cost-Token。没配时这两个接口一律 403
    'cost_token' => trim((string) env('BILLING_COST_TOKEN', '')),

    // 只记账、不限额（成本账）
    'cost_only' => ['ai_points'],

    // 不扣点的动作：每月防滥用上限（客户看不到；-1 = 不限）。按版本给，没写的版本用 default
    'free_caps' => [
        'docgen_docs' => ['default' => 20000],
        'df_runs' => ['default' => 200000],
        'survey_responses' => ['default' => 100000],
        'messages' => ['default' => 200000],
        'form_import_rows' => ['default' => 500000],
        'screenshots' => ['default' => 20000],
        'page_builds' => ['default' => 20000],
    ],

    // 费用中心用量页在点数模式下藏起来的老计量项
    'legacy_hidden' => [
        'ai_points', 'page_assist_runs', 'screenshots', 'page_builds', 'ai_vision_images', 'ocr_calls', 'asr_minutes',
        'docgen_docs', 'df_runs', 'survey_responses', 'sms', 'wps_sessions', 'messages', 'form_import_rows',
    ],

    // 涨价至少提前多少天生效（降价可以立刻生效）
    'raise_notice_days' => (int) env('BILLING_POINTS_RAISE_NOTICE_DAYS', 30),

    // 余额提醒：剩余 ≤ 本月可用总量的这个百分比时提醒管理员
    'low_percent' => 20,

    // 自动续点：默认买哪个包；同一家企业两次自动续点至少隔多少秒、每天最多几次（防止失控）
    'auto_topup' => [
        'pack' => 'PACK_PTS_500',
        'min_interval_seconds' => 60,
        'max_per_day' => 10,
        'failure_backoff_seconds' => 600,   // 失败后 10 分钟内不再试
        'max_failures_per_day' => 3,        // 每天最多失败 3 次，之后当天不再自动买
        'max_qty' => 5,                     // 一次按缺口最多买 5 个包
    ],

    // 迁移：老包按实付金额 ÷ 这个单价（分 / 点）折成点数；赠送的老包按老计量项的超额单价估价
    'migrate_cents_per_point' => 7,
];

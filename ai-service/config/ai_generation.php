<?php

/*
 * AI 工作台生成。只放改了就能生效的数值；capability_fit、generic_data_flows 的缺省值在读取处。
 */
return [
    /*
     * 目录规模分三档（product/45）。只影响工作台新规划的目录，老向导不分档。
     *  - 精简 lite：一张表 / 一个台账 / 小工具，或客户在确认卡上选了精简、点数不够标准档时；
     *  - 标准 standard（「一套 / 系统 / 平台」默认）：勾选模块的蓝本表单全建，夹在 standard_min~standard_max；
     *  - 完整 full：说了「完整 / 全部 / 全套」，蓝本全建，封顶 max。
     * 客户自己说了张数时以他为准（「就要 N 张」照数；「N 张左右 / 起步」至少 N 张；「最多 N 张」不超过 N）。
     */
    'outline_phase' => [
        // 精简档：单领域 / 多领域合计。AI_OUTLINE_SINGLE 是改名前的老键，留着兼容
        'lite' => (int) env('AI_OUTLINE_LITE', env('AI_OUTLINE_SINGLE', 15)),
        'team' => (int) env('AI_OUTLINE_TEAM', 40),
        // 标准档的上下限；没有专家资料时就取下限
        'standard_min' => (int) env('AI_OUTLINE_STANDARD_MIN', 40),
        'standard_max' => (int) env('AI_OUTLINE_STANDARD_MAX', 60),
        // 多领域时每位子专家的张数范围，人越多越靠近下限；剩下的给主专家。精简档 / 标准档各一组
        'member_min' => (int) env('AI_OUTLINE_MEMBER_MIN', 6),
        'member_max' => (int) env('AI_OUTLINE_MEMBER_MAX', 10),
        'member_min_standard' => (int) env('AI_OUTLINE_MEMBER_MIN_STANDARD', 8),
        'member_max_standard' => (int) env('AI_OUTLINE_MEMBER_MAX_STANDARD', 14),
        // 完整档、客户自己说了更大的数量时，最多到这里
        'max' => (int) env('AI_OUTLINE_MAX', 80),
        // 专家资料里没有的模块（客户的特例），每个模块留几张
        'custom_module' => (int) env('AI_OUTLINE_CUSTOM_MODULE', 3),
        // 没有专家资料的通用模式，标准 / 完整档每个模块最多几张（按模块一次调用，防截断）
        'generic_module' => (int) env('AI_OUTLINE_GENERIC_MODULE', 6),
    ],

    // 目录确认前的预计点数
    'estimate' => [
        // 每张表单从生成字段到自检大约几点。2026-12-15 用真实模型实测：40 张 240 点（没开深度思考）
        // 复测 F5 · G3：按专家 / 通用分开校准（见 GenerationEstimate::pointsFor）。专家：60 + 4.4×张数；通用：20 + 3.8×张数
        // 复测 F6 · G3：按 HK4–HK7 四次流水线实扣重新拟合（见 GenerationEstimate::pointsFor）：专家 8 + 7.0×张数
        'points_per_form' => (float) env('AI_ESTIMATE_POINTS_PER_FORM', 7.0),
        // 起步点数（看板 / 驾驶舱设计、报表、打印模板这些和张数关系不大的开销）。12-18 会话 64 实测：17 张 148.76 点，
        // 其中 17 次字段约 81 点、其余 5 次约 67 点 → 50 + 6×张数（17 张估 152）
        'points_base' => (float) env('AI_ESTIMATE_POINTS_BASE', 8),
        // 复测 F10：通用模式按 HK6–HK10 五次流水线实扣重新拟合 → 12 + 6.0×张数（见 GenerationEstimate::pointsFor）
        'generic_points_base' => (float) env('AI_ESTIMATE_GENERIC_POINTS_BASE', 12),
        'generic_points_per_form' => (float) env('AI_ESTIMATE_GENERIC_POINTS_PER_FORM', 6.0),
        // 预计用时（分钟）= 起步 + 表单数 / 每分钟张数。实测 40 张 3.5 分、72~78 张 3.5~8 分
        'minutes_base' => (float) env('AI_ESTIMATE_MINUTES_BASE', 1),
        'forms_per_minute' => (float) env('AI_ESTIMATE_FORMS_PER_MINUTE', 15),
    ],

    // 复测 F6 · 专家串行业：专家的 not_for 是写给模型看的，模型偶尔不理（食品厂被派给刀具质量专家）。
    // 这里列硬排除词：需求里出现任何一个，这位专家就不能主导，也不能当配合专家（用户自己点名选的不受限）。
    'expert_exclude' => [
        'mfg_quality' => ['食品', '食堂', '餐饮', '饮料', '乳品', '乳制品', '肉制品', '烘焙', '糕点', '调味', '保健品', '药品', '制药', '药厂', 'GMP', '医疗器械',
            '化妆品', '实验室', 'LIMS', '检测机构', '第三方检测', '农产品', '生鲜', '酒厂', '白酒', '茶叶', '水产', '冷链', '中央厨房', '进货验收', '留样'],
        'safety_production' => ['食品安全', '药品GMP', '药品 GMP'],
    ],
];

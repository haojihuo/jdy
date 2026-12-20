<?php

/*
 * AI 工作台生成。只放改了就能生效的数值；capability_fit、generic_data_flows 的缺省值在读取处。
 */
return [
    /*
     * 目录分期：第一期只搭核心表单，其余记成「可以继续加的内容」。只影响工作台新规划的目录，老向导不分期。
     */
    'outline_phase' => [
        // 没说数量时，第一期的表单张数：单领域 / 多领域合计
        'single' => (int) env('AI_OUTLINE_SINGLE', 15),
        'team' => (int) env('AI_OUTLINE_TEAM', 40),
        // 多领域时每位子专家的张数范围，人越多越靠近下限；剩下的给主专家
        'member_min' => (int) env('AI_OUTLINE_MEMBER_MIN', 6),
        'member_max' => (int) env('AI_OUTLINE_MEMBER_MAX', 10),
        // 客户说了「要完整 / 全部」、点名很多、或自己说了更大的数量时，最多到这里
        'max' => (int) env('AI_OUTLINE_MAX', 80),
        // 专家资料里没有的模块（客户的特例），每个模块留几张
        'custom_module' => (int) env('AI_OUTLINE_CUSTOM_MODULE', 3),
    ],

    // 目录确认前的预计点数
    'estimate' => [
        // 每张表单从生成字段到自检大约几点。2026-12-15 用真实模型实测：40 张 240 点（没开深度思考）
        'points_per_form' => (float) env('AI_ESTIMATE_POINTS_PER_FORM', 6),
    ],
];

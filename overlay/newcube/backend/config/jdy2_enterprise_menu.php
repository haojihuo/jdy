<?php

/**
 * 企业端左侧栏一级菜单整理（overlay 新增文件，2026-12-10 用户要求；说明 product/e2e/M1-菜单调整.md）。
 * 由 App\Http\Middleware\Jdy2EnterpriseMenuArranger 在所有 Inject*Menu / 平台分组之后、委托裁剪之前，对 GET api/v1/users/menu 的结果做：
 *  1. 隐藏「官网」（website）一级菜单（只是不下发菜单项，路由与接口都在；开关 JDY2_WEBSITE_MENU_HIDDEN，缺省 true）；
 *  2. 「AI 小工具」（ai-tools）挪到「基础设置」里「CUBE系统设置」下面，作为二级栏目「AI小工具设置」（routeKey / 权限不变）；
 *  3. 改名：org-security「安全」→「审计与日志」；service-provider「服务商」→「生态合作」，子项里的「服务商」→「合作伙伴」；
 *  4. 排序：basic-settings 正数第 3、cube 正数第 4，其余保持原相对顺序；末尾依次 生态合作 → 审计与日志 → 平台管理（平台管理只有平台企业才有）。
 * 只改响应，不改库：新企业 / 老企业 / 平台企业、存量菜单数据一律在出口生效。总开关 JDY2_ENTERPRISE_MENU_ARRANGE（缺省 true，关掉 = 原样）。
 */
return [
    'enabled' => filter_var(env('JDY2_ENTERPRISE_MENU_ARRANGE', true), FILTER_VALIDATE_BOOLEAN),
    'hide_website' => filter_var(env('JDY2_WEBSITE_MENU_HIDDEN', true), FILTER_VALIDATE_BOOLEAN),
    // 扩展中心总开关（product/76 第 1 节）：开着叫「扩展中心」，关着和原来一样叫「AI 小工具」。网关里别处的叫法也看这一项
    'ext_center' => filter_var(env('EXT_CENTER_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'hidden' => ['website'],

    // 一级 → 某一级菜单下的二级栏目
    'nest' => [
        'ai-tools' => ['parent' => 'basic-settings', 'after' => 'basic-settings_cube-system', 'title' => filter_var(env('EXT_CENTER_ENABLED', false), FILTER_VALIDATE_BOOLEAN) ? '扩展中心' : 'AI小工具设置'],
    ],

    // 改名（title 生效时把 i18nKey 置空，前端显示 title）
    'rename' => [
        'org-security' => '审计与日志',
        'service-provider' => '生态合作',
    ],
    // 这些一级菜单的整棵子树里，标题中的 from → to
    'rename_text' => [
        'subtrees' => ['service-provider', 'website'],
        'from' => '服务商',
        'to' => '合作伙伴',
    ],

    // 固定位置（从 1 起算，按菜单数组位置）
    'positions' => [
        'basic-settings' => 3,
        'cube' => 4,
    ],
    // 末尾顺序（存在才排）：倒数第三 / 倒数第二 / 最后
    'tail' => ['service-provider', 'org-security', 'platform-manage'],
];

<?php

/**
 * 「平台管理」菜单分组表（overlay 新增文件，平台后台 M1；方案 product/21 §1、product/admin-plan/A1 §3、§4.1）。
 *
 * 这是平台菜单分组的**唯一**来源：Jdy2PlatformMenuGrouper 在所有平台菜单注入器（Jdy2GatewayResponseFilter 的 AI 项、
 * InjectBillingPlatformMenu、InjectPartnerMenus、InjectMarketMenus）之后，按本表把「平台管理」下平铺的页面重排成
 * 平台管理 → 分组 → 页面（最多三级）。只重排，不增删：谁能看到哪一页仍由各注入器 / menu-context / 上游模板决定。
 *
 *  - enabled：JDY2_PLATFORM_MENU_GROUPED，缺省 false（先关着部署，看过再开；关着时菜单原样平铺）。
 *  - groups：有序。key 是分组节点的 routeKey（前端 views/platform-manage/g-* 概览页，必须是真实路由，否则前端清洗会丢掉）；
 *    items 是组内页面的 routeKey，组内按此顺序（子分区只靠顺序体现，不拆第四层）。
 *  - fallback：没登记的平台 key 落这里（「其他」），按原顺序排在所有分组之后，不会丢。
 *  - tail：不属于任何分组的页面，直接作为「平台管理」的二级菜单，按表内顺序排在最后（「其他」之后）。不写或空数组 = 没有这类页面。
 *    同一个 key 只能登记在 groups 或 tail 其中一处；两处都写时以 tail 为准。
 *  - 空组不下发。
 *
 * 新增平台页面时**必须**在这里登记（groups 或 tail；Jdy2PlatformMenuGrouperTest 的守护测试会检查各注入器的白名单）。
 * 前端分组概览页的标题 / 图标 / 说明在 overlay/vueweb/src/components/admin-menu/platform-group-routes.ts，改组名两边一起改。
 */
return [
    'enabled' => filter_var(env('JDY2_PLATFORM_MENU_GROUPED', false), FILTER_VALIDATE_BOOLEAN),

    'parent' => 'platform-manage',

    'groups' => [
        [
            'key' => 'platform-manage_g-customer',
            'title' => '企业客户',
            'localIcon' => 'menu-customer-manage',
            'items' => [
                'platform-manage_customer-center',
                'platform-manage_support-view', // Y3 代查看
                'platform-manage_data-release', // 到期与数据释放（product/67）
                'platform-manage_customer-manage',
                'platform-manage_system-trash',
                'platform-manage_contract-list',
                'platform-manage_enterprise-audit',
            ],
        ],
        [
            'key' => 'platform-manage_g-billing',
            'title' => '套餐与计费',
            'localIcon' => 'menu-package-config',
            'items' => [
                'platform-manage_billing-plans',
                'platform-manage_billing-meters',
                'platform-manage_billing-companies',
                // 上游「套餐配置」已被 billing-plans 取代，建议加进 JDY2_GW_MENU_HIDDEN_ROUTE_KEYS；没隐藏时排在本组最后
                'platform-manage_package-config',
            ],
        ],
        [
            'key' => 'platform-manage_g-finance',
            'title' => '财务与结算',
            'localIcon' => 'menu-data-factory',
            'items' => [
                'platform-manage_billing-finance',
                'platform-manage_billing-settlements',
                'platform-manage_billing-reports',
                'platform-manage_cost-accounting', // 成本核算（CC-成本核算器.md），随 jdy2_guard.menu_platform_ai 只下发给平台超管
            ],
        ],
        [
            'key' => 'platform-manage_g-partner',
            'title' => '合作伙伴',
            'localIcon' => 'menu-external-org',
            'items' => [
                // 入驻
                'platform-manage_partner-reviews',
                'platform-manage_partner-flows',
                'platform-manage_partner-conditions',
                'platform-manage_partner-roles',
                // 等级
                'platform-manage_partner-tiers',
                'platform-manage_partner-tier-assign',
                // 名册
                'platform-manage_partner-list',
                'platform-manage_partner-directory',
                // 业务
                'platform-manage_partner-leads',
                'platform-manage_partner-coop',
                'platform-manage_partner-delegations',
                'platform-manage_partner-sandbox-residuals',
                // 治理
                'platform-manage_partner-score',
                'platform-manage_partner-complaints',
                // 报表
                'platform-manage_partner-reports',
            ],
        ],
        [
            'key' => 'platform-manage_g-promo',
            'title' => '推广与佣金',
            'localIcon' => 'menu-message-push',
            'items' => [
                'platform-manage_partner-promo-templates',
                'platform-manage_partner-referral',
                'platform-manage_partner-commission',
                // 官网上架与分销 Q5（契约 29 J6）：商品分销报表（只读），InjectSiteMarketMenu 下发
                'platform-manage_distribution-report',
            ],
        ],
        [
            'key' => 'platform-manage_g-market',
            'title' => '应用市场',
            'localIcon' => 'menu-product-listing',
            'items' => [
                // 商品
                'platform-manage_market-products',
                'platform-manage_market-reviews',
                'platform-manage_market-applications',
                'platform-manage_market-categories',
                // 运营
                'platform-manage_market-slots',
                'platform-manage_market-bundles',
                'platform-manage_market-price-rules',
                'platform-manage_market-promo',
                'platform-manage_market-search',
                // 交易
                'platform-manage_market-orders',
                'platform-manage_market-after-sales',
                'platform-manage_market-quotes',
                'platform-manage_market-marketplace',
                // 治理
                'platform-manage_market-feedback',
                'platform-manage_market-supervision',
                'platform-manage_market-installs',
                // 报表
                'platform-manage_market-reports',
                // 上游占位页「产品上架管理」：线上由 JDY2_GW_MENU_HIDDEN_ROUTE_KEYS 删掉；万一下发，归在市场组最后
                'platform-manage_product-listing',
            ],
        ],
        [
            'key' => 'platform-manage_g-ai',
            'title' => 'AI 配置',
            'localIcon' => 'menu-system-manage',
            'items' => [
                'platform-manage_ai-models',
                'platform-manage_ai-rules',
                // 平台后台 X4（A4 C3）：AI 内容库，随 jdy2_guard.menu_platform_ai 下发
                'platform-manage_sys-ai-prompts',
                'platform-manage_sys-ai-patterns',
                'platform-manage_sys-ai-experts',
                // 平台后台 Y4（A4 C7 / C8）：AI 额度与限流、小工具模板与自动绑定规则，随 jdy2_guard.menu_platform_ai 下发
                'platform-manage_sys-ai-quota',
                'platform-manage_sys-ai-tools',
                // 平台教程问答（product/guide），随 jdy2_guard.menu_platform_ai 下发
                'platform-manage_guide-chat',
                'platform-manage_sys-guide',
            ],
        ],
        [
            'key' => 'platform-manage_g-content',
            'title' => '消息与内容',
            'localIcon' => 'menu-message-push',
            'items' => [
                'platform-manage_push-message-manage',
                // 平台后台 X5（A4 C10）：页面示例模板、组件库、问卷平台模板，InjectPageAdminMenu 下发
                'platform-manage_sys-templates',
                // 企业官网 S5（契约 28 S5）：站点管理 / 主题区块库 / 内容安全 / 起稿模板，InjectWebsiteAdminMenu 下发
                'platform-manage_sys-website',
            ],
        ],
        [
            'key' => 'platform-manage_g-audit',
            'title' => '日志与审计',
            'localIcon' => 'menu-enterprise-audit',
            'items' => [
                // 平台后台 X2（A3 LG6）：日志中心，InjectLogCenterMenu 下发
                'platform-manage_log-timeline',
                'platform-manage_log-login',
                'platform-manage_log-audit',
                'platform-manage_log-events',
                'platform-manage_log-ai',
                'platform-manage_log-billing',
                'platform-manage_log-security',
                'platform-manage_log-system',
                'platform-manage_log-tail',
                'platform-manage_log-access',
            ],
        ],
        [
            // 功能配置中心（A4）页面上线后登记到这里；现在为空，不下发
            'key' => 'platform-manage_g-system',
            'title' => '系统设置',
            'localIcon' => 'menu-basic-settings',
            'items' => [
                // 上线准备（product/32 C1）：收款、邮箱、审核人一张清单，InjectLaunchMenu 下发
                'platform-manage_sys-launch',
                // 平台后台 W4（A4 C2 / C5）：功能配置总览 + 只读通道页，InjectOpsConfigMenu 下发
                'platform-manage_sys-overview',
                'platform-manage_sys-channels',
                'platform-manage_sys-docs',
                'platform-manage_sys-qr-h5',
                'platform-manage_sys-storage',
                'platform-manage_sys-domain',
                'platform-manage_sys-guards',
                'platform-manage_sys-growth',
                // 平台后台 X5（A4 C4）：自定义页面（模型链与限额只读、页面助手开放范围），InjectPageAdminMenu 下发
                'platform-manage_sys-custom-page',
                // 平台后台 Y5（A4 C9）：配置变更单（env 白名单枚举键在线修改 → 双审 → root 执行器），InjectConfigChangesMenu 下发
                'platform-manage_sys-changes',
                // 平台后台 Y1（F1–F5）：员工与角色（员工 / 角色 / 待复核 / 我的二次验证），InjectOpsStaffMenu 下发
                'platform-manage_sys-staff',
            ],
        ],
    ],

    'fallback' => [
        'key' => 'platform-manage_g-other',
        'title' => '其他',
        'localIcon' => 'menu-default',
    ],

    'tail' => [
        // 业务流程图（product/biz-flow），随 jdy2_guard.menu_platform_ai 下发；用户要求固定为「平台管理」最后一项
        'platform-manage_biz-flow',
    ],
];

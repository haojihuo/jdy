<?php

/**
 * 平台路由 → 权限点映射（overlay 新增文件，平台后台第三波 Y1；契约 product/24 F2/F3，发布稿 product/admin-handoff/Y1-权限点.md §4）。
 *
 * 由 Jdy2OpsPerm（别名 ops.perm）读取。判定顺序：
 *   1. 路由自己声明了 ->middleware('ops.perm:<点>')：用它（全局那一道跳过，避免重复判断）；
 *   2. 下面 routes 表，从上往下第一条命中的；
 *   3. Jdy2PlatformRouteGuard 命中规则上的 perm 字段（守卫放行时写进请求属性 jdy2_ops_rule_perm）；
 *   4. 路径落在 platform_prefixes 里却没有任何点 → 记为 unmapped：shadow 记日志，on 模式只放超级管理员。
 *
 * 每条：['m' => 'R'（GET/HEAD/OPTIONS）| 'W'（其余方法）| '*', 'p' => 相对 api/v1/ 的正则（自动加 ^ 与 i 标志）,
 *        'perm' => '权限点'（多个用 | 分隔 = 任一即可）, 'stepup' => 'always'（可选：写请求一律要 2FA 凭证，不看 L3 开关）,
 *        'enforce' => true（可选：这一行不看 JDY2_OPS_RBAC_ENFORCE，一律拦；平台超级管理员放行，规则见 Jdy2OpsPerm 说明第 3 条）]
 *
 * 共享文件：Y2–Y5 只追加行（放在自己模块的段里、兜底行之前），改前重读。
 */
$R = 'R';
$W = 'W';

return [
    'routes' => [
        // ---------------------------------------------------------------- Y1 员工与角色（ops-service 自己也按点再判一次）
        ['m' => '*', 'p' => 'ops/(me|2fa)(/|$)', 'perm' => '@self'],          // @self：本人接口，只要求是员工（不在 ops_staff 的人 /ops/me 返回 is_staff=false）
        ['m' => $R, 'p' => 'ops/(staff|scopes)(/|$)', 'perm' => 'ops:system:staff:view'],
        ['m' => $R, 'p' => 'ops/(roles|permissions|sod)(/|$)', 'perm' => 'ops:system:role:view|ops:system:staff:view'],
        ['m' => $W, 'p' => 'ops/roles/changes/[0-9]+/(approve|reject)$', 'perm' => 'ops:system:role:approve', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'ops/roles/changes/[0-9]+/withdraw$', 'perm' => 'ops:system:role:edit'],
        ['m' => $W, 'p' => 'ops/sod(/|$)', 'perm' => 'ops:system:role:view|ops:system:staff:view'],
        ['m' => $W, 'p' => 'ops/roles(/|$)', 'perm' => 'ops:system:role:edit', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'ops/staff/[0-9]+/roles$', 'perm' => 'ops:system:role:edit', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'ops/staff/[0-9]+/2fa-reset$', 'perm' => 'ops:system:staff:edit', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'ops/staff(/|$)', 'perm' => 'ops:system:staff:edit'],

        // ---------------------------------------------------------------- 系统设置（W4 / X5 / Y5）
        ['m' => $R, 'p' => 'ops/config(/|$)', 'perm' => 'ops:system:config:view|ops:system:channel:view|ops:system:doc:view|ops:system:qr:view|ops:system:storage:view|ops:system:domain:view|ops:system:guard:view|ops:system:growth:view'],
        ['m' => $W, 'p' => 'ops/config(/|$)', 'perm' => 'ops:system:config:edit'],
        // 上线准备（product/32 C1）：读只看状态；写一律二次验证，且控制器只认平台超级管理员
        ['m' => $R, 'p' => 'ops/launch(/|$)', 'perm' => 'ops:system:launch:view'],
        ['m' => $W, 'p' => 'ops/launch(/|$)', 'perm' => 'ops:system:launch:edit', 'stepup' => 'always'],
        // Y5 配置变更单（预登记；路径不同请追加行）
        ['m' => $R, 'p' => 'ops/config-changes(/|$)', 'perm' => 'ops:system:change:view'],
        ['m' => $W, 'p' => 'ops/config-changes/(changes/)?[0-9]+/(approve|reject)$', 'perm' => 'ops:system:change:approve', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'ops/config-changes(/|$)', 'perm' => 'ops:system:change:create', 'stepup' => 'always'],
        ['m' => $R, 'p' => 'pages/admin/templates(/|$)', 'perm' => 'ops:content:template:view'],
        ['m' => $W, 'p' => 'pages/admin/templates(/|$)', 'perm' => 'ops:content:template:edit'],
        ['m' => $R, 'p' => 'pages/admin(/|$)', 'perm' => 'ops:system:page:view|ops:content:template:view'],
        ['m' => $W, 'p' => 'pages/admin(/|$)', 'perm' => 'ops:system:page:edit'],
        ['m' => $R, 'p' => 'survey/admin(/|$)', 'perm' => 'ops:content:template:view'],
        ['m' => $W, 'p' => 'survey/admin(/|$)', 'perm' => 'ops:content:template:edit'],
        // 企业官网 S5（site-service website-admin/*；细的在前。网关守卫 website-admin 规则由 S1 加，perm 用下面兜底两行）
        ['m' => $W, 'p' => 'website-admin/status-changes/changes/[0-9]+/(approve|reject)$', 'perm' => 'ops:content:website-status:approve', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'website-admin/status-changes/changes/[0-9]+/withdraw$', 'perm' => 'ops:content:website-status:edit'],
        ['m' => $W, 'p' => 'website-admin/sites/[0-9]+/status-changes$', 'perm' => 'ops:content:website-status:edit', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'website-admin/sites/[0-9]+/assist(/|$)', 'perm' => 'ops:content:website-assist:sensitive', 'stepup' => 'always'],
        // FD7：读整份草稿（代客调整入口）也要敏感点；2FA 由 site-service 在读时再判（网关的 2FA 只拦写）
        ['m' => $R, 'p' => 'website-admin/sites/[0-9]+/assist/config$', 'perm' => 'ops:content:website-assist:sensitive'],
        ['m' => $W, 'p' => 'website-admin/safety(/|$)', 'perm' => 'ops:content:website-safety:edit'],
        // 官网自有域名 / CDN（product/51）：控制器只认平台超级管理员。测试连接只读账号信息，不要二次验证
        ['m' => $R, 'p' => 'website-admin/cdn(/|$)', 'perm' => 'ops:content:website-domain:view'],
        ['m' => $W, 'p' => 'website-admin/cdn/test$', 'perm' => 'ops:content:website-domain:view'],
        ['m' => $W, 'p' => 'website-admin/cdn(/|$)', 'perm' => 'ops:content:website-domain:edit', 'stepup' => 'always'],
        ['m' => $R, 'p' => 'website-admin(/|$)', 'perm' => 'ops:content:website:view'],
        ['m' => $W, 'p' => 'website-admin(/|$)', 'perm' => 'ops:content:website-safety:edit'],

        // ---------------------------------------------------------------- 企业客户
        // Y2 客户运维单（预登记，建议路径 platform/customer-center/ops-requests[/{action}]；审单走 X4 同形 changes 接口）
        ['m' => $W, 'p' => 'platform/customer-center/ops-requests/changes/[0-9]+/(approve|reject)$', 'perm' => 'ops:customer:ops-request:approve', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'platform/customer-center/ops-requests/changes/[0-9]+/withdraw$', 'perm' => 'ops:customer:ops-request:view'],
        ['m' => $W, 'p' => 'platform/customer-center/ops-requests/(suspend|resume)$', 'perm' => 'ops:customer:status:edit', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'platform/customer-center/ops-requests/(freeze|unfreeze)$', 'perm' => 'ops:customer:freeze:edit', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'platform/customer-center/ops-requests/extend$', 'perm' => 'ops:customer:extend:edit', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'platform/customer-center/ops-requests/gift$', 'perm' => 'ops:customer:gift:create', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'platform/customer-center/ops-requests/change-edition$', 'perm' => 'ops:customer:subscription:edit', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'platform/customer-center/ops-requests/revoke-partner$', 'perm' => 'ops:customer:partner-grant:delete', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'platform/customer-center/ops-requests/reset-admin$', 'perm' => 'ops:customer:admin-reset:sensitive', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'platform/customer-center/ops-requests/(recover-system|extend-system-trash)$', 'perm' => 'ops:customer:system-trash:edit', 'stepup' => 'always'], // jdy2-close: trash perm
        ['m' => $R, 'p' => 'platform/customer-center/system-trash(/|$)', 'perm' => 'ops:customer:system-trash:view'],
        ['m' => $W, 'p' => 'platform/customer-center/system-trash(/|$)', 'perm' => 'ops:customer:system-trash:edit', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'platform/customer-center/ops-requests/release-(extend|pause|unpause|restore|force)$', 'perm' => 'ops:customer:data-release:edit', 'stepup' => 'always'], // product/67
        ['m' => $R, 'p' => 'platform/customer-center/ops-requests(/|$)', 'perm' => 'ops:customer:ops-request:view'],
        ['m' => $W, 'p' => 'platform/customer-center/ops-requests(/|$)', 'perm' => 'ops:customer:ops-request:approve', 'stepup' => 'always'],
        // Y3 只读代查看（预登记，建议路径 platform/customer-center/support/*）
        // Y3 追加：会话延续动作（进入码换 token / support 标签页刷新恢复 / 结束会话 / 撤回自己的申请）不再要 2FA——进入（enter）那一步已验过，进入码 60 秒、绑定本人
        ['m' => $W, 'p' => 'platform/customer-center/support/(exchange|sessions/[0-9]+/(reenter|end)|changes/[0-9]+/withdraw)$', 'perm' => 'ops:customer:support:view'],
        ['m' => $W, 'p' => 'platform/customer-center/support/(sessions/)?changes/[0-9]+/(approve|reject)$', 'perm' => 'ops:customer:support:approve', 'stepup' => 'always'],
        ['m' => $R, 'p' => 'platform/customer-center/support(/|$)', 'perm' => 'ops:customer:support:view'],
        ['m' => $W, 'p' => 'platform/customer-center/support(/|$)', 'perm' => 'ops:customer:support:sensitive', 'stepup' => 'always'],
        // 到期与数据释放（product/67 §7）：发起、批准都要二次验证；暂停和登记电话按 L3 开关走，免得要紧时停不下来
        ['m' => $W, 'p' => 'platform/customer-center/data-release/changes/[0-9]+/(approve|reject)$', 'perm' => 'ops:customer:data-release:approve', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'platform/customer-center/data-release/changes/[0-9]+/withdraw$', 'perm' => 'ops:customer:data-release:view'],
        ['m' => $W, 'p' => 'platform/customer-center/data-release/changes$', 'perm' => 'ops:customer:data-release:edit', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'platform/customer-center/data-release/rules/preview$', 'perm' => 'ops:customer:data-release:view'],
        ['m' => $W, 'p' => 'platform/customer-center/data-release(/|$)', 'perm' => 'ops:customer:data-release:edit'],
        ['m' => $R, 'p' => 'platform/customer-center/data-release(/|$)', 'perm' => 'ops:customer:data-release:view'],
        // 客户中心（W2 / X3）
        ['m' => $W, 'p' => 'platform/customer-center/score-rules/changes/[0-9]+/(approve|reject)$', 'perm' => 'ops:customer:score:approve'],
        ['m' => $W, 'p' => 'platform/customer-center/score-rules/preview$', 'perm' => 'ops:customer:center:view'],
        ['m' => $W, 'p' => 'platform/customer-center/score-rules(/|$)', 'perm' => 'ops:customer:score:edit'],
        ['m' => $R, 'p' => 'platform/customer-center(/|$)', 'perm' => 'ops:customer:center:view'],
        ['m' => $W, 'p' => 'platform/customer-center(/|$)', 'perm' => 'ops:customer:center:edit'],
        // 上游客户管理 / 合同（守卫 platform_api）
        ['m' => $W, 'p' => 'platform/customers/[^/]+/(change-plan|extend-period)$', 'perm' => 'ops:customer:subscription:edit'],
        ['m' => $W, 'p' => 'platform/customers/[^/]+/(suspend|restore)$', 'perm' => 'ops:customer:status:edit'],
        ['m' => $W, 'p' => 'platform/customers/[^/]+/follow-up$', 'perm' => 'ops:customer:followup:edit'],
        ['m' => $W, 'p' => 'platform/customers/[^/]+/contracts(/|$)', 'perm' => 'ops:customer:contract:edit'],
        ['m' => $W, 'p' => 'platform/customers/resolve-names$', 'perm' => 'ops:customer:manage:view|ops:customer:center:view|ops:customer:contract:view'],
        ['m' => $R, 'p' => 'platform/customers/[^/]+/accounts$', 'perm' => 'ops:customer:manage:view|ops:customer:center:view'],
        ['m' => $R, 'p' => 'platform/customers(/|$)', 'perm' => 'ops:customer:manage:view|ops:customer:contract:view'],
        ['m' => $R, 'p' => 'platform/contracts(/|$)', 'perm' => 'ops:customer:contract:view'],
        ['m' => $R, 'p' => 'company-cert/applications(/|$)', 'perm' => 'ops:customer:cert:view'],
        ['m' => $W, 'p' => 'company-cert/applications(/|$)', 'perm' => 'ops:customer:cert:approve'],

        // ---------------------------------------------------------------- 日志与审计（X2 / Y5）
        ['m' => $R, 'p' => 'platform/logs/chain(/|$)', 'perm' => 'ops:audit:chain:view'],
        ['m' => '*', 'p' => 'platform/logs/exports(/|$)', 'perm' => 'ops:audit:log:export'],
        ['m' => $R, 'p' => 'platform/logs/login(/|$)', 'perm' => 'ops:audit:login:view|ops:audit:log:view'],
        ['m' => $R, 'p' => 'platform/logs/audit(/|$)', 'perm' => 'ops:audit:operation:view|ops:audit:log:view'],
        ['m' => $R, 'p' => 'platform/logs/events(/|$)', 'perm' => 'ops:audit:event:view|ops:audit:log:view'],
        ['m' => $R, 'p' => 'platform/logs/security(/|$)', 'perm' => 'ops:audit:security:view|ops:audit:log:view'],
        ['m' => $R, 'p' => 'platform/logs/access(/|$)', 'perm' => 'ops:audit:access:view'],
        ['m' => $R, 'p' => 'platform/logs/ai(/|$)', 'perm' => 'ops:audit:ai:view|ops:audit:log:view'],
        ['m' => $R, 'p' => 'platform/logs/billing(/|$)', 'perm' => 'ops:audit:billing:view|ops:audit:log:view'],
        ['m' => $R, 'p' => 'platform/logs/system(/|$)', 'perm' => 'ops:audit:system:view|ops:audit:log:view'],
        ['m' => $R, 'p' => 'platform/logs/tail(/|$)', 'perm' => 'ops:audit:tail:view|ops:audit:log:view'],
        ['m' => $R, 'p' => 'platform/logs(/|$)', 'perm' => 'ops:audit:log:view'],
        ['m' => $W, 'p' => 'platform/logs(/|$)', 'perm' => 'ops:audit:log:export'],

        // ---------------------------------------------------------------- AI（X4 / Y4 / 模型主备 / 规则）
        // 教程问答（product/guide）：提问与自己的会话一个点；教程资料库查看、修改各一个点
        ['m' => '*', 'p' => 'ai-generator/platform-content/guide/(sessions|turns)(/|$)', 'perm' => 'ops:ai:guide:view'],
        // AI 配置助手（product/34）：卡片等级由 ai-service 判，L2 起它自己要二次验证；执行时还会按目标接口的权限点再判一次
        ['m' => $R, 'p' => 'ai-generator/platform-content/guide/(cards|config)(/|$)', 'perm' => 'ops:ai:guide:view'],
        ['m' => $W, 'p' => 'ai-generator/platform-content/guide/config/changes/[0-9]+/approve$', 'perm' => 'ops:ai:guide-config:approve', 'stepup' => 'always'],
        ['m' => $W, 'p' => 'ai-generator/platform-content/guide/config/changes/[0-9]+/reject$', 'perm' => 'ops:ai:guide-config:edit'],
        ['m' => $W, 'p' => 'ai-generator/platform-content/guide/(cards|config)(/|$)', 'perm' => 'ops:ai:guide-config:edit'],
        ['m' => $R, 'p' => 'ai-generator/platform-content/guide/images(/|$)', 'perm' => 'ops:ai:guide:view|ops:ai:guide-kb:view'],
        ['m' => $R, 'p' => 'ai-generator/platform-content/guide(/|$)', 'perm' => 'ops:ai:guide-kb:view'],
        ['m' => $W, 'p' => 'ai-generator/platform-content/guide(/|$)', 'perm' => 'ops:ai:guide-kb:edit'],
        ['m' => $R, 'p' => 'ai-generator/platform-content/(quota|settings)(/|$)', 'perm' => 'ops:ai:quota:view'],
        ['m' => $W, 'p' => 'ai-generator/platform-content/(quota|settings)(/|$)', 'perm' => 'ops:ai:quota:edit'],
        ['m' => $R, 'p' => 'ai-generator/platform-content/(tools|tool-templates|bind-rules)(/|$)', 'perm' => 'ops:ai:tool:view'],
        ['m' => $W, 'p' => 'ai-generator/platform-content/(tools|tool-templates|bind-rules)(/|$)', 'perm' => 'ops:ai:tool:edit'],
        ['m' => $W, 'p' => 'ai-generator/platform-content/prompts/changes/[0-9]+/(approve|reject)$', 'perm' => 'ops:ai:prompt:approve'],
        ['m' => $R, 'p' => 'ai-generator/platform-content/prompts(/|$)', 'perm' => 'ops:ai:prompt:view'],
        ['m' => $W, 'p' => 'ai-generator/platform-content/prompts(/|$)', 'perm' => 'ops:ai:prompt:edit'],
        ['m' => $R, 'p' => 'ai-generator/platform-content/patterns(/|$)', 'perm' => 'ops:ai:pattern:view'],
        ['m' => $W, 'p' => 'ai-generator/platform-content/patterns(/|$)', 'perm' => 'ops:ai:pattern:edit'],
        ['m' => $R, 'p' => 'ai-generator/platform-content/experts(/|$)', 'perm' => 'ops:ai:expert:view'],
        ['m' => $R, 'p' => 'ai-generator/platform-content(/|$)', 'perm' => 'ops:ai:prompt:view|ops:ai:pattern:view|ops:ai:expert:view'],
        ['m' => $W, 'p' => 'ai-generator/platform-content(/|$)', 'perm' => 'ops:ai:prompt:edit'],
        ['m' => $R, 'p' => 'ai-generator/models(/|$)', 'perm' => 'ops:ai:model:view'],
        ['m' => $W, 'p' => 'ai-generator/models(/|$)', 'perm' => 'ops:ai:model:edit'],
        ['m' => $R, 'p' => 'ai-generator/platform-rules(/|$)', 'perm' => 'ops:ai:rule:view'],
        ['m' => $W, 'p' => 'ai-generator/platform-rules(/|$)', 'perm' => 'ops:ai:rule:edit'],

        // ---------------------------------------------------------------- 套餐与计费 / 财务（billing/admin/*）
        ['m' => $R, 'p' => 'billing/admin/(editions|skus|packs|wallet-types)(/|$)', 'perm' => 'ops:billing:plan:view|ops:billing:company:view'],
        ['m' => $W, 'p' => 'billing/admin/(editions|skus|packs|wallet-types)(/|$)', 'perm' => 'ops:billing:plan:edit'],
        ['m' => $R, 'p' => 'billing/admin/meters(/|$)', 'perm' => 'ops:billing:meter:view'],
        ['m' => $W, 'p' => 'billing/admin/meters(/|$)', 'perm' => 'ops:billing:meter:edit'],
        ['m' => $W, 'p' => 'billing/admin/companies/[^/]+/subscription$', 'perm' => 'ops:billing:subscription:edit'],
        ['m' => $W, 'p' => 'billing/admin/companies/[^/]+/grant$', 'perm' => 'ops:billing:grant:create'],
        ['m' => $R, 'p' => 'billing/admin/companies/[^/]+/ledger$', 'perm' => 'ops:billing:company:view|ops:audit:billing:view|ops:customer:center:view'],
        ['m' => $R, 'p' => 'billing/admin/companies(/|$)', 'perm' => 'ops:billing:company:view|ops:customer:center:view'],
        ['m' => $W, 'p' => 'billing/admin/companies(/|$)', 'perm' => 'ops:billing:company:edit'],
        ['m' => $W, 'p' => 'billing/admin/wallet-adjustments/[^/]+/(approve|reject)$', 'perm' => 'ops:finance:adjust:approve'],
        ['m' => $W, 'p' => 'billing/admin/wallet-adjustments(/|$)', 'perm' => 'ops:finance:adjust:create'],
        ['m' => $W, 'p' => 'billing/admin/credits/[^/]+/(approve|reject)$', 'perm' => 'ops:finance:credit:approve'],
        ['m' => $W, 'p' => 'billing/admin/credits(/|$)', 'perm' => 'ops:finance:credit:create'],
        ['m' => $W, 'p' => 'billing/admin/transfers(/|$)', 'perm' => 'ops:finance:transfer:approve'],
        ['m' => $W, 'p' => 'billing/admin/(refunds|market-refunds)/[^/]+/(approve|reject)$', 'perm' => 'ops:finance:refund:approve'],
        ['m' => $W, 'p' => 'billing/admin/(refunds|market-refunds)(/|$)', 'perm' => 'ops:finance:refund:create'],
        ['m' => $R, 'p' => 'billing/admin/(wallet-adjustments|credits|transfers|refunds)(/|$)', 'perm' => 'ops:finance:audit:view'],
        ['m' => $R, 'p' => 'billing/admin/market-refunds(/|$)', 'perm' => 'ops:finance:settlement:view|ops:finance:audit:view'],
        ['m' => $R, 'p' => 'billing/admin/reports/usage$', 'perm' => 'ops:finance:report:view|ops:audit:billing:view|ops:audit:ai:view'],
        ['m' => $R, 'p' => 'billing/admin/(reports|reconcile)(/|$)', 'perm' => 'ops:finance:report:view'],
        ['m' => $W, 'p' => 'billing/admin/settlements/ops/[^/]+/(approve|reject)$', 'perm' => 'ops:finance:settlement:approve'],
        ['m' => $R, 'p' => 'billing/admin/settlements(/|$)', 'perm' => 'ops:finance:settlement:view'],
        ['m' => $W, 'p' => 'billing/admin/settlements(/|$)', 'perm' => 'ops:finance:settlement:edit'],
        ['m' => $W, 'p' => 'billing/admin/commission/(rules/changes/[^/]+|statements/[^/]+)/(approve|reject)$', 'perm' => 'ops:promo:commission:approve'],
        ['m' => $R, 'p' => 'billing/admin/commission(/|$)', 'perm' => 'ops:promo:commission:view|ops:partner:tier:view'],
        ['m' => $W, 'p' => 'billing/admin/commission(/|$)', 'perm' => 'ops:promo:commission:edit'],
        ['m' => $R, 'p' => 'billing/admin(/|$)', 'perm' => 'ops:finance:audit:view|ops:billing:company:view'],
        ['m' => $W, 'p' => 'billing/admin(/|$)', 'perm' => 'ops:billing:company:edit'],
        // 上游套餐配置（RestrictPlatformPlanWrites 只拦写；读对所有企业开放，不在这里管）
        ['m' => $W, 'p' => 'plans(/|$)', 'perm' => 'ops:billing:package:edit'],

        // ---------------------------------------------------------------- 合作伙伴 / 推广（partner/admin/*）
        ['m' => $R, 'p' => 'partner/admin/reviews(/|$)', 'perm' => 'ops:partner:review:view'],
        ['m' => $W, 'p' => 'partner/admin/reviews(/|$)', 'perm' => 'ops:partner:review:approve'],
        ['m' => $W, 'p' => 'partner/admin/flow/interventions/[^/]+/[^/]+$', 'perm' => 'ops:partner:flow:approve'],
        ['m' => $R, 'p' => 'partner/admin/flow/(condition-sets|threshold-sets|thresholds|threshold-bindings)(/|$)', 'perm' => 'ops:partner:flow:view|ops:partner:condition:view'],
        ['m' => $R, 'p' => 'partner/admin/flow(/|$)', 'perm' => 'ops:partner:flow:view'],
        ['m' => $W, 'p' => 'partner/admin/flow(/|$)', 'perm' => 'ops:partner:flow:edit'],
        ['m' => $R, 'p' => 'partner/admin/(plans|role-types|capabilities|entitlement-keys|gift-bundles)(/|$)', 'perm' => 'ops:partner:role:view'],
        ['m' => $W, 'p' => 'partner/admin/(plans|role-types|capabilities|entitlement-keys|gift-bundles)(/|$)', 'perm' => 'ops:partner:role:edit'],
        ['m' => $R, 'p' => 'partner/admin/(tiers|tier-requests|tier-partners)(/|$)', 'perm' => 'ops:partner:tier:view|ops:partner:tier-assign:view'],
        ['m' => $W, 'p' => 'partner/admin/(tiers|tier-requests|tier-partners)(/|$)', 'perm' => 'ops:partner:tier:edit'],
        ['m' => $R, 'p' => 'partner/admin/(subjects|memberships)(/|$)', 'perm' => 'ops:partner:member:view'],
        ['m' => $W, 'p' => 'partner/admin/(subjects|memberships)(/|$)', 'perm' => 'ops:partner:member:edit'],
        ['m' => $R, 'p' => 'partner/admin/reports(/|$)', 'perm' => 'ops:partner:report:view'],
        ['m' => $R, 'p' => 'partner/admin/coop/(pool|nc-leads|nc-stats)(/|$)', 'perm' => 'ops:partner:lead:view'],
        ['m' => $W, 'p' => 'partner/admin/coop/(pool|nc-leads|nc-stats)(/|$)', 'perm' => 'ops:partner:lead:edit'],
        ['m' => $W, 'p' => 'partner/admin/coop/profile-reviews/[^/]+/(approve|reject)$', 'perm' => 'ops:partner:coop:approve'],
        ['m' => $R, 'p' => 'partner/admin/coop(/|$)', 'perm' => 'ops:partner:coop:view|ops:partner:directory:view'],
        ['m' => $W, 'p' => 'partner/admin/coop(/|$)', 'perm' => 'ops:partner:coop:edit'],
        ['m' => $R, 'p' => 'partner/admin/delegations(/|$)', 'perm' => 'ops:partner:delegation:view'],
        ['m' => $W, 'p' => 'partner/admin/delegations(/|$)', 'perm' => 'ops:partner:delegation:edit'],
        ['m' => $R, 'p' => 'partner/admin/sandbox(/|$)', 'perm' => 'ops:partner:sandbox:view'],
        ['m' => $W, 'p' => 'partner/admin/sandbox(/|$)', 'perm' => 'ops:partner:sandbox:edit'],
        ['m' => $R, 'p' => 'partner/admin/score/(complaints|appeals|penalty-bills)(/|$)', 'perm' => 'ops:partner:complaint:view|ops:partner:score:view'],
        ['m' => $W, 'p' => 'partner/admin/score/(complaints|appeals|penalty-bills)(/|$)', 'perm' => 'ops:partner:complaint:edit'],
        ['m' => $W, 'p' => 'partner/admin/score/(models|score-events)/[^/]+/approve$', 'perm' => 'ops:partner:score:approve'],
        ['m' => $R, 'p' => 'partner/admin/score(/|$)', 'perm' => 'ops:partner:score:view|ops:partner:complaint:view'],
        ['m' => $W, 'p' => 'partner/admin/score(/|$)', 'perm' => 'ops:partner:score:edit'],
        ['m' => $R, 'p' => 'partner/admin/promo(/|$)', 'perm' => 'ops:promo:template:view'],
        ['m' => $W, 'p' => 'partner/admin/promo(/|$)', 'perm' => 'ops:promo:template:edit'],
        ['m' => $W, 'p' => 'partner/admin/referral/changes/[^/]+/(approve|reject)$', 'perm' => 'ops:promo:referral:approve'],
        ['m' => $R, 'p' => 'partner/admin/referral(/|$)', 'perm' => 'ops:promo:referral:view'],
        ['m' => $W, 'p' => 'partner/admin/referral(/|$)', 'perm' => 'ops:promo:referral:edit'],
        ['m' => $R, 'p' => 'partner/admin(/|$)', 'perm' => 'ops:partner:misc:view'],
        ['m' => $W, 'p' => 'partner/admin(/|$)', 'perm' => 'ops:partner:misc:edit'],

        // ---------------------------------------------------------------- 应用市场（market/admin/*）
        // 应用市场管理（product/61 §3）。带 enforce 的一律拦；紧急暂停不设点，market-service 自己只认平台超级管理员
        ['m' => $W, 'p' => 'market/admin/product-board/[^/]+/emergency-pause$', 'perm' => 'ops:market:product:edit'],
        ['m' => $W, 'p' => 'market/admin/product-board/[^/]+/notify-partner$', 'perm' => 'ops:market:dispose:create', 'enforce' => true],
        ['m' => $W, 'p' => 'market/admin/product-board(/|$)', 'perm' => 'ops:market:product:delete', 'enforce' => true],
        ['m' => $R, 'p' => 'market/admin/product-board(/|$)', 'perm' => 'ops:market:product:view'],
        ['m' => $W, 'p' => 'market/admin/product-requests/[^/]+/(approve|reject|execute-delete)$', 'perm' => 'ops:market:dispose:approve', 'enforce' => true],
        ['m' => $W, 'p' => 'market/admin/product-requests(/|$)', 'perm' => 'ops:market:dispose:create', 'enforce' => true],
        ['m' => $R, 'p' => 'market/admin/product-requests(/|$)', 'perm' => 'ops:market:dispose:create|ops:market:dispose:approve', 'enforce' => true],
        ['m' => $W, 'p' => 'market/admin/product-appeals(/|$)', 'perm' => 'ops:market:appeal:edit', 'enforce' => true],
        ['m' => $R, 'p' => 'market/admin/product-appeals(/|$)', 'perm' => 'ops:market:appeal:edit|ops:market:dispose:approve', 'enforce' => true],
        ['m' => $R, 'p' => 'market/admin/todo-summary$', 'perm' => 'ops:market:product:view'],
        ['m' => $W, 'p' => 'market/admin/dual-reviews(/|$)', 'perm' => 'ops:market:dual:approve'],
        ['m' => $R, 'p' => 'market/admin/dual-reviews(/|$)', 'perm' => 'ops:market:product:view|ops:market:price:view|ops:market:order:view'],
        ['m' => $R, 'p' => 'market/admin/reviews(/|$)', 'perm' => 'ops:market:review:view'],
        ['m' => $W, 'p' => 'market/admin/reviews(/|$)', 'perm' => 'ops:market:review:approve'],
        ['m' => $R, 'p' => 'market/admin/(applications|listing)(/|$)', 'perm' => 'ops:market:listing:view|ops:market:product:view'],
        ['m' => $W, 'p' => 'market/admin/(applications|listing)(/|$)', 'perm' => 'ops:market:listing:edit'],
        ['m' => $R, 'p' => 'market/admin/products(/|$)', 'perm' => 'ops:market:product:view'],
        ['m' => $W, 'p' => 'market/admin/products(/|$)', 'perm' => 'ops:market:product:edit'],
        ['m' => $R, 'p' => 'market/admin/categories(/|$)', 'perm' => 'ops:market:category:view|ops:market:product:view'],
        ['m' => $W, 'p' => 'market/admin/categories(/|$)', 'perm' => 'ops:market:category:edit'],
        ['m' => $R, 'p' => 'market/admin/(slots|topics)(/|$)', 'perm' => 'ops:market:slot:view'],
        ['m' => $W, 'p' => 'market/admin/(slots|topics)(/|$)', 'perm' => 'ops:market:slot:edit'],
        ['m' => $R, 'p' => 'market/admin/joint-bundles(/|$)', 'perm' => 'ops:market:bundle:view'],
        ['m' => $W, 'p' => 'market/admin/joint-bundles(/|$)', 'perm' => 'ops:market:bundle:edit'],
        ['m' => $R, 'p' => 'market/admin/price-rules(/|$)', 'perm' => 'ops:market:price:view'],
        ['m' => $W, 'p' => 'market/admin/price-rules/(preview|trial|diff)$', 'perm' => 'ops:market:price:view'],
        ['m' => $W, 'p' => 'market/admin/price-rules(/|$)', 'perm' => 'ops:market:price:edit'],
        ['m' => $W, 'p' => 'market/admin/promotions/[^/]+/(approve|reject)$', 'perm' => 'ops:market:promo:approve'],
        ['m' => $R, 'p' => 'market/admin/(promotions|promo)(/|$)', 'perm' => 'ops:market:promo:view'],
        ['m' => $W, 'p' => 'market/admin/(promotions|promo)(/|$)', 'perm' => 'ops:market:promo:edit'],
        ['m' => $R, 'p' => 'market/admin/search(/|$)', 'perm' => 'ops:market:search:view'],
        ['m' => $W, 'p' => 'market/admin/search(/|$)', 'perm' => 'ops:market:search:edit'],
        ['m' => $R, 'p' => 'market/admin/(orders|licenses)(/|$)', 'perm' => 'ops:market:order:view'],
        ['m' => $W, 'p' => 'market/admin/(orders|licenses)(/|$)', 'perm' => 'ops:market:order:edit'],
        ['m' => $R, 'p' => 'market/admin/(after-sales|services|compensations)(/|$)', 'perm' => 'ops:market:aftersale:view'],
        ['m' => $W, 'p' => 'market/admin/(after-sales|services|compensations)(/|$)', 'perm' => 'ops:market:aftersale:edit'],
        ['m' => $R, 'p' => 'market/admin/quotes(/|$)', 'perm' => 'ops:market:quote:view'],
        ['m' => $W, 'p' => 'market/admin/quotes(/|$)', 'perm' => 'ops:market:quote:edit'],
        ['m' => $R, 'p' => 'market/admin/marketplace(/|$)', 'perm' => 'ops:market:marketplace:view'],
        ['m' => $W, 'p' => 'market/admin/marketplace(/|$)', 'perm' => 'ops:market:marketplace:approve'],
        ['m' => $R, 'p' => 'market/admin/feedback(/|$)', 'perm' => 'ops:market:feedback:view'],
        ['m' => $W, 'p' => 'market/admin/feedback(/|$)', 'perm' => 'ops:market:feedback:edit'],
        ['m' => $R, 'p' => 'market/admin/supervision(/|$)', 'perm' => 'ops:market:supervision:view'],
        ['m' => $W, 'p' => 'market/admin/supervision(/|$)', 'perm' => 'ops:market:supervision:edit'],
        ['m' => $R, 'p' => 'market/admin/installer(/|$)', 'perm' => 'ops:market:install:view'],
        ['m' => $W, 'p' => 'market/admin/installer(/|$)', 'perm' => 'ops:market:install:edit'],
        ['m' => $R, 'p' => 'market/admin/reports(/|$)', 'perm' => 'ops:market:report:view'],
        // FD7：Q5 商品分销报表（只读）；停用分销链接（写）仍按市场兜底 ops:market:misc:edit
        ['m' => $R, 'p' => 'market/admin/distribution(/|$)', 'perm' => 'ops:promo:distribution:view'],
        ['m' => $R, 'p' => 'market/admin(/|$)', 'perm' => 'ops:market:misc:view'],
        ['m' => $W, 'p' => 'market/admin(/|$)', 'perm' => 'ops:market:misc:edit'],

        // ---------------------------------------------------------------- 上游其他平台接口（守卫规则自带 perm，这里只写比守卫更细的）
        ['m' => $W, 'p' => 'companies$', 'perm' => 'ops:customer:lifecycle:create'],
    ],

    /*
     * 这些前缀下的请求都算「平台接口」：没映射到任何点 = unmapped（shadow 记日志；on 只放超级管理员）。
     * 不在这里、也没命中上表 / 守卫规则的请求，ops.perm 完全不管（企业端接口）。
     */
    'platform_prefixes' => [
        'ops/', 'platform/', 'billing/admin', 'partner/admin', 'market/admin', 'ai-generator/platform-content', 'ai-generator/platform-rules',
        'ai-generator/models', 'pages/admin', 'survey/admin', 'company-cert/applications',
        'website-admin', // 企业官网 S5
    ],

    /*
     * L3 点（= ops-service App\Rbac\Catalog::stepUpKeys()；ops-service 的 CatalogDocTest 守护两边一致）：
     * 命中它们的写请求按 JDY2_OPS_STEPUP_ENFORCE 要 2FA 凭证（shadow 只记日志；on = 428）。表里带 'stepup' => 'always' 的另算（任何模式都要）。
     */
    'stepup_perms' => [
        'ops:customer:lifecycle:create',
        'ops:customer:lifecycle:edit',
        'ops:customer:ops-request:approve',
        'ops:customer:status:edit',
        'ops:customer:freeze:edit',
        'ops:customer:extend:edit',
        'ops:customer:gift:create',
        'ops:customer:subscription:edit',
        'ops:customer:partner-grant:delete',
        'ops:customer:admin-reset:sensitive',
        'ops:customer:support:sensitive',
        'ops:customer:support:approve',
        'ops:customer:data-release:edit',
        'ops:customer:data-release:approve',
        'ops:billing:plan:edit',
        'ops:billing:subscription:edit',
        'ops:billing:grant:create',
        'ops:billing:package:edit',
        'ops:finance:adjust:create',
        'ops:finance:adjust:approve',
        'ops:finance:credit:create',
        'ops:finance:credit:approve',
        'ops:finance:transfer:approve',
        'ops:finance:refund:create',
        'ops:finance:refund:approve',
        'ops:finance:settlement:edit',
        'ops:finance:settlement:approve',
        'ops:promo:referral:approve',
        'ops:promo:commission:approve',
        'ops:market:dual:approve',
        'ops:market:dispose:approve', // product/61
        'ops:market:price:edit',
        'ops:market:order:edit',
        'ops:market:aftersale:edit',
        'ops:system:launch:edit', // product/32 C1
        'ops:system:change:create',
        'ops:system:change:approve',
        'ops:system:role:edit',
        'ops:system:role:approve',
        'ops:system:user:edit',
        'ops:ai:guide-config:approve',
        'ops:content:website-status:edit',
        'ops:content:website-status:approve',
        'ops:content:website-assist:sensitive',
        'ops:content:website-domain:edit', // product/51
    ],
];

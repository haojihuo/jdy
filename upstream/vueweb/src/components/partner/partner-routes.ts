import type { RouteMetaPatch } from '@/router/routes/patch';
import { delegationReviewRoutePatches } from '@/views/service-provider/delegation-review/routes';
import { partnerSandboxResidualsRoutePatches } from '@/views/platform-manage/partner-sandbox-residuals/routes';

/**
 * 合作伙伴体系全部页面的路由 meta（契约 §8 routeKey 表；由 overlay/patches.d/77-partner-entry.mjs 合并进
 * router/routes/index.ts 的 moduleRoutePatches）。
 *
 * 为什么集中放在 J 的共享组件目录：views/partner-center、views/service-provider 的模块级 routes.ts 不在任何包的白名单里，
 * 各包页面又分散在同一模块下；集中一处给标题、图标、requiresServerMenu，其他包不需要再写 meta。
 * 菜单是否出现、顺序、标题以网关 InjectPartnerMenus 下发为准（I 包）；这里管页签 / 面包屑 / 浏览器标题与准入。
 *
 * 规则（P6 B.4.2、契约 Z15）：
 *   - 除 partner-join、delegate-enter 外全部 requiresServerMenu（没下发菜单的人直接输地址进不来）；
 *   - 隐藏详情页 hideInMenu + activeMenu 挂到列表页，不加 requiresServerMenu（网关只下发白名单 routeKey，见 partner-handoff/I.md）；
 *     伙伴列表详情是同一路由的 ?id=，沿用列表页的准入；
 *   - 中文 title + i18nKey: null（overlay 惯例，不改 locale 文件）。
 * 某个包的页面还没建时，对应条目只会在控制台 warn 一次「未匹配到基础路由」，不影响运行。
 */

function page(name: string, title: string, localIcon: string, extra: Record<string, unknown> = {}): RouteMetaPatch {
  return { name, meta: { title, i18nKey: null, localIcon, requiresServerMenu: true, ...extra } };
}

/**
 * 各包页面自带的模块路由补丁（如 G 的 delegationReviewRoutePatches）经这里并进 partnerRoutePatches，再由 77 补丁
 * 一起合并进 moduleRoutePatches（K 包；不另开补丁锚点）。页面包自己的 meta 为底，补上准入用的 activeMenu：
 * applyRouteMetaPatches 同名以后者为准、整条覆盖，所以必须在这里合成一条，不能两条都放进去。
 */
function withActiveMenu(patches: RouteMetaPatch[], activeMenu: string): RouteMetaPatch[] {
  return patches.map((p) => ({ ...p, meta: { ...p.meta, hideInMenu: true, activeMenu: activeMenu as never } }));
}

function hidden(name: string, title: string, activeMenu: string): RouteMetaPatch {
  // activeMenu 的类型是 RouteKey：目标页由别的包建，可能还没生成，这里放宽类型
  return { name, meta: { title, i18nKey: null, hideInMenu: true, activeMenu: activeMenu as never } };
}

export const partnerRoutePatches: RouteMetaPatch[] = [
  // —— 企业端：成为合作伙伴（一级单页，所有人能看，提交由后端判超管）——
  {
    name: 'partner-join',
    meta: { title: '成为合作伙伴', i18nKey: null, localIcon: 'menu-product-listing', hideInMenu: true },
  },
  // —— 企业端一级菜单「服务商」 ——
  { name: 'service-provider', meta: { title: '服务商', i18nKey: null, localIcon: 'menu-customer-manage', order: 8 } },
  page('service-provider_directory', '服务商名录', 'menu-customer-manage'),
  // 隐藏详情页：不加 requiresServerMenu（网关白名单不下发它们），用 activeMenu 挂到白名单里的父菜单（I.md）
  hidden('service-provider_profile', '服务商主页', 'service-provider_directory'),
  page('service-provider_cooperations', '我的服务商与合作', 'menu-external-org'),
  page('service-provider_delegations', '委托与验收', 'menu-external-permission'),
  // G 的差异审核页：meta 来自 views/service-provider/delegation-review/routes.ts，这里补 activeMenu
  ...withActiveMenu(delegationReviewRoutePatches, 'service-provider_delegations'),
  page('service-provider_feedback', '我的评价与投诉', 'menu-message-push'),

  // —— 伙伴端一级菜单「合作伙伴中心」 ——
  { name: 'partner-center', meta: { title: '合作伙伴中心', i18nKey: null, localIcon: 'menu-product-listing', order: 8.5 } },
  page('partner-center_overview', '伙伴概览', 'menu-home'),
  page('partner-center_profile', '资料与主页', 'menu-enterprise-audit'),
  page('partner-center_memberships', '身份与套餐', 'menu-package-config'),
  // V2（N1）：伙伴身份免费，钱包页下线 —— 网关不再下发菜单；保留 meta 只为 requiresServerMenu 拦住直接输地址
  page('partner-center_wallets', '伙伴钱包', 'menu-package-config'),
  page('partner-center_customers', '合作与客户', 'menu-customer-manage'),
  page('partner-center_pool', '公海池与线索', 'menu-data-factory'),
  page('partner-center_delegations', '委托工作台', 'menu-external-permission'),
  page('partner-center_score', '我的评分', 'menu-approval-flow'),
  // PV：推广（推广视频 + 邀请码；菜单由网关 InjectPartnerMenus 按 PARTNER_PROMO_VIDEO_ENABLED 下发）
  page('partner-center_promo', '推广', 'menu-message-push'),
  // N2：推广收益（佣金明细 / 月度账单 / 提现；菜单由网关按 PARTNER_COMMISSION_ENABLED 下发）
  page('partner-center_earnings', '推广收益', 'menu-product-listing'),
  page('partner-center_team', '团队分工', 'menu-internal-org'),

  // —— 委托进入（一级单页，隐藏、无需服务端菜单）——
  { name: 'delegate-enter', meta: { title: '委托进入', i18nKey: null, hideInMenu: true } },

  // —— 平台端：平铺在 platform-manage 下 ——
  page('platform-manage_partner-roles', '伙伴角色与资质', 'menu-admin-permission'),
  // V2（N1）：合作等级（替代旧的「伙伴套餐」「钱包类型」；旧两页网关不再下发，保留 meta 只为 requiresServerMenu 拦直达）
  page('platform-manage_partner-tiers', '合作等级与分成规则', 'menu-package-config'),
  page('platform-manage_partner-tier-assign', '手工指定等级', 'menu-admin-permission'),
  page('platform-manage_partner-list', '伙伴列表', 'menu-customer-manage'),
  page('platform-manage_partner-conditions', '伙伴门槛条件', 'menu-approval-flow'),
  page('platform-manage_partner-flows', '伙伴入驻流程', 'menu-approval-flow'),
  page('platform-manage_partner-reviews', '伙伴申请审核', 'menu-enterprise-audit'),
  page('platform-manage_partner-directory', '名录与推广位', 'menu-product-listing'),
  page('platform-manage_partner-leads', '公海与新客线索', 'menu-data-factory'),
  page('platform-manage_partner-coop', '合作与对话监管', 'menu-external-org'),
  page('platform-manage_partner-delegations', '委托监管', 'menu-external-permission'),
  // 委托第二批 W1 的残留清理页：meta 来自页面目录的 routes.ts（标题），这里补图标与 requiresServerMenu（菜单由网关下发）
  ...partnerSandboxResidualsRoutePatches.map((p) => ({
    ...p,
    meta: { ...p.meta, localIcon: 'menu-cube', requiresServerMenu: true },
  })),
  page('platform-manage_partner-score', '评分与处罚规则', 'menu-system-manage'),
  page('platform-manage_partner-complaints', '投诉申诉与违约', 'menu-message-push'),
  page('platform-manage_partner-reports', '伙伴报表', 'menu-data-factory'),
  page('platform-manage_partner-promo-templates', '推广模板', 'menu-message-push'),
  page('platform-manage_partner-referral', '推荐归属', 'menu-customer-manage'),
  // N2：推广佣金（佣金明细 / 月度账单双审 / 分成规则）
  page('platform-manage_partner-commission', '推广佣金', 'menu-data-factory'),
];

export default partnerRoutePatches;

import type { RouteMetaPatch } from '@/router/routes/patch';
import { DISTRIBUTION_REPORT_ROUTE, DISTRIBUTION_ROUTE } from './components/distribution-view';

/**
 * Q5：伙伴中心「分销中心」与平台「分销报表」的路由 meta（由 overlay/patches.d/99e-site-market-fe.mjs 合并进 moduleRoutePatches）。
 * 骨架由 elegant 按 views/partner-center/distribution、views/platform-manage/distribution-report 生成；
 * 菜单由网关 InjectSiteMarketMenu 下发（伙伴中心可见 + MARKET_DISTRIBUTION_ENABLED；平台管理员），requiresServerMenu 拦直达。
 */
export const distributionRoutePatches: RouteMetaPatch[] = [
  {
    name: DISTRIBUTION_ROUTE.routeKey,
    meta: { title: DISTRIBUTION_ROUTE.title, i18nKey: null, localIcon: DISTRIBUTION_ROUTE.localIcon, requiresServerMenu: true },
  },
  {
    name: DISTRIBUTION_REPORT_ROUTE.routeKey,
    meta: { title: DISTRIBUTION_REPORT_ROUTE.title, i18nKey: null, localIcon: DISTRIBUTION_REPORT_ROUTE.localIcon, requiresServerMenu: true },
  },
  // Q2 官网素材工作台（views/partner-center/site-kit，Q2 只交付页面；meta 与菜单由 Q5 接线：伙伴中心可见 + SITE_PARTNER_KIT_ENABLED）
  {
    name: 'partner-center_site-kit',
    meta: { title: '官网素材', i18nKey: null, localIcon: 'menu-website', requiresServerMenu: true },
  },
];

export default distributionRoutePatches;

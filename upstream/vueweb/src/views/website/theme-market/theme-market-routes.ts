import type { RouteMetaPatch } from '@/router/routes/patch';
import { THEME_MARKET_ROUTE } from './components/theme-market-view';

/**
 * Q5：企业端「官网 → 主题与区块市场」路由 meta（由 overlay/patches.d/99e-site-market-fe.mjs 合并进 router/routes/index.ts）。
 * 路由骨架由 elegant 按 views/website/theme-market 自动生成（website_theme-market）；菜单由网关 InjectSiteMarketMenu
 * 追加到「官网」一级菜单下（与 S3 的 InjectWebsiteMenu 同口径：企业管理员 + f_website），requiresServerMenu 拦直达。
 */
export const themeMarketRoutePatches: RouteMetaPatch[] = [
  {
    name: THEME_MARKET_ROUTE.routeKey,
    meta: { title: THEME_MARKET_ROUTE.title, i18nKey: null, localIcon: THEME_MARKET_ROUTE.localIcon, requiresServerMenu: true },
  },
];

export default themeMarketRoutePatches;

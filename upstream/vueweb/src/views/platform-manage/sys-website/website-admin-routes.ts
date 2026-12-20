import type { RouteMetaPatch } from '@/router/routes/patch';
import { WEBSITE_ADMIN_PAGE } from './components/website-admin-view';

/**
 * 企业官网 S5：平台「企业官网」页的路由 meta（由 overlay/patches.d/99d-website-admin-fe.mjs 合并进 router/routes/index.ts）。
 * 路由骨架由 elegant 按 views/platform-manage/sys-website 自动生成；菜单由网关 InjectWebsiteAdminMenu 只对平台企业超管 / 管理员下发，
 * requiresServerMenu 让没下发的人直接输地址也进不来。中文 title + i18nKey: null（overlay 惯例，不改 locale 文件）。
 */
export const websiteAdminRoutePatches: RouteMetaPatch[] = [
  {
    name: WEBSITE_ADMIN_PAGE.routeKey,
    meta: { title: WEBSITE_ADMIN_PAGE.title, i18nKey: null, localIcon: WEBSITE_ADMIN_PAGE.localIcon, requiresServerMenu: true },
  },
];

export default websiteAdminRoutePatches;

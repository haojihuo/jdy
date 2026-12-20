import type { RouteMetaPatch } from '@/router/routes/patch';
import { PAGE_ADMIN_PAGES } from './components/page-admin-view';

/**
 * 平台后台 X5：「自定义页面」「平台模板」两页的路由 meta（由 overlay/patches.d/91-page-admin-fe.mjs 合并进 router/routes/index.ts）。
 * 路由骨架由 elegant 按 views/platform-manage/sys-custom-page、sys-templates 自动生成；菜单由网关 InjectPageAdminMenu
 * 只对平台企业超管 / 管理员下发，requiresServerMenu 让没下发的人直接输地址也进不来。中文 title + i18nKey: null（overlay 惯例）。
 */
export const pageAdminRoutePatches: RouteMetaPatch[] = PAGE_ADMIN_PAGES.map((p) => ({
  name: p.routeKey,
  meta: { title: p.title, i18nKey: null, localIcon: p.localIcon, requiresServerMenu: true },
}));

export default pageAdminRoutePatches;

import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * Q3 官网代建授权：企业端「官网 → 代建授权」、伙伴中心「官网代建」的路由 meta。
 * 骨架由 elegant 按 views/website/delegate、views/partner-center/site-projects 自动生成；
 * 合并进路由与菜单下发由 Q5（patches.d/99e、网关菜单注入）接线——本包只交付 meta，不改 S3 的 routes.ts。
 * 两页都 requiresServerMenu：没下发菜单的人直接输地址也进不来；真正的权限在网关 / site-service。
 */
export const siteDelegateRoutePatches: RouteMetaPatch[] = [
  {
    name: 'website_delegate',
    meta: { title: '代建授权', i18nKey: null, localIcon: 'menu-website', order: 7, requiresServerMenu: true },
  },
  {
    name: 'partner-center_site-projects',
    meta: { title: '官网代建', i18nKey: null, localIcon: 'menu-website', requiresServerMenu: true },
  },
];

export default siteDelegateRoutePatches;

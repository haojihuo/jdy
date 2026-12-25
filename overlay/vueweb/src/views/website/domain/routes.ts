import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 官网自有域名 D3（契约 product/51 §5）：企业端「官网 → 域名」的路由 meta（由 overlay/patches.d/99f-site-domain-fe.mjs 合并）。
 * 骨架由 elegant 按 views/website/domain/index.vue 自动生成；菜单由网关 InjectSiteDomainMenu 下发，requiresServerMenu 让没下发的人进不来。
 */
export const siteDomainRoutePatches: RouteMetaPatch[] = [
  {
    name: 'website_domain',
    meta: { title: '域名', i18nKey: null, localIcon: 'menu-website', order: 6, requiresServerMenu: true },
  },
];

export default siteDomainRoutePatches;

import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 「到期与数据释放」路由 meta，由 overlay/patches.d/99z-xrelease-fe.mjs 合并进 router/routes/index.ts。
 * 路由骨架由 elegant 按本目录 index.vue 生成；菜单由网关下发，没下发的人直接输地址也进不来。
 */
export const dataReleaseRoutePatches: RouteMetaPatch[] = [
  { name: 'platform-manage_data-release', meta: { title: '到期与数据释放', i18nKey: null, localIcon: 'menu-customer-manage', requiresServerMenu: true } },
];

export default dataReleaseRoutePatches;

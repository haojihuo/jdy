import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 「已删除系统留底」路由 meta，由 overlay/patches.d/99z-sysclose-trash-fe.mjs 合并进 router/routes/index.ts。
 * 路由骨架由 elegant 按本目录 index.vue 生成；菜单由网关下发（平台管理 → 企业客户），没下发的人直接输地址也进不来。
 */
export const systemTrashRoutePatches: RouteMetaPatch[] = [
  {
    name: 'platform-manage_system-trash',
    meta: { title: '已删除系统留底', i18nKey: null, localIcon: 'menu-cube-system', requiresServerMenu: true },
  },
];

export default systemTrashRoutePatches;

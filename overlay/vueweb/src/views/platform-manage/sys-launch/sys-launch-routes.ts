import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 上线准备（product/32 C1）的路由 meta，由 overlay/patches.d/99t-launch-prep-fe.mjs 合并进 router/routes/index.ts。
 * 菜单由网关 InjectLaunchMenu 只对平台企业超管 / 管理员下发；requiresServerMenu 让没下发的人直接输地址也进不来。
 */
export const launchRoutePatches: RouteMetaPatch[] = [
  { name: 'platform-manage_sys-launch', meta: { title: '上线准备', i18nKey: null, localIcon: 'menu-enterprise-audit', requiresServerMenu: true } },
];

export default launchRoutePatches;

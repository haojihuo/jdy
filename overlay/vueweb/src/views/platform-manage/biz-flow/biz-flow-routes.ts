import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 业务流程（product/biz-flow）：路由 meta，由 overlay/patches.d/99q-biz-flow-fe.mjs 合并进 router/routes/index.ts。
 * 路由骨架由 elegant 按 views/platform-manage/biz-flow/index.vue 自动生成；菜单由网关（jdy2_guard.menu_platform_ai）
 * 只对平台企业超管下发，requiresServerMenu 让没下发的人直接输地址也进不来。
 * 不要加 keepAlive：页面靠卸载来恢复系统侧栏，缓存后离开页面不会卸载。
 * 侧栏图标以网关下发的 localIcon 为准（Jdy2GatewayResponseFilter::PLATFORM_AI_ICONS），这里的用于页签，两边保持一致。
 */
export const bizFlowRoutePatches: RouteMetaPatch[] = [
  {
    name: 'platform-manage_biz-flow',
    meta: {
      title: '业务流程',
      i18nKey: null,
      localIcon: 'menu-approval-flow',
      requiresServerMenu: true,
    },
  },
];

export default bizFlowRoutePatches;

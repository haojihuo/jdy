import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 成本核算（product/billing-handoff/CC-成本核算器.md）：路由 meta，由 overlay/patches.d/99z-cost-accounting-fe.mjs 合并进 router/routes/index.ts。
 * 路由骨架由 elegant 按 views/platform-manage/cost-accounting/index.vue 生成；菜单由网关（jdy2_guard.menu_platform_ai）只对平台企业超管下发，
 * requiresServerMenu 让没下发的人直接输地址也进不来；接口另由 billing 只认平台超管（双保险）。
 */
export const costAccountingRoutePatches: RouteMetaPatch[] = [
  {
    name: 'platform-manage_cost-accounting',
    meta: {
      title: '成本核算',
      i18nKey: null,
      localIcon: 'menu-data-factory',
      requiresServerMenu: true,
    },
  },
];

export default costAccountingRoutePatches;

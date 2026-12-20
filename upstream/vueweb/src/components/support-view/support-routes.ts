import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * Y3 代查看的路由 meta 补丁（patches.d/93 合并进 router/routes/index.ts 的 moduleRoutePatches，排在委托之后）。
 *   support-enter                    代查看进入 / 已结束页：constant（不先用员工本人 token 初始化业务路由）、blank 布局、隐藏
 *   platform-manage_support-view     平台「代查看」（菜单由网关 InjectSupportViewMenu 下发，分组表 g-customer）
 *   org-security_support-grants      企业「安全 → 平台协助授权」（企业超管）
 */
export const supportViewRoutePatches: RouteMetaPatch[] = [
  { name: 'support-enter', meta: { title: '代查看', i18nKey: null, constant: true, hideInMenu: true } },
  {
    name: 'platform-manage_support-view',
    meta: { title: '代查看', i18nKey: null, localIcon: 'menu-external-permission', requiresServerMenu: true },
  },
  {
    name: 'org-security_support-grants',
    meta: { title: '平台协助授权', i18nKey: null, localIcon: 'menu-external-permission', requiresServerMenu: true },
  },
];

export default supportViewRoutePatches;

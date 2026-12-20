import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 委托（F 包）的路由 meta 补丁，由 patches.d/78-partner-delegation-fe.mjs 合并进 router/routes/index.ts 的 moduleRoutePatches
 * （排在 J 包 partnerRoutePatches 之后：applyRouteMetaPatches 按 name 建 Map，同名以后者为准）。
 *
 * 三个委托页面（service-provider_delegations / partner-center_delegations / platform-manage_partner-delegations）的
 * 标题、图标、requiresServerMenu 已由 J 包 components/partner/partner-routes.ts 统一给出，这里不重复。
 * 只补 delegate-enter：J 那条没有 constant。这里必须是 constant ——
 *   进入页要在「还没建业务路由、没拉服务端菜单」时就能打开（马上要整页刷新成委托会话，不该先用伙伴本人 token 初始化一遍）；
 *   页面自己检查本人登录态，没登录就提示去登录。blank 布局由 routes/patch.ts 的 BLANK_LAYOUT_ROUTE_NAMES 给。
 */
export const delegationRoutePatches: RouteMetaPatch[] = [
  {
    name: 'delegate-enter',
    meta: { title: '委托进入', i18nKey: null, constant: true, hideInMenu: true },
  },
];

export default delegationRoutePatches;

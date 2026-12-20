import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 客户中心的路由 meta 补丁（W5；由 overlay/patches.d/85-customer-center.mjs 合并进 router/routes/index.ts 的 moduleRoutePatches）。
 *
 * 路由骨架由 elegant 根据本目录 index.vue 自动生成：platform-manage_customer-center  /platform-manage/customer-center
 * （components/ 被 pageExcludePatterns 排除，mock/ 下没有 index.vue，都不会生成路由）。
 *  - requiresServerMenu：菜单由网关注入（W2 InjectCustomerCenterMenu，分组表登记在 g-customer 第一位），没下发的人直接输地址进不来；
 *  - 详情页用 query（?cid=&tab=），不新增路由 key，准入规则不变；
 *  - 中文 title + i18nKey: null（overlay 惯例，不改 locale 文件）。
 */
export const customerCenterRoutePatches: RouteMetaPatch[] = [
  {
    name: 'platform-manage_customer-center',
    meta: {
      title: '客户中心',
      i18nKey: null,
      localIcon: 'menu-customer-manage',
      requiresServerMenu: true,
      keepAlive: false,
    },
  },
];

export default customerCenterRoutePatches;

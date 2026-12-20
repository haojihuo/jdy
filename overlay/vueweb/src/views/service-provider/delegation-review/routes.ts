import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 差异审核与发布的路由 meta 补丁（G 包）。
 *
 * 路由骨架由 elegant 根据 src/views/service-provider/delegation-review/index.vue 构建时自动生成：
 *   service-provider_delegation-review   /service-provider/delegation-review?id=&submission=
 * 这是从「委托与验收」点进来的详情页，不进菜单；i18nKey 置空直接用中文标题，不改 locale 文件。
 *
 * 本文件只导出补丁，不自己注册：需要由 service-provider 模块的 routes.ts 聚合（或 patches.d 往
 * router/routes/index.ts 的 moduleRoutePatches 里加一行），那两个文件不在 G 包白名单内。
 * activeMenu（高亮「委托与验收」）等 F 包的 service-provider_delegations 进了 elegant 生成的 RouteKey 后再由聚合方补上，
 * 现在写死会让 vue-tsc 在路由类型重生之前报错。
 */
export const delegationReviewRoutePatches: RouteMetaPatch[] = [
  {
    name: 'service-provider_delegation-review',
    meta: {
      title: '差异审核与发布',
      i18nKey: null,
      hideInMenu: true,
    },
  },
];

export default delegationReviewRoutePatches;

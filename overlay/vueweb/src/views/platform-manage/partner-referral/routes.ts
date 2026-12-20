import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 推荐归属页的路由 meta 补丁（PR 包）。
 *
 * 路由骨架由 elegant 根据本目录 index.vue 构建时自动生成：platform-manage_partner-referral  /platform-manage/partner-referral
 * 本文件只导出补丁，不自己注册：components/partner/partner-routes.ts 的聚合与网关平台菜单不在 PR 白名单内，
 * 由总控加一行（见 product/promo-handoff/PR.md「需要别的包配合」）：
 *   page('platform-manage_partner-referral', '推荐归属', 'menu-external-org'),
 */
export const partnerReferralRoutePatches: RouteMetaPatch[] = [
  {
    name: 'platform-manage_partner-referral',
    meta: {
      title: '推荐归属',
      i18nKey: null,
    },
  },
];

export default partnerReferralRoutePatches;

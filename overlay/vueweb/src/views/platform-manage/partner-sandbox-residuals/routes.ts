import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 残留清理队列的路由 meta 补丁（委托第二批 W1）。
 *
 * 路由骨架由 elegant 根据本目录 index.vue 构建时自动生成：platform-manage_partner-sandbox-residuals  /platform-manage/partner-sandbox-residuals
 * 本文件只导出补丁，不自己注册：菜单项（InjectPartnerMenus）与 components/partner/partner-routes.ts 的聚合不在 W1 白名单内，
 * 由负责菜单的一方加一行（见 product/partner-handoff/W1.md「需要别的包配合」）。
 */
export const partnerSandboxResidualsRoutePatches: RouteMetaPatch[] = [
  {
    name: 'platform-manage_partner-sandbox-residuals',
    meta: {
      title: '沙箱残留清理',
      i18nKey: null,
    },
  },
];

export default partnerSandboxResidualsRoutePatches;

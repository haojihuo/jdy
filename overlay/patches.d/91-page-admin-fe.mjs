/**
 * 91-page-admin-fe.mjs —— 平台后台 X5（自定义页面配置 + 平台模板）的前端锚点补丁。
 * 契约 product/23 X5；方案 product/admin-plan/A4 C4、C10；交接单 product/admin-handoff/X5.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；marker 一律带 `jdy2-admin: X5` 前缀；只插不改，第二遍「已打过」（幂等）。锚点同 84 / 86（在锚点前 / 后插入，互不冲突）。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/platform-manage/sys-custom-page/sys-page-routes.ts，合并进 moduleRoutePatches
 *                                （platform-manage_sys-custom-page、platform-manage_sys-templates 的中文标题、图标、requiresServerMenu）
 * 引用的新文件（overlay 直接复制）：views/platform-manage/sys-custom-page/{index.vue,sys-page-routes.ts,components/**}、
 *   views/platform-manage/sys-templates/{index.vue,components/**}、views/custom-page/studio/template-picker.vue、service/api/page-admin.ts。
 *   企业端工作台 views/custom-page/studio/index.vue 是 overlay 自己的文件（+2 行），不走补丁。不改 locale、不改 shared.ts。
 * 网关侧：Jdy2PageAdminServiceProvider（由 AiBridgeServiceProvider 带起）、InjectPageAdminMenu、分组表 g-system / g-content 已登记。
 */
export default function pageAdminFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: X5 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { pageAdminRoutePatches } from '@/views/platform-manage/sys-custom-page/sys-page-routes'; // jdy2-admin: X5 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: X5 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...pageAdminRoutePatches, // jdy2-admin: X5 route patches\n',
  });
}

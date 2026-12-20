/**
 * 99d-website-admin-fe.mjs —— 企业官网 S5（平台后台「企业官网」）的前端锚点补丁。
 * 契约 product/28 §1 S5；交接单 product/site-handoff/S5.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；marker 一律带 `jdy2-site: S5` 前缀；只插不改，第二遍「已打过」（幂等）。锚点同 84 / 91 / 95（在锚点前 / 后插入，互不冲突）。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/platform-manage/sys-website/website-admin-routes.ts，合并进 moduleRoutePatches
 *                                （platform-manage_sys-website 的中文标题、图标、requiresServerMenu）
 * 引用的新文件（overlay 直接复制）：views/platform-manage/sys-website/{index.vue,website-admin-routes.ts,components/**}、
 *   service/api/website-admin.ts。复用 components/admin-review（X4）与 service/api/ops.ts（Y1 2FA）。不改 locale、不改 shared.ts。
 * 网关侧：Jdy2WebsiteAdminServiceProvider（由 AiBridgeServiceProvider 带起）、InjectWebsiteAdminMenu、分组表 g-content 已登记 sys-website。
 */
export default function websiteAdminFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-site: S5 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { websiteAdminRoutePatches } from '@/views/platform-manage/sys-website/website-admin-routes'; // jdy2-site: S5 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-site: S5 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...websiteAdminRoutePatches, // jdy2-site: S5 route patches\n',
  });
}

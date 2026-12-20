/**
 * 92-ops-staff-fe.mjs —— 平台后台 Y1（平台员工与权限）的前端锚点补丁。
 * 契约 product/24 Y1 / F1–F5；发布稿 product/admin-handoff/Y1-权限点.md；交接单 product/admin-handoff/Y1.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；marker 一律带 `jdy2-admin: Y1` 前缀；只插不改，第二遍「已打过」（幂等）。锚点同 95（在锚点前 / 后插入，互不冲突）。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/platform-manage/sys-staff/sys-staff-routes.ts，合并进 moduleRoutePatches
 *                                （platform-manage_sys-staff 的中文标题、图标、requiresServerMenu）
 * 引用的新文件（overlay 直接复制）：views/platform-manage/sys-staff/{index.vue,sys-staff-routes.ts,components/**}、service/api/ops.ts。
 *   复用 components/admin-review（X4）。不改 locale、不改 shared.ts。
 * 网关侧：Jdy2OpsServiceProvider（由 AiBridgeServiceProvider 带起）、InjectOpsStaffMenu、分组表 g-system 已登记 sys-staff。
 */
export default function opsStaffFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: Y1 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert: "import { opsStaffRoutePatches } from '@/views/platform-manage/sys-staff/sys-staff-routes'; // jdy2-admin: Y1 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: Y1 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...opsStaffRoutePatches, // jdy2-admin: Y1 route patches\n',
  });
}

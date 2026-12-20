/**
 * 95-config-changes-fe.mjs —— 平台后台 Y5（配置变更单）的前端锚点补丁。
 * 契约 product/24 Y5；方案 product/admin-plan/A4 §2.4 B 类、C9；交接单 product/admin-handoff/Y5.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；marker 一律带 `jdy2-admin: Y5` 前缀；只插不改，第二遍「已打过」（幂等）。锚点同 84 / 86 / 91（在锚点前 / 后插入，互不冲突）。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/platform-manage/sys-changes/sys-changes-routes.ts，合并进 moduleRoutePatches
 *                                （platform-manage_sys-changes 的中文标题、图标、requiresServerMenu）
 * 引用的新文件（overlay 直接复制）：views/platform-manage/sys-changes/{index.vue,sys-changes-routes.ts,components/**}、
 *   service/api/config-changes.ts。复用 components/admin-review（X4）。不改 locale、不改 shared.ts。
 * 网关侧：Jdy2ConfigChangeServiceProvider（由 AiBridgeServiceProvider 带起）、InjectConfigChangesMenu、分组表 g-system 已登记 sys-changes。
 */
export default function configChangesFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: Y5 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { configChangesRoutePatches } from '@/views/platform-manage/sys-changes/sys-changes-routes'; // jdy2-admin: Y5 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: Y5 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...configChangesRoutePatches, // jdy2-admin: Y5 route patches\n',
  });
}

/**
 * 86-ops-config-fe.mjs —— 平台后台 W4（功能配置总览 + 只读通道页）的前端锚点补丁。
 * 方案 product/admin-plan/A4 §2.1、§2.2；契约 product/22 W4；交接单 product/admin-handoff/W4.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；marker 一律带 `jdy2-admin: W4` 前缀；只插不改，第二遍「已打过」（幂等）。锚点同 84（在锚点前 / 后插入，互不冲突）。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/platform-manage/sys-overview/sys-routes.ts，合并进 moduleRoutePatches
 *                                （8 个页面 platform-manage_sys-* 的中文标题、图标、requiresServerMenu）
 * 引用的新文件（overlay 直接复制）：views/platform-manage/sys-{overview,channels,docs,qr-h5,storage,domain,guards,growth}/index.vue、
 *   views/platform-manage/sys-overview/{sys-routes.ts,components/**}（components/ 被 elegant 的 pageExcludePatterns 排除，不生成路由）、
 *   service/api/ops-config.ts。不改 locale 文件、不改 shared.ts。
 * 网关侧：Jdy2OpsConfigServiceProvider（由 AiBridgeServiceProvider 带起）、InjectOpsConfigMenu、分组表 g-system 已登记 8 个 key。
 */
export default function opsConfigFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: W4 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { opsConfigRoutePatches } from '@/views/platform-manage/sys-overview/sys-routes'; // jdy2-admin: W4 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: W4 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...opsConfigRoutePatches, // jdy2-admin: W4 route patches\n',
  });
}

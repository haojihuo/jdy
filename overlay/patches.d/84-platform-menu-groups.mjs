/**
 * 84-platform-menu-groups.mjs —— 平台后台 M1（「平台管理」菜单分类）的前端锚点补丁。
 * 方案 product/21 §1、product/admin-plan/A1 §4.1 第 4 步；交接单 product/admin-handoff/M1.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；marker 一律带 `jdy2-admin: M1` 前缀；只插不改，第二遍「已打过」（幂等）。锚点与 77 相同（都是在锚点后 / 前插入，互不冲突）。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 components/admin-menu/platform-group-routes.ts，合并进 moduleRoutePatches
 *                                （11 个分组概览页 platform-manage_g-* 的标题、图标、requiresServerMenu）
 * 引用的新文件（overlay 直接复制）：components/admin-menu/**、views/platform-manage/g-{customer,billing,finance,partner,promo,
 *   market,ai,content,audit,system,other}/index.vue（elegant 按目录自动生成路由，分组节点因此是真实路由，前端清洗不会丢）。
 * 不改上游 store/modules/route/shared.ts：侧栏、面包屑、选中路径、搜索、准入本来就递归，支持三级。
 * 后端分组在网关 Jdy2PlatformMenuGrouper（overlay 新文件，Jdy2AdminMenuServiceProvider 由 AiBridgeServiceProvider 带起，不加锚点）。
 */
export default function platformMenuGroupPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: M1 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { platformGroupRoutePatches } from '@/components/admin-menu/platform-group-routes'; // jdy2-admin: M1 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: M1 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...platformGroupRoutePatches, // jdy2-admin: M1 route patches\n',
  });
}

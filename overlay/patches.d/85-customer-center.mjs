/**
 * 85-customer-center.mjs —— 平台后台 W5（客户中心前端）的前端锚点补丁。
 * 方案 product/21 §2、product/admin-plan/A2 §3.1/§3.2；契约 product/22 W5；交接单 product/admin-handoff/W5.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；marker 一律带 `jdy2-admin: W5` 前缀；只插不改，第二遍「已打过」（幂等）。锚点与 84 相同（都是在锚点前 / 后插入，互不冲突）。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/platform-manage/customer-center/routes.ts，合并进 moduleRoutePatches
 *                                （platform-manage_customer-center 的标题、图标、requiresServerMenu）
 * 引用的新文件（overlay 直接复制）：views/platform-manage/customer-center/**、service/api/customer-center.ts、typings/customer-center.d.ts。
 * 菜单由网关下发（W2：InjectCustomerCenterMenu + 分组表 g-customer 第一位），前端不改 shared.ts / 菜单代码。
 */
export default function customerCenterPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: W5 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { customerCenterRoutePatches } from '@/views/platform-manage/customer-center/routes'; // jdy2-admin: W5 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: W5 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...customerCenterRoutePatches, // jdy2-admin: W5 route patches\n',
  });
}

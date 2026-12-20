/**
 * 99q-cost-accounting-fe.mjs —— 平台端「成本核算」页（product/billing-handoff/CC-成本核算器.md）的前端锚点补丁。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)。
 * 只动 vueweb；marker 一律带 `jdy2-cost:` 前缀；只插不改，幂等；锚点同 99q-biz-flow-fe.mjs。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/platform-manage/cost-accounting/cost-routes.ts，合并进 moduleRoutePatches
 *                                （platform-manage_cost-accounting「成本核算」的标题、图标、requiresServerMenu）
 * 引用的新文件（overlay 直接复制）：views/platform-manage/cost-accounting/**、service/api/cost-accounting.ts。
 * 网关侧：jdy2_guard.menu_platform_ai、Jdy2GatewayResponseFilter 的标题与图标、jdy2_platform_menu 的 g-finance 组已含这个 key。
 */
export default function costAccountingFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-cost: route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { costAccountingRoutePatches } from '@/views/platform-manage/cost-accounting/cost-routes'; // jdy2-cost: route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-cost: route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...costAccountingRoutePatches, // jdy2-cost: route patches\n',
  });
}

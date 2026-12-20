/**
 * 99q-biz-flow-fe.mjs —— 业务流程页（product/biz-flow）的前端锚点补丁。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)。
 * 只动 vueweb；marker 一律带 `jdy2-biz-flow:` 前缀；只插不改，第二遍「已打过」（幂等）；找不到锚点由 patch() 记失败，整次退出码 1。锚点同 99p。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/platform-manage/biz-flow/biz-flow-routes.ts，合并进 moduleRoutePatches
 *                                （platform-manage_biz-flow「业务流程」的标题、图标、requiresServerMenu）
 * 引用的新文件（overlay 直接复制）：views/platform-manage/biz-flow/**。
 * 网关侧：jdy2_guard.menu_platform_ai、Jdy2GatewayResponseFilter 的标题与图标、jdy2_platform_menu.tail（排在「平台管理」最后）已含这个 key。
 */
export default function bizFlowFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-biz-flow: route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { bizFlowRoutePatches } from '@/views/platform-manage/biz-flow/biz-flow-routes'; // jdy2-biz-flow: route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-biz-flow: route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...bizFlowRoutePatches, // jdy2-biz-flow: route patches\n',
  });
}

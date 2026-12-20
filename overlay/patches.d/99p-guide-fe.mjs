/**
 * 99p-guide-fe.mjs —— 平台教程问答（product/guide）的前端锚点补丁。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)。
 * 只动 vueweb；marker 一律带 `jdy2-guide:` 前缀；只插不改，第二遍「已打过」（幂等）；找不到锚点由 patch() 记失败，整次退出码 1。锚点同 90 / 97。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/platform-manage/sys-guide/guide-routes.ts，合并进 moduleRoutePatches
 *                                （platform-manage_guide-chat「教程问答」、platform-manage_sys-guide「教程资料库」的标题、图标、requiresServerMenu）
 * 引用的新文件（overlay 直接复制）：views/platform-manage/{guide-chat,sys-guide}/**、service/api/ai-guide.ts、service/api/ai-guide-sse.ts。
 * 网关侧：jdy2_guard.menu_platform_ai 与 Jdy2GatewayResponseFilter::PLATFORM_AI_TITLES 已含这 2 个 key。
 */
export default function guideFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-guide: route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { guideRoutePatches } from '@/views/platform-manage/sys-guide/guide-routes'; // jdy2-guide: route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-guide: route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...guideRoutePatches, // jdy2-guide: route patches\n',
  });
}

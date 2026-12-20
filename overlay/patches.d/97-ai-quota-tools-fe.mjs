/**
 * 97-ai-quota-tools-fe.mjs —— 平台后台第三波 Y4（AI 额度与限流 / AI 小工具模板）的前端锚点补丁。
 * 方案 product/admin-plan/A4 C7 / C8；契约 product/24 Y4；交接单 product/admin-handoff/Y4.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)。
 * 只动 vueweb；marker 一律带 `jdy2-admin: Y4` 前缀；只插不改，第二遍「已打过」（幂等）。锚点同 90。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/platform-manage/sys-ai-quota/ai-quota-tools-routes.ts，合并进 moduleRoutePatches
 *                                （2 个页面 platform-manage_sys-ai-{quota,tools} 的中文标题、图标、requiresServerMenu）
 * 引用的新文件（overlay 直接复制）：views/platform-manage/sys-ai-quota/**、views/platform-manage/sys-ai-tools/**、
 *   service/api/ai-content.ts（追加）。
 * 网关侧：Jdy2PlatformRouteGuard（ai-generator/platform-content 要求 platform_admin，规则 ai_content，X4 已有）、
 *   jdy2_guard.menu_platform_ai 追加 2 个 key、Jdy2GatewayResponseFilter::PLATFORM_AI_TITLES 加 2 个标题、分组表 g-ai 追加 2 个 key。
 */
export default function aiQuotaToolsFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: Y4 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { aiQuotaToolsRoutePatches } from '@/views/platform-manage/sys-ai-quota/ai-quota-tools-routes'; // jdy2-admin: Y4 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: Y4 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...aiQuotaToolsRoutePatches, // jdy2-admin: Y4 route patches\n',
  });
}

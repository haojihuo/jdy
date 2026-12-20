/**
 * 90-ai-content-fe.mjs —— 平台后台 X4（AI 内容库：提示词库 / 模式库 / 行业专家）的前端锚点补丁。
 * 方案 product/admin-plan/A4 §2.5、C3；契约 product/23 X4；交接单 product/admin-handoff/X4.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)。
 * 只动 vueweb；marker 一律带 `jdy2-admin: X4` 前缀；只插不改，第二遍「已打过」（幂等）。锚点同 86 / 91。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/platform-manage/sys-ai-prompts/ai-content-routes.ts，合并进 moduleRoutePatches
 *                                （3 个页面 platform-manage_sys-ai-{prompts,patterns,experts} 的中文标题、图标、requiresServerMenu）
 * 引用的新文件（overlay 直接复制）：views/platform-manage/sys-ai-{prompts,patterns,experts}/**、components/admin-review/**、
 *   service/api/ai-content.ts。
 * 网关侧：Jdy2PlatformRouteGuard（ai-generator/platform-content 要求 platform_admin）、jdy2_guard.menu_platform_ai 追加 3 个 key、
 *   分组表 g-ai 追加 3 个 key。
 */
export default function aiContentFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: X4 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { aiContentRoutePatches } from '@/views/platform-manage/sys-ai-prompts/ai-content-routes'; // jdy2-admin: X4 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: X4 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...aiContentRoutePatches, // jdy2-admin: X4 route patches\n',
  });
}

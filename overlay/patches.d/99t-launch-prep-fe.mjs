/**
 * 99t-launch-prep-fe.mjs —— 平台后台「上线准备」页（product/32 C1）的前端锚点补丁。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用；只插不改，第二遍「已打过」（幂等）。锚点与 95-config-changes-fe.mjs 相同，互不冲突。
 * 动了上游哪里：src/router/routes/index.ts +2 行（引入 sys-launch-routes.ts、合并进 moduleRoutePatches）。
 * 新文件（overlay 直接复制）：views/platform-manage/sys-launch/**、service/api/launch.ts、components/billing/billing-online-pay.vue。
 * 网关侧：Jdy2LaunchServiceProvider（由 AiBridgeServiceProvider 带起）、InjectLaunchMenu、分组表 g-system 已登记。
 */
export default function launchPrepFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-launch: C1 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert: "import { launchRoutePatches } from '@/views/platform-manage/sys-launch/sys-launch-routes'; // jdy2-launch: C1 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-launch: C1 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...launchRoutePatches, // jdy2-launch: C1 route patches\n',
  });
}

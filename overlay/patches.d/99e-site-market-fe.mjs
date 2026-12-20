/**
 * 99e-site-market-fe.mjs —— 官网服务商上架与分销 Q5（主题与区块市场 / 分销中心 / 分销报表）的前端锚点补丁。
 * 契约 product/29 §1 Q5；交接单 product/site-handoff/Q5.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；marker 一律带 `jdy2-site: Q5` 前缀；只插不改，第二遍「已打过」（幂等）。锚点同 91 / 92 / 99d（在锚点前 / 后插入，互不冲突）。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +4 行：引入 views/website/theme-market/theme-market-routes.ts、
 *                                views/partner-center/distribution/distribution-routes.ts，合并进 moduleRoutePatches
 *                                （website_theme-market、partner-center_distribution、platform-manage_distribution-report 的中文标题、图标、requiresServerMenu）
 *                                另 +2 行：接 Q3 views/website/delegate/routes.ts 的 siteDelegateRoutePatches（website_delegate、partner-center_site-projects）
 *   src/router/index.ts          +2 行：addRoute 分销落地重定向 /app-market/product/:id → /app-market/detail?code=&dist=
 *                                （views/partner-center/distribution/dist-land-route.ts；Q4 的分销链接格式）
 * 引用的新文件（overlay 直接复制）：views/website/theme-market/**、views/partner-center/distribution/**、
 *   views/platform-manage/distribution-report/**、service/api/{site-market,distribution}.ts。复用 S3 的 preview-frame.vue 与 service/api/website.ts（只读引用）。
 *   不改 locale、不改 shared.ts。
 * 网关侧：Jdy2SiteMarketMenuServiceProvider（由 AiBridgeServiceProvider 带起）+ InjectSiteMarketMenu。
 */
export default function siteMarketFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-site: Q5 route import market',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { themeMarketRoutePatches } from '@/views/website/theme-market/theme-market-routes'; // jdy2-site: Q5 route import market\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-site: Q5 route import distribution',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { distributionRoutePatches } from '@/views/partner-center/distribution/distribution-routes'; // jdy2-site: Q5 route import distribution\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-site: Q5 route import delegate',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert: "import { siteDelegateRoutePatches } from '@/views/website/delegate/routes'; // jdy2-site: Q5 route import delegate\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-site: Q5 Q3 delegate route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...siteDelegateRoutePatches, // jdy2-site: Q5 Q3 delegate route patches\n',
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-site: Q5 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...themeMarketRoutePatches, ...distributionRoutePatches, // jdy2-site: Q5 route patches\n',
  });

  const routerIndex = path.join(vueweb, 'src', 'router/index.ts');
  patch({
    file: routerIndex,
    marker: 'jdy2-site: Q5 dist land import',
    anchor: "import { createRouterGuard } from './guard';",
    insert: "\nimport { distLandRoute } from '@/views/partner-center/distribution/dist-land-route'; // jdy2-site: Q5 dist land import",
  });
  patch({
    file: routerIndex,
    marker: 'jdy2-site: Q5 dist land route',
    anchor: '  routes: createBuiltinVueRoutes(),\n});',
    insert: '\nrouter.addRoute(distLandRoute); // jdy2-site: Q5 dist land route',
  });
}

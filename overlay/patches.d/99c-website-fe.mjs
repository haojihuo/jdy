/**
 * 99c-website-fe.mjs —— 企业官网 S3（企业端「官网」菜单与编辑器）的前端锚点补丁。
 * 契约 product/28 S3；接口 product/site-handoff/S1-接口.md §8；交接单 product/site-handoff/S3.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；marker 一律带 `jdy2-site: S3` 前缀；只插不改，第二遍「已打过」（幂等）。锚点同 91 / 92（在锚点前 / 后插入，互不冲突）。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/website/routes.ts，合并进 moduleRoutePatches
 *                                （website 一级菜单、6 个子页、S4 开通向导 website_wizard 的中文标题 / 图标 / requiresServerMenu / hideInMenu）
 * 引用的新文件（overlay 直接复制）：views/website/{routes.ts,overview,editor,style,content,settings,publish,components/**}、
 *   service/api/website.ts、assets/svg-icon/menu-website.svg。views/website/wizard/** 与 service/api/website-ai.ts 是 S4 的。
 * 网关侧：Jdy2WebsiteMenuServiceProvider（由 AiBridgeServiceProvider 带起）+ InjectWebsiteMenu（f_website + 管理员才下发菜单）。
 */
export default function websiteFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-site: S3 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert: "import { websiteRoutePatches } from '@/views/website/routes'; // jdy2-site: S3 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-site: S3 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...websiteRoutePatches, // jdy2-site: S3 route patches\n',
  });
}

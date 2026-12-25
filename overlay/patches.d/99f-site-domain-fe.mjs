/**
 * 99f-site-domain-fe.mjs —— 官网自有域名 D3 的前端锚点补丁（契约 product/51 §5；交接单 product/sitedom-handoff/D3.md）。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { vueweb, path, patch, … }。
 * 只插不改，第二遍「已打过」（幂等）。锚点同 99c / 99d / 99e，互不冲突。
 *   src/router/routes/index.ts   +2 行：引入 views/website/domain/routes.ts，合并进 moduleRoutePatches（企业端「官网 → 域名」）
 * 引用的新文件（overlay 直接复制）：views/website/domain/**、service/api/website-domain.ts、service/api/site-domain-admin.ts、
 *   views/platform-manage/sys-website/components/site-domain/**（平台端是「企业官网」页里的一个标签，不加路由）。
 * 网关侧：InjectSiteDomainMenu（JDY2_SITE_DOMAIN_MENU=true 才下发「域名」菜单）。
 */
export default function siteDomainFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;
  const file = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file,
    marker: 'jdy2-site: D3 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert: "import { siteDomainRoutePatches } from '@/views/website/domain/routes'; // jdy2-site: D3 route import\n",
  });
  patch({
    file,
    marker: 'jdy2-site: D3 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...siteDomainRoutePatches, // jdy2-site: D3 route patches\n',
  });
}

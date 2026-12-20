/**
 * 99b-site-gateway.mjs —— 企业官网 S1（契约 product/28 S1；接口 product/site-handoff/S1-接口.md §9；交接单 product/site-handoff/S1.md）。
 * 由 overlay/patch-upstream.mjs 的分文件加载器加载。marker 一律带 `jdy2-s1:`；只加行，第二遍全部「已打过」（幂等）。
 *
 * 动了上游哪里：
 *   newcube/backend/bootstrap/providers.php   +1 行：注册网关 App\Providers\WebsiteBridgeServiceProvider
 *                                               （/api/v1/website/* 与 /api/v1/website-admin/* 转发 site-service）
 * 其余全是新文件（overlay 直接复制）：WebsiteBridgeServiceProvider、WebsiteBridgeController、config/jdy2_website.php、
 *   tests/Feature/Jdy2WebsiteGatewayTest.php；守卫规则 website_admin 在 overlay 的 Jdy2PlatformRouteGuard.php（只加行）。
 * 锚点：providers.php 用和其它包同一行（插在后面），不依赖别的补丁插进来的文本。
 */
export default function siteGatewayPatches({ newcube, path, patch }) {
  if (!newcube) return;
  patch({
    file: path.join(newcube, 'backend', 'bootstrap/providers.php'),
    marker: 'jdy2-s1: website bridge',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\WebsiteBridgeServiceProvider::class, // jdy2-s1: website bridge',
  });
}

/**
 * 79-market-fe.mjs —— 应用市场 MF1 包（企业端前端）对上游 vueweb 的锚点补丁。契约：product/15 §8 MF1 行、§10。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；失败只通过 patch 记账，这里不 exit。marker 一律带 `jdy2-market: MF1` 前缀；第二遍全部「已打过」（幂等）。
 * 排在 77 / 78（合作伙伴 J / F）之后：路由补丁追加在数组末尾，应用市场的 partner-center_market-* 条目不和 J 的条目重名。
 *
 * 清单（都在 vueweb/src 下）：
 *   router/routes/index.ts                       合并 components/market/market-routes.ts（应用市场全部页面的 meta，含 MF2 的伙伴端 / 平台端页面）
 *   layouts/base-layout/index.vue                运行时授权横幅 <MarketLicenseBanner />（宽限期 / 只读 / 冻结；装全局闸门拦截器），放在订阅只读横幅之后
 *   views/home/index.vue                         工作台「应用市场推荐」卡片 <MarketHomeCard />，放在「AI 洞察」那一行之前
 *   views/home/modules/hero-launch.vue           AI 生成输入框下方「应用市场已有 N 个现成应用」提示（M1 §6.3 第 4 条：先看现成的）
 *   （原来还有「新建系统」弹框 views/ai-system/components/create-dialog.vue：2026-12-15 弹框取消，提示改由 views/ai-studio/index.vue 直接引用）
 *   views/basic-settings/cube-system/system-config/list.vue  「新建系统」旁加「从应用市场安装」（市场菜单没下发时不显示）
 * 引用的新文件（overlay 直接复制）：components/market/**、service/api/market.ts、typings/market.d.ts、views/app-market/**
 * 不改 locale 文件（i18nKey: null）；不碰 MF2 / WK / AG 的文件（views/ai-studio 只读引用）。
 */

export default function marketFePatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const src = (rel) => path.join(vueweb, 'src', rel);
  const L = (...lines) => lines.join('\n');

  // ---------- 1. 路由 meta ----------
  const routesIndex = src('router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-market: MF1 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert: "import { marketRoutePatches } from '@/components/market/market-routes'; // jdy2-market: MF1 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-market: MF1 route patches',
    anchor: '  ...userCenterRoutePatches,\n',
    insert: '  ...marketRoutePatches, // jdy2-market: MF1 route patches\n',
  });

  // ---------- 2. 运行时授权横幅 ----------
  const baseLayout = src('layouts/base-layout/index.vue');
  patch({
    file: baseLayout,
    marker: 'jdy2-market: MF1 layout import',
    anchor: "import SubscriptionReadonlyBanner from '../modules/subscription-readonly-banner.vue';",
    insert: "\nimport MarketLicenseBanner from '@/components/market/market-license-banner.vue'; // jdy2-market: MF1 layout import",
  });
  patch({
    file: baseLayout,
    marker: 'jdy2-market: MF1 layout banner',
    anchor: '    <SubscriptionReadonlyBanner />\n',
    insert: L('    <!-- jdy2-market: MF1 layout banner —— 市场应用授权受限（宽限 / 只读 / 冻结）横幅；没有受限应用时不渲染 -->', '    <MarketLicenseBanner />', ''),
  });

  // ---------- 3. 工作台推荐卡片 ----------
  const home = src('views/home/index.vue');
  patch({
    file: home,
    marker: 'jdy2-market: MF1 home import',
    anchor: "import HeroLaunch from './modules/hero-launch.vue';",
    insert: "\nimport MarketHomeCard from '@/components/market/market-home-card.vue'; // jdy2-market: MF1 home import",
  });
  patch({
    file: home,
    marker: 'jdy2-market: MF1 home card',
    anchor: '    <div class="home__split">\n      <InsightEntry\n',
    before: true,
    insert: L('    <!-- jdy2-market: MF1 home card —— 应用市场推荐（按已装系统 / 行业；市场没开或没有推荐时不渲染） -->', '    <MarketHomeCard />', ''),
  });

  // ---------- 4. AI 生成入口：先看看市场里有没有现成的 ----------
  const hero = src('views/home/modules/hero-launch.vue');
  patch({
    file: hero,
    marker: 'jdy2-market: MF1 hero import',
    anchor: "import { INDUSTRY_GROUPS } from '@/views/ai-studio/industry-templates';",
    insert: "\nimport MarketAiHint from '@/components/market/market-ai-hint.vue'; // jdy2-market: MF1 hero import",
  });
  patch({
    file: hero,
    marker: 'jdy2-market: MF1 hero hint',
    anchor: '      <div class="hero__tags">',
    before: true,
    insert: L('      <!-- jdy2-market: MF1 hero hint —— 输入需求时提示「应用市场已有 N 个现成应用」 -->', '      <MarketAiHint :text="intent" />', ''),
  });

  // ---------- 5. 系统列表「从应用市场安装」 ----------
  const sysList = src('views/basic-settings/cube-system/system-config/list.vue');
  patch({
    file: sysList,
    marker: 'jdy2-market: MF1 system-list import',
    anchor: "import { useSystemConfigListStore } from '@/store/modules/system-config-list';",
    insert: "\nimport MarketInstallEntry from '@/components/market/market-install-entry.vue'; // jdy2-market: MF1 system-list import",
  });
  patch({
    file: sysList,
    marker: 'jdy2-market: MF1 system-list entry',
    anchor: '          <ElButton type="primary" class="shrink-0" @click="emit(\'create\')">',
    before: true,
    insert: L('          <!-- jdy2-market: MF1 system-list entry —— 市场菜单没下发时不渲染 -->', '          <MarketInstallEntry />', ''),
  });
}

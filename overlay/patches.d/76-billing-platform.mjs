/**
 * 套餐钱包 · F 包（平台端费用页面）对上游 vueweb 的锚点补丁。
 * 由 overlay/patch-upstream.mjs 的分文件加载器执行；契约见 product/10-套餐钱包研发契约.md §7 F 行。
 *
 * 新页面（整文件新增，apply-overlay.sh 用 rsync 叠上去；elegant 构建时按目录自动生成路由）：
 *   src/views/platform-manage/billing-plans/index.vue      → routeKey platform-manage_billing-plans      套餐与价格
 *   src/views/platform-manage/billing-meters/index.vue     → routeKey platform-manage_billing-meters     计量项
 *   src/views/platform-manage/billing-companies/index.vue  → routeKey platform-manage_billing-companies  企业费用
 *   src/views/platform-manage/billing-finance/index.vue    → routeKey platform-manage_billing-finance    财务审核
 *   src/views/platform-manage/billing-reports/index.vue    → routeKey platform-manage_billing-reports    报表与对账
 *   （各目录下的 components/** 被 elegant 的 pageExcludePatterns 排除，不会变成路由）
 *
 * 动了上游哪里：
 *   src/views/platform-manage/routes.ts   +5 条 meta：图标、requiresServerMenu（菜单由网关 D 包只对平台管理员下发，
 *                                         没下发的人直接输地址也进不来，和同目录其它平台页一致）
 *   src/locales/langs/zh-cn.ts、en-us.ts  +5 个路由标题：和同目录其它平台页一样走 i18nKey `route.<routeKey>`；
 *                                         route 是 Record<I18nRouteKey, string>，不补这 5 个键 vue-tsc 会多报缺键
 *
 * 约定：marker 统一带 `jdy2-billing: F` 前缀；锚点只选干净上游里的原文；只插不改。
 */
export default function billingPlatformPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;
  const src = (...p) => path.join(vueweb, 'src', ...p);

  // 路由 meta：插在数组最后一项之后（`];` 之前）。不设 order：同级平台页都没设，按 elegant 生成顺序（目录名字母序）排在一起。
  patch({
    file: src('views/platform-manage/routes.ts'),
    marker: 'jdy2-billing: F route meta',
    anchor: '];\n\nexport default platformManageRoutePatches;',
    before: true,
    insert:
      '  // jdy2-billing: F route meta —— 平台端费用页面（套餐钱包契约 §7 F），菜单由网关只对平台管理员下发\n' +
      "  {\n    name: 'platform-manage_billing-plans',\n    meta: { localIcon: 'menu-package-config', requiresServerMenu: true },\n  },\n" +
      "  {\n    name: 'platform-manage_billing-meters',\n    meta: { localIcon: 'menu-system-manage', requiresServerMenu: true },\n  },\n" +
      "  {\n    name: 'platform-manage_billing-companies',\n    meta: { localIcon: 'menu-customer-manage', requiresServerMenu: true },\n  },\n" +
      "  {\n    name: 'platform-manage_billing-finance',\n    meta: { localIcon: 'menu-enterprise-audit', requiresServerMenu: true },\n  },\n" +
      "  {\n    name: 'platform-manage_billing-reports',\n    meta: { localIcon: 'menu-data-factory', requiresServerMenu: true },\n  },\n",
  });

  // 路由标题
  patch({
    file: src('locales/langs/zh-cn.ts'),
    marker: 'jdy2-billing: F route titles',
    anchor: "    'platform-manage_push-message-manage': '推送消息管理',\n",
    insert:
      '    // jdy2-billing: F route titles\n' +
      "    'platform-manage_billing-plans': '套餐与价格',\n" +
      "    'platform-manage_billing-meters': '计量项',\n" +
      "    'platform-manage_billing-companies': '企业费用',\n" +
      "    'platform-manage_billing-finance': '财务审核',\n" +
      "    'platform-manage_billing-reports': '报表与对账',\n",
  });
  patch({
    file: src('locales/langs/en-us.ts'),
    marker: 'jdy2-billing: F route titles',
    anchor: "    'platform-manage_push-message-manage': 'Push Message Management',\n",
    insert:
      '    // jdy2-billing: F route titles\n' +
      "    'platform-manage_billing-plans': 'Plans & Pricing',\n" +
      "    'platform-manage_billing-meters': 'Meters',\n" +
      "    'platform-manage_billing-companies': 'Company Billing',\n" +
      "    'platform-manage_billing-finance': 'Finance Review',\n" +
      "    'platform-manage_billing-reports': 'Billing Reports',\n",
  });
}

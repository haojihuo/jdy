/**
 * 77-partner-entry.mjs —— 合作伙伴体系 J 包（伙伴中心与平台配置前端）的锚点补丁。契约：product/13-合作伙伴研发契约.md §8、§9 J 行。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；失败只通过 patch 记账，这里不 exit。marker 一律带 `jdy2-partner: J` 前缀；只插不改，第二遍「已打过」（幂等）。
 *
 * 清单（都在 vueweb/src 下）：
 *   —— 上游文件 ——
 *   router/routes/index.ts            引入 components/partner/partner-routes.ts，合并进 moduleRoutePatches
 *                                     （全部伙伴页面的标题、图标、requiresServerMenu；views/partner-center、service-provider 的模块级
 *                                      routes.ts 不在任何包的白名单里，所以集中在 J 的共享组件目录）
 *   layouts/modules/global-header/components/user-avatar.vue
 *                                     头像下拉：是伙伴 → 「合作伙伴中心」；企业超管、非平台企业、还不是伙伴 → 「成为合作伙伴」。
 *                                     放在 75 的「费用中心」之后（同一锚点 before 插入，75 先打所以排在它后面）
 *   —— 别的包的 overlay 文件 ——
 *   views/home/index.vue              首页审批卡片下面插「成为合作伙伴 / 伙伴状态」卡片（PartnerHomeCard 自己取数，不相干的人不渲染）
 * 引用的新文件（overlay 直接复制）：components/partner/**、service/api/partner-core.ts、typings/partner-core.d.ts、
 *   views/partner-center/{overview,memberships,wallets,team}/**、views/platform-manage/partner-{roles,plans,wallet-types,list,reports}/**
 */

export default function partnerEntryPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const src = (rel) => path.join(vueweb, 'src', rel);
  const L = (...lines) => lines.join('\n');

  // ---------- 1. 路由 meta ----------
  const routesIndex = src('router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-partner: J route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert: "import { partnerRoutePatches } from '@/components/partner/partner-routes'; // jdy2-partner: J route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-partner: J route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...partnerRoutePatches, // jdy2-partner: J route patches\n',
  });

  // ---------- 2. 头像下拉 ----------
  const avatar = src('layouts/modules/global-header/components/user-avatar.vue');
  patch({
    file: avatar,
    marker: 'jdy2-partner: J avatar import',
    anchor: "import { useAuthStore } from '@/store/modules/auth';",
    insert: "\nimport { usePartnerEntry } from '@/components/partner/use-partner-entry'; // jdy2-partner: J avatar import",
  });
  patch({
    file: avatar,
    marker: 'jdy2-partner: J avatar state',
    anchor: 'const { SvgIconVNode } = useSvgIcon();\n',
    insert: L(
      '',
      '// jdy2-partner: J avatar state —— 入口状态读 /api/v1/partner/me（60 秒缓存，和首页卡片共用一次请求）；',
      '// partner-service 不可用时两项都不出（fail closed）',
      'const partnerEntry = usePartnerEntry();',
      'watch(',
      '  () => [authStore.isLogin, authStore.userInfo.companyId],',
      '  () => {',
      '    if (authStore.isLogin) partnerEntry.load();',
      '  },',
      '  { immediate: true },',
      ');',
      '',
    ),
  });
  patch({
    file: avatar,
    marker: 'jdy2-partner: J avatar entry',
    anchor: L('  opts.push(', '    {', "      label: $t('common.changePassword'),"),
    before: true,
    insert: L(
      '  // jdy2-partner: J avatar entry —— 12 §1、P6 B.2.1：伙伴 → 合作伙伴中心；超管且还不是伙伴（非平台企业）→ 成为合作伙伴',
      '  if (partnerEntry.canEnterCenter.value) {',
      '    opts.push({',
      "      label: '合作伙伴中心',",
      "      key: 'partner-center_overview' as DropdownKey,",
      "      icon: SvgIconVNode({ localIcon: 'menu-product-listing', fontSize: 18 }),",
      '    });',
      '  } else if (partnerEntry.canApply.value) {',
      '    opts.push({',
      "      label: '成为合作伙伴',",
      "      key: 'partner-join' as DropdownKey,",
      "      icon: SvgIconVNode({ localIcon: 'menu-product-listing', fontSize: 18 }),",
      '    });',
      '  }',
      '',
      '',
    ),
  });

  // ---------- 3. 首页卡片（home/index.vue 是 overlay 文件） ----------
  const home = src('views/home/index.vue');
  patch({
    file: home,
    marker: 'jdy2-partner: J home import',
    anchor: "import ApprovalApps from './modules/approval-apps.vue';",
    insert: "\nimport PartnerHomeCard from '@/components/partner/partner-home-card.vue'; // jdy2-partner: J home import",
  });
  patch({
    file: home,
    marker: 'jdy2-partner: J home card',
    anchor: '    <ApprovalApps :todo-count="approvalCounts.todo" :counts="approvalCounts" />\n',
    insert: L(
      '',
      '    <!-- jdy2-partner: J home card —— 成为合作伙伴 / 伙伴状态（不相干的人不渲染） -->',
      '    <PartnerHomeCard />',
      '',
    ),
  });
}

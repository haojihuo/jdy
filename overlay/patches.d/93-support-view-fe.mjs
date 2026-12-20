/**
 * 93-support-view-fe.mjs —— 平台后台 Y3（只读代查看）的前端锚点补丁。契约 product/24 Y3；交接单 product/admin-handoff/Y3.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；marker 一律带 `jdy2-admin: Y3` 前缀；第二遍全部「已打过」（幂等）。**必须排在 78（委托）之后**：
 * 存储层、启动、401、退出、水印、横幅、头像下拉都套在委托那一层的外面 / 前面（代查看标签页里委托逻辑一律不生效）。
 *
 * 代查看模式 = 本标签页 sessionStorage 里有 jdy2_support_session（support-enter 页把进入码交给 support-boot，换到只读 token 后写入）。
 *
 * 清单（vueweb/src 下）：
 *   utils/storage.ts                 localStg 在委托包装外面再包 jdy2SupportAwareStorage：代查看标签页读写转 sessionStorage（前缀 <prefix>sv_），
 *                                    token / refreshToken 只放内存；员工本人 localStorage 登录态一个字节不碰
 *   main.ts                          启动前先 bootSupportSession()（换 / 恢复只读 token），再走委托启动、setupApp
 *   service/request/shared.ts        handleHttpUnauthorized：代查看标签页 401 → 结束代查看（落到 support-enter 已结束页）
 *   store/modules/auth/index.ts      logout：代查看标签页 = 结束代查看
 *   App.vue                          代查看全屏红色水印（员工名 + 会话号 + 只读 + 时间）；挂 <SupportViewShell />（全屏页浮动红条 + 页面拦截）
 *   layouts/base-layout/index.vue    顶部红色横幅 <SupportViewBanner />（剩余时间、结束代查看），排在委托横幅之前
 *   layouts/modules/global-header/components/user-avatar.vue  代查看下拉只留「结束代查看」
 *   router/routes/index.ts           合并 components/support-view/support-routes.ts（support-enter 设为 constant；两页中文标题 / requiresServerMenu）
 *   router/routes/patch.ts           BLANK_LAYOUT_ROUTE_NAMES 加 support-enter
 * 引用的新文件（overlay 直接复制）：components/support-view/**、service/api/support-view.ts、views/support-enter/**、
 *   views/platform-manage/support-view/**、views/org-security/support-grants/**
 * 网关侧：Jdy2SupportViewServiceProvider（AiBridgeServiceProvider 带起）、Jdy2SupportViewGuard、InjectSupportViewMenu；分组表 g-customer 已登记。
 */
export default function supportViewFrontendPatches(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;

  const src = (rel) => path.join(vueweb, 'src', rel);
  const L = (...lines) => lines.join('\n');

  // ---------- 1. 存储层 ----------
  const storage = src('utils/storage.ts');
  patch({
    file: storage,
    marker: 'jdy2-admin: Y3 storage import',
    anchor: "import { createLocalforage, createStorage } from '@sa/utils';",
    insert: "\nimport { jdy2SupportAwareStorage } from '@/components/support-view/support-session'; // jdy2-admin: Y3 storage import",
  });
  patchReplaceAll({
    file: storage,
    marker: 'jdy2-admin: Y3 storage wrap',
    search: L(
      'export const localStg = jdy2DelegateAwareStorage(',
      "  createStorage<StorageType.Local>('local', storagePrefix),",
      "  createStorage<StorageType.Local>('session', `${storagePrefix}dlg_`),",
      '  storagePrefix,',
      ');',
    ),
    replacement: L(
      '// jdy2-admin: Y3 storage wrap —— 代查看标签页（sessionStorage 有代查看标记）读写转 sessionStorage / 内存，套在委托那一层外面',
      'export const localStg = jdy2SupportAwareStorage(',
      '  jdy2DelegateAwareStorage(',
      "    createStorage<StorageType.Local>('local', storagePrefix),",
      "    createStorage<StorageType.Local>('session', `${storagePrefix}dlg_`),",
      '    storagePrefix,',
      '  ),',
      "  createStorage<StorageType.Local>('session', `${storagePrefix}sv_`),",
      '  storagePrefix,',
      ');',
    ),
    expect: 1,
  });

  // ---------- 2. 启动 ----------
  const main = src('main.ts');
  patch({
    file: main,
    marker: 'jdy2-admin: Y3 boot import',
    anchor: "import { bootDelegateSession } from '@/components/delegation/delegate-boot';",
    insert: "\nimport { bootSupportSession } from '@/components/support-view/support-boot'; // jdy2-admin: Y3 boot import",
  });
  patchReplaceAll({
    file: main,
    marker: 'jdy2-admin: Y3 boot before setup',
    search: 'bootDelegateSession().finally(() => setupApp());',
    replacement: L(
      '// jdy2-admin: Y3 boot before setup —— 代查看标签页先换 / 恢复只读 token（只放内存），非代查看标签页立即返回',
      'bootSupportSession()',
      '  .then(() => bootDelegateSession())',
      '  .finally(() => setupApp());',
    ),
    expect: 1,
  });

  // ---------- 3. 401 ----------
  const shared = src('service/request/shared.ts');
  patch({
    file: shared,
    marker: 'jdy2-admin: Y3 shared import',
    anchor: "import type { RequestInstanceState } from './type';",
    insert: "\nimport { handleSupportUnauthorized } from '@/components/support-view/support-runtime'; // jdy2-admin: Y3 shared import",
  });
  patch({
    file: shared,
    marker: 'jdy2-admin: Y3 support 401',
    anchor: '  if (handleDelegateUnauthorized()) return;\n',
    before: true,
    insert: L(
      '  // jdy2-admin: Y3 support 401 —— 只读会话到期 / 被撤销 / 已结束：只清本标签页，落到「代查看已结束」页；员工本人登录态不动',
      '  if (handleSupportUnauthorized()) return;',
      '',
    ),
  });

  // ---------- 4. 退出登录 = 结束代查看 ----------
  const auth = src('store/modules/auth/index.ts');
  patch({
    file: auth,
    marker: 'jdy2-admin: Y3 auth import',
    anchor: "import { clearAuthStorage, getToken } from './shared';",
    insert: L(
      '',
      "import { exitSupportView } from '@/components/support-view/support-runtime'; // jdy2-admin: Y3 auth import",
      "import { isSupportMode } from '@/components/support-view/support-session';",
    ),
  });
  patch({
    file: auth,
    marker: 'jdy2-admin: Y3 support logout',
    anchor: '  async function logout() {\n',
    insert: L(
      '    // jdy2-admin: Y3 support logout —— 代查看标签页里「退出登录」= 结束代查看（只读 token 立即失效），不碰员工本人的登录',
      '    if (isSupportMode()) {',
      '      await exitSupportView(false);',
      '      return;',
      '    }',
      '',
    ),
  });

  // ---------- 5. App.vue：水印、外壳 ----------
  const app = src('App.vue');
  patch({
    file: app,
    marker: 'jdy2-admin: Y3 app import',
    anchor: "import { UILocales } from './locales/ui';",
    insert: L(
      '',
      "import SupportViewShell from '@/components/support-view/support-shell.vue'; // jdy2-admin: Y3 app import",
      "import { supportClock, supportWatermarkProps } from '@/components/support-view/support-runtime';",
    ),
  });
  patch({
    file: app,
    marker: 'jdy2-admin: Y3 support watermark',
    anchor: 'const watermarkProps = computed<WatermarkProps>(() => {\n',
    insert: L(
      '  // jdy2-admin: Y3 support watermark —— 代查看全屏红色水印（员工名 + 会话号 + 只读 + 时间），不受主题水印开关影响',
      '  const supportWm = supportWatermarkProps(new Date(supportClock.value));',
      '  if (supportWm) return supportWm;',
      '',
    ),
  });
  patch({
    file: app,
    marker: 'jdy2-admin: Y3 app shell',
    anchor: '        <RouterView class="bg-layout" />\n',
    insert: L('        <!-- jdy2-admin: Y3 app shell —— 代查看：全屏页浮动红条 + 页面拦截；非代查看不渲染 -->', '        <SupportViewShell />', ''),
  });

  // ---------- 6. 顶部横幅 ----------
  const baseLayout = src('layouts/base-layout/index.vue');
  patch({
    file: baseLayout,
    marker: 'jdy2-admin: Y3 layout import',
    anchor: "import SubscriptionReadonlyBanner from '../modules/subscription-readonly-banner.vue';",
    insert: "\nimport SupportViewBanner from '@/components/support-view/support-banner.vue'; // jdy2-admin: Y3 layout import",
  });
  patch({
    file: baseLayout,
    marker: 'jdy2-admin: Y3 layout banner',
    anchor: '    <SubscriptionReadonlyBanner />\n',
    before: true,
    insert: L('    <!-- jdy2-admin: Y3 layout banner —— 代查看红色横幅（剩余时间、结束代查看），非代查看不渲染 -->', '    <SupportViewBanner />', ''),
  });

  // ---------- 7. 头像下拉 ----------
  const avatar = src('layouts/modules/global-header/components/user-avatar.vue');
  patch({
    file: avatar,
    marker: 'jdy2-admin: Y3 avatar import',
    anchor: "import { $t } from '@/locales';",
    insert: L(
      '',
      "import { isSupportMode } from '@/components/support-view/support-session'; // jdy2-admin: Y3 avatar import",
      "import { exitSupportView } from '@/components/support-view/support-runtime';",
    ),
  });
  patch({
    file: avatar,
    marker: 'jdy2-admin: Y3 avatar options',
    anchor: 'const options = computed(() => {\n',
    insert: L(
      '  // jdy2-admin: Y3 avatar options —— 代查看只留「结束代查看」',
      '  if (isSupportMode()) {',
      "    return [{ label: '结束代查看', key: 'logout', icon: SvgIconVNode({ localIcon: 'user-logout', fontSize: 18 }) }] as DropdownOption[];",
      '  }',
      '',
    ),
  });
  patch({
    file: avatar,
    marker: 'jdy2-admin: Y3 avatar logout',
    anchor: 'function logout() {\n',
    insert: L('  // jdy2-admin: Y3 avatar logout', '  if (isSupportMode()) {', '    exitSupportView();', '    return;', '  }', ''),
  });

  // ---------- 8. 路由 ----------
  const routesIndex = src('router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: Y3 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert: "import { supportViewRoutePatches } from '@/components/support-view/support-routes'; // jdy2-admin: Y3 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: Y3 route patches',
    anchor: '  ...delegationRoutePatches, // jdy2-partner-F: route patches\n',
    insert: '  ...supportViewRoutePatches, // jdy2-admin: Y3 route patches\n',
  });
  patch({
    file: src('router/routes/patch.ts'),
    marker: 'jdy2-admin: Y3 blank layout',
    anchor: "  'delegate-enter', // jdy2-partner-F: blank layout\n",
    insert: "  'support-enter', // jdy2-admin: Y3 blank layout\n",
  });
}

/**
 * 78-partner-delegation-fe.mjs —— 合作伙伴 F 包（委托）前端对上游 vueweb 的锚点补丁。契约：product/13 §8 F 行、P5 §2。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；失败只通过 patch / patchReplaceAll 记账，这里不 exit。marker 一律带 `jdy2-partner-F:` 前缀；第二遍全部「已打过」（幂等）。
 * 排在 77（J 包）之后：路由补丁要排在 J 的 partnerRoutePatches 后面（同名以后者为准），头像下拉与 J 的插入点互不重叠。
 *
 * 委托模式 = 本标签页 sessionStorage 里有 jdy2_delegate_session（delegate-enter 页换到委托 token 后写入）。
 *
 * 清单（都在 vueweb/src 下）：
 *   utils/storage.ts                  localStg 包一层 jdy2DelegateAwareStorage：委托模式下读写全部转到 sessionStorage（前缀 <prefix>dlg_），
 *                                     token / refreshToken / companyId / lastLoginUserId / globalTabs 不回退读 localStorage。
 *                                     这一处同时覆盖了请求层 getAuthorization / getToken 和 P5 §2 第 5 条列的直读 localStg.get('token') 的地方
 *                                     （router/guard/route.ts 两处、store/modules/route、hardsys store、report-view、org-picker-data），
 *                                     也保证委托标签页里任何 localStg.set / remove / clear 都碰不到伙伴本人的登录态。
 *   service/request/shared.ts         handleHttpUnauthorized：确认是会话失效后，委托模式只清 sessionStorage 并落到「委托已结束」页，
 *                                     不走 resetStore（那会清登录态、跳登录页）。
 *   store/modules/auth/index.ts       logout：委托模式 = 退出委托（吊销委托 token、清 sessionStorage、关标签页）。
 *   App.vue                           装 423 DESIGN_LOCKED_BY_DELEGATION 统一提示（默认 axios 实例，只认这一个码）；
 *                                     委托模式全屏水印（伙伴名 + 员工名 + 手机尾号 + 时间）覆盖主题水印；挂 <DelegationShell />（浮动条 + 页面拦截）。
 *   layouts/base-layout/index.vue     顶部横幅 <DelegationBanner />（生产红 / 沙箱橙、剩余时间、退出委托），放在订阅只读横幅之前。
 *   layouts/modules/global-header/components/user-avatar.vue
 *                                     委托模式下拉只留「退出委托」（个人中心、企业认证、费用中心、改密、伙伴中心都属于伙伴本人，不给委托身份）。
 *   router/routes/index.ts            合并 components/delegation/delegation-routes.ts（delegate-enter 设为 constant）。
 *   router/routes/patch.ts            BLANK_LAYOUT_ROUTE_NAMES 加 delegate-enter。
 *   —— 第二批 W4（F §5 第 22 条），marker 前缀 `jdy2-partner-W4:` ——
 *   main.ts                           第一个 import 换成 components/delegation/delegate-boot（加载即包 axios.create，所有实例都有 423 提示）；
 *                                     setupApp() 改为等 bootDelegateSession() 跑完（委托 token 只在内存，刷新后用一次性进入码恢复）。
 *   utils/storage.ts                  localforage 包一层 jdy2DelegateAwareForage：委托标签页的键加 dlg_<委托单 id>_ 前缀，互不串。
 * 引用的新文件（overlay 直接复制）：components/delegation/**、service/api/partner-delegation.ts、typings/partner-delegation.d.ts、
 *   views/service-provider/delegations/**、views/partner-center/delegations/**、views/platform-manage/partner-delegations/**、views/delegate-enter/**
 * 页面标题 / 图标 / requiresServerMenu 由 J 包 components/partner/partner-routes.ts 给，这里不重复；locale 文件不动（i18nKey: null）。
 */

export default function partnerDelegationFePatches(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;

  const src = (rel) => path.join(vueweb, 'src', rel);
  const L = (...lines) => lines.join('\n');

  // ---------- 1. 存储层：委托模式读写 sessionStorage ----------
  const storage = src('utils/storage.ts');
  patch({
    file: storage,
    marker: 'jdy2-partner-F: storage import',
    anchor: "import { createLocalforage, createStorage } from '@sa/utils';",
    insert: "\nimport { jdy2DelegateAwareStorage } from '@/components/delegation/delegate-session'; // jdy2-partner-F: storage import",
  });
  patchReplaceAll({
    file: storage,
    marker: 'jdy2-partner-F: storage wrap',
    search: "export const localStg = createStorage<StorageType.Local>('local', storagePrefix);",
    replacement: L(
      '// jdy2-partner-F: storage wrap —— 委托标签页（sessionStorage 有委托标记）读写转到 sessionStorage，伙伴本人的 localStorage 登录态不被读到、也不被改到',
      'export const localStg = jdy2DelegateAwareStorage(',
      "  createStorage<StorageType.Local>('local', storagePrefix),",
      "  createStorage<StorageType.Local>('session', `${storagePrefix}dlg_`),",
      '  storagePrefix,',
      ');',
    ),
    expect: 1,
  });

  // W4：localforage 按委托会话隔离
  patch({
    file: storage,
    marker: 'jdy2-partner-W4: forage import',
    anchor: "import { createLocalforage, createStorage } from '@sa/utils';",
    insert: "\nimport { jdy2DelegateAwareForage } from '@/components/delegation/delegate-session'; // jdy2-partner-W4: forage import",
  });
  patchReplaceAll({
    file: storage,
    marker: 'jdy2-partner-W4: forage wrap',
    search: "export const localforage = createLocalforage<StorageType.Local>('local');",
    replacement: L(
      '// jdy2-partner-W4: forage wrap —— 委托标签页里的键加 dlg_<委托单 id>_ 前缀，读写删清只碰本委托那一份；非委托模式行为不变',
      "export const localforage = jdy2DelegateAwareForage(createLocalforage<StorageType.Local>('local'));",
    ),
    expect: 1,
  });

  // ---------- 1b. 启动：委托 token 只在内存，刷新后先恢复再起应用（W4） ----------
  const main = src('main.ts');
  patch({
    file: main,
    marker: 'jdy2-partner-W4: delegate boot import',
    anchor: "import { createApp } from 'vue';",
    before: true,
    insert: L(
      '// jdy2-partner-W4: delegate boot import —— 必须是第一个 import：一加载就包 axios.create（早于任何模块级实例），并负责委托标签页的 token 恢复',
      "import { bootDelegateSession } from '@/components/delegation/delegate-boot';",
      '',
    ),
  });
  patchReplaceAll({
    file: main,
    marker: 'jdy2-partner-W4: boot before setup',
    search: '\nsetupApp();\n',
    replacement: L(
      '',
      '// jdy2-partner-W4: boot before setup —— 委托标签页先把内存里的委托 token 准备好（新进入 / 刷新恢复），非委托标签页立即返回',
      'bootDelegateSession().finally(() => setupApp());',
      '',
    ),
    expect: 1,
  });

  // ---------- 2. 请求层 401 ----------
  const shared = src('service/request/shared.ts');
  patch({
    file: shared,
    marker: 'jdy2-partner-F: shared import',
    anchor: "import type { RequestInstanceState } from './type';",
    insert: "\nimport { handleDelegateUnauthorized } from '@/components/delegation/delegate-runtime'; // jdy2-partner-F: shared import",
  });
  patch({
    file: shared,
    marker: 'jdy2-partner-F: delegate 401',
    anchor: L(
      'export async function handleHttpUnauthorized(error?: unknown): Promise<void> {',
      '  if (error !== undefined && !isSessionExpiredHttpError(error)) return;',
      '',
    ),
    insert: L(
      '  // jdy2-partner-F: delegate 401 —— 委托 token 到期 / 被收回：只清本标签页 sessionStorage，落到「委托已结束」页；伙伴本人登录态不动',
      '  if (handleDelegateUnauthorized()) return;',
      '',
    ),
  });

  // ---------- 3. 退出登录 = 退出委托 ----------
  const auth = src('store/modules/auth/index.ts');
  patch({
    file: auth,
    marker: 'jdy2-partner-F: auth import',
    anchor: "import { clearAuthStorage, getToken } from './shared';",
    insert: L(
      '',
      "import { exitDelegation } from '@/components/delegation/delegate-runtime'; // jdy2-partner-F: auth import",
      "import { isDelegateMode } from '@/components/delegation/delegate-session';",
    ),
  });
  patch({
    file: auth,
    marker: 'jdy2-partner-F: delegate logout',
    anchor: '  async function logout() {\n',
    insert: L(
      '    // jdy2-partner-F: delegate logout —— 委托标签页里「退出登录」只退出委托（吊销委托 token、清 sessionStorage），不碰伙伴本人的登录',
      '    if (isDelegateMode()) {',
      '      await exitDelegation(false);',
      '      return;',
      '    }',
      '',
    ),
  });

  // ---------- 4. App.vue：423 提示、水印、外壳 ----------
  const app = src('App.vue');
  patch({
    file: app,
    marker: 'jdy2-partner-F: app import',
    anchor: "import { UILocales } from './locales/ui';",
    insert: L(
      '',
      "import DelegationShell from '@/components/delegation/delegation-shell.vue'; // jdy2-partner-F: app import",
      "import { delegateWatermarkProps, installDelegationAxiosGuard } from '@/components/delegation/delegate-runtime';",
      "import { delegateClock } from '@/components/delegation/delegate-state';",
    ),
  });
  patch({
    file: app,
    marker: 'jdy2-partner-F: lock guard',
    anchor: "defineOptions({ name: 'App' });\n",
    insert: L(
      '',
      '// jdy2-partner-F: lock guard —— 设计锁 423 DESIGN_LOCKED_BY_DELEGATION 统一提示（只认这个码，其他错误原样往下传）',
      'installDelegationAxiosGuard();',
      '',
    ),
  });
  patch({
    file: app,
    marker: 'jdy2-partner-F: delegate watermark',
    anchor: 'const watermarkProps = computed<WatermarkProps>(() => {\n',
    insert: L(
      '  // jdy2-partner-F: delegate watermark —— 委托模式强制水印（伙伴名 + 员工名 + 手机尾号 + 时间），不受主题水印开关影响',
      '  const delegateWm = delegateWatermarkProps(new Date(delegateClock.value));',
      '  if (delegateWm) return delegateWm;',
      '',
    ),
  });
  patch({
    file: app,
    marker: 'jdy2-partner-F: app shell',
    anchor: '        <RouterView class="bg-layout" />\n',
    insert: L(
      '        <!-- jdy2-partner-F: app shell —— 委托模式浮动条（全屏页没有 base 布局横幅时）+ 页面拦截；非委托模式不渲染 -->',
      '        <DelegationShell />',
      '',
    ),
  });

  // ---------- 5. 顶部横幅 ----------
  const baseLayout = src('layouts/base-layout/index.vue');
  patch({
    file: baseLayout,
    marker: 'jdy2-partner-F: layout import',
    anchor: "import SubscriptionReadonlyBanner from '../modules/subscription-readonly-banner.vue';",
    insert: "\nimport DelegationBanner from '@/components/delegation/delegation-banner.vue'; // jdy2-partner-F: layout import",
  });
  patch({
    file: baseLayout,
    marker: 'jdy2-partner-F: layout banner',
    anchor: '    <SubscriptionReadonlyBanner />\n',
    before: true,
    insert: L('    <!-- jdy2-partner-F: layout banner —— 委托模式横幅（生产红 / 沙箱橙），非委托模式不渲染 -->', '    <DelegationBanner />', ''),
  });

  // ---------- 6. 头像下拉 ----------
  const avatar = src('layouts/modules/global-header/components/user-avatar.vue');
  patch({
    file: avatar,
    marker: 'jdy2-partner-F: avatar import',
    anchor: "import { $t } from '@/locales';",
    insert: L(
      '',
      "import { isDelegateMode } from '@/components/delegation/delegate-session'; // jdy2-partner-F: avatar import",
      "import { exitDelegation } from '@/components/delegation/delegate-runtime';",
    ),
  });
  patch({
    file: avatar,
    marker: 'jdy2-partner-F: avatar options',
    anchor: 'const options = computed(() => {\n',
    insert: L(
      '  // jdy2-partner-F: avatar options —— 委托模式只留「退出委托」：个人中心、企业认证、费用中心、改密、伙伴中心都属于伙伴本人',
      '  if (isDelegateMode()) {',
      "    return [{ label: '退出委托', key: 'logout', icon: SvgIconVNode({ localIcon: 'user-logout', fontSize: 18 }) }] as DropdownOption[];",
      '  }',
      '',
    ),
  });
  patch({
    file: avatar,
    marker: 'jdy2-partner-F: avatar logout',
    anchor: 'function logout() {\n',
    insert: L(
      '  // jdy2-partner-F: avatar logout —— 委托模式用「退出委托」确认框（文案不同），不弹「确认退出登录」',
      '  if (isDelegateMode()) {',
      '    exitDelegation();',
      '    return;',
      '  }',
      '',
    ),
  });

  // ---------- 7. 路由 ----------
  const routesIndex = src('router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-partner-F: route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert: "import { delegationRoutePatches } from '@/components/delegation/delegation-routes'; // jdy2-partner-F: route import\n",
  });
  patch({
    file: routesIndex,
    // 放在数组末尾：排在 J 的 partnerRoutePatches 之后，同名 delegate-enter 以这里（带 constant）为准
    marker: 'jdy2-partner-F: route patches',
    anchor: '  ...userCenterRoutePatches,\n',
    insert: '  ...delegationRoutePatches, // jdy2-partner-F: route patches\n',
  });
  patch({
    file: src('router/routes/patch.ts'),
    marker: 'jdy2-partner-F: blank layout',
    anchor: "  'custom-page-studio',\n",
    insert: "  'delegate-enter', // jdy2-partner-F: blank layout\n",
  });
}

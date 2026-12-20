/**
 * 80-ui.mjs —— 工作包 I（界面文案与可访问性）的上游锚点补丁。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用（契约见 audit/00-修复计划.md 第 1 节）：
 *   export default function (ctx) { … }，ctx = { newcube, vueweb, path, patch, patchReplaceAll, checkOnly }
 * 只动 vueweb；失败由 patch / patchReplaceAll 记进主脚本的 failures，这里不 exit。
 *
 * 写法约定：
 * - 每处 marker 都带 `jdy2-audit:` 前缀，写在插入文本里的注释中（Vue 模板用 <!-- -->，脚本用 //，样式用 /* *\/）。
 * - Vue 模板里要给已有元素加属性时，用 replaceOnce（patchReplaceAll，expect 1）：
 *   search 取「开标签起头的几行」，replacement = 注释 + 同一开标签 + 新属性 + 原来的后续行。
 *   replacement 里不能原样包含 search，否则第二遍会再打一次（下面的 replaceOnce 会直接报错拦住）。
 * - 锚点尽量选结构行；只有「改文案」本身必须锚在文案上（上游改了文案就会显式失败，需要人工看）。
 *
 * 清单（全部在 vueweb/src 下）：
 *   views/form-print/routes.ts                       Z-175 打印模板设计页标题
 *   router/routes/builtin.ts                         Z-175 404 页标题
 *   router/routes/share-form.ts                      Z-175 分享填报页标题
 *   components/common/exception-base.vue             Z-176 403/404/500 显示标题和说明
 *   layouts/modules/global-header/index.vue          Z-111 窄屏隐藏次要按钮；Z-182 主题按钮只在开发构建显示
 *   components/custom/button-icon.vue                Z-181 图标按钮 aria-label
 *   layouts/modules/global-tab/index.vue             Z-181 页签 role/tabindex/键盘操作
 *   views/login/modules/pwd-login.vue                Z-181 账号 / 密码输入框 aria-label，去掉无效的 show-password-on
 *   views/org-permission/internal-org/memberContent.vue  Z-112 KPI 面板按容器宽度换行
 *   views/org-permission/system-manage/index.vue     Z-110 切换系统 / 离开页面前确认未保存的成员
 *   views/org-permission/member-menu/index.vue       Z-110 切换员工 / 离开页面前确认未保存的菜单勾选
 *   views/aggregate-page/editor/index.vue            Z-110 离开确认；Z-174 窄屏提示；Z-177 缺参引导
 *   views/dashboard-page/editor/index.vue            Z-174 窄屏提示；Z-177 缺参引导（离开确认上游已有）
 *   views/form-designer/index.vue                    Z-174 窄屏提示
 *   views/basic-settings/data-factory/views/FlowDesignerPage.vue  Z-110 未保存检测 + 离开确认；Z-174 窄屏提示
 *   views/basic-settings/approval-flow-designer/index.vue  Z-177 缺参引导；Z-184 ElLink underline
 *   views/basic-settings/approval-flow/index.vue     Z-179 「cube系统」统一写作「CUBE 系统」
 *   views/share/form/[token].vue                     Z-179 不对外显示「create-only」开发术语
 *   main.ts                                          Z-178 全局 errorHandler（utils/jdy2-error-message.ts）
 * 引用的新文件（overlay 直接复制）：components/jdy2-ui/*、utils/jdy2-error-message.ts
 */

export default function uiPatches(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;

  const src = (rel) => path.join(vueweb, 'src', rel);
  const L = (...lines) => lines.join('\n');

  /** 模板里「替换开标签」专用：expect 恒为 1，并防止 replacement 原样包含 search 造成重复打 */
  function replaceOnce({ file, marker, search, replacement }) {
    if (replacement.includes(search)) {
      throw new Error(`80-ui.mjs 写错了：${file} 的 replacement 原样包含 search，第二遍会重复打`);
    }
    if (!replacement.includes(marker)) {
      throw new Error(`80-ui.mjs 写错了：${file} 的 replacement 不含 marker ${marker}`);
    }
    patchReplaceAll({ file, marker, search, replacement, expect: 1 });
  }

  // ---------- Z-175 路由标题 ----------
  patch({
    file: src('views/form-print/routes.ts'),
    marker: 'jdy2-audit: Z-175 form-print editor title',
    anchor: L("    name: 'form-print_editor',", '    meta: {'),
    insert: L(
      '',
      '      // jdy2-audit: Z-175 form-print editor title',
      '      // 上游 locale 里没有 route.form-print_editor，面包屑 / 页签 / 浏览器标题会显示 key 本身',
      "      title: '打印模板设计',",
      '      i18nKey: null,',
    ),
  });
  replaceOnce({
    file: src('router/routes/builtin.ts'),
    marker: 'jdy2-audit: Z-175 not-found title',
    search: "    title: 'not-found',",
    replacement: L('    // jdy2-audit: Z-175 not-found title（原来浏览器标题显示 not-found）', "    title: '页面不存在',"),
  });
  replaceOnce({
    file: src('router/routes/share-form.ts'),
    marker: 'jdy2-audit: Z-175 share-form title',
    search: "    title: 'share-form',",
    replacement: L(
      '    // jdy2-audit: Z-175 share-form title（分享出去的填报页，浏览器标签原来显示 share-form）',
      "    title: '表单填报',",
    ),
  });

  // ---------- Z-176 异常页说明文字 ----------
  {
    const file = src('components/common/exception-base.vue');
    patch({
      file,
      marker: 'jdy2-audit: Z-176 import',
      anchor: "import { computed } from 'vue';",
      insert: "\nimport { useRoute } from 'vue-router'; // jdy2-audit: Z-176 import",
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-176 exception text',
      anchor: 'const icon = computed(() => iconMap[props.type]);',
      insert: L(
        '',
        '',
        '// jdy2-audit: Z-176 exception text',
        '// 原来异常页只有一张大图和「返回首页」，用户不知道是没权限、套餐没开还是服务出错。',
        '// ?reason=plan 时按套餐原因提示（路由守卫目前不带 reason，默认按权限说明）。',
        'const jdy2Route = useRoute();',
        'const jdy2ExceptionText = computed(() => {',
        "  if (props.type === '403') {",
        "    if (jdy2Route.query.reason === 'plan') {",
        '      return {',
        "        title: '当前套餐未包含此功能',",
        "        description: '企业当前的套餐没有开通这个功能。如需使用，请联系企业管理员升级套餐。',",
        '      };',
        '    }',
        '    return {',
        "      title: '无权访问此页面',",
        "      description: '你的账号没有这个页面的访问权限，或企业未开通该功能。如需使用，请联系企业管理员开通菜单权限。',",
        '    };',
        '  }',
        "  if (props.type === '404') {",
        "    return { title: '页面不存在', description: '你访问的页面不存在或已被移除，请检查链接是否正确。' };",
        '  }',
        '  return {',
        "    title: '服务暂时不可用',",
        "    description: '服务器处理请求时出错，请稍后刷新重试；如果问题持续存在，请联系管理员。',",
        '  };',
        '});',
      ),
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-176 exception template',
      anchor: `    <ElButton type="primary" @click="routerPushByKey('root')">`,
      before: true,
      insert: L(
        '    <!-- jdy2-audit: Z-176 exception template -->',
        '    <div class="max-w-480px px-16px text-center">',
        '      <h1 class="m-0 text-20px font-600 text-[var(--el-text-color-primary)]">{{ jdy2ExceptionText.title }}</h1>',
        '      <p class="mb-0 mt-8px text-14px leading-22px text-[var(--el-text-color-regular)]">',
        '        {{ jdy2ExceptionText.description }}',
        '      </p>',
        '    </div>',
        '',
      ),
    });
  }

  // ---------- Z-111 / Z-182 顶栏 ----------
  {
    const file = src('layouts/modules/global-header/index.vue');
    patch({
      file,
      marker: 'jdy2-audit: Z-182 import',
      anchor: "import { useFullscreen } from '@vueuse/core';",
      before: true,
      insert: "import { computed } from 'vue'; // jdy2-audit: Z-182 import\n",
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-182 theme button',
      anchor: 'const { isFullscreen, toggle } = useFullscreen();',
      insert: L(
        '',
        '',
        '// jdy2-audit: Z-182 theme button',
        '// 主题抽屉是 Soybean 模板给开发者用的（布局、主色、水印、复制配置），普通员工改了会写进 localStorage 长期生效，',
        '// 客服复现问题时各人界面不一样。生产构建一律不显示；窄屏也不显示（Z-111）。',
        'const jdy2ShowThemeButton = computed(() => import.meta.env.DEV && !appStore.isMobile);',
      ),
    });
    // Z-111：375 宽时右侧按钮组 445px，整页横向滚动、用户菜单被挤出屏幕。窄屏只留消息铃和头像菜单。
    replaceOnce({
      file,
      marker: 'jdy2-audit: Z-111 subscription',
      search: L('      <div>', '        <CompanySubscriptionButton />'),
      replacement: L(
        '      <!-- jdy2-audit: Z-111 subscription 窄屏隐藏套餐按钮 -->',
        '      <div v-show="!appStore.isMobile">',
        '        <CompanySubscriptionButton />',
      ),
    });
    replaceOnce({
      file,
      marker: 'jdy2-audit: Z-111 search',
      search: '      <GlobalSearch v-if="themeStore.header.globalSearch.visible" />',
      replacement: L(
        '      <!-- jdy2-audit: Z-111 search 窄屏隐藏搜索 -->',
        '      <GlobalSearch v-if="themeStore.header.globalSearch.visible && !appStore.isMobile" />',
      ),
    });
    replaceOnce({
      file,
      marker: 'jdy2-audit: Z-111 Z-182 theme',
      search: L('      <div>', '        <ThemeButton />'),
      replacement: L(
        '      <!-- jdy2-audit: Z-111 Z-182 theme 主题按钮只在开发构建、宽屏显示 -->',
        '      <div v-if="jdy2ShowThemeButton">',
        '        <ThemeButton />',
      ),
    });
    replaceOnce({
      file,
      marker: 'jdy2-audit: Z-111 session',
      search: '      <SessionContext />',
      replacement: L(
        '      <!-- jdy2-audit: Z-111 session 窄屏隐藏「企业 · 身份」（头像菜单里仍可看到） -->',
        '      <SessionContext v-if="!appStore.isMobile" />',
      ),
    });
  }

  // ---------- Z-181 可访问性 ----------
  replaceOnce({
    file: src('components/custom/button-icon.vue'),
    marker: 'jdy2-audit: Z-181 button aria-label',
    // 注释放在 ElButton 里面：ElTooltip 默认插槽只能有一个子节点，开发模式下多一个注释节点会告警
    search: L(
      '    <ElButton text quaternary :class="twMerge(DEFAULT_CLASS, props.class)" v-bind="$attrs">',
      '      <div class="flex-center gap-8px text-lg">',
    ),
    replacement: L(
      '    <ElButton',
      '      text',
      '      quaternary',
      '      :aria-label="tooltipContent || undefined"',
      '      :class="twMerge(DEFAULT_CLASS, props.class)"',
      '      v-bind="$attrs"',
      '    >',
      '      <!-- jdy2-audit: Z-181 button aria-label：只有图标的按钮把提示文字同时作为读屏名称 -->',
      '      <div class="flex-center gap-8px text-lg">',
    ),
  });
  {
    const file = src('layouts/modules/global-tab/index.vue');
    patch({
      file,
      marker: 'jdy2-audit: Z-181 tab keydown',
      anchor: L('function handleCloseTab(tab: App.Global.Tab) {', '  tabStore.removeTab(tab.id);', '}'),
      insert: L(
        '',
        '',
        '// jdy2-audit: Z-181 tab keydown',
        '// 页签原来是不可聚焦的 div，键盘用户无法切换。Enter / 空格切换；关闭仍用页签上的关闭按钮或右键菜单',
        'function jdy2HandleTabKeydown(event: KeyboardEvent, tab: App.Global.Tab) {',
        "  if (event.key === 'Enter' || event.key === ' ') {",
        '    event.preventDefault();',
        '    tabStore.switchRouteByTab(tab);',
        '  }',
        '}',
      ),
    });
    replaceOnce({
      file,
      marker: 'jdy2-audit: Z-181 tablist',
      search: L('        <div', '          ref="tabRef"'),
      replacement: L(
        '        <!-- jdy2-audit: Z-181 tablist -->',
        '        <div',
        '          role="tablist"',
        '          aria-label="已打开的页面"',
        '          ref="tabRef"',
      ),
    });
    replaceOnce({
      file,
      marker: 'jdy2-audit: Z-181 tab focusable',
      search: L('          <PageTab', '            v-for="tab in tabStore.tabs"'),
      replacement: L(
        '          <!-- jdy2-audit: Z-181 tab focusable -->',
        '          <PageTab',
        '            role="tab"',
        '            tabindex="0"',
        '            :aria-selected="tab.id === tabStore.activeTabId"',
        '            @keydown="jdy2HandleTabKeydown($event, tab)"',
        '            v-for="tab in tabStore.tabs"',
      ),
    });
  }
  {
    const file = src('views/login/modules/pwd-login.vue');
    replaceOnce({
      file,
      marker: 'jdy2-audit: Z-181 login account label',
      search: L('          <ElInput', '            v-model="credentialsModel.userName"'),
      replacement: L(
        '          <!-- jdy2-audit: Z-181 login account label：输入框只有 placeholder，读屏读不出用途 -->',
        '          <ElInput',
        '            aria-label="手机号"',
        '            v-model="credentialsModel.userName"',
      ),
    });
    replaceOnce({
      file,
      marker: 'jdy2-audit: Z-181 login password label',
      search: L(
        '          <ElInput',
        '            v-model="credentialsModel.password"',
        '            type="password"',
        '            show-password-on="click"',
      ),
      replacement: L(
        '          <!-- jdy2-audit: Z-181 login password label；顺带去掉 Naive UI 残留属性（对 ElInput 无效） -->',
        '          <ElInput',
        '            aria-label="密码"',
        '            v-model="credentialsModel.password"',
        '            type="password"',
      ),
    });
  }

  // ---------- Z-112 内部组织 KPI 面板 ----------
  patch({
    file: src('views/org-permission/internal-org/memberContent.vue'),
    marker: 'jdy2-audit: Z-112 kpi container query',
    anchor: '</style>',
    before: true,
    insert: L(
      '',
      '/* jdy2-audit: Z-112 kpi container query',
      ' * 面板 min-width 888px，而断点只按视口（768）算；1280~1500 的笔记本上左侧菜单 + 组织树占掉宽度，',
      ' * KPI 区右侧被截断、要横向滚动。外层已声明容器 member-kpi，这里按容器宽度：不够宽时换行，角色分布单独占一行。 */',
      '@container member-kpi (max-width: 900px) {',
      '  .member-kpi-panel {',
      '    flex-wrap: wrap;',
      '    min-width: 0;',
      '    row-gap: 16px;',
      '  }',
      '',
      '  .member-kpi-panel__summary,',
      '  .member-kpi-panel__link {',
      '    flex: 1 1 200px;',
      '    width: auto;',
      '    min-width: 0;',
      '  }',
      '',
      '  .member-kpi-panel__role {',
      '    order: 3;',
      '    flex: 1 1 100%;',
      '    min-width: 0;',
      '    padding: 16px 0 0;',
      '    border-top: 1px solid #f0f0f0;',
      '    border-right: none;',
      '    border-left: none;',
      '  }',
      '',
      '  .role-distribution {',
      '    min-width: 0;',
      '  }',
      '}',
      '',
    ),
  });

  // ---------- Z-110 组织权限：系统授权成员 ----------
  {
    const file = src('views/org-permission/system-manage/index.vue');
    patch({
      file,
      marker: 'jdy2-audit: Z-110 import',
      anchor: "import { ElMessage } from 'element-plus';",
      insert: L(
        '',
        '// jdy2-audit: Z-110 import',
        "import { jdy2ConfirmDiscard, useJdy2UnsavedGuard } from '@/components/jdy2-ui/use-unsaved-guard';",
      ),
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-110 members baseline',
      anchor: 'const draftMembers = ref<PickerMember[]>([]);',
      insert: L(
        '',
        '',
        '// jdy2-audit: Z-110 members baseline',
        '// 切换系统时 watch 会直接用接口结果覆盖草稿，没点保存的勾选被静默丢掉。记一份基线，切换 / 离开前比较。',
        'const jdy2MembersBaseline = ref<string | null>(null);',
        'function jdy2MembersSnapshot(): string {',
        '  return draftMembers.value',
        '    .map((member) => member.id)',
        '    .sort()',
        "    .join(',');",
        '}',
        'function jdy2CaptureMembersBaseline(): void {',
        '  jdy2MembersBaseline.value = jdy2MembersSnapshot();',
        '}',
        'function jdy2MembersDirty(): boolean {',
        '  return (',
        '    selectedSystemId.value !== null &&',
        '    !membersLoading.value &&',
        '    jdy2MembersBaseline.value !== null &&',
        '    jdy2MembersSnapshot() !== jdy2MembersBaseline.value',
        '  );',
        '}',
        'useJdy2UnsavedGuard(jdy2MembersDirty, {',
        "  message: '当前系统的授权成员还没有保存，离开后将丢失，是否继续？',",
        '});',
      ),
    });
    // 加载结束（成功或失败）时以当前草稿为基线
    patch({
      file,
      marker: 'jdy2-audit: Z-110 baseline after load',
      anchor: '    membersLoading.value = false;',
      insert: '\n    jdy2CaptureMembersBaseline(); // jdy2-audit: Z-110 baseline after load',
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-110 baseline after save',
      anchor: L(
        '    const items = await saveSystemAppAccessMembers(selectedSystemId.value, iamUserIds);',
        '    draftMembers.value = items.map(mapAccessMember);',
      ),
      insert: '\n    jdy2CaptureMembersBaseline(); // jdy2-audit: Z-110 baseline after save',
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-110 confirm switch system',
      anchor: 'function selectSystem(system: SystemConfigItem) {',
      insert: L(
        '',
        '  // jdy2-audit: Z-110 confirm switch system',
        '  if (system.id !== selectedSystemId.value && jdy2MembersDirty()) {',
        "    jdy2ConfirmDiscard(true, '当前系统的授权成员还没有保存，切换后将丢失，是否继续？').then((ok) => {",
        '      if (ok) selectedSystemId.value = system.id;',
        '    });',
        '    return;',
        '  }',
      ),
    });
  }

  // ---------- Z-110 组织权限：员工菜单授权 ----------
  {
    const file = src('views/org-permission/member-menu/index.vue');
    patch({
      file,
      marker: 'jdy2-audit: Z-110 import',
      anchor: "import { ElMessage } from 'element-plus';",
      insert: L(
        '',
        '// jdy2-audit: Z-110 import',
        "import { jdy2ConfirmDiscard, useJdy2UnsavedGuard } from '@/components/jdy2-ui/use-unsaved-guard';",
      ),
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-110 grants baseline',
      anchor: 'const checkedRouteKeys = ref<string[]>([]);',
      insert: L(
        '',
        '',
        '// jdy2-audit: Z-110 grants baseline',
        '// 切换员工时 watch 会直接覆盖勾选，没点保存的修改被静默丢掉。记一份基线，切换 / 离开前比较。',
        'const jdy2GrantsBaseline = ref<string | null>(null);',
        'function jdy2GrantsSnapshot(): string {',
        "  return [...checkedRouteKeys.value].sort().join(',');",
        '}',
        'function jdy2CaptureGrantsBaseline(): void {',
        '  jdy2GrantsBaseline.value = jdy2GrantsSnapshot();',
        '}',
        'function jdy2GrantsDirty(): boolean {',
        '  return (',
        '    selectedIamUserId.value !== null &&',
        '    !detailLoading.value &&',
        '    jdy2GrantsBaseline.value !== null &&',
        '    jdy2GrantsSnapshot() !== jdy2GrantsBaseline.value',
        '  );',
        '}',
        'useJdy2UnsavedGuard(jdy2GrantsDirty, {',
        "  message: '当前员工的菜单授权还没有保存，离开后将丢失，是否继续？',",
        '});',
      ),
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-110 baseline after load',
      anchor: '    detailLoading.value = false;',
      insert: '\n    jdy2CaptureGrantsBaseline(); // jdy2-audit: Z-110 baseline after load',
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-110 baseline after save',
      anchor: L(
        '    const data = await saveMemberMenuGrants(selectedIamUserId.value, checkedRouteKeys.value);',
        '    checkedRouteKeys.value = [...(data.route_keys ?? [])];',
      ),
      insert: '\n    jdy2CaptureGrantsBaseline(); // jdy2-audit: Z-110 baseline after save',
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-110 confirm switch employee',
      anchor: 'function selectEmployee(row: EmployeeRow) {',
      insert: L(
        '',
        '  // jdy2-audit: Z-110 confirm switch employee',
        '  if (row.id !== selectedIamUserId.value && jdy2GrantsDirty()) {',
        "    jdy2ConfirmDiscard(true, '当前员工的菜单授权还没有保存，切换后将丢失，是否继续？').then((ok) => {",
        '      if (ok) selectedIamUserId.value = row.id;',
        '    });',
        '    return;',
        '  }',
      ),
    });
  }

  // 复核 R3-19：缺参引导的 v-if 都带上「当前路由仍是本编辑器」——离开时 useRoute() 先变成目标路由，
  // query 里没有系统 / 栏目，原写法会在编辑器卸载前闪一下引导页。
  // ---------- 聚合页编辑器：Z-110 / Z-174 / Z-177 ----------
  {
    const file = src('views/aggregate-page/editor/index.vue');
    patch({
      file,
      marker: 'jdy2-audit: Z-110 Z-174 Z-177 import',
      anchor: "import { isValidAggregateScope, readAggregateRouteContext } from '../utils/route-context';",
      insert: L(
        '',
        '// jdy2-audit: Z-110 Z-174 Z-177 import',
        "import Jdy2DesktopOnly from '@/components/jdy2-ui/jdy2-desktop-only.vue';",
        "import Jdy2MissingContext from '@/components/jdy2-ui/jdy2-missing-context.vue';",
        "import { useJdy2UnsavedGuard } from '@/components/jdy2-ui/use-unsaved-guard';",
      ),
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-110 aggregate leave guard',
      anchor: 'const hasUnsavedChanges = computed(() => JSON.stringify(schema.value) !== savedSnapshot.value);',
      insert: L(
        '',
        '',
        '// jdy2-audit: Z-110 aggregate leave guard',
        '// 界面上显示「未保存」，但「返回」、侧栏、页签都直接跳走。savedSnapshot 为空表示还没加载完（或缺参），不拦。',
        'useJdy2UnsavedGuard(',
        "  () => isValidAggregateScope(scope.value) && savedSnapshot.value !== '' && hasUnsavedChanges.value,",
        '  {',
        '    confirmOnUpdate: (to, from) => {',
        '      const next = readAggregateRouteContext(to.query);',
        '      const current = readAggregateRouteContext(from.query);',
        '      return next.systemAppId !== current.systemAppId || next.columnId !== current.columnId;',
        '    },',
        '  },',
        ');',
      ),
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-174 Z-177 aggregate template',
      anchor: '  <div class="aggregate-page-editor h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden">',
      insert: L(
        '',
        '    <!-- jdy2-audit: Z-174 Z-177 aggregate template：缺系统 / 栏目参数时盖住编辑器给引导；窄屏提示 -->',
        '    <Jdy2MissingContext',
        '      v-if="$route.name === \'aggregate-page_editor\' && !isValidAggregateScope(scope)"',
        '      title="无法打开聚合页编辑器"',
        '      description="链接里缺少系统或栏目信息。请从「基础设置 → CUBE 系统 → 栏目配置」进入聚合页编辑。"',
        '      back-text="返回 CUBE 系统设置"',
        "      :back-to=\"{ name: 'basic-settings_cube-system' }\"",
        '    />',
        '    <Jdy2DesktopOnly v-else name="聚合页编辑器" />',
      ),
    });
  }

  // ---------- 仪表盘编辑器：Z-174 / Z-177（未保存拦截上游已有） ----------
  {
    const file = src('views/dashboard-page/editor/index.vue');
    patch({
      file,
      marker: 'jdy2-audit: Z-174 Z-177 import',
      anchor: "import { isValidDashboardScope, readDashboardRouteContext } from '../utils/route-context';",
      insert: L(
        '',
        '// jdy2-audit: Z-174 Z-177 import',
        "import Jdy2DesktopOnly from '@/components/jdy2-ui/jdy2-desktop-only.vue';",
        "import Jdy2MissingContext from '@/components/jdy2-ui/jdy2-missing-context.vue';",
      ),
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-174 Z-177 dashboard template',
      anchor: '  <div class="dashboard-page-editor h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden">',
      insert: L(
        '',
        '    <!-- jdy2-audit: Z-174 Z-177 dashboard template：缺系统 / 栏目参数时盖住编辑器给引导；窄屏提示 -->',
        '    <Jdy2MissingContext',
        '      v-if="$route.name === \'dashboard-page_editor\' && !isValidDashboardScope(ctx)"',
        '      title="无法打开仪表盘编辑器"',
        '      description="链接里缺少系统或栏目信息。请从「基础设置 → CUBE 系统 → 栏目配置」进入仪表盘编辑。"',
        '      back-text="返回 CUBE 系统设置"',
        "      :back-to=\"{ name: 'basic-settings_cube-system' }\"",
        '    />',
        '    <Jdy2DesktopOnly v-else name="仪表盘编辑器" />',
      ),
    });
  }

  // ---------- 表单设计器：Z-174 ----------
  {
    const file = src('views/form-designer/index.vue');
    patch({
      file,
      marker: 'jdy2-audit: Z-174 import',
      anchor: "import DesignerEmptyState from './components/designer-empty-state.vue';",
      before: true,
      insert: "import Jdy2DesktopOnly from '@/components/jdy2-ui/jdy2-desktop-only.vue'; // jdy2-audit: Z-174 import\n",
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-174 form designer template',
      anchor: L(
        '    class="form-designer h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden bg-[var(--el-bg-color)]"',
        '  >',
      ),
      insert: L('', '    <!-- jdy2-audit: Z-174 form designer template -->', '    <Jdy2DesktopOnly name="表单设计器" />'),
    });
  }

  // ---------- 数据工厂设计器：Z-110 / Z-174 ----------
  {
    const file = src('views/basic-settings/data-factory/views/FlowDesignerPage.vue');
    patch({
      file,
      marker: 'jdy2-audit: Z-110 Z-174 import',
      anchor: "import { useDesignerPersist } from '../composables/useDesignerPersist';",
      insert: L(
        '',
        '// jdy2-audit: Z-110 Z-174 import',
        "import Jdy2DesktopOnly from '@/components/jdy2-ui/jdy2-desktop-only.vue';",
        "import { useJdy2UnsavedGuard } from '@/components/jdy2-ui/use-unsaved-guard';",
      ),
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-110 flow dirty',
      anchor: L(
        'const { titleEditing, titleDraft, titleRemoteHint, startEditTitle, onTitleBlur, onTitleKeydown } =',
        '  useDesignerTitle({ savedFlowId, resolveAppId });',
      ),
      insert: L(
        '',
        '',
        '// jdy2-audit: Z-110 flow dirty',
        '// 数据工厂原来没有任何未保存检测：编排到一半点「返回」或关掉页签，整张画布直接丢失。',
        '// 用「节点 + 连线」的序列化快照和基线比较（不含标题：标题由 useDesignerTitle 单独保存）。',
        '// 基线时机：新建页挂载后、详情加载完成后、/flows/save 成功返回时（取发请求那一刻的快照，',
        '// 因为保存 / 发布前 flushInspectorToNodeConfigs 会把检查器里的编辑写回节点）。',
        'function jdy2FlowSnapshot(): string {',
        '  return JSON.stringify({',
        '    nodes: store.nodes.map((n) => ({ id: n.id, type: n.type, name: n.name, x: n.x, y: n.y, config: n.config })),',
        '    edges: store.edges.map((e) => ({ from: e.from, to: e.to })),',
        '  });',
        '}',
        'const jdy2FlowBaseline = ref<string | null>(null);',
        'function jdy2FlowDirty(): boolean {',
        '  if (flowDetailLoading.value || jdy2FlowBaseline.value === null) return false;',
        '  return jdy2FlowSnapshot() !== jdy2FlowBaseline.value;',
        '}',
        'watch(flowDetailLoading, (loadingNow) => {',
        '  if (!loadingNow) jdy2FlowBaseline.value = jdy2FlowSnapshot();',
        '});',
        'let jdy2SaveInterceptors: { req: number; res: number } | null = null;',
        '/** 发请求那一刻的快照挂在 axios config 上，响应里原样带回 */',
        'type Jdy2SnapCarrier = { jdy2FlowSnapshot?: string };',
        'onMounted(() => {',
        '  nextTick(() => {',
        '    if (jdy2FlowBaseline.value === null && !flowDetailLoading.value) {',
        '      jdy2FlowBaseline.value = jdy2FlowSnapshot();',
        '    }',
        '  });',
        '  const isSaveUrl = (url: unknown) => typeof url === \'string\' && /\\/flows\\/save$/.test(url);',
        '  jdy2SaveInterceptors = {',
        '    req: http.interceptors.request.use((config) => {',
        '      if (isSaveUrl(config.url)) (config as unknown as Jdy2SnapCarrier).jdy2FlowSnapshot = jdy2FlowSnapshot();',
        '      return config;',
        '    }),',
        '    res: http.interceptors.response.use((response) => {',
        '      const snap = (response.config as unknown as Jdy2SnapCarrier).jdy2FlowSnapshot;',
        '      const body = response.data as { ok?: boolean } | undefined;',
        '      if (snap !== undefined && body?.ok !== false) jdy2FlowBaseline.value = snap;',
        '      return response;',
        '    }),',
        '  };',
        '});',
        'onUnmounted(() => {',
        '  if (!jdy2SaveInterceptors) return;',
        '  http.interceptors.request.eject(jdy2SaveInterceptors.req);',
        '  http.interceptors.response.eject(jdy2SaveInterceptors.res);',
        '  jdy2SaveInterceptors = null;',
        '});',
        "useJdy2UnsavedGuard(jdy2FlowDirty, { message: '数据流还有未保存的修改，离开后将丢失，是否继续？' });",
      ),
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-174 data factory template',
      anchor: '  <div class="designer datafactory-designer-page">',
      insert: L('', '    <!-- jdy2-audit: Z-174 data factory template -->', '    <Jdy2DesktopOnly name="数据工厂设计器" />'),
    });
  }

  // ---------- 审批流设计器：Z-177 / Z-184 ----------
  {
    const file = src('views/basic-settings/approval-flow-designer/index.vue');
    patch({
      file,
      marker: 'jdy2-audit: Z-177 import',
      anchor: "import UnsavedGuardDialog from './components/unsaved-guard-dialog.vue';",
      insert: "\nimport Jdy2MissingContext from '@/components/jdy2-ui/jdy2-missing-context.vue'; // jdy2-audit: Z-177 import",
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-177 approval flow template',
      anchor: '  <div class="afd">',
      insert: L(
        '',
        '    <!-- jdy2-audit: Z-177 approval flow template：直接访问 / 刷新丢参时原来仍显示可点「保存」「启用」的空画布 -->',
        '    <Jdy2MissingContext',
        '      v-if="$route.name === \'basic-settings_approval-flow-designer\' && (!systemAppId || !columnId)"',
        '      title="无法打开审批流设计器"',
        '      description="链接里缺少系统或栏目信息。请从「基础设置 → 审批流设置」中选择栏目后点「配置流程」进入。"',
        '      back-text="返回审批流设置"',
        '      back-to="/basic-settings/approval-flow"',
        '    />',
      ),
    });
    replaceOnce({
      file,
      marker: 'jdy2-audit: Z-184 el-link underline',
      search: '              <ElLink type="primary" :underline="false" @click="guardedAddVersion">',
      replacement: L(
        '              <!-- jdy2-audit: Z-184 el-link underline：布尔值写法在 Element Plus 3.0 废弃 -->',
        '              <ElLink type="primary" underline="never" @click="guardedAddVersion">',
      ),
    });
  }

  // ---------- Z-179 文案 ----------
  patchReplaceAll({
    file: src('views/basic-settings/approval-flow/index.vue'),
    marker: 'jdy2-audit: Z-179 CUBE',
    search: 'cube系统\n',
    replacement: '<!-- jdy2-audit: Z-179 CUBE 与菜单写法统一 -->CUBE 系统\n',
    expect: 2,
  });
  replaceOnce({
    file: src('views/share/form/[token].vue'),
    marker: 'jdy2-audit: Z-179 share link copy',
    search: "    loadError.value = '未找到分享信息，请在本机 create-only 页面重新生成分享链接';",
    replacement: L(
      '    // jdy2-audit: Z-179 share link copy：原文案带开发术语「create-only」，对外用户看不懂',
      "    loadError.value = '分享链接已失效或不存在，请联系分享人重新生成';",
    ),
  });

  // ---------- Z-178 全局 errorHandler ----------
  {
    const file = src('main.ts');
    patch({
      file,
      marker: 'jdy2-audit: Z-178 import',
      anchor: "import App from './App.vue';",
      insert: "\nimport { setupJdy2ErrorHandler } from './utils/jdy2-error-message'; // jdy2-audit: Z-178 import",
    });
    patch({
      file,
      marker: 'jdy2-audit: Z-178 error handler',
      anchor: '  const app = createApp(App);',
      insert: L(
        '',
        '',
        '  // jdy2-audit: Z-178 error handler：组件里没捕获的异常只写控制台，界面给统一中文提示，不显示英文原文',
        '  setupJdy2ErrorHandler(app);',
      ),
    });
  }
}

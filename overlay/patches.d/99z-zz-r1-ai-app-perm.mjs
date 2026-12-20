/**
 * 99z-zz-r1-ai-app-perm.mjs —— R1 AI 应用权限（product/studio-handoff/R1-AI应用权限.md）。幂等。
 *
 * AI 相关的使用权限统一到「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」。动了上游哪里：
 *
 *   vueweb/src/views/org-permission/admin-permission/PermissionContent.vue  3 处：
 *       基础设置的权限分组末尾加「AI 应用权限」一组（10 项）；script 加一行 import；
 *       sections 计算属性：AI 搭建（手动+自动）没开放的环境不显示那一项
 *   vueweb/src/views/org-permission/admin-permission/index.vue              3 处：
 *       新权限项登记为「仅编辑」项（取消勾选存 none）；基础设置默认值补这 10 项；网址带 ?tab=basic 时直接打开基础设置
 *   vueweb/src/views/basic-settings/cube-system/system-config/list.vue      2 处：
 *       「AI生成系统」按钮（patch-upstream.mjs 第 3 组加的）外面包一层 <Jdy2AiAppGate need="studio">，没权限不显示
 *   vueweb/src/views/basic-settings/cube-system/column-config/tree.vue      2 处：
 *       两个「新建自定义页面」菜单项包一层 <Jdy2AiAppGate need="custom_page">
 *
 * 门组件 src/components/jdy2-ui/jdy2-ai-app-gate.vue、取权限的 src/jdy2/ai-app/access.ts 是 overlay 新文件。
 */
const AI_KEYS = [
  'aiStudio',
  'aiStudioEdit',
  'aiExperts',
  'aiCubeBuild',
  'aiInsight',
  'aiInsightReport',
  'aiTools',
  'customPage',
  'survey',
  'aiGuide',
];

function item(key, title, description) {
  return (
    '      {\n' +
    `        key: '${key}',\n` +
    `        title: '${title}',\n` +
    `        description: '${description}',\n` +
    "        controlType: 'checkbox',\n" +
    "        controls: [{ type: 'checkbox', field: 'edit', label: '开通' }],\n" +
    '      },\n'
  );
}

const AI_SECTION =
  '  // jdy2-r1-ai-apps：AI 应用权限（R1）。企业超级管理员默认全有；接口按同样的键拦截\n' +
  '  {\n' +
  "    key: 'aiApps',\n" +
  "    title: 'AI 应用权限',\n" +
  "    description: '管理 AI 生成系统、AI 问数、AI 小工具、自定义页面、问卷管理等功能的使用范围',\n" +
  "    icon: 'menu-cube-system',\n" +
  "    hint: '勾选后才显示并能使用对应功能，直接调接口也会被拦下；企业超级管理员默认全有',\n" +
  '    items: [\n' +
  item('aiStudio', 'AI 生成系统 · 查看', '进入 AI 系统设置、AI 工作台，查看会话和生成的系统') +
  item('aiStudioEdit', 'AI 生成系统 · 新建/修改/发布', '含 CUBE 系统设置的「AI生成系统」按钮、AI 工作台对话生成；发布仍受搭建范围和表单设计器维护权限限制') +
  item('aiExperts', 'AI 专家库与生成规则维护', '编辑行业专家与知识库、企业生成规则、联网与附件开关（需同时开通 AI 生成系统 · 新建/修改/发布）') +
  item('aiCubeBuild', '手动+自动（AI 搭建）', '在表单设计器里让 AI 自动搭建（还需表单设计器维护/发布权限）') +
  item('aiInsight', 'AI 问数 · 提问', '对已有系统的数据提问') +
  item('aiInsightReport', 'AI 问数 · 生成报告', '生成和管理数据报告、刷新表单语义（含提问）') +
  item('aiTools', 'AI 小工具', '进入小工具中心，创建、修改、发布 AI 小工具；填表时使用已发布的小工具不受限制') +
  item('customPage', '自定义页面', '新建、设计、发布自定义页面（含页面助手 AI）；还需该系统的搭建范围和表单设计器维护权限') +
  item('survey', '问卷管理', '创建、发布问卷，查看统计和答卷；填写问卷不受限制') +
  item('aiGuide', '教程问答', '仅平台企业有效：教程问答、教程资料库、AI 配置助手') +
  '    ],\n' +
  '  },\n';

export default function r1AiAppPerm(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;
  const src = (p) => path.join(vueweb, 'src', p);

  // ---------- 管理员权限配置：权限项 ----------
  const content = src('views/org-permission/admin-permission/PermissionContent.vue');
  const qrEnd =
    "        key: 'qrCodeSettings',\n" +
    "        title: '二维码设置',\n" +
    "        description: '编辑二维码配置',\n" +
    "        controlType: 'checkbox',\n" +
    "        controls: [{ type: 'checkbox', field: 'edit', label: '编辑' }],\n" +
    '      },\n' +
    '    ],\n' +
    '  },\n';
  patch({
    file: content,
    marker: 'jdy2-r1-ai-apps',
    anchor: qrEnd + '];\n',
    insert: AI_SECTION + '];\n',
    before: false,
  });
  // 上面是在原「];」后面又补了一段 + 「];」：把原来那个「];」去掉，AI 分组就落在数组里面
  patchReplaceAll({
    file: content,
    marker: 'jdy2-r1-ai-apps-joined',
    search: qrEnd + '];\n  // jdy2-r1-ai-apps',
    replacement: qrEnd + '  // jdy2-r1-ai-apps-joined\n  // jdy2-r1-ai-apps',
    expect: 1,
  });
  patch({
    file: content,
    marker: "from '@/jdy2/ai-app/access'",
    anchor: "import StandardDialog from '@/components/common/standard-dialog.vue';\n",
    insert: "import { useAiApps } from '@/jdy2/ai-app/access'; // jdy2-r1：AI 搭建没开放的环境不显示那一项\n",
  });
  patchReplaceAll({
    file: content,
    marker: 'jdy2-r1-cube-filter',
    search: "const sections = computed(() => (props.systemTab === 'basic' ? basicSections : cloudSections));",
    replacement:
      '// jdy2-r1-cube-filter：「手动+自动（AI 搭建）」只在开放了 AI 搭建的环境显示（正式站暂未开放）\n' +
      'const aiAppsForPerm = useAiApps();\n' +
      'const sections = computed(() => {\n' +
      "  if (props.systemTab !== 'basic') return cloudSections;\n" +
      '  const cubeOn = aiAppsForPerm.apps.value?.cube_build_enabled === true;\n' +
      "  return basicSections.map((s) => (s.key === 'aiApps' && !cubeOn ? { ...s, items: s.items.filter((i) => i.key !== 'aiCubeBuild') } : s));\n" +
      '});',
    expect: 1,
  });

  const index = src('views/org-permission/admin-permission/index.vue');
  patch({
    file: index,
    marker: "  'aiStudioEdit', // jdy2-r1",
    anchor: "  'productCenter',\n]);",
    insert: AI_KEYS.map((k) => `  '${k}', // jdy2-r1\n`).join(''),
    before: false,
  });
  // 上一步插在「]);」之后，挪回数组里面
  patchReplaceAll({
    file: index,
    marker: "  'productCenter',\n  'aiStudio', // jdy2-r1",
    search: "  'productCenter',\n]);" + AI_KEYS.map((k) => `  '${k}', // jdy2-r1\n`).join(''),
    replacement: "  'productCenter',\n" + AI_KEYS.map((k) => `  '${k}', // jdy2-r1\n`).join('') + ']);',
    expect: 1,
  });
  patch({
    file: index,
    marker: 'jdy2-r1 AI 应用权限默认值',
    anchor: '      qrCodeSettings: { edit: false },\n',
    insert:
      '      // jdy2-r1 AI 应用权限默认值\n' + AI_KEYS.map((k) => `      ${k}: { edit: false },\n`).join(''),
  });
  patchReplaceAll({
    file: index,
    marker: 'jdy2-r1-tab-query',
    search: "const activeSystemTab = ref<SystemTabKey>('cloud');",
    replacement:
      "// jdy2-r1-tab-query：从「AI 系统设置 → 权限设置」跳过来时带 ?tab=basic，直接打开基础设置\n" +
      "const activeSystemTab = ref<SystemTabKey>(new URLSearchParams(window.location.search).get('tab') === 'basic' ? 'basic' : 'cloud');",
    expect: 1,
  });

  // ---------- CUBE 系统设置：「AI生成系统」按钮 ----------
  const list = src('views/basic-settings/cube-system/system-config/list.vue');
  patch({
    file: list,
    marker: '<Jdy2AiAppGate need="studio">',
    anchor:
      '          <ElButton\n' +
      '            class="shrink-0"\n' +
      '            style="border: none; color: #fff; background: linear-gradient(135deg, #4f6bff 0%, #8b5cf6 100%)"\n' +
      "            @click=\"$router.push({ name: 'ai-system' })\"\n",
    insert: '          <Jdy2AiAppGate need="studio">\n',
    before: true,
  });
  patch({
    file: list,
    marker: '</Jdy2AiAppGate><!-- jdy2-r1 -->',
    anchor: '            AI生成系统\n          </ElButton>\n',
    insert: '          </Jdy2AiAppGate><!-- jdy2-r1 -->\n',
  });

  // ---------- 栏目树：「新建自定义页面」 ----------
  const tree = src('views/basic-settings/cube-system/column-config/tree.vue');
  patchReplaceAll({
    file: tree,
    marker: '<Jdy2AiAppGate need="custom_page"><ElDropdownItem command="new-custom-page" data-pg-menu="root">',
    // 带上行首缩进：包好之后缩进后面紧跟的是 <Jdy2AiAppGate，不会再匹配（幂等）
    search: '            <ElDropdownItem command="new-custom-page" data-pg-menu="root">新建自定义页面</ElDropdownItem>',
    replacement:
      '            <Jdy2AiAppGate need="custom_page"><ElDropdownItem command="new-custom-page" data-pg-menu="root">新建自定义页面</ElDropdownItem></Jdy2AiAppGate>',
    expect: 1,
  });
  patchReplaceAll({
    file: tree,
    marker: '<Jdy2AiAppGate need="custom_page"><ElDropdownItem command="new-custom-page" data-pg-menu="group">',
    // 带上行首缩进：包好之后缩进后面紧跟的是 <Jdy2AiAppGate，不会再匹配（幂等）
    search: '                    <ElDropdownItem command="new-custom-page" data-pg-menu="group">新建自定义页面</ElDropdownItem>',
    replacement:
      '                    <Jdy2AiAppGate need="custom_page"><ElDropdownItem command="new-custom-page" data-pg-menu="group">新建自定义页面</ElDropdownItem></Jdy2AiAppGate>',
    expect: 1,
  });

  // ---------- 复测 F3：说明和实现对齐（生成规则、联网与附件开关归「专家库与生成规则维护」，更严） ----------
  // 已经打过旧版本补丁的树：把旧说明换成新说明；新树上面已插入新说明，这里跳过
  patchReplaceAll({
    file: content,
    marker: '含 CUBE 系统设置的「AI生成系统」按钮、AI 工作台对话生成；发布仍受搭建范围和表单设计器维护权限限制',
    search: "'含 CUBE 系统设置的「AI生成系统」按钮、AI 工作台对话生成、生成规则；发布仍受搭建范围和表单设计器维护权限限制'",
    replacement: "'含 CUBE 系统设置的「AI生成系统」按钮、AI 工作台对话生成；发布仍受搭建范围和表单设计器维护权限限制'",
    expect: 1,
  });
  patchReplaceAll({
    file: content,
    marker: '编辑行业专家与知识库、企业生成规则、联网与附件开关（需同时开通 AI 生成系统 · 新建/修改/发布）',
    search: "'AI 专家库维护',\n        description: '编辑行业专家与知识库、附件与联网设置（需同时开通 AI 生成系统 · 新建/修改/发布）'",
    replacement: "'AI 专家库与生成规则维护',\n        description: '编辑行业专家与知识库、企业生成规则、联网与附件开关（需同时开通 AI 生成系统 · 新建/修改/发布）'",
    expect: 1,
  });

  // ---------- 复测 F1：路由准入的「旧网关兜底」不再只看 ai-insight ----------
  // 旧逻辑：原始菜单里没有 ai-insight 就当网关是旧版，ai-system / ai-studio / ai-insight 等不拦。
  // R1 的网关菜单过滤会给没开「AI 问数」的人去掉 ai-insight，兜底就对他们误生效（直接输网址能进外壳页）。
  // 现在：ai-insight 和 weboffice 都没有才算旧网关。两者都由网关 jdy2_guard.menu_grant_all（默认 ai-insight,weboffice，
  // 开发服和正式站都是默认值）对全员下发；R1 只裁 ai-insight，从不裁 weboffice。真旧网关两个都没有，兜底照旧。
  patchReplaceAll({
    file: src('store/modules/route/index.ts'),
    marker: 'jdy2-r1-legacy-sentinel',
    search: "return JDY2_HIDDEN_ADMISSION_KEYS.has(routeKey) && !jdy2RawMenuKeys.value.has('ai-insight');",
    replacement:
      "// jdy2-r1-legacy-sentinel：ai-insight 可能被 R1 按人裁掉，weboffice 不会；两个都没有才是旧网关\n" +
      "    return (\n" +
      "      JDY2_HIDDEN_ADMISSION_KEYS.has(routeKey) &&\n" +
      "      !jdy2RawMenuKeys.value.has('ai-insight') &&\n" +
      "      !jdy2RawMenuKeys.value.has('weboffice')\n" +
      "    );",
    expect: 1,
  });
}

/**
 * 99w-cube-ai-float.mjs —— AI 鼠标搭建的悬浮窗和入口（product/37，D4）。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用；第二遍「已打过」（幂等）。新文件在 src/jdy2/cube-ai/ui/**，overlay 直接复制。
 * 总开关 JDY2_AI_CUBE_BUILDER_ENABLED 关着时，下面每一处都和上游原来一样，不出现任何入口。
 *
 * 动了上游哪里：
 *   layouts/base-layout/index.vue                                挂 <CubeAiFloat />，换页面不消失
 *   views/basic-settings/cube-system/index.vue                   告诉悬浮窗现在在哪个系统、哪个子页面；新建系统后直接进去
 *   views/basic-settings/cube-system/system-config/dialog.vue    新建成功多发一个 created 事件，带上新系统
 *   views/basic-settings/cube-system/column-config/tree.vue      告诉悬浮窗有几个栏目；让它能选中某张表单
 *   views/basic-settings/cube-system/column-config/preview.vue   空系统右边显示「让 AI 搭给我看 / 我自己搭」
 *   views/form-designer/index.vue                                有 AI 搭建时藏掉左边旧的「AI 助手」页签
 *   views/form-designer/components/designer-canvas-shell.vue     同上：空画布上「从左侧 AI 助手输入需求」那张卡也不显示
 */
export default function cubeAiFloatPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;
  const src = (rel) => path.join(vueweb, 'src', rel);
  const replace = (file, marker, search, replacement) => ctx.patchReplaceAll({ file, marker, search, replacement, expect: 1 });

  // ---------- 1. 外框 ----------
  const layout = src('layouts/base-layout/index.vue');
  patch({
    file: layout,
    marker: 'jdy2-cube-ai: float import',
    anchor: "import SubscriptionExpiredDialog from '../modules/subscription-expired-dialog.vue';",
    insert: "\nimport CubeAiFloat from '@/jdy2/cube-ai/ui/cube-ai-float.vue'; // jdy2-cube-ai: float import",
  });
  patch({
    file: layout,
    marker: 'jdy2-cube-ai: float mount',
    anchor: '    <SubscriptionExpiredDialog />\n',
    insert: '    <!-- jdy2-cube-ai: float mount —— 开关没开时不渲染 -->\n    <CubeAiFloat />\n',
  });

  // ---------- 2. 系统管理页 ----------
  const cube = src('views/basic-settings/cube-system/index.vue');
  patch({
    file: cube,
    marker: 'jdy2-cube-ai: page import',
    anchor: "import SystemConfigList from './system-config/list.vue';",
    insert: "\nimport { entersNewSystem, noteCreated, reportCubePage } from '@/jdy2/cube-ai/ui'; // jdy2-cube-ai: page import",
  });
  patch({
    file: cube,
    marker: 'jdy2-cube-ai: page report',
    anchor: 'watch(() => route.query.systemAppId, syncSubViewFromQuery, { immediate: true });\n',
    insert:
      '\n// jdy2-cube-ai: page report —— 悬浮窗挂在外框上，要知道现在看的是哪个系统\n' +
      'watch(\n' +
      '  [subView, columnTarget],\n' +
      '  () => reportCubePage(subView.value, columnTarget.value ? { id: columnTarget.value.id, name: columnTarget.value.name } : null),\n' +
      '  { immediate: true },\n' +
      ');\n\n' +
      'function onSystemCreated(item: SystemConfigItem) {\n' +
      '  if (!entersNewSystem()) return;\n' +
      '  noteCreated(item.id);\n' +
      '  goToColumnPage(item);\n' +
      '}\n',
  });
  replace(
    cube,
    '@created="onSystemCreated"',
    '<SystemConfigDialog ref="dialogRef" @saved="onDialogSaved" />',
    '<SystemConfigDialog ref="dialogRef" @saved="onDialogSaved" @created="onSystemCreated" />',
  );

  const dialog = src('views/basic-settings/cube-system/system-config/dialog.vue');
  patch({
    file: dialog,
    marker: 'jdy2-cube-ai: created event',
    anchor: 'const emit = defineEmits<{\n  saved: [];\n',
    insert: '  /** jdy2-cube-ai: created event */\n  created: [item: SystemConfigItem];\n',
  });
  replace(dialog, 'const created = await createSystemConfig({', '      await createSystemConfig({', '      const created = await createSystemConfig({');
  patch({
    file: dialog,
    marker: "emit('created', created);",
    anchor: "      ElMessage.success('已添加');\n",
    insert: "      emit('created', created);\n",
  });

  // ---------- 3. 栏目树和空系统 ----------
  const tree = src('views/basic-settings/cube-system/column-config/tree.vue');
  patch({
    file: tree,
    marker: 'jdy2-cube-ai: tree import',
    anchor: "import { confirmDelete } from '@/hooks/common/confirm-delete';",
    insert: "\nimport { reportTree, useCubeAiTree } from '@/jdy2/cube-ai/ui'; // jdy2-cube-ai: tree import",
  });
  patch({
    file: tree,
    marker: 'jdy2-cube-ai: tree bridge',
    anchor: 'defineExpose({ renameFormById });\n',
    before: true,
    insert:
      '// jdy2-cube-ai: tree bridge\n' +
      'watch([treeLoading, () => treeData.value.length], () => {\n' +
      '  if (!treeLoading.value) reportTree(props.systemAppId, treeData.value.length);\n' +
      '});\n' +
      'useCubeAiTree((columnId) => {\n' +
      '  if (findNodeById(treeData.value, String(columnId))) selectedNodeId.value = String(columnId);\n' +
      '});\n\n',
  });

  const preview = src('views/basic-settings/cube-system/column-config/preview.vue');
  patch({
    file: preview,
    marker: 'jdy2-cube-ai: empty import',
    anchor: "import { useAuthStore } from '@/store/modules/auth';",
    insert:
      "\nimport { useCubeAiEntry } from '@/jdy2/cube-ai/ui'; // jdy2-cube-ai: empty import" +
      "\nimport CubeAiEmptyStart from '@/jdy2/cube-ai/ui/empty-start.vue';",
  });
  patch({
    file: preview,
    marker: 'const { empty: cubeAiEmpty } = useCubeAiEntry();',
    anchor: "const canMaintainFormDesigner = computed(() => authStore.formDesignerMaintainAccess === 'edit');\n",
    insert: 'const { empty: cubeAiEmpty } = useCubeAiEntry();\n',
  });
  patch({
    file: preview,
    marker: 'v-else-if="!activeLeaf && cubeAiEmpty"',
    anchor: '      <div\n        v-else\n        class="h-full min-h-200px flex flex-col',
    before: true,
    insert: '      <div v-else-if="!activeLeaf && cubeAiEmpty" class="h-full min-h-200px flex">\n        <CubeAiEmptyStart />\n      </div>\n\n',
  });

  // ---------- 4. 设计器旧的 AI 助手 ----------
  const designer = src('views/form-designer/index.vue');
  patch({
    file: designer,
    marker: 'jdy2-cube-ai: hide old ai',
    anchor: "const leftPanelTab = ref<'palette' | 'ai'>('palette');\n",
    insert: 'const { on: cubeAiOn } = useCubeAiEntry(); // jdy2-cube-ai: hide old ai\n',
  });
  patch({
    file: designer,
    marker: 'jdy2-cube-ai: designer import',
    anchor: "import DesignerHeader from './components/designer-header.vue';",
    before: true,
    insert: "import { useCubeAiEntry } from '@/jdy2/cube-ai/ui'; // jdy2-cube-ai: designer import\n",
  });
  replace(
    designer,
    '<ElTabPane v-if="!cubeAiOn" name="ai" label="AI 助手" :lazy="true">',
    '<ElTabPane name="ai" label="AI 助手" :lazy="true">',
    '<ElTabPane v-if="!cubeAiOn" name="ai" label="AI 助手" :lazy="true">',
  );

  const shell = src('views/form-designer/components/designer-canvas-shell.vue');
  patch({
    file: shell,
    marker: 'jdy2-cube-ai: shell import',
    anchor: "import { useAiWorkspaceBridge } from '../composables/use-ai-workspace-bridge';",
    before: true,
    insert: "import { useCubeAiEntry } from '@/jdy2/cube-ai/ui'; // jdy2-cube-ai: shell import\n",
  });
  replace(
    shell,
    '!emptyGuideDismissed.value && !cubeAiOn.value);',
    'const showEmptyGuide = computed(() => isCanvasEmpty.value && !emptyGuideDismissed.value);',
    'const { on: cubeAiOn } = useCubeAiEntry();\nconst showEmptyGuide = computed(() => isCanvasEmpty.value && !emptyGuideDismissed.value && !cubeAiOn.value);',
  );
}

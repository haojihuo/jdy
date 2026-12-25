/**
 * 分文件补丁 · 自动化评审修改的前端（2026-12-23）：只管没有 overlay 副本的三个上游文件，其余改动在 overlay/vueweb/src 里。
 *   system-manage/index.vue                    从失败提醒点进来：打开那条规则的执行记录
 *   system-manage/.../table.vue                工具栏「自动化」入口；批量 AI 写回不改单据状态、按字段标识写
 *   system-manage/service/use-system-manage-page.ts   编辑已提交的普通单子时不显示「保存草稿」
 * 排在最后（在 auto-ui、主脚本第 17 组之后）；跑几遍结果一样。
 */
const OPS = [
  {
    "file": "src/views/cube/system-manage/index.vue",
    "search": "import { Lock } from '@element-plus/icons-vue';\nimport AggregatePageRuntime from '@/views/aggregate-page/runtime/index.vue';\n",
    "replacement": "import { Lock } from '@element-plus/icons-vue';\nimport { useAuthStore } from '@/store/modules/auth';\nimport AggregatePageRuntime from '@/views/aggregate-page/runtime/index.vue';\n"
  },
  {
    "file": "src/views/cube/system-manage/index.vue",
    "search": "\ntype LinkNode = NonNullable<(typeof page.selectedNode)['value']>;\n",
    "replacement": "\nconst DocgenRulesDialog = defineAsyncComponent(() => import('@/views/docgen/rules-dialog.vue'));\n\n/** 自动化失败提醒点进来的：打开那条规则的执行记录 */\nconst runs = reactive({ visible: false, systemId: 0, columnId: 0, title: '', focus: { ruleId: 0, triggerId: 0 } });\n\ntype LinkNode = NonNullable<(typeof page.selectedNode)['value']>;\n"
  },
  {
    "file": "src/views/cube/system-manage/index.vue",
    "search": "const router = useRouter();\nconst linked = reactive({ visible: false, systemId: 0, columnId: 0, recordId: '', title: '' });\n",
    "replacement": "const router = useRouter();\nconst authStore = useAuthStore();\nconst linked = reactive({ visible: false, systemId: 0, columnId: 0, recordId: '', title: '' });\n"
  },
  {
    "file": "src/views/cube/system-manage/index.vue",
    "search": "  openWhenReady = false;\n  const { columnId: _column, recordId: _record, ...query } = route.query;\n  router.replace({ path: route.path, query }).catch(() => undefined);\n",
    "replacement": "  openWhenReady = false;\n  const { columnId: _column, recordId: _record, automation: _automation, ruleId: _rule, triggerId: _trigger, ...query } = route.query;\n  router.replace({ path: route.path, query }).catch(() => undefined);\n"
  },
  {
    "file": "src/views/cube/system-manage/index.vue",
    "search": "\n// 排在「栏目树变了就选第一张表单」之后执行，所以这里选的算数\n",
    "replacement": "\n/** 不是管理员的，规则看不了：就按普通列表显示 */\nasync function openRuns(ruleId: number, at: { systemId: number; columnId: number; title: string }) {\n  const triggerId = Number(route.query.triggerId) || 0;\n  const access = authStore.formDesignerMaintainAccess ?? (await authStore.refreshFormDesignerMaintainAccess());\n  if (access === 'edit') Object.assign(runs, { ...at, focus: { ruleId, triggerId }, visible: true });\n}\n\nwatch(\n  () => runs.visible,\n  (open) => {\n    if (!open && route.query.automation) clearLink();\n  },\n);\n\n// 排在「栏目树变了就选第一张表单」之后执行，所以这里选的算数\n"
  },
  {
    "file": "src/views/cube/system-manage/index.vue",
    "search": "watch(\n  () => [page.treeData.value, page.treeLoading.value, route.query.systemId, route.query.columnId, route.query.recordId] as const,\n  ([tree, treeLoading, rawSystem, rawColumn, rawRecord], before) => {\n",
    "replacement": "watch(\n  () => [page.treeData.value, page.treeLoading.value, route.query.systemId, route.query.columnId, route.query.recordId, route.query.triggerId] as const,\n  ([tree, treeLoading, rawSystem, rawColumn, rawRecord], before) => {\n"
  },
  {
    "file": "src/views/cube/system-manage/index.vue",
    "search": "    const node = findColumnNode(tree as LinkNode[], columnId);\n    const key = `${systemId}/${columnId}/${recordId}`;\n    if (key === handledLink) return;\n",
    "replacement": "    const node = findColumnNode(tree as LinkNode[], columnId);\n    const ruleId = route.query.automation === '1' ? Number(route.query.ruleId) || 0 : 0;\n    const key = `${systemId}/${columnId}/${recordId}/${ruleId}/${route.query.triggerId ?? ''}`;\n    if (key === handledLink) return;\n"
  },
  {
    "file": "src/views/cube/system-manage/index.vue",
    "search": "    page.selectedNodeId.value = node.id;\n    if (!recordId) return;\n",
    "replacement": "    page.selectedNodeId.value = node.id;\n    if (ruleId > 0) openRuns(ruleId, { systemId, columnId, title: node.name });\n    if (!recordId) return;\n"
  },
  {
    "file": "src/views/cube/system-manage/index.vue",
    "search": "    />\n  </div>\n",
    "replacement": "    />\n    <DocgenRulesDialog\n      v-if=\"runs.columnId\"\n      v-model:visible=\"runs.visible\"\n      :system-id=\"runs.systemId\"\n      :column-id=\"runs.columnId\"\n      :column-name=\"runs.title\"\n      :focus=\"runs.focus\"\n    />\n  </div>\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "import { systemManagePageKey } from '../../service/system-manage-page-key';\nimport { mapSubformLineItemsToRows } from '../../runtime/instance';\nimport {\n",
    "replacement": "import { systemManagePageKey } from '../../service/system-manage-page-key';\nimport { buildInstanceEditPayloadFromSchema, mapDetailToDialogModel, mapSubformLineItemsToRows } from '../../runtime/instance';\nimport {\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "} from '../../runtime/dialog-values';\nimport { resolveCubeFieldKey } from '../../runtime/form-runtime-adapter';\nimport {\n",
    "replacement": "} from '../../runtime/dialog-values';\nimport { cubeModelToRuntimeModel, resolveCubeFieldKey } from '../../runtime/form-runtime-adapter';\nimport {\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "import DocgenGenerateDialog from '@/views/docgen/generate-dialog.vue';\nimport { type DocgenAvailableRule, fetchAvailableDocgenRules } from '@/service/api/docgen';\n",
    "replacement": "import DocgenGenerateDialog from '@/views/docgen/generate-dialog.vue';\nimport DocgenAutomationEntry from '@/views/docgen/automation-entry.vue';\nimport { type DocgenAvailableRule, fetchAvailableDocgenRules } from '@/service/api/docgen';\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "  loadRowRuntimeModel,\n  getRowMongoId,\n",
    "replacement": "  loadRowRuntimeModel,\n  loadInstanceDetail,\n  getRowMongoId,\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "}\nasync function aiBatchLoadDetail(mongoId: string) {\n",
    "replacement": "}\n/** 直接取单据最新内容；取不到就报错，不拿列表里的旧内容顶替（追加要接在最新内容后面） */\nasync function aiBatchLoadDetail(mongoId: string) {\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "async function aiBatchLoadDetail(mongoId: string) {\n  const row = dynamicTableRows.value.find((r) => getRowMongoId(r) === mongoId);\n  if (!row) return { root_values: {} };\n  const model = await loadRowRuntimeModel(row);\n  return { root_values: model };\n}\n",
    "replacement": "async function aiBatchLoadDetail(mongoId: string) {\n  const detail = await loadInstanceDetail(mongoId);\n  const model = mapDetailToDialogModel(detail, aiBatchFields.value);\n  return { root_values: cubeModelToRuntimeModel(model, aiBatchFields.value), updated_at: detail.updated_at };\n}\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "}\nasync function aiBatchPatchRow(mongoId: string, rootValues: Record<string, unknown>) {\n  await patchInstance({ mongo_instance_id: mongoId, root_values: rootValues, submit_mode: 'draft' });\n}\n",
    "replacement": "}\nasync function aiBatchPatchRow(mongoId: string, rootValues: Record<string, unknown>, updatedAt?: string | null) {\n  // 识别结果按字段 id 给，单据里按字段标识存；不带 submit_mode，已提交的仍是已提交，草稿仍是草稿\n  const keys = new Map(aiBatchFields.value.filter((f) => Object.hasOwn(rootValues, f.id)).map((f) => [resolveCubeFieldKey(f), f.id]));\n  const model = Object.fromEntries([...keys].map(([key, id]) => [key, rootValues[id]]));\n  const { root_values: all } = buildInstanceEditPayloadFromSchema(aiBatchFields.value, model);\n  const root_values = Object.fromEntries(Object.entries(all).filter(([key]) => keys.has(key)));\n  await patchInstance({ mongo_instance_id: mongoId, root_values, expected_updated_at: updatedAt });\n}\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "        </ElButton>\n      </div>\n",
    "replacement": "        </ElButton>\n        <DocgenAutomationEntry :system-id=\"Number(currentSystemId)\" :column-id=\"Number(currentColumnId)\" :column-name=\"rightTitle\" />\n      </div>\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "  const rowDialogIsDraft = ref(false);\n  const rowDialogModel = ref<Record<string, any>>({});\n",
    "replacement": "  const rowDialogIsDraft = ref(false);\n  /** 正在编辑的这张是不是已经提交；拿不到状态时为 false */\n  const rowDialogIsSubmitted = ref(false);\n  const rowDialogModel = ref<Record<string, any>>({});\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "    const mode = rowDialogMode.value;\n    if (mode === 'create' && !canCreateByPublish.value) return false;\n    if (mode === 'edit' && !canMutateByPublish.value) return false;\n    const formSchema = selectedFd.value?.schema?.formSchema as Record<string, unknown> | undefined;\n    const buttonConfig = formSchema?.buttonConfig as Record<string, unknown> | undefined;\n    return buttonConfig?.draft === true;\n",
    "replacement": "    const mode = rowDialogMode.value;\n    if (mode === 'create' && !canCreateByPublish.value) return false;\n    if (mode === 'edit' && !canMutateByPublish.value) return false;\n    // 已提交的普通单子不能再变回草稿；流程表单（撤回、退回后）照旧\n    if (mode === 'edit' && rowDialogIsSubmitted.value && !isFlowFormColumn.value) return false;\n    const formSchema = selectedFd.value?.schema?.formSchema as Record<string, unknown> | undefined;\n    const buttonConfig = formSchema?.buttonConfig as Record<string, unknown> | undefined;\n    return buttonConfig?.draft === true;\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "    rowDialogIsDraft.value = false;\n    editingRowId.value = null;\n",
    "replacement": "    rowDialogIsDraft.value = false;\n    rowDialogIsSubmitted.value = false;\n    editingRowId.value = null;\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "    rowDialogIsDraft.value = getRowStatus(row) === 'draft';\n    runtimeDialogModelReady.value = false;\n",
    "replacement": "    rowDialogIsDraft.value = getRowStatus(row) === 'draft';\n    rowDialogIsSubmitted.value = false;\n    runtimeDialogModelReady.value = false;\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "          editingInstanceUpdatedAt.value = detail.updated_at || null;\n          rowDialogModel.value = mapDetailToDialogModel(\n",
    "replacement": "          editingInstanceUpdatedAt.value = detail.updated_at || null;\n          rowDialogIsSubmitted.value = detail.status === 'submitted';\n          rowDialogModel.value = mapDetailToDialogModel(\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "    loadRowRuntimeModel,\n    getRowMongoId,\n",
    "replacement": "    loadRowRuntimeModel,\n    loadInstanceDetail,\n    getRowMongoId,\n"
  }
];

export default function autoFrontend2({ vueweb, path, fs, patchReplaceAll }) {
  if (!vueweb) return;
  for (const op of OPS) {
    const file = path.join(vueweb, op.file);
    // 替换后的文字里仍可能含原片段，先看打过没有
    if (fs.existsSync(file) && fs.readFileSync(file, 'utf8').includes(op.replacement)) continue;
    patchReplaceAll({ ...op, file, marker: op.replacement, expect: 1 });
  }
}

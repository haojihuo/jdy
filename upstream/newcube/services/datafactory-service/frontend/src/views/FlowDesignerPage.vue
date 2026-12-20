<script setup lang="ts">
import axios from 'axios'
import { Delete } from '@element-plus/icons-vue'
import { ElMessage } from 'element-plus'
import { computed, nextTick, onMounted, onUnmounted, ref, useTemplateRef, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useFlowDesignerStore, type LoadedFlowEdgeRow, type LoadedFlowNodeRow } from '../stores/flowDesigner'
import type { FlowNode, FlowNodeType } from '../types/flow'
import { AGGREGATE_FUNCS, type AggregateGroupField, type AggregateMetricField } from '../types/flowAggregate'
import JoinConfigPanel from '../components/data-factory/join/JoinConfigPanel.vue'
import JoinExamplePanel from '../components/data-factory/join/JoinExamplePanel.vue'
import SourceSelectModal from '../components/SourceSelectModal.vue'
import FlatDataPreviewTable from '../components/data-factory/preview/FlatDataPreviewTable.vue'
import AggregateConfigForm from '../components/designer/config/AggregateConfigForm.vue'
import CleanNodeConfigForm from '../components/designer/config/CleanNodeConfigForm.vue'
import type { CleanNodeConfig } from '../types/cleanNode'
import { http } from '../api/http'
import { buildAggregatePreview } from '../utils/aggregatePreview'
import { buildCleanPreviewShape, normalizeCleanConfig } from '../utils/cleanNodePreview'
import {
  buildSelectedFieldsFromUpstreamOutput,
  defaultCleanConfigFromUpstreamShape,
  mergeSelectedFieldsFromUpstream,
  upstreamFormulaFieldNames,
} from '../utils/columnSettingOutput'
import {
  collectFilterTreeValidationErrors,
  collectInvalidFilterOperators,
  FILTER_PUBLISH_ALLOWED_OPS,
} from '../utils/filterTree'
import { buildFieldSchemasFromPreview } from '../utils/cleanUpstreamFieldSchema'
import FilterConfigPanel from '../components/data-factory/filter/FilterConfigPanel.vue'
import DedupeConfigPanel from '../components/data-factory/dedupe/DedupeConfigPanel.vue'
import {
  applyRowFilterPreview,
  readRowFilterConfig,
  collectRowFilterValidationErrors,
  type RowFilterConfig,
} from '../utils/rowFilterPreview'
import {
  applyDedupePreview,
  readDedupeConfig,
  collectDedupeValidationErrors,
  type DedupeConfig,
} from '../utils/dedupePreview'
import { inputSelectFieldCodesFingerprint } from '../utils/inputNodeOutputFields'
import {
  buildInputFieldsForInspector,
  normalizeApiFieldRow,
  type InputSourceFieldItem,
} from '../utils/inputSourceFields'
import {
  buildInputSourcePreviewDisplay,
  parseDataSourcePreviewPayload,
  type JoinSourcePreviewEntry,
} from '../utils/previewSubtableJoin'
import { getDefaultNodeName } from '../utils/nodeDefaultNames'
import { buildFlowOrthogonalPath, computeFlowAutoLayoutPositions } from '../utils/flowAutoLayout'
import {
  buildBranchColumnMeta,
  buildUnionStack,
  collectRenameAliasesFromCleanConfig,
  dedupeUnionResultFieldsByKey,
  hasUnionSavedResultFields,
  newUnionFieldId,
  nodeConfigToNormRows,
  normalizeUnionMappingRows,
  parseUnionResultFieldRow,
  readUnionPostProcessOptions,
  resolveUnionNormRowsFromBranches,
  unionNormRowsFromSavedConfig,
  syncUnionSchemaFromBranches,
  unionResultFieldTooltip,
  unionSchemaSignature,
  type UnionBranchUpstreamMeta,
  type UnionEmptyFillMode,
  type UnionPostProcessOptions,
  type UnionResultField,
} from '../utils/unionNodeConfig'

const route = useRoute()
const router = useRouter()
const store = useFlowDesignerStore()

/** 左侧 palette 是否展示「清洗」节点（临时隐藏入口；画布已有 filter 节点与保存逻辑不受影响） */
const PALETTE_SHOW_CLEAN_NODE = false

function isColumnSettingNodeType(type: string | undefined): boolean {
  return type === 'filter' || type === 'field'
}

/** 已落库的数据流 id（来自保存接口或列表「编辑」进入时的 query.flowId） */
const savedFlowId = ref<number | null>(null)
const saveLoading = ref(false)
const saveMessage = ref('')
const publishLoading = ref(false)
/** 0 未发布 1 已发布（与后端 df_flows.publish_status 一致） */
const flowPublishStatus = ref(0)
const flowPublishVersion = ref(0)
const flowPublishedAtIso = ref<string | null>(null)

const titleEditing = ref(false)
const titleDraft = ref('')
const titleBeforeEdit = ref('')
const titleInputRef = useTemplateRef<HTMLInputElement>('flowTitleInput')
const outputDatasetInputRef = useTemplateRef<HTMLInputElement>('outputDatasetInput')
/** 标题同步数据库后的轻提示（已同步 / 失败 / 未落库提示） */
const titleRemoteHint = ref('')
let titleFinishLock = false
let titleHintTimer: number | null = null

function showTitleHint(text: string, clearMs: number): void {
  titleRemoteHint.value = text
  if (titleHintTimer !== null) window.clearTimeout(titleHintTimer)
  titleHintTimer = window.setTimeout(() => {
    titleRemoteHint.value = ''
    titleHintTimer = null
  }, clearMs)
}

function startEditTitle(): void {
  titleBeforeEdit.value = store.flowName
  titleDraft.value = store.flowName
  titleEditing.value = true
  nextTick(() => {
    titleInputRef.value?.focus()
    titleInputRef.value?.select()
  })
}

function cancelTitleEdit(): void {
  titleDraft.value = store.flowName
  titleEditing.value = false
}

/**
 * 失焦 / Enter：写入 store；若已存在 flow_id 则 PATCH 同步 df_flows.flow_name。
 */
async function finishTitleEdit(): Promise<void> {
  if (titleFinishLock || !titleEditing.value) return
  titleFinishLock = true
  try {
    store.setFlowName(titleDraft.value)
    titleEditing.value = false

    const fid = savedFlowId.value
    const appId = resolveAppId()
    if (!fid) {
      showTitleHint('首次点击「保存」画布后，标题会一并写入数据库', 4500)
      return
    }

    try {
      const { data } = await http.patch('/api/v1/flows/title', {
        app_id: appId,
        flow_id: fid,
        flow_name: store.flowName,
      })
      const serverName = data?.data?.flow_name
      if (typeof serverName === 'string' && serverName.trim() !== '') {
        store.setFlowName(serverName)
      }
      showTitleHint('标题已同步到数据库', 2200)
    } catch (e: unknown) {
      store.setFlowName(titleBeforeEdit.value)
      let msg = '标题同步失败，已恢复修改前名称'
      if (axios.isAxiosError(e)) {
        const body = e.response?.data as { message?: string } | undefined
        if (typeof body?.message === 'string' && body.message) msg = body.message
      }
      showTitleHint(msg, 5000)
    }
  } finally {
    titleFinishLock = false
  }
}

function onTitleBlur(): void {
  if (!titleEditing.value) return
  void finishTitleEdit()
}

function onTitleKeydown(ev: KeyboardEvent): void {
  if (ev.key === 'Enter') {
    ev.preventDefault()
    void finishTitleEdit()
  } else if (ev.key === 'Escape') {
    ev.preventDefault()
    cancelTitleEdit()
  }
}
const canvasRef = ref<HTMLElement | null>(null)
const bottomTab = ref<'config' | 'fields'>('config')
const sourceModalVisible = ref(false)
const pendingAddInputAt = ref<{ x: number; y: number } | null>(null)
const pendingReplaceInputNodeId = ref<string | null>(null)
const dragLinkFromId = ref<string | null>(null)
const dragLinkToId = ref<string | null>(null)
const dragLinkMouse = ref<{ x: number; y: number } | null>(null)
const connectError = ref('')
const validationMessage = ref('')
const hoveredEdgeId = ref<string | null>(null)
/** 当前选中的连接线 id（SVG 边；与节点选中互斥展示高亮） */
const selectedEdgeId = ref<string | null>(null)
let connectErrorTimer: number | null = null
const inspectorError = ref('')
const fieldsLoading = ref(false)
const previewLoading = ref(false)
const inputFields = ref<InputSourceFieldItem[]>([])
const previewColumns = ref<string[]>([])
const previewRows = ref<Array<Record<string, unknown>>>([])
/** /fields 接口原始元数据（未与 preview 合并） */
const rawFieldsCache = ref<Record<string, InputSourceFieldItem[]>>({})
/** df_data_sources.source_type，供 mysql 扁平原表字段展示策略 */
const sourceTypeByCode = ref<Record<string, string>>({})
/** 检查器合并字段（fields + preview + layout），供勾选与下游 meta 共用 */
const inspectorFieldsCache = ref<Record<string, InputSourceFieldItem[]>>({})
const fieldsCache = ref<Record<string, InputSourceFieldItem[]>>({})
const previewCache = ref<Record<string, JoinSourcePreviewEntry>>({})
/** 清洗节点「数据预览」分页：默认每页 100 条 */
const cleanPreviewPage = ref(1)
const cleanPreviewPageSize = ref(100)
const selectedFieldCodes = ref<string[]>([])
/** 底部配置/预览面板高度（可拖拽调节），默认略大于最小高度以符合「预览为主」的交互 */
const inspectorHeight = ref(320)

const NODE_WIDTH = 160
const NODE_CENTER_Y = 26
const NODE_HEIGHT = 52
const MIN_ZOOM = 0.4
const MAX_ZOOM = 1.8
/** 从 canvas_json 恢复视图时允许的「放大」上限；超过则不采用保存的 zoom/pan，避免列表进画布即 180% 等观感 */
const RESTORED_VIEW_ZOOM_MAX = 1
const zoom = ref(1)
const pan = ref({ x: 80, y: 70 })
const isPanning = ref(false)

function displayNodeTitle(node: FlowNode): string {
  const t = (node.name ?? '').trim()
  return t === '' ? getDefaultNodeName(node.type) : node.name
}

const nodeSubLabelMap: Record<FlowNodeType, string> = {
  input: '数据输入',
  join: '数据关联',
  union: '数据合并',
  aggregate: '聚合计算',
  filter: '数据清洗',
  field: '列设置',
  row_filter: '数据筛选',
  dedupe: '数据去重',
  output: '结果输出',
}

/** 画布节点副标题：输出节点展示「输出数据集」名称（与下方配置同步），未填写时回退为类型说明 */
function nodeCanvasSubtitle(node: FlowNode): string {
  if (node.type === 'output') {
    const c = node.config as Record<string, unknown> | null | undefined
    let raw = ''
    if (c && typeof c === 'object') {
      if (Object.prototype.hasOwnProperty.call(c, 'output_dataset_name') && typeof c.output_dataset_name === 'string') {
        raw = c.output_dataset_name
      } else if (typeof c.outputDatasetName === 'string') {
        raw = c.outputDatasetName
      }
    }
    const t = raw.trim()
    if (t !== '') return t
  }
  return nodeSubLabelMap[node.type]
}

/** 左侧 palette 进入「点击画布放置」模式；与画布节点选中态分离，避免误触重复添加 */
const placementNodeType = ref<FlowNodeType | null>(null)
const PAN_CLICK_MOVE_THRESHOLD = 5

const viewportTransform = computed(() => ({
  transform: `translate(${pan.value.x}px, ${pan.value.y}px) scale(${zoom.value})`,
}))

function buildCurvePath(x1: number, y1: number, x2: number, y2: number): string {
  const dx = Math.max(40, Math.abs(x2 - x1) * 0.45)
  const c1x = x1 + dx
  const c2x = x2 - dx
  return `M ${x1} ${y1} C ${c1x} ${y1}, ${c2x} ${y2}, ${x2} ${y2}`
}

const edgeLayerBox = computed(() => {
  const b = canvasBounds.value
  return {
    left: b.minX,
    top: b.minY,
    width: b.width,
    height: b.height,
  }
})

const persistedEdgeLines = computed(() =>
  store.edges.map((e) => {
    const from = store.nodes.find((n) => n.id === e.from)
    const to = store.nodes.find((n) => n.id === e.to)
    if (!from || !to) return null
    return {
      id: e.id,
      x1: from.x + NODE_WIDTH - edgeLayerBox.value.left,
      y1: from.y + NODE_CENTER_Y - edgeLayerBox.value.top,
      x2: to.x - edgeLayerBox.value.left,
      y2: to.y + NODE_CENTER_Y - edgeLayerBox.value.top,
      fromId: from.id,
      toId: to.id,
    }
  }).filter(Boolean) as Array<{ id: string; x1: number; y1: number; x2: number; y2: number; fromId: string; toId: string }>,
)

const transientEdgeLine = computed(() => {
  if (!dragLinkFromId.value || !dragLinkMouse.value) return null
  const from = store.nodes.find((n) => n.id === dragLinkFromId.value)
  if (!from) return null
  let x2 = dragLinkMouse.value.x
  let y2 = dragLinkMouse.value.y
  if (dragLinkToId.value) {
    const to = store.nodes.find((n) => n.id === dragLinkToId.value)
    if (to) {
      x2 = to.x
      y2 = to.y + NODE_CENTER_Y
    }
  }
  return {
    id: '__temp__',
    x1: from.x + NODE_WIDTH - edgeLayerBox.value.left,
    y1: from.y + NODE_CENTER_Y - edgeLayerBox.value.top,
    x2: x2 - edgeLayerBox.value.left,
    y2: y2 - edgeLayerBox.value.top,
    path: buildCurvePath(
      from.x + NODE_WIDTH - edgeLayerBox.value.left,
      from.y + NODE_CENTER_Y - edgeLayerBox.value.top,
      x2 - edgeLayerBox.value.left,
      y2 - edgeLayerBox.value.top,
    ),
  }
})

const canvasBounds = computed(() => {
  if (!store.nodes.length) return { minX: 0, minY: 0, maxX: 1000, maxY: 700, width: 1000, height: 700 }
  const xs = store.nodes.map((n) => n.x)
  const ys = store.nodes.map((n) => n.y)
  const minX = Math.min(...xs) - 80
  const minY = Math.min(...ys) - 80
  const maxX = Math.max(...xs) + NODE_WIDTH + 80
  const maxY = Math.max(...ys) + NODE_HEIGHT + 80
  return {
    minX,
    minY,
    maxX,
    maxY,
    width: Math.max(300, maxX - minX),
    height: Math.max(220, maxY - minY),
  }
})

const minimap = computed(() => {
  const W = 190
  const H = 130
  const b = canvasBounds.value
  const scale = Math.min(W / b.width, H / b.height)
  const mapW = b.width * scale
  const mapH = b.height * scale
  const offsetX = (W - mapW) / 2
  const offsetY = (H - mapH) / 2
  return { W, H, b, scale, mapW, mapH, offsetX, offsetY }
})

const minimapNodes = computed(() => {
  const m = minimap.value
  return store.nodes.map((n) => ({
    id: n.id,
    x: (n.x - m.b.minX) * m.scale + m.offsetX,
    y: (n.y - m.b.minY) * m.scale + m.offsetY,
    w: NODE_WIDTH * m.scale,
    h: NODE_HEIGHT * m.scale,
    type: n.type,
    selected: store.selectedNodeId === n.id,
  }))
})

const minimapViewport = computed(() => {
  const m = minimap.value
  if (!canvasRef.value) return { x: 0, y: 0, w: 50, h: 40 }
  const viewW = canvasRef.value.clientWidth / zoom.value
  const viewH = canvasRef.value.clientHeight / zoom.value
  const left = (-pan.value.x) / zoom.value
  const top = (-pan.value.y) / zoom.value
  return {
    x: (left - m.b.minX) * m.scale + m.offsetX,
    y: (top - m.b.minY) * m.scale + m.offsetY,
    w: Math.max(18, viewW * m.scale),
    h: Math.max(12, viewH * m.scale),
  }
})
void minimapNodes
void minimapViewport

const selectedJoinIncomingCount = computed(() => {
  const selected = store.selectedNode
  if (!selected || selected.type !== 'join') return 0
  return store.edges.filter((e) => e.to === selected.id).length
})

/** 关联节点出线数（进入下一环节） */
const selectedJoinOutgoingCount = computed(() => {
  const selected = store.selectedNode
  if (!selected || selected.type !== 'join') return 0
  return store.edges.filter((e) => e.from === selected.id).length
})

const selectedUnionIncomingCount = computed(() => {
  const selected = store.selectedNode
  if (!selected || selected.type !== 'union') return 0
  return incomingEdgesToNodeSorted(selected.id).length
})

const selectedUnionOutgoingCount = computed(() => {
  const selected = store.selectedNode
  if (!selected || selected.type !== 'union') return 0
  return store.edges.filter((e) => e.from === selected.id).length
})

const unionIncomingFromKey = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'union') return ''
  return incomingEdgesToNodeSorted(n.id).map((e) => e.from).join(',')
})

const unionPreviewReadinessKey = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'union') return ''
  const codes = collectLeafDatasetCodes(n.id)
  return codes.map((c) => `${c}:${joinSourcePreviewMap.value[c]?.columns?.length ?? 0}`).join('|')
})

/** 关联 / 合并 / 页签提示：右上角图标展开错误详情，避免遮挡操作区 */
const joinErrorsFabOpen = ref(false)
const unionErrorsFabOpen = ref(false)
const inspectorTabUnionOutgoingOpen = ref(false)
/** 画布侧可选左/内/右；旧数据 full 在加载时映射为 inner 以便与三档 UI 一致 */
const joinType = ref<'inner' | 'left' | 'right'>('inner')
/** code 与预览列名一致（field_name）；fieldCode 为库内 field_code，用于兼容旧画布里保存的连接键 */
const joinSourceFieldsMap = ref<Record<string, Array<{ code: string; name: string; fieldCode: string; type: string }>>>({})
const joinSourcePreviewMap = ref<Record<string, JoinSourcePreviewEntry>>({})
const joinVisibleFieldCodes = ref<string[]>([])
const outputVisibleFieldCodes = ref<string[]>([])
/** 合并结果列（并集顺序）；source 映射在 unionBranchFieldMaps[branchIndex][key] */
const unionResultFields = ref<UnionResultField[]>([])
const unionBranchFieldMaps = ref<Record<string, string>[]>([])
const unionEmptyFill = ref<UnionEmptyFillMode>('null')
const unionDedupeEnabled = ref(false)
const unionDedupeFieldKeys = ref<string[]>([])
/** 上次已同步的上游列签名，避免重复写回 config */
const unionLastSyncedSchemaSig = ref('')
/** 合并结果列拖拽排序 */
const unionColumnDragId = ref<string | null>(null)
/** 合并结果列名编辑前快照（按列 id），blur 时迁移各分支 field_map 的键，避免与 v-model 不同步 */
const unionResultKeySnapshotById = ref<Record<string, string>>({})
/** 合并结果列：点击后进入列名编辑态（仅一列） */
const unionResultEditingId = ref<string | null>(null)
const unionResultNameEditInput = useTemplateRef<HTMLInputElement>('unionResultNameEditInput')
/** 分支字段映射：点击单元格后弹出的选择器（固定定位，可向上翻转避免被裁切） */
type UnionBranchPickerState = {
  rfId: string
  branchIndex: number
  left: number
  top: number
  width: number
  maxHeight: number
  placement: 'below' | 'above'
}
const unionBranchPicker = ref<UnionBranchPickerState | null>(null)

const UNION_PICKER_GAP = 6
const UNION_PICKER_MAX_H = 320
const UNION_PICKER_MIN_H = 140

watch(unionBranchPicker, (v, _old, onCleanup) => {
  if (!v) return
  const onKey = (e: KeyboardEvent): void => {
    if (e.key === 'Escape') {
      unionBranchPicker.value = null
    }
  }
  window.addEventListener('keydown', onKey, true)
  onCleanup(() => window.removeEventListener('keydown', onKey, true))
})

watch(bottomTab, () => {
  closeUnionBranchPicker()
  unionResultEditingId.value = null
})

const joinConditionRows = ref<Array<{
  id: string
  leftField: string
  rightField: string
}>>([])

const joinIncomingNodeNames = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'join') return { left: '-', right: '-' }
  const inc = incomingEdgesToNodeSorted(n.id)
  const leftNode = store.nodes.find((x) => x.id === inc[0]?.from)
  const rightNode = store.nodes.find((x) => x.id === inc[1]?.from)
  return {
    left: leftNode?.name ?? '-',
    right: rightNode?.name ?? '-',
  }
})

/** 关联入线两侧直接上游节点 id（与落库边排序一致） */
const joinIncomingUpstreamNodeIds = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'join') return { left: '', right: '' }
  return getJoinIncomingUpstreamNodeIds(n.id)
})

const joinIncomingSourceCodes = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'join') return { left: '', right: '' }
  return getJoinIncomingSourceCodesByNodeId(n.id)
})

/** 驱动关联字段下拉：上游 preview 就绪后刷新列选项 */
const joinUpstreamPreviewKey = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'join') return ''
  const inc = incomingEdgesToNodeSorted(n.id)
  const codes = new Set<string>()
  for (const e of inc) {
    for (const c of collectLeafDatasetCodes(e.from)) {
      if (c) codes.add(c)
    }
  }
  const shapeSig = inc
    .map((e) => {
      const shape = buildUpstreamPreviewShape(e.from, new Set())
      return `${e.from}:${shape.columns.join(',')}`
    })
    .join('|')
  const mapSig = [...codes].map((c) => `${c}:${joinSourcePreviewMap.value[c]?.columns?.length ?? 0}`).join(';')
  return `${shapeSig}::${mapSig}`
})

const joinLeftFieldOptions = computed(() => {
  void joinUpstreamPreviewKey.value
  const { left: leftNodeId } = joinIncomingUpstreamNodeIds.value
  if (!leftNodeId) return []
  const shape = buildUpstreamPreviewShape(leftNodeId, new Set())
  const ds = getJoinIncomingSourceCodesByNodeId(store.selectedNode?.id ?? '').left
  return fieldOptionsFromPreviewColumns(shape.columns, ds)
})

const joinRightFieldOptions = computed(() => {
  void joinUpstreamPreviewKey.value
  const { right: rightNodeId } = joinIncomingUpstreamNodeIds.value
  if (!rightNodeId) return []
  const shape = buildUpstreamPreviewShape(rightNodeId, new Set())
  const ds = getJoinIncomingSourceCodesByNodeId(store.selectedNode?.id ?? '').right
  return fieldOptionsFromPreviewColumns(shape.columns, ds)
})

const joinAvailableColumns = computed(() => {
  void joinUpstreamPreviewKey.value
  const { left: leftNodeId, right: rightNodeId } = joinIncomingUpstreamNodeIds.value
  const leftCols = leftNodeId ? buildUpstreamPreviewShape(leftNodeId, new Set()).columns : []
  const rightCols = rightNodeId ? buildUpstreamPreviewShape(rightNodeId, new Set()).columns : []
  return mergeJoinPreviewColumnNames(leftCols, rightCols)
})

const joinPreviewVisibleColumns = computed(() => {
  if (!joinAvailableColumns.value.length) return []
  const picked = new Set(joinVisibleFieldCodes.value)
  return joinAvailableColumns.value.filter((c) => picked.has(c))
})

function setJoinType(t: 'inner' | 'left' | 'right'): void {
  joinType.value = t
  syncJoinConditionsToNode()
}

function getJoinIncomingUpstreamNodeIds(joinNodeId: string): { left: string; right: string } {
  const inc = incomingEdgesToNodeSorted(joinNodeId)
  return { left: inc[0]?.from ?? '', right: inc[1]?.from ?? '' }
}

/** 关联左右侧用于拉取数据源 preview/fields 的叶子 source_code（处理节点无 datasetCode） */
function getJoinIncomingSourceCodesByNodeId(joinNodeId: string): { left: string; right: string } {
  const { left, right } = getJoinIncomingUpstreamNodeIds(joinNodeId)
  const leftCodes = left ? collectLeafDatasetCodes(left) : []
  const rightCodes = right ? collectLeafDatasetCodes(right) : []
  return { left: leftCodes[0] ?? '', right: rightCodes[0] ?? '' }
}

/** 与落库边顺序一致：按 from 节点 id 排序，便于合并分支下标稳定 */
function incomingEdgesToNodeSorted(nodeId: string): Array<{ from: string; to: string }> {
  return store.edges
    .filter((e) => e.to === nodeId)
    .sort((a, b) => (a.from < b.from ? -1 : a.from > b.from ? 1 : 0))
}

/** 收集节点子图内所有输入数据源的 source_code（用于拉取 preview） */
function collectLeafDatasetCodes(nodeId: string, visited: Set<string> = new Set()): string[] {
  if (visited.has(nodeId)) return []
  visited.add(nodeId)
  const n = store.nodes.find((x) => x.id === nodeId)
  if (!n) return []
  if (n.type === 'input') {
    const code = typeof n.config?.datasetCode === 'string' ? n.config.datasetCode : ''
    return code ? [code] : []
  }
  if (n.type === 'join' || n.type === 'union') {
    const inc = incomingEdgesToNodeSorted(n.id)
    const acc: string[] = []
    for (const e of inc) {
      acc.push(...collectLeafDatasetCodes(e.from, visited))
    }
    return [...new Set(acc)]
  }
  if (n.type === 'aggregate') {
    const inc = incomingEdgesToNodeSorted(n.id)
    if (inc[0]) {
      return collectLeafDatasetCodes(inc[0].from, visited)
    }
    return []
  }
  if (isColumnSettingNodeType(n.type) || n.type === 'row_filter' || n.type === 'dedupe') {
    const inc = incomingEdgesToNodeSorted(n.id)
    if (inc[0]) {
      return collectLeafDatasetCodes(inc[0].from, visited)
    }
    return []
  }
  return []
}

/** 从任意上游节点解析需拉取 /api/.../preview 的数据源 source_code 列表 */
function collectPreviewSourceCodesFromUpstreamNode(upNode: FlowNode | undefined): string[] {
  if (!upNode) return []
  if (upNode.type === 'input') {
    const code = typeof upNode.config?.datasetCode === 'string' ? upNode.config.datasetCode : ''
    return code ? [code] : []
  }
  if (upNode.type === 'join' || upNode.type === 'union') {
    return collectLeafDatasetCodes(upNode.id)
  }
  if (upNode.type === 'aggregate') {
    return collectLeafDatasetCodes(upNode.id)
  }
  if (isColumnSettingNodeType(upNode.type)) {
    return collectLeafDatasetCodes(upNode.id)
  }
  if (upNode.type === 'row_filter' || upNode.type === 'dedupe') {
    return collectLeafDatasetCodes(upNode.id)
  }
  return []
}

async function fetchDataSourcePreviewEntry(sourceCode: string, appId: number): Promise<JoinSourcePreviewEntry> {
  try {
    const resp = await http.get(`/api/v1/data-sources/${encodeURIComponent(sourceCode)}/preview`, {
      params: { app_id: appId },
    })
    return parseDataSourcePreviewPayload(resp?.data?.data, normalizePreviewRows)
  } catch {
    return { columns: [], rows: [] }
  }
}

async function ensureSourcePreviewEntry(sourceCode: string, appId: number): Promise<void> {
  await ensureSourceFieldsMeta(sourceCode, appId)
  const prev = joinSourcePreviewMap.value[sourceCode]
  if (!shouldRefetchJoinSourcePreview(prev)) return
  const entry = await fetchDataSourcePreviewEntry(sourceCode, appId)
  joinSourcePreviewMap.value[sourceCode] = entry
  previewCache.value[sourceCode] = entry
  syncInspectorFieldsForSource(sourceCode)
}

function cacheSourceTypeFromFieldsPayload(sourceCode: string, payload: unknown): void {
  const data = payload as { source_type?: unknown; sourceType?: unknown } | null | undefined
  const t = String(data?.source_type ?? data?.sourceType ?? '').trim()
  if (t !== '') {
    sourceTypeByCode.value[sourceCode] = t
  }
}

function syncInspectorFieldsForSource(sourceCode: string): void {
  const raw = rawFieldsCache.value[sourceCode] ?? []
  const entry = joinSourcePreviewMap.value[sourceCode]
  let items: InputSourceFieldItem[] = raw
  if (entry?.columns?.length) {
    items = buildInputFieldsForInspector(
      raw,
      entry.columns,
      entry.rows_before_expand ?? entry.rows,
      entry.preview_layout,
      { sourceType: sourceTypeByCode.value[sourceCode] ?? null },
    )
  }
  inspectorFieldsCache.value[sourceCode] = items
  fieldsCache.value[sourceCode] = items
  joinSourceFieldsMap.value[sourceCode] = items.map((f) => ({
    code: f.field_code,
    name: f.field_name,
    fieldCode: f.field_code,
    type: f.field_type,
  }))
}

/** 输入节点：合并 fields + preview 后回显勾选（保留 hydrateInputSelectedFieldCodes 语义） */
function refreshInputInspectorFields(sourceCode: string): void {
  syncInspectorFieldsForSource(sourceCode)
  if (selectedInputSourceCode.value !== sourceCode) return
  const items = inspectorFieldsCache.value[sourceCode] ?? []
  inputFields.value = items
  hydrateInputSelectedFieldCodes(items.map((f) => f.field_code))
}

/** 为输出或分组节点预拉上游依赖的数据源 preview（写入 joinSourcePreviewMap），否则 buildUpstreamPreviewShape 无列 */
async function prefetchJoinSourcePreviewsForFlowTargets(targetNode: FlowNode): Promise<void> {
  if (
    targetNode.type !== 'output' &&
    targetNode.type !== 'aggregate' &&
    !isColumnSettingNodeType(targetNode.type) &&
    targetNode.type !== 'row_filter' &&
    targetNode.type !== 'dedupe'
  ) {
    return
  }
  const appId = resolveAppId()
  let needCodes: string[] = []
  if (targetNode.type === 'output') {
    const inEdge = store.edges.find((e) => e.to === targetNode.id)
    const up = inEdge ? store.nodes.find((n) => n.id === inEdge.from) : undefined
    needCodes = collectPreviewSourceCodesFromUpstreamNode(up)
  } else if (isColumnSettingNodeType(targetNode.type) || targetNode.type === 'row_filter' || targetNode.type === 'dedupe') {
    const inc = incomingEdgesToNodeSorted(targetNode.id)
    const up = inc[0] ? store.nodes.find((n) => n.id === inc[0].from) : undefined
    needCodes = collectPreviewSourceCodesFromUpstreamNode(up)
    needCodes = [...new Set(needCodes)].filter(Boolean)
  } else {
    for (const e of incomingEdgesToNodeSorted(targetNode.id)) {
      const up = store.nodes.find((n) => n.id === e.from)
      needCodes.push(...collectPreviewSourceCodesFromUpstreamNode(up))
    }
    needCodes = [...new Set(needCodes)].filter(Boolean)
  }
  for (const sourceCode of needCodes) {
    await ensureSourcePreviewEntry(sourceCode, appId)
  }
}

async function ensureSourceFieldsMeta(sourceCode: string, appId: number): Promise<void> {
  if (rawFieldsCache.value[sourceCode]?.length) {
    syncInspectorFieldsForSource(sourceCode)
    return
  }
  try {
    const resp = await http.get(`/api/v1/data-sources/${encodeURIComponent(sourceCode)}/fields`, {
      params: { app_id: appId },
    })
    cacheSourceTypeFromFieldsPayload(sourceCode, resp?.data?.data)
    const fields = (Array.isArray(resp?.data?.data?.fields) ? resp.data.data.fields : [])
      .map((row: unknown) => normalizeApiFieldRow(row))
      .filter((x: InputSourceFieldItem | null): x is InputSourceFieldItem => x !== null)
    rawFieldsCache.value[sourceCode] = fields
    syncInspectorFieldsForSource(sourceCode)
  } catch {
    rawFieldsCache.value[sourceCode] = []
    inspectorFieldsCache.value[sourceCode] = []
    fieldsCache.value[sourceCode] = []
    joinSourceFieldsMap.value[sourceCode] = []
  }
}

/**
 * 输出节点按「当前预览列」过滤勾选字段时，必须先确认上游预览已就绪。
 * join 两侧 data-source 的 preview 异步回填时，会先出现仅左表列的中间态，此时 merged 列不全，
 * 若立刻 filter 会永久丢掉 学号_right 等需右表参与合并后的列名（刷新后勾选与预览不一致）。
 */
function isOutputPreviewColumnListTrustworthy(): boolean {
  const selected = store.selectedNode
  if (!selected || selected.type !== 'output') return false
  if (!outputPreviewData.value.columns.length) return false
  const inEdge = store.edges.find((e) => e.to === selected.id)
  const upNode = inEdge ? store.nodes.find((x) => x.id === inEdge.from) : undefined
  if (!upNode) return false
  const map = joinSourcePreviewMap.value
  if (upNode.type === 'input') {
    const code = typeof upNode.config?.datasetCode === 'string' ? upNode.config.datasetCode : ''
    if (code && !Object.prototype.hasOwnProperty.call(map, code)) return false
    return true
  }
  if (upNode.type === 'join') {
    const codes = getJoinIncomingSourceCodesByNodeId(upNode.id)
    if (codes.left && !Object.prototype.hasOwnProperty.call(map, codes.left)) return false
    if (codes.right && !Object.prototype.hasOwnProperty.call(map, codes.right)) return false
    return true
  }
  if (upNode.type === 'union') {
    const codes = collectLeafDatasetCodes(upNode.id)
    for (const c of codes) {
      if (c && !Object.prototype.hasOwnProperty.call(map, c)) return false
    }
    return true
  }
  if (upNode.type === 'aggregate') {
    const codes = collectLeafDatasetCodes(upNode.id)
    for (const c of codes) {
      if (c && !Object.prototype.hasOwnProperty.call(map, c)) return false
    }
    return true
  }
  if (isColumnSettingNodeType(upNode.type) || upNode.type === 'row_filter' || upNode.type === 'dedupe') {
    const codes = collectLeafDatasetCodes(upNode.id)
    for (const c of codes) {
      if (c && !Object.prototype.hasOwnProperty.call(map, c)) return false
    }
    return true
  }
  return true
}

/** 从行对象取连接键：预览行键为 field_name；旧配置可能存 field_code；键与元数据列名不一致时做宽松匹配 */
function joinPreviewCell(
  row: Record<string, unknown>,
  fieldKey: string,
  opts: Array<{ code: string; name: string; fieldCode: string; type: string }>,
): string {
  return String(joinPreviewRowValue(row, fieldKey, opts) ?? '').trim()
}

/** 读取单元格原始值（用于合并行展示，与 joinPreviewCell 解析规则一致） */
function joinPreviewRowValue(
  row: Record<string, unknown>,
  colKey: string,
  opts: Array<{ code: string; name: string; fieldCode: string; type: string }>,
): unknown {
  const k = String(colKey ?? '').trim()
  if (!k) return null
  if (Object.prototype.hasOwnProperty.call(row, k)) return row[k]
  const hit = opts.find((o) => o.fieldCode === k || o.code === k || o.name === k)
  if (hit) {
    if (Object.prototype.hasOwnProperty.call(row, hit.code)) return row[hit.code]
    if (Object.prototype.hasOwnProperty.call(row, hit.name)) return row[hit.name]
    if (Object.prototype.hasOwnProperty.call(row, hit.fieldCode)) return row[hit.fieldCode]
  }
  for (const rk of Object.keys(row)) {
    if (String(rk).trim() === k) return row[rk]
  }
  return null
}

function applyJoinPreviewColumnProjection(
  mergedColumns: string[],
  rows: Array<Record<string, unknown>>,
  visibleFields?: string[],
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  if (!visibleFields || visibleFields.length === 0) {
    return { columns: mergedColumns, rows }
  }
  const visibleSet = new Set(visibleFields)
  const visibleCols = mergedColumns.filter((c) => visibleSet.has(c))
  const narrowed = rows.map((row) => {
    const line: Record<string, unknown> = {}
    for (const c of visibleCols) line[c] = row[c] ?? null
    return line
  })
  return { columns: visibleCols, rows: narrowed }
}

/** 关联预览合并后的输出列名（右表重名列加 _right 后缀） */
function mergeJoinPreviewColumnNames(leftCols: string[], rightCols: string[]): string[] {
  const rightRenameMap = new Map<string, string>()
  for (const c of rightCols) {
    rightRenameMap.set(c, leftCols.includes(c) ? `${c}_right` : c)
  }
  return [...leftCols, ...rightCols.map((c) => rightRenameMap.get(c) ?? c)]
}

/** 将上游预览列转为连接字段下拉项（列名与预览行键一致） */
function fieldOptionsFromPreviewColumns(
  columns: string[],
  datasetCode?: string,
): Array<{ code: string; name: string; fieldCode: string; type: string }> {
  const meta = datasetCode ? (joinSourceFieldsMap.value[datasetCode] ?? []) : []
  return columns.map((col) => {
    const k = String(col ?? '').trim()
    if (!k) return null
    const hit = meta.find((o) => o.code === k || o.name === k || o.fieldCode === k)
    return {
      code: k,
      name: k,
      fieldCode: String(hit?.fieldCode ?? k),
      type: String(hit?.type ?? 'string'),
    }
  }).filter((x): x is { code: string; name: string; fieldCode: string; type: string } => x !== null)
}

function buildJoinPreviewByConfig(params: {
  leftCode?: string
  rightCode?: string
  leftShape?: { columns: string[]; rows: Array<Record<string, unknown>> }
  rightShape?: { columns: string[]; rows: Array<Record<string, unknown>> }
  joinType: 'inner' | 'full' | 'left' | 'right'
  conds: Array<{ leftField: string; rightField: string }>
  visibleFields?: string[]
  leftFieldOpts?: Array<{ code: string; name: string; fieldCode: string; type: string }>
  rightFieldOpts?: Array<{ code: string; name: string; fieldCode: string; type: string }>
}): { columns: string[]; rows: Array<Record<string, unknown>> } {
  if (!params.conds.length) {
    return { columns: [], rows: [] }
  }
  const leftPreview =
    params.leftShape ??
    (params.leftCode ? joinSourcePreviewMap.value[params.leftCode] : undefined)
  const rightPreview =
    params.rightShape ??
    (params.rightCode ? joinSourcePreviewMap.value[params.rightCode] : undefined)
  const leftRows = leftPreview?.rows ?? []
  const rightRows = rightPreview?.rows ?? []
  const leftCols = leftPreview?.columns ?? []
  const rightCols = rightPreview?.columns ?? []
  if (!leftCols.length && !rightCols.length) {
    return { columns: [], rows: [] }
  }
  const leftOpts = params.leftFieldOpts ?? []
  const rightOpts = params.rightFieldOpts ?? []
  const mergedColumns = mergeJoinPreviewColumnNames(leftCols, rightCols)
  const rightRenameMap = new Map<string, string>()
  for (const c of rightCols) {
    rightRenameMap.set(c, leftCols.includes(c) ? `${c}_right` : c)
  }

  if (leftRows.length === 0 && rightRows.length === 0) {
    return applyJoinPreviewColumnProjection(mergedColumns, [], params.visibleFields)
  }

  const makeKey = (row: Record<string, unknown>, side: 'left' | 'right') =>
    params.conds
      .map((c) =>
        joinPreviewCell(row, side === 'left' ? c.leftField : c.rightField, side === 'left' ? leftOpts : rightOpts),
      )
      .join('||')
  const rightIndex = new Map<string, Array<{ row: Record<string, unknown>; idx: number }>>()
  rightRows.forEach((r, idx) => {
    const k = makeKey(r, 'right')
    const arr = rightIndex.get(k) ?? []
    arr.push({ row: r, idx })
    rightIndex.set(k, arr)
  })
  const buildRow = (l?: Record<string, unknown>, r?: Record<string, unknown>) => {
    const out: Record<string, unknown> = {}
    for (const c of leftCols) {
      out[c] = l ? joinPreviewRowValue(l, c, leftOpts) : null
    }
    for (const c of rightCols) {
      const alias = rightRenameMap.get(c) ?? c
      out[alias] = r ? joinPreviewRowValue(r, c, rightOpts) : null
    }
    return out
  }
  const rows: Array<Record<string, unknown>> = []
  const matchedRight = new Set<number>()
  for (const l of leftRows) {
    const k = makeKey(l, 'left')
    const matches = rightIndex.get(k) ?? []
    if (matches.length > 0) {
      for (const m of matches) {
        rows.push(buildRow(l, m.row))
        matchedRight.add(m.idx)
      }
    } else if (params.joinType === 'left' || params.joinType === 'full') {
      rows.push(buildRow(l, undefined))
    }
  }
  if (params.joinType === 'right' || params.joinType === 'full') {
    rightRows.forEach((r, idx) => {
      if (!matchedRight.has(idx)) rows.push(buildRow(undefined, r))
    })
  }
  return applyJoinPreviewColumnProjection(mergedColumns, rows, params.visibleFields)
}

/** 各合并入线分支：上游预览列（含列设置重命名）+ 重命名别名表 */
function unionDatasetTypeLookup(datasetCode: string): Record<string, string> {
  const out: Record<string, string> = {}
  const opts = joinSourceFieldsMap.value[datasetCode] ?? []
  for (const o of opts) {
    const name = String(o.name ?? o.code ?? '').trim()
    if (name) out[name] = String(o.type ?? 'string')
  }
  return out
}

function buildSingleUnionBranchMeta(
  fromNodeId: string,
  shape: { columns: string[] },
): UnionBranchUpstreamMeta {
  const parent = store.nodes.find((x) => x.id === fromNodeId)
  const isField = parent && isColumnSettingNodeType(parent.type)
  const ds = unionBranchPrimaryDatasetCodeByFromNode(fromNodeId)
  return {
    columns: [...shape.columns],
    renameAliases: isField
      ? collectRenameAliasesFromCleanConfig((parent!.config ?? {}) as Record<string, unknown>)
      : {},
    columnMeta: buildBranchColumnMeta(
      shape.columns,
      isField ? ((parent!.config ?? {}) as Record<string, unknown>) : null,
      ds ? unionDatasetTypeLookup(ds) : {},
    ),
  }
}

function buildUnionBranchUpstreamMeta(unionNodeId: string): UnionBranchUpstreamMeta[] {
  const inc = incomingEdgesToNodeSorted(unionNodeId)
  const vis = new Set<string>()
  return inc.map((e) => {
    const shape = buildUpstreamPreviewShape(e.from, vis)
    return buildSingleUnionBranchMeta(e.from, shape)
  })
}

function unionBranchPrimaryDatasetCodeByFromNode(fromNodeId: string): string {
  const codes = collectLeafDatasetCodes(fromNodeId)
  return codes[0] ?? ''
}

function normalizeUnionEditorState(): void {
  const deduped = dedupeUnionResultFieldsByKey(unionResultFields.value, unionBranchFieldMaps.value)
  unionResultFields.value = deduped.resultFields
  unionBranchFieldMaps.value = deduped.branchMaps
}

function applyUnionSchemaSyncFromUpstream(force = false): void {
  const n = store.selectedNode
  if (!n || n.type !== 'union') return
  const inc = incomingEdgesToNodeSorted(n.id)
  if (inc.length < 2) return
  const branches = buildUnionBranchUpstreamMeta(n.id)
  const codes = collectLeafDatasetCodes(n.id)
  if (codes.some((c) => !(joinSourcePreviewMap.value[c]?.columns?.length))) return
  if (branches.every((b) => b.columns.length === 0)) return
  const sig = unionSchemaSignature(branches)
  if (!force && sig === unionLastSyncedSchemaSig.value && unionResultFields.value.length > 0) return
  unionLastSyncedSchemaSig.value = sig
  const cfg = n.config as Record<string, unknown>
  const preserveResultKeysOnly =
    hasUnionSavedResultFields(cfg) &&
    unionResultFields.value.some((r) => String(r.key ?? '').trim() !== '')
  const synced = syncUnionSchemaFromBranches(
    branches,
    {
      resultFields: unionResultFields.value,
      branchMaps: unionBranchFieldMaps.value,
    },
    { preserveResultKeysOnly },
  )
  unionResultFields.value = synced.resultFields
  unionBranchFieldMaps.value = synced.branchMaps
  const validKeys = new Set(synced.resultFields.map((r) => String(r.key ?? '').trim()).filter(Boolean))
  unionDedupeFieldKeys.value = unionDedupeFieldKeys.value.filter((k) => validKeys.has(k))
  syncUnionConfigToNode()
}

function unionPostProcessOptionsFromEditor(): UnionPostProcessOptions {
  return {
    emptyFill: unionEmptyFill.value,
    dedupeEnabled: unionDedupeEnabled.value,
    dedupeFields: unionDedupeFieldKeys.value.map((k) => String(k).trim()).filter(Boolean),
  }
}

function hydrateUnionEditorFromNodeConfig(): void {
  const n = store.selectedNode
  if (!n || n.type !== 'union') {
    unionResultFields.value = []
    unionBranchFieldMaps.value = []
    unionEmptyFill.value = 'null'
    unionDedupeEnabled.value = false
    unionDedupeFieldKeys.value = []
    return
  }
  const bc = incomingEdgesToNodeSorted(n.id).length
  const cfg = n.config as Record<string, unknown>
  const rows = nodeConfigToNormRows(cfg, Math.max(bc, 1))
  const rfRaw = cfg.result_fields ?? cfg.resultFields
  const rfByKey = new Map<string, Record<string, unknown>>()
  if (Array.isArray(rfRaw)) {
    for (const row of rfRaw as Array<Record<string, unknown>>) {
      if (!row || typeof row !== 'object') continue
      const k = String(row.key ?? row.output_key ?? '').trim()
      if (k) rfByKey.set(k, row)
    }
  }
  unionResultFields.value = rows.map((r) =>
    parseUnionResultFieldRow(rfByKey.get(r.output_key) ?? { id: r.id, key: r.output_key }, r.output_key, r.id),
  )
  unionBranchFieldMaps.value =
    bc > 0
      ? Array.from({ length: bc }, (_, bi) => {
          const o: Record<string, string> = {}
          for (const r of rows) o[r.output_key] = r.branch_fields[bi] ?? ''
          return o
        })
      : []
  normalizeUnionEditorState()
  const post = readUnionPostProcessOptions(cfg)
  unionEmptyFill.value = post.emptyFill
  unionDedupeEnabled.value = post.dedupeEnabled
  unionDedupeFieldKeys.value = [...post.dedupeFields]
}

/** 发布/画布校验：合并映射是否可用于 UNION ALL（兼容新旧 config） */
function isUnionClientConfigValid(cfg: Record<string, unknown>, inc: number): boolean {
  if (inc < 2) return false
  const norm = nodeConfigToNormRows(cfg, inc)
  if (!norm.length) return false
  return norm.every((row) => row.branch_fields.slice(0, inc).some((x) => String(x ?? '').trim() !== ''))
}

/** 多条入线时纵向合并上游预览行（列取并集），与左侧字段列表合并规则一致，便于聚合预览与拖拽配置一致 */
function mergeAggregateUpstreamPreviewShapes(
  shapes: Array<{ columns: string[]; rows: Array<Record<string, unknown>> }>,
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  const nonEmpty = shapes.filter((s) => s.columns.length > 0 || s.rows.length > 0)
  if (nonEmpty.length === 0) return { columns: [], rows: [] }
  if (nonEmpty.length === 1) {
    const s = nonEmpty[0]

    return { columns: [...s.columns], rows: s.rows.map((r) => ({ ...r })) }
  }
  const columnOrder: string[] = []
  const seen = new Set<string>()
  for (const sh of nonEmpty) {
    for (const c of sh.columns) {
      if (!seen.has(c)) {
        seen.add(c)
        columnOrder.push(c)
      }
    }
  }
  const rows: Array<Record<string, unknown>> = []
  for (const sh of nonEmpty) {
    for (const r of sh.rows) {
      const line: Record<string, unknown> = {}
      for (const c of columnOrder) {
        line[c] = Object.prototype.hasOwnProperty.call(r, c) ? r[c] : null
      }
      rows.push(line)
    }
  }

  return { columns: columnOrder, rows }
}

export type BuildUpstreamPreviewOptions = {
  /** 清洗节点：仅取直接上游原始形状，避免在预览区二次套用清洗导致重命名后取不到列 */
  rawUpstreamOnly?: boolean
}

/** 为合并/输出预览解析任意上游节点形状（input / join / union） */
function buildUpstreamPreviewShape(
  nodeId: string,
  visited: Set<string> = new Set(),
  options?: BuildUpstreamPreviewOptions,
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  if (visited.has(nodeId)) return { columns: [], rows: [] }
  visited.add(nodeId)
  const n = store.nodes.find((x) => x.id === nodeId)
  if (!n) return { columns: [], rows: [] }
  if (n.type === 'input') {
    const code = typeof n.config?.datasetCode === 'string' ? n.config.datasetCode : ''
    const entry = code ? joinSourcePreviewMap.value[code] : undefined
    if (!entry?.columns?.length) return { columns: [], rows: [] }
    const cfg = (n.config ?? {}) as Record<string, unknown>
    const rawSel = cfg.select_field_codes ?? cfg.selectFieldCodes
    if (Array.isArray(rawSel) && rawSel.length === 0) {
      return { columns: [], rows: [] }
    }
    const selectedCodes = Array.isArray(rawSel) ? rawSel.map(String) : []
    const fieldItems = inspectorFieldsCache.value[code]
    return buildInputSourcePreviewDisplay(entry, selectedCodes, fieldItems)
  }
  if (n.type === 'join') {
    const inc = incomingEdgesToNodeSorted(n.id)
    if (inc.length < 2) return { columns: [], rows: [] }
    const codes = getJoinIncomingSourceCodesByNodeId(n.id)
    const leftShape = buildUpstreamPreviewShape(inc[0].from, visited)
    const rightShape = buildUpstreamPreviewShape(inc[1].from, visited)
    const conds = Array.isArray(n.config?.join_conditions)
      ? (n.config.join_conditions as Array<{ leftField: string; rightField: string }>).filter((x) => x.leftField && x.rightField)
      : []
    const jt = n.config?.join_type
    const type: 'inner' | 'full' | 'left' | 'right' =
      jt === 'full' || jt === 'left' || jt === 'right' ? jt : 'inner'
    return buildJoinPreviewByConfig({
      leftShape,
      rightShape,
      leftCode: codes.left,
      rightCode: codes.right,
      joinType: type,
      conds,
      visibleFields: undefined,
      leftFieldOpts: fieldOptionsFromPreviewColumns(leftShape.columns, codes.left),
      rightFieldOpts: fieldOptionsFromPreviewColumns(rightShape.columns, codes.right),
    })
  }
  if (n.type === 'union') {
    const inc = incomingEdgesToNodeSorted(n.id)
    if (inc.length < 2) return { columns: [], rows: [] }
    const branches: UnionBranchUpstreamMeta[] = []
    const shapes: Array<{ columns: string[]; rows: Array<Record<string, unknown>> }> = []
    for (const e of inc) {
      const shape = buildUpstreamPreviewShape(e.from, visited)
      shapes.push(shape)
      branches.push(buildSingleUnionBranchMeta(e.from, shape))
    }
    const maps = resolveUnionNormRowsFromBranches(branches, n.config as Record<string, unknown>)
    return buildUnionStack(
      shapes,
      normalizeUnionMappingRows(maps, inc.length),
      readUnionPostProcessOptions(n.config as Record<string, unknown>),
    )
  }
  if (n.type === 'aggregate') {
    const inc = incomingEdgesToNodeSorted(n.id)
    if (inc.length < 1) return { columns: [], rows: [] }
    const cfg = (n.config ?? {}) as Record<string, unknown>
    if (inc.length === 1) {
      const up = buildUpstreamPreviewShape(inc[0].from, visited)
      return buildAggregatePreview(up, cfg)
    }
    const shapes = inc.map((e) => buildUpstreamPreviewShape(e.from, visited))
    const merged = mergeAggregateUpstreamPreviewShapes(shapes)
    return buildAggregatePreview(merged, cfg)
  }
  if (isColumnSettingNodeType(n.type)) {
    const inc = incomingEdgesToNodeSorted(n.id)
    if (inc.length < 1) return { columns: [], rows: [] }
    const up = buildUpstreamPreviewShape(inc[0].from, visited, options)
    if (options?.rawUpstreamOnly) return up
    const cfg = (n.config ?? {}) as Record<string, unknown>
    return buildCleanPreviewShape(up.columns, up.rows, cfg)
  }
  if (n.type === 'row_filter') {
    const inc = incomingEdgesToNodeSorted(n.id)
    if (inc.length < 1) return { columns: [], rows: [] }
    const up = buildUpstreamPreviewShape(inc[0].from, visited)
    return applyRowFilterPreview(up.columns, up.rows, readRowFilterConfig((n.config ?? {}) as Record<string, unknown>))
  }
  if (n.type === 'dedupe') {
    const inc = incomingEdgesToNodeSorted(n.id)
    if (inc.length < 1) return { columns: [], rows: [] }
    const up = buildUpstreamPreviewShape(inc[0].from, visited)
    return applyDedupePreview(up.columns, up.rows, readDedupeConfig((n.config ?? {}) as Record<string, unknown>))
  }
  return { columns: [], rows: [] }
}

/** 列设置/清洗：直接上游节点的完整输出（含上游公式列与重命名），非 raw 原始列 */
function getCleanDirectUpstreamShape(nodeId: string): {
  columns: string[]
  rows: Array<Record<string, unknown>>
} {
  const inc = incomingEdgesToNodeSorted(nodeId)
  if (!inc[0]) return { columns: [], rows: [] }
  return buildUpstreamPreviewShape(inc[0].from, new Set())
}

const joinPreviewData = computed(() => {
  void joinUpstreamPreviewKey.value
  if (selectedJoinIncomingCount.value < 2 || !joinConditionRows.value.length) {
    return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> }
  }
  const { left: leftNodeId, right: rightNodeId } = joinIncomingUpstreamNodeIds.value
  const leftShape = leftNodeId ? buildUpstreamPreviewShape(leftNodeId, new Set()) : { columns: [], rows: [] }
  const rightShape = rightNodeId ? buildUpstreamPreviewShape(rightNodeId, new Set()) : { columns: [], rows: [] }
  const conds = joinConditionRows.value.filter((x) => x.leftField && x.rightField)
  const built = buildJoinPreviewByConfig({
    leftShape,
    rightShape,
    leftCode: joinIncomingSourceCodes.value.left,
    rightCode: joinIncomingSourceCodes.value.right,
    joinType: joinType.value,
    conds,
    leftFieldOpts: joinLeftFieldOptions.value,
    rightFieldOpts: joinRightFieldOptions.value,
  })
  return built
})

const outputPreviewData = computed(() => {
  const selected = store.selectedNode
  if (!selected || selected.type !== 'output') return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> }
  const inEdge = store.edges.find((e) => e.to === selected.id)
  if (!inEdge) return { columns: [], rows: [] }
  const upNode = store.nodes.find((n) => n.id === inEdge.from)
  if (!upNode) return { columns: [], rows: [] }
  if (upNode.type === 'input') {
    const sourceCode = typeof upNode.config?.datasetCode === 'string' ? upNode.config.datasetCode : ''
    const p = sourceCode ? joinSourcePreviewMap.value[sourceCode] : undefined
    return p ?? { columns: [], rows: [] }
  }
  if (upNode.type === 'join') {
    const inc = incomingEdgesToNodeSorted(upNode.id)
    const codes = getJoinIncomingSourceCodesByNodeId(upNode.id)
    const leftShape = inc[0] ? buildUpstreamPreviewShape(inc[0].from, new Set()) : { columns: [], rows: [] }
    const rightShape = inc[1] ? buildUpstreamPreviewShape(inc[1].from, new Set()) : { columns: [], rows: [] }
    const conds = Array.isArray(upNode.config?.join_conditions)
      ? (upNode.config.join_conditions as Array<{ leftField: string; rightField: string }>).filter((x) => x.leftField && x.rightField)
      : []
    const jt = upNode.config?.join_type
    const type: 'inner' | 'full' | 'left' | 'right' =
      jt === 'full' || jt === 'left' || jt === 'right' ? jt : 'inner'
    // 输出节点预览须用上游关联「全量合并列」，勿用关联节点上的 join_visible_fields 裁剪，
    // 否则 output_visible_fields 会被下游 watch 按截断后的列过滤并 sync 回配置，造成回显缺列。
    return buildJoinPreviewByConfig({
      leftShape,
      rightShape,
      leftCode: codes.left,
      rightCode: codes.right,
      joinType: type,
      conds,
      visibleFields: undefined,
      leftFieldOpts: fieldOptionsFromPreviewColumns(leftShape.columns, codes.left),
      rightFieldOpts: fieldOptionsFromPreviewColumns(rightShape.columns, codes.right),
    })
  }
  if (upNode.type === 'union') {
    return buildUpstreamPreviewShape(upNode.id, new Set())
  }
  if (upNode.type === 'aggregate') {
    return buildUpstreamPreviewShape(upNode.id, new Set())
  }
  if (isColumnSettingNodeType(upNode.type)) {
    return buildUpstreamPreviewShape(upNode.id, new Set())
  }
  if (upNode.type === 'row_filter' || upNode.type === 'dedupe') {
    return buildUpstreamPreviewShape(upNode.id, new Set())
  }
  return { columns: [], rows: [] }
})

/** 合并预览映射：优先节点配置区「合并结果」列（编辑器状态 → 已保存 config） */
function buildUnionPreviewNormRows(): Array<{ output_key: string; branch_fields: string[] }> {
  const n = store.selectedNode
  if (!n || n.type !== 'union') return []
  const bc = incomingEdgesToNodeSorted(n.id).length
  if (bc < 1) return []

  const fromEditor = unionResultFields.value
    .map((rf) => String(rf.key ?? '').trim())
    .filter(Boolean)
    .map((key) => ({
      output_key: key,
      branch_fields: Array.from({ length: bc }, (_, bi) =>
        String(unionBranchFieldMaps.value[bi]?.[key] ?? '').trim(),
      ),
    }))
  if (fromEditor.length > 0) {
    return fromEditor
  }

  return unionNormRowsFromSavedConfig(n.config as Record<string, unknown>, bc)
}

const unionPreviewMappingKey = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'union') return ''
  const bc = incomingEdgesToNodeSorted(n.id).length
  return unionResultFields.value
    .map((rf) => {
      const k = String(rf.key ?? '').trim()
      const maps = Array.from({ length: bc }, (_, bi) => String(unionBranchFieldMaps.value[bi]?.[k] ?? '').trim()).join('|')
      return `${k}:${maps}`
    })
    .join(';;')
})

const unionPreviewData = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'union') return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> }
  void unionPreviewMappingKey.value
  const inc = incomingEdgesToNodeSorted(n.id)
  if (inc.length < 2) return { columns: [], rows: [] }
  const vis = new Set<string>()
  const shapes = inc.map((e) => buildUpstreamPreviewShape(e.from, vis))
  let maps = buildUnionPreviewNormRows()
  if (!maps.length) {
    const branches = buildUnionBranchUpstreamMeta(n.id)
    maps = resolveUnionNormRowsFromBranches(branches, n.config as Record<string, unknown>)
  }
  return buildUnionStack(
    shapes,
    normalizeUnionMappingRows(maps, inc.length),
    unionPostProcessOptionsFromEditor(),
  )
})

const unionDedupeFieldOptions = computed(() =>
  unionResultFields.value
    .map((rf) => String(rf.key ?? '').trim())
    .filter(Boolean),
)

function slugifyAggregateCode(label: string): string {
  const s = label
    .trim()
    .toLowerCase()
    .replace(/[^a-z0-9_]+/g, '_')
    .replace(/^_+|_+$/g, '')
  return s || 'field'
}

function inferAggregateColumnType(col: string, rows: Array<Record<string, unknown>>): string {
  for (const r of rows.slice(0, 40)) {
    const v = r[col]
    if (v === null || v === undefined) continue
    if (typeof v === 'number') return 'decimal'
    if (typeof v === 'boolean') return 'boolean'
    if (typeof v === 'string' && v.trim() !== '' && !Number.isNaN(Number(v)) && Number.isFinite(Number(v))) return 'decimal'
  }
  return 'string'
}

/** 聚合字段列表随各上游数据源 preview 就绪情况变化，驱动计算属性刷新 */
const aggregateFieldListReadinessKey = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'aggregate') return ''
  const parts: string[] = []
  for (const e of incomingEdgesToNodeSorted(n.id)) {
    const codes = collectLeafDatasetCodes(e.from)
    for (const c of codes) {
      parts.push(`${c}:${joinSourcePreviewMap.value[c]?.columns?.length ?? 0}`)
    }
  }
  return parts.join('::')
})

/** 上游父节点关键配置变化（如输入换源）时触发重新预拉 preview */
const aggregateUpstreamParentsFingerprint = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'aggregate') return ''
  return incomingEdgesToNodeSorted(n.id)
    .map((e) => {
      const p = store.nodes.find((x) => x.id === e.from)
      if (!p) return `missing:${e.from}`
      const c = (p.config ?? {}) as Record<string, unknown>
      if (p.type === 'input') {
        return `in:${e.from}:${String(c.datasetCode ?? c.dataset_code ?? '')}:${inputSelectFieldCodesFingerprint(c)}`
      }
      return `${p.type}:${e.from}`
    })
    .join('|')
})

/**
 * 聚合左侧字段列表：合并所有直接上游节点的预览列（等价于各分支 outputSchema / 列名），
 * 按 slug(fieldName) 去重；多上游同名列保留首条。
 */
const aggregateUpstreamFieldOptions = computed(
  (): Array<{
    fieldCode: string
    fieldName: string
    fieldType: string
    sourceNodeId?: string
    originFieldCode?: string
  }> => {
  void aggregateFieldListReadinessKey.value

  const n = store.selectedNode
  if (!n || n.type !== 'aggregate') return []
  const sortedIn = incomingEdgesToNodeSorted(n.id)
  if (!sortedIn.length) return []

  const byDedupeKey = new Map<
    string,
    { fieldCode: string; fieldName: string; fieldType: string; sourceNodeId?: string; originFieldCode?: string }
  >()
  const usedCodes = new Set<string>()

  for (const edge of sortedIn) {
    const parent = store.nodes.find((x) => x.id === edge.from)
    const raw = buildUpstreamPreviewShape(edge.from, new Set())
    for (const col of raw.columns) {
      if (byDedupeKey.has(col)) continue

      const slug = slugifyAggregateCode(col)
      let fieldCode = slug || `f_${byDedupeKey.size}`
      let i = 2
      while (usedCodes.has(fieldCode)) {
        fieldCode = `${slug || 'f'}_${i++}`
      }
      usedCodes.add(fieldCode)

      byDedupeKey.set(col, {
        fieldCode,
        fieldName: col,
        fieldType: inferAggregateColumnType(col, raw.rows),
        sourceNodeId: parent?.id,
        originFieldCode: col,
      })
    }
  }
  return Array.from(byDedupeKey.values())
})

const aggregatePreviewData = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'aggregate') return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> }
  const full = buildUpstreamPreviewShape(n.id, new Set())
  return { columns: full.columns, rows: full.rows.slice(0, 50) }
})

const aggregateConfigView = computed({
  get() {
    const n = store.selectedNode
    if (!n || n.type !== 'aggregate') return { groupFields: [] as AggregateGroupField[], metrics: [] as AggregateMetricField[] }
    const c = n.config as Record<string, unknown>
    return {
      groupFields: Array.isArray(c.groupFields) ? (c.groupFields as AggregateGroupField[]) : [],
      metrics: Array.isArray(c.metrics) ? (c.metrics as AggregateMetricField[]) : [],
    }
  },
  set(v: { groupFields: AggregateGroupField[]; metrics: AggregateMetricField[] }) {
    const n = store.selectedNode
    if (!n || n.type !== 'aggregate') return
    n.config = { ...n.config, groupFields: v.groupFields, metrics: v.metrics }
  },
})

function emptyCleanNodeConfig(): CleanNodeConfig {
  return { selected_fields: [], formula_fields: [], filters: { logic: 'AND', children: [] } }
}

const cleanConfigView = computed({
  get(): CleanNodeConfig {
    const n = store.selectedNode
    if (!n || !isColumnSettingNodeType(n.type)) return emptyCleanNodeConfig()
    return normalizeCleanConfig((n.config ?? {}) as Record<string, unknown>)
  },
  set(v: CleanNodeConfig) {
    const n = store.selectedNode
    if (!n || !isColumnSettingNodeType(n.type)) return
    n.config = {
      ...n.config,
      selected_fields: v.selected_fields,
      formula_fields: v.formula_fields,
      filters: v.filters,
    }
  },
})

const cleanUpstreamParentsFingerprint = computed(() => {
  const n = store.selectedNode
  if (!n || !isColumnSettingNodeType(n.type)) return ''
  const inc = incomingEdgesToNodeSorted(n.id)
  const e = inc[0]
  if (!e) return 'none'
  const p = store.nodes.find((x) => x.id === e.from)
  if (!p) return 'missing'
  const c = (p.config ?? {}) as Record<string, unknown>
  if (p.type === 'input') {
    return `in:${e.from}:${String(c.datasetCode ?? c.dataset_code ?? '')}:${inputSelectFieldCodesFingerprint(c)}`
  }
  if (isColumnSettingNodeType(p.type)) {
    const shape = buildUpstreamPreviewShape(p.id, new Set())
    const norm = normalizeCleanConfig(c)
    const formulaSig = norm.formula_fields.map((f) => f.name).join(',')
    const selSig = norm.selected_fields
      .filter((f) => f.enabled)
      .map((f) => f.name)
      .join(',')
    return `${p.type}:${e.from}:cols=${shape.columns.join('|')}:sel=${selSig}:ff=${formulaSig}`
  }
  const shape = buildUpstreamPreviewShape(p.id, new Set())
  return `${p.type}:${e.from}:${shape.columns.join('|')}`
})

const columnSettingIncomingCount = computed(() => {
  const n = store.selectedNode
  if (!n || !isColumnSettingNodeType(n.type)) return 0
  return incomingEdgesToNodeSorted(n.id).length
})

const cleanPreviewFull = computed(() => {
  const n = store.selectedNode
  if (!n || !isColumnSettingNodeType(n.type)) return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> }
  const up = getCleanDirectUpstreamShape(n.id)
  return buildCleanPreviewShape(up.columns, up.rows, (n.config ?? {}) as Record<string, unknown>)
})

const cleanPreviewTotalPages = computed(() =>
  Math.max(1, Math.ceil(cleanPreviewFull.value.rows.length / cleanPreviewPageSize.value)),
)

const cleanPreviewPageRows = computed(() => {
  const start = (cleanPreviewPage.value - 1) * cleanPreviewPageSize.value
  return cleanPreviewFull.value.rows.slice(start, start + cleanPreviewPageSize.value)
})

const cleanUpstreamColumns = computed(() => {
  const n = store.selectedNode
  if (!n || !isColumnSettingNodeType(n.type)) return [] as string[]
  return getCleanDirectUpstreamShape(n.id).columns
})

/** 筛选节点：直接父节点输出列（不含本节点筛选），用于条件字段下拉 */
const rowFilterUpstreamColumns = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'row_filter') return [] as string[]
  const inc = incomingEdgesToNodeSorted(n.id)
  if (!inc[0]) return []
  return buildUpstreamPreviewShape(inc[0].from, new Set()).columns
})

const rowFilterUpstreamFieldOptions = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'row_filter') return [] as { code: string; name: string; type: string }[]
  const inc = incomingEdgesToNodeSorted(n.id)
  if (!inc[0]) return []
  const shape = buildUpstreamPreviewShape(inc[0].from, new Set())
  return buildFieldSchemasFromPreview(shape).map((s) => ({
    code: s.name,
    name: s.name,
    type: s.type,
  }))
})

const rowFilterConfigView = computed({
  get(): RowFilterConfig {
    const n = store.selectedNode
    if (!n || n.type !== 'row_filter') return { logic: 'AND', conditions: [] }
    return readRowFilterConfig(n.config as Record<string, unknown>)
  },
  set(v: RowFilterConfig) {
    const n = store.selectedNode
    if (!n || n.type !== 'row_filter') return
    n.config = {
      ...n.config,
      row_filter_logic: v.logic,
      row_filter_conditions: v.conditions.map((c) => ({
        fieldCode: c.fieldCode,
        fieldName: c.fieldName,
        fieldType: c.fieldType,
        operator: c.operator,
        value: c.value,
      })),
    }
  },
})

const rowFilterPreviewFull = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'row_filter') return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> }
  const inc = incomingEdgesToNodeSorted(n.id)
  if (!inc[0]) return { columns: [], rows: [] }
  const up = buildUpstreamPreviewShape(inc[0].from, new Set())
  return applyRowFilterPreview(up.columns, up.rows, readRowFilterConfig(n.config as Record<string, unknown>))
})

const rowFilterValidationErrors = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'row_filter') return [] as string[]
  return collectRowFilterValidationErrors(readRowFilterConfig(n.config as Record<string, unknown>), rowFilterUpstreamColumns.value)
})

const rowFilterUpstreamParentsFingerprint = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'row_filter') return ''
  const inc = incomingEdgesToNodeSorted(n.id)
  const e = inc[0]
  if (!e) return 'none'
  const p = store.nodes.find((x) => x.id === e.from)
  if (!p) return 'missing'
  const c = (p.config ?? {}) as Record<string, unknown>
  if (p.type === 'input') {
    return `in:${e.from}:${String(c.datasetCode ?? c.dataset_code ?? '')}:${inputSelectFieldCodesFingerprint(c)}`
  }
  return `${p.type}:${e.from}`
})

/** 筛选节点入线数量：用于未连线时展示占位引导（与参考稿「请将 1 个节点连接至本节点」一致） */
const selectedRowFilterIncomingCount = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'row_filter') return 0
  return incomingEdgesToNodeSorted(n.id).length
})

const dedupeUpstreamColumns = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'dedupe') return [] as string[]
  const inc = incomingEdgesToNodeSorted(n.id)
  if (!inc[0]) return []
  return buildUpstreamPreviewShape(inc[0].from, new Set()).columns
})

const dedupeUpstreamFieldOptions = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'dedupe') return [] as { code: string; name: string; type: string }[]
  const inc = incomingEdgesToNodeSorted(n.id)
  if (!inc[0]) return []
  const shape = buildUpstreamPreviewShape(inc[0].from, new Set())
  return buildFieldSchemasFromPreview(shape).map((s) => ({
    code: s.name,
    name: s.name,
    type: s.type,
  }))
})

const dedupeConfigView = computed({
  get(): DedupeConfig {
    const n = store.selectedNode
    if (!n || n.type !== 'dedupe') return { fields: [] }
    return readDedupeConfig(n.config as Record<string, unknown>)
  },
  set(v: DedupeConfig) {
    const n = store.selectedNode
    if (!n || n.type !== 'dedupe') return
    n.config = {
      ...n.config,
      dedupe_fields: v.fields.map((f) => ({
        fieldCode: f.fieldCode,
        fieldName: f.fieldName,
        fieldType: f.fieldType,
      })),
    }
  },
})

const dedupePreviewFull = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'dedupe') return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> }
  const inc = incomingEdgesToNodeSorted(n.id)
  if (!inc[0]) return { columns: [], rows: [] }
  const up = buildUpstreamPreviewShape(inc[0].from, new Set())
  return applyDedupePreview(up.columns, up.rows, readDedupeConfig(n.config as Record<string, unknown>))
})

const dedupeValidationErrors = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'dedupe') return [] as string[]
  return collectDedupeValidationErrors(readDedupeConfig(n.config as Record<string, unknown>), dedupeUpstreamColumns.value)
})

const dedupeUpstreamParentsFingerprint = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'dedupe') return ''
  const inc = incomingEdgesToNodeSorted(n.id)
  const e = inc[0]
  if (!e) return 'none'
  const p = store.nodes.find((x) => x.id === e.from)
  if (!p) return 'missing'
  const c = (p.config ?? {}) as Record<string, unknown>
  if (p.type === 'input') {
    return `in:${e.from}:${String(c.datasetCode ?? c.dataset_code ?? '')}:${inputSelectFieldCodesFingerprint(c)}`
  }
  return `${p.type}:${e.from}`
})

const selectedDedupeIncomingCount = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'dedupe') return 0
  return incomingEdgesToNodeSorted(n.id).length
})

watch(
  () =>
    [store.selectedNodeId, store.selectedNode?.type, cleanUpstreamParentsFingerprint.value, cleanUpstreamColumns.value.join('|')] as const,
  () => {
    const n = store.selectedNode
    if (!n || !isColumnSettingNodeType(n.type)) return
    const inc = incomingEdgesToNodeSorted(n.id)
    if (!inc[0]) return
    const upShape = getCleanDirectUpstreamShape(n.id)
    if (upShape.columns.length === 0) return
    const parent = store.nodes.find((x) => x.id === inc[0].from)
    const upstreamConfig = (parent?.config ?? null) as Record<string, unknown> | null
    const seeds = buildSelectedFieldsFromUpstreamOutput(upShape, upstreamConfig)
    const cfg = normalizeCleanConfig((n.config ?? {}) as Record<string, unknown>)
    const current = cfg.selected_fields
    if (current.length === 0) {
      const seed = defaultCleanConfigFromUpstreamShape(upShape, upstreamConfig)
      n.config = { ...n.config, ...seed }
      return
    }
    const merged = mergeSelectedFieldsFromUpstream(current, seeds)
    if (JSON.stringify(merged) !== JSON.stringify(current)) {
      n.config = { ...n.config, selected_fields: merged }
    }
  },
  { immediate: true },
)

watch(
  () =>
    [
      store.selectedNodeId,
      store.selectedNode?.type,
      rowFilterUpstreamParentsFingerprint.value,
      rowFilterUpstreamColumns.value.join('|'),
    ] as const,
  () => {
    const n = store.selectedNode
    if (!n || n.type !== 'row_filter') return
    if (rowFilterUpstreamColumns.value.length === 0) return
    const cfg = readRowFilterConfig(n.config as Record<string, unknown>)
    if (cfg.conditions.length > 0) return
    const col = rowFilterUpstreamColumns.value[0]
    n.config = {
      ...n.config,
      row_filter_logic: 'AND',
      row_filter_conditions: [
        { fieldCode: col, fieldName: col, fieldType: 'string', operator: '=', value: '' },
      ],
    }
  },
  { immediate: true },
)

watch(
  () =>
    [
      store.selectedNodeId,
      store.selectedNode?.type,
      dedupeUpstreamParentsFingerprint.value,
      dedupeUpstreamColumns.value.join('|'),
    ] as const,
  () => {
    const n = store.selectedNode
    if (!n || n.type !== 'dedupe') return
    if (dedupeUpstreamColumns.value.length === 0) return
    const cfg = readDedupeConfig(n.config as Record<string, unknown>)
    if (cfg.fields.length > 0) return
    const col = dedupeUpstreamColumns.value[0]
    n.config = {
      ...n.config,
      dedupe_fields: [{ fieldCode: col, fieldName: col, fieldType: 'string' }],
    }
  },
  { immediate: true },
)

watch([() => cleanPreviewFull.value.rows.length, () => store.selectedNodeId], () => {
  cleanPreviewPage.value = 1
})

const outputPreviewVisibleColumns = computed(() => {
  if (!outputPreviewData.value.columns.length) return []
  const picked = new Set(outputVisibleFieldCodes.value)
  return outputPreviewData.value.columns.filter((c) => picked.has(c))
})

watch(
  () => store.selectedNodeId,
  () => {
    joinErrorsFabOpen.value = false
    unionErrorsFabOpen.value = false
    inspectorTabUnionOutgoingOpen.value = false
    const n = store.selectedNode
    /** 输入节点无独立「节点配置」面板，配置在「数据预览」中完成 */
    if (n?.type === 'input') {
      bottomTab.value = 'fields'
    }
    if (n?.type === 'join') {
      const jt = n.config?.join_type
      joinType.value = jt === 'left' || jt === 'right' ? jt : 'inner'
      const visible = n.config?.join_visible_fields
      joinVisibleFieldCodes.value = Array.isArray(visible) ? [...visible] : []
      const conds = n.config?.join_conditions
      joinConditionRows.value = Array.isArray(conds) && conds.length > 0
        ? (conds as Array<{ id?: string; leftField?: string; rightField?: string; left_field?: string; right_field?: string }>).map((x, idx) => ({
          id: x.id || `jc_${Date.now()}_${idx}`,
          leftField: String(x.leftField ?? x.left_field ?? ''),
          rightField: String(x.rightField ?? x.right_field ?? ''),
        }))
        : []
    } else {
      joinConditionRows.value = []
      joinVisibleFieldCodes.value = []
    }
    if (n?.type === 'output') {
      const c = n.config as Record<string, unknown>
      const visible = c.output_visible_fields ?? c.outputVisibleFields
      outputVisibleFieldCodes.value = Array.isArray(visible) ? visible.map((x) => String(x)) : []
    } else {
      outputVisibleFieldCodes.value = []
    }
    if (n?.type === 'union') {
      unionResultEditingId.value = null
      unionBranchPicker.value = null
      unionLastSyncedSchemaSig.value = ''
      hydrateUnionEditorFromNodeConfig()
      nextTick(() => applyUnionSchemaSyncFromUpstream(true))
    } else {
      unionResultEditingId.value = null
      unionBranchPicker.value = null
      unionResultFields.value = []
      unionBranchFieldMaps.value = []
      unionEmptyFill.value = 'null'
      unionDedupeEnabled.value = false
      unionDedupeFieldKeys.value = []
    }
  },
  { immediate: true },
)

watch(
  () => [store.selectedNodeId, outputPreviewData.value.columns.join('|')] as const,
  () => {
    const n = store.selectedNode
    if (!n || n.type !== 'output') return
    if (!outputPreviewData.value.columns.length) return
    if (!isOutputPreviewColumnListTrustworthy()) return
    const codeSet = new Set(outputPreviewData.value.columns)
    outputVisibleFieldCodes.value = outputVisibleFieldCodes.value.filter((x) => codeSet.has(x))
    if (outputVisibleFieldCodes.value.length === 0) {
      outputVisibleFieldCodes.value = [...outputPreviewData.value.columns]
    }
    // 不在此 watch 写回 node.config：避免预览列异步变全时把已保存的 output_visible_fields 截断并污染画布数据
  },
)

watch(
  () => [store.selectedNodeId, joinAvailableColumns.value.join('|')] as const,
  () => {
    const n = store.selectedNode
    if (!n || n.type !== 'join') return
    if (!joinAvailableColumns.value.length) return
    const codeSet = new Set(joinAvailableColumns.value)
    joinVisibleFieldCodes.value = joinVisibleFieldCodes.value.filter((x) => codeSet.has(x))
    if (joinVisibleFieldCodes.value.length === 0) {
      joinVisibleFieldCodes.value = [...joinAvailableColumns.value]
    }
    syncJoinVisibleFieldsToNode()
  },
)

watch(
  () => [store.selectedNodeId, joinIncomingSourceCodes.value.left, joinIncomingSourceCodes.value.right] as const,
  async () => {
    const selected = store.selectedNode
    if (!selected || selected.type !== 'join') return
    const appId = resolveAppId()
    const targets = [joinIncomingSourceCodes.value.left, joinIncomingSourceCodes.value.right].filter(Boolean)
    for (const sourceCode of targets) {
      if (joinSourceFieldsMap.value[sourceCode]) continue
      try {
        const resp = await http.get(`/api/v1/data-sources/${encodeURIComponent(sourceCode)}/fields`, {
          params: { app_id: appId },
        })
        const fields = Array.isArray(resp?.data?.data?.fields) ? resp.data.data.fields : []
        joinSourceFieldsMap.value[sourceCode] = fields.map((f: { field_code: string; field_name: string; field_type: string }) => ({
          code: f.field_name,
          name: f.field_name,
          fieldCode: f.field_code,
          type: f.field_type,
        }))
      } catch {
        joinSourceFieldsMap.value[sourceCode] = []
      }
    }
  },
)

watch(
  () => store.selectedNodeId,
  async () => {
    const selected = store.selectedNode
    if (
      !selected ||
      (selected.type !== 'output' &&
        selected.type !== 'aggregate' &&
        !isColumnSettingNodeType(selected.type) &&
        selected.type !== 'row_filter' &&
        selected.type !== 'dedupe')
    ) {
      return
    }
    await prefetchJoinSourcePreviewsForFlowTargets(selected)
  },
)

watch(
  () => [store.selectedNodeId, joinIncomingSourceCodes.value.left, joinIncomingSourceCodes.value.right] as const,
  async () => {
    const selected = store.selectedNode
    if (!selected || selected.type !== 'join') return
    const appId = resolveAppId()
    const targets = [joinIncomingSourceCodes.value.left, joinIncomingSourceCodes.value.right].filter(Boolean)
    for (const sourceCode of targets) {
      await ensureSourcePreviewEntry(sourceCode, appId)
    }
  },
)

watch(
  () =>
    [
      store.selectedNodeId,
      store.edges.map((e) => `${e.from}>${e.to}`).join('|'),
      aggregateUpstreamParentsFingerprint.value,
      cleanUpstreamParentsFingerprint.value,
      rowFilterUpstreamParentsFingerprint.value,
      dedupeUpstreamParentsFingerprint.value,
    ] as const,
  async () => {
    const selected = store.selectedNode
    if (!selected) return

    if (
      selected.type === 'aggregate' ||
      isColumnSettingNodeType(selected.type) ||
      selected.type === 'row_filter' ||
      selected.type === 'dedupe'
    ) {
      await prefetchJoinSourcePreviewsForFlowTargets(selected)
      return
    }

    if (selected.type === 'join') {
      const appId = resolveAppId()
      const targets = [...new Set(collectLeafDatasetCodes(selected.id))].filter(Boolean)
      for (const sourceCode of targets) {
        await ensureSourcePreviewEntry(sourceCode, appId)
      }
      return
    }

    if (selected.type !== 'union') return
    const appId = resolveAppId()
    const targets = [...new Set(collectLeafDatasetCodes(selected.id))].filter(Boolean)
    for (const sourceCode of targets) {
      await ensureSourcePreviewEntry(sourceCode, appId)
    }
  },
)

watch(
  () => [store.selectedNodeId, unionIncomingFromKey.value] as const,
  () => {
    const n = store.selectedNode
    if (!n || n.type !== 'union') return
    const bc = incomingEdgesToNodeSorted(n.id).length
    if (bc < 1) return
    const next = [...unionBranchFieldMaps.value]
    while (next.length < bc) next.push({})
    const trimmed = next.slice(0, bc).map((m) => {
      const o = { ...m }
      for (const rf of unionResultFields.value) {
        const k = String(rf.key ?? '').trim()
        if (k && !(k in o)) o[k] = ''
      }
      return o
    })
    unionBranchFieldMaps.value = trimmed
  },
)

const unionUpstreamSchemaFingerprint = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'union') return ''
  const branches = buildUnionBranchUpstreamMeta(n.id)
  return `${unionIncomingFromKey.value}|${unionPreviewReadinessKey.value}|${unionSchemaSignature(branches)}`
})

watch(
  () =>
    [
      store.selectedNodeId,
      unionIncomingFromKey.value,
      unionPreviewReadinessKey.value,
      unionUpstreamSchemaFingerprint.value,
      cleanUpstreamParentsFingerprint.value,
    ] as const,
  () => {
    applyUnionSchemaSyncFromUpstream(false)
  },
)

const joinValidationErrors = computed(() => {
  const selected = store.selectedNode
  if (!selected || selected.type !== 'join') return []
  const errs: string[] = []
  const hasValidCondition = joinConditionRows.value.some((x) => x.leftField && x.rightField)
  if (selectedJoinIncomingCount.value < 2) errs.push('最少需要2条入线')
  if (selectedJoinOutgoingCount.value < 1) errs.push('最少需要1条出线')
  if (selectedJoinIncomingCount.value >= 2 && !hasValidCondition) errs.push('至少配置1个有效连接字段')
  return errs
})

/** 清洗节点：与画布校验一致的三类提示（入线 / 出线 / 有效输出字段） */
const cleanValidationErrors = computed(() => {
  const selected = store.selectedNode
  if (!selected || !isColumnSettingNodeType(selected.type)) return []
  const errs: string[] = []
  const inc = store.edges.filter((e) => e.to === selected.id).length
  const out = selectedFilterOutgoingCount.value
  if (inc < 1) errs.push('最少需要1条入线')
  else if (inc > 1) errs.push('须仅有1条入线')
  if (out < 1) errs.push('最少需要1条出线')
  const norm = normalizeCleanConfig((selected.config ?? {}) as Record<string, unknown>)
  const hasValidFormula = norm.formula_fields.some((ff) => {
    if (ff.name.trim() === '') return false
    const k = ff.calc_kind ?? 'formula'
    if (k === 'rank' || k === 'cumulative') return Boolean((ff.source_field ?? ff.expression).trim())
    return ff.expression.trim() !== ''
  })
  const hasEnabledField = norm.selected_fields.some((f) => f.enabled && f.name.trim() !== '')
  if (!hasValidFormula && !hasEnabledField) errs.push('至少选择1个有效字段')
  return errs
})

const unionValidationErrors = computed(() => {
  const selected = store.selectedNode
  if (!selected || selected.type !== 'union') return []
  const errs: string[] = []
  if (selectedUnionIncomingCount.value < 2) errs.push('最少需要2条入线')
  if (selectedUnionOutgoingCount.value < 1) errs.push('最少需要1条出线')
  const bc = selectedUnionIncomingCount.value
  if (bc >= 2) {
    const named = unionResultFields.value.filter((r) => String(r.key ?? '').trim() !== '')
    const anyBranchFilled = unionBranchFieldMaps.value.some((m, bi) => {
      if (bi >= bc) return false
      return Object.values(m).some((v) => String(v ?? '').trim() !== '')
    })
    if (named.length === 0) {
      if (!anyBranchFilled) errs.push('至少选择1个有效字段')
      else errs.push('请填写合并结果中的输出列名')
    } else {
      const anyNamedMapped = named.some((rf) => {
        const k = String(rf.key).trim()
        return unionBranchFieldMaps.value.slice(0, bc).some((m) => String(m[k] ?? '').trim() !== '')
      })
      if (!anyNamedMapped) errs.push('至少选择1个有效字段')
    }
    const keyCounts = new Map<string, number>()
    for (const rf of named) {
      const k = String(rf.key).trim()
      keyCounts.set(k, (keyCounts.get(k) ?? 0) + 1)
    }
    for (const [k, count] of keyCounts) {
      if (count > 1) errs.push(`输出列名「${k}」重复，请删除或重命名`)
    }
    for (const rf of named) {
      const k = String(rf.key).trim()
      const bf = unionBranchFieldMaps.value.slice(0, bc).map((m) => String(m[k] ?? '').trim())
      if (bf.length < bc) {
        errs.push('字段映射与入线数不一致')
        break
      }
      if (!bf.some((x) => x !== '')) {
        errs.push(`输出列「${k}」至少在一个分支上选择源字段`)
        break
      }
    }
  }
  return errs
})

/** 将右侧检查器中的字段勾选写入输入节点 config，供保存接口映射到 select_fields_json */
function syncInputFieldCodesToNode(): void {
  const n = store.selectedNode
  if (!n || n.type !== 'input') return
  n.config = {
    ...n.config,
    select_field_codes: [...selectedFieldCodes.value],
  }
  pruneDownstreamAfterInputFieldChange(n.id)
}

/** 上游输入节点可见列变化后，裁剪下游节点配置中已不可用的字段引用 */
function pruneDownstreamAfterInputFieldChange(inputNodeId: string): void {
  const queue: string[] = []
  for (const e of store.edges) {
    if (e.from === inputNodeId) queue.push(e.to)
  }
  const seen = new Set<string>()
  while (queue.length) {
    const nodeId = queue.shift()!
    if (seen.has(nodeId)) continue
    seen.add(nodeId)
    pruneNodeConfigToDirectUpstream(nodeId)
    for (const e of store.edges) {
      if (e.from === nodeId) queue.push(e.to)
    }
  }
}

function pruneNodeConfigToDirectUpstream(nodeId: string): void {
  const node = store.nodes.find((x) => x.id === nodeId)
  if (!node) return
  const inc = incomingEdgesToNodeSorted(nodeId)
  if (!inc[0]) return
  const upCols = new Set(buildUpstreamPreviewShape(inc[0].from, new Set()).columns)

  if (isColumnSettingNodeType(node.type)) {
    const cfg = (node.config ?? {}) as Record<string, unknown>
    const sf = cfg.selected_fields ?? cfg.selectedFields
    if (Array.isArray(sf)) {
      const next = sf.filter((row) => {
        if (!row || typeof row !== 'object') return false
        const o = row as Record<string, unknown>
        const name = String(o.name ?? '').trim()
        const src = String(o.source_column ?? o.sourceColumn ?? name).trim()
        return (name !== '' && upCols.has(name)) || (src !== '' && upCols.has(src))
      })
      if (next.length !== sf.length) {
        node.config = { ...node.config, selected_fields: next }
      }
    }
  }

  if (node.type === 'row_filter') {
    const cfg = readRowFilterConfig(node.config as Record<string, unknown>)
    const nextConds = cfg.conditions.filter(
      (c) => upCols.has(c.fieldCode) || upCols.has(c.fieldName),
    )
    if (nextConds.length !== cfg.conditions.length) {
      node.config = {
        ...node.config,
        row_filter_logic: cfg.logic,
        row_filter_conditions: nextConds.map((c) => ({
          fieldCode: c.fieldCode,
          fieldName: c.fieldName,
          fieldType: c.fieldType,
          operator: c.operator,
          value: c.value,
        })),
      }
    }
  }

  if (node.type === 'dedupe') {
    const cfg = readDedupeConfig(node.config as Record<string, unknown>)
    const nextFields = cfg.fields.filter(
      (f) => upCols.has(f.fieldCode) || upCols.has(f.fieldName),
    )
    if (nextFields.length !== cfg.fields.length) {
      node.config = {
        ...node.config,
        dedupe_fields: nextFields.map((f) => ({
          fieldCode: f.fieldCode,
          fieldName: f.fieldName,
          fieldType: f.fieldType,
        })),
      }
    }
  }
}

/** 从节点 config 回显字段勾选；未配置时默认全选（与后端 select_fields_json=null 一致） */
function hydrateInputSelectedFieldCodes(allFieldCodes: string[]): void {
  const n = store.selectedNode
  if (!n || n.type !== 'input') {
    selectedFieldCodes.value = []
    return
  }
  const codeSet = new Set(allFieldCodes)
  const raw = n.config?.select_field_codes ?? n.config?.selectFieldCodes
  if (!Array.isArray(raw)) {
    selectedFieldCodes.value = [...allFieldCodes]
    return
  }
  if (raw.length === 0) {
    selectedFieldCodes.value = []
    return
  }
  const picked = raw.map((x) => String(x)).filter((c) => codeSet.has(c))
  selectedFieldCodes.value = picked.length > 0 ? picked : [...allFieldCodes]
}

function flushInspectorToNodeConfigs(): void {
  syncJoinConditionsToNode()
  syncJoinVisibleFieldsToNode()
  syncUnionConfigToNode()
  syncOutputVisibleFieldsToNode()
  syncInputFieldCodesToNode()
}

function syncJoinConditionsToNode(): void {
  const n = store.selectedNode
  if (!n || n.type !== 'join') return
  n.config = {
    ...n.config,
    join_type: joinType.value,
    join_conditions: joinConditionRows.value.map((x) => ({ ...x })),
  }
}

function syncJoinVisibleFieldsToNode(): void {
  const n = store.selectedNode
  if (!n || n.type !== 'join') return
  n.config = {
    ...n.config,
    join_visible_fields: [...joinVisibleFieldCodes.value],
  }
}

function isJoinVisible(code: string): boolean {
  return joinVisibleFieldCodes.value.includes(code)
}

function toggleJoinVisible(code: string): void {
  if (isJoinVisible(code)) {
    joinVisibleFieldCodes.value = joinVisibleFieldCodes.value.filter((x) => x !== code)
  } else {
    joinVisibleFieldCodes.value = [...joinVisibleFieldCodes.value, code]
  }
  syncJoinVisibleFieldsToNode()
}

function syncOutputVisibleFieldsToNode(): void {
  const n = store.selectedNode
  if (!n || n.type !== 'output') return
  n.config = {
    ...n.config,
    output_visible_fields: [...outputVisibleFieldCodes.value],
  }
}

function syncUnionConfigToNode(): void {
  const n = store.selectedNode
  if (!n || n.type !== 'union') return
  normalizeUnionEditorState()
  const inc = incomingEdgesToNodeSorted(n.id)
  const prev = { ...(n.config as Record<string, unknown>) }
  delete prev.union_column_mappings
  delete prev.unionColumnMappings
  const fields = unionResultFields.value
    .map((r) => {
      const key = String(r.key ?? '').trim()
      if (!key) return null
      const row: Record<string, unknown> = { id: r.id, key }
      const sc = String(r.source_column ?? '').trim()
      const ft = String(r.field_type ?? '').trim()
      if (sc) row.source_column = sc
      if (ft) row.field_type = ft
      return row
    })
    .filter((r): r is Record<string, unknown> => r !== null)
  const validKeys = new Set(fields.map((r) => r.key))
  unionDedupeFieldKeys.value = unionDedupeFieldKeys.value.filter((k) => validKeys.has(k))
  const maps = inc.map((_, bi) => ({
    branch_index: bi,
    field_map: { ...(unionBranchFieldMaps.value[bi] ?? {}) },
  }))
  n.config = {
    ...prev,
    union_mode: 'union_all',
    result_fields: fields,
    source_mappings: maps,
    union_empty_fill: unionEmptyFill.value,
    union_dedupe_enabled: unionDedupeEnabled.value,
    union_dedupe_fields: unionDedupeFieldKeys.value.map((k) => String(k).trim()).filter(Boolean),
  }
}

function onUnionPostProcessChange(): void {
  syncUnionConfigToNode()
}

function moveUnionResultColumn(id: string, delta: number): void {
  const idx = unionResultFields.value.findIndex((x) => x.id === id)
  if (idx < 0) return
  const next = idx + delta
  if (next < 0 || next >= unionResultFields.value.length) return
  const arr = [...unionResultFields.value]
  const [item] = arr.splice(idx, 1)
  arr.splice(next, 0, item)
  unionResultFields.value = arr
  syncUnionConfigToNode()
}

function onUnionColumnDragStart(id: string, ev: DragEvent): void {
  unionColumnDragId.value = id
  if (ev.dataTransfer) {
    ev.dataTransfer.setData('text/plain', id)
    ev.dataTransfer.effectAllowed = 'move'
  }
}

function onUnionColumnDragOver(ev: DragEvent): void {
  ev.preventDefault()
  if (ev.dataTransfer) ev.dataTransfer.dropEffect = 'move'
}

function onUnionColumnDrop(targetId: string, ev: DragEvent): void {
  ev.preventDefault()
  const fromId = unionColumnDragId.value ?? ev.dataTransfer?.getData('text/plain') ?? ''
  unionColumnDragId.value = null
  if (!fromId || fromId === targetId) return
  const fromIdx = unionResultFields.value.findIndex((x) => x.id === fromId)
  const toIdx = unionResultFields.value.findIndex((x) => x.id === targetId)
  if (fromIdx < 0 || toIdx < 0 || fromIdx === toIdx) return
  const arr = [...unionResultFields.value]
  const [item] = arr.splice(fromIdx, 1)
  arr.splice(toIdx, 0, item)
  unionResultFields.value = arr
  syncUnionConfigToNode()
}

function onUnionColumnDragEnd(): void {
  unionColumnDragId.value = null
}

function toggleUnionDedupeField(key: string, checked: boolean): void {
  const k = String(key ?? '').trim()
  if (!k) return
  const set = new Set(unionDedupeFieldKeys.value)
  if (checked) set.add(k)
  else set.delete(k)
  unionDedupeFieldKeys.value = [...set]
  syncUnionConfigToNode()
}

function onUnionResultColumnFocus(rf: UnionResultField): void {
  unionResultKeySnapshotById.value = {
    ...unionResultKeySnapshotById.value,
    [rf.id]: String(rf.key ?? '').trim(),
  }
}

function onUnionResultColumnBlur(rf: UnionResultField): void {
  const snap = { ...unionResultKeySnapshotById.value }
  const oldK = snap[rf.id] ?? ''
  delete snap[rf.id]
  unionResultKeySnapshotById.value = snap

  const newK = String(rf.key ?? '').trim()
  if (oldK === newK) {
    syncUnionConfigToNode()
    return
  }
  if (newK !== '') {
    const dup = unionResultFields.value.some((x) => x.id !== rf.id && String(x.key ?? '').trim() === newK)
    if (dup) {
      rf.key = oldK
      syncUnionConfigToNode()
      return
    }
  }
  if (oldK && newK && oldK !== newK) {
    unionBranchFieldMaps.value = unionBranchFieldMaps.value.map((m) => {
      const o = { ...m }
      if (!Object.prototype.hasOwnProperty.call(o, oldK)) {
        return o
      }
      const v = o[oldK] ?? ''
      delete o[oldK]
      o[newK] = v
      return o
    })
  } else if (oldK && newK === '') {
    unionBranchFieldMaps.value = unionBranchFieldMaps.value.map((m) => {
      const o = { ...m }
      delete o[oldK]
      return o
    })
  }
  syncUnionConfigToNode()
}

function addUnionColumnMappingRow(): void {
  const n = store.selectedNode
  if (!n || n.type !== 'union') return
  const bc = Math.max(1, incomingEdgesToNodeSorted(n.id).length)
  const id = newUnionFieldId()
  const placeholder = `列_${unionResultFields.value.length + 1}`
  unionResultFields.value = [...unionResultFields.value, { id, key: placeholder }]
  const maps = [...unionBranchFieldMaps.value]
  while (maps.length < bc) maps.push({})
  for (let bi = 0; bi < bc; bi++) {
    maps[bi] = { ...maps[bi], [placeholder]: '' }
  }
  unionBranchFieldMaps.value = maps.slice(0, bc)
  syncUnionConfigToNode()
}

function removeUnionColumnMappingRow(id: string): void {
  const hit = unionResultFields.value.find((x) => x.id === id)
  if (!hit) return
  const k = String(hit.key ?? '').trim()
  unionResultFields.value = unionResultFields.value.filter((x) => x.id !== id)
  if (k) {
    unionBranchFieldMaps.value = unionBranchFieldMaps.value.map((m) => {
      const o = { ...m }
      delete o[k]
      return o
    })
  }
  normalizeUnionEditorState()
  syncUnionConfigToNode()
}

function onUnionBranchFieldChange(resultKey: string, branchIndex: number, value: string | Event): void {
  const k = String(resultKey ?? '').trim()
  if (!k) return
  const v = typeof value === 'string' ? value : String((value.target as HTMLSelectElement).value ?? '')
  const maps = [...unionBranchFieldMaps.value]
  const m = { ...(maps[branchIndex] ?? {}) }
  m[k] = v
  maps[branchIndex] = m
  unionBranchFieldMaps.value = maps
  syncUnionConfigToNode()
}

function unionBranchColumnOptions(branchIndex: number): string[] {
  const n = store.selectedNode
  if (!n || n.type !== 'union') return []
  const inc = incomingEdgesToNodeSorted(n.id)
  const e = inc[branchIndex]
  if (!e) return []
  return buildUpstreamPreviewShape(e.from, new Set()).columns
}

const unionBranchHeaders = computed(() => {
  const n = store.selectedNode
  if (!n || n.type !== 'union') return [] as string[]
  return incomingEdgesToNodeSorted(n.id).map((e, idx) => {
    const from = store.nodes.find((x) => x.id === e.from)
    const name = from?.name ?? `分支${idx + 1}`
    if (idx === 0) {
      return `主表 · ${name}`
    }
    return `输入表 ${idx + 1} · ${name}`
  })
})

/** 合并分支根节点对应的主数据源编码（用于字段类型展示；嵌套 join 时取左表） */
function unionBranchPrimaryDatasetCode(branchIndex: number): string {
  const n = store.selectedNode
  if (!n || n.type !== 'union') return ''
  const inc = incomingEdgesToNodeSorted(n.id)
  const edge = inc[branchIndex]
  if (!edge) return ''
  return primaryDatasetCodeFromNodeId(edge.from)
}

function primaryDatasetCodeFromNodeId(nodeId: string): string {
  const node = store.nodes.find((x) => x.id === nodeId)
  if (!node) return ''
  if (node.type === 'input') return String(node.config?.datasetCode ?? '').trim()
  if (node.type === 'join') {
    const { left } = getJoinIncomingSourceCodesByNodeId(node.id)
    return left || ''
  }
  if (node.type === 'union') {
    const inc = incomingEdgesToNodeSorted(node.id)
    const first = inc[0]
    return first ? primaryDatasetCodeFromNodeId(first.from) : ''
  }
  return ''
}

function unionLookupFieldType(datasetCode: string, fieldKey: string): string {
  const k = String(fieldKey ?? '').trim()
  if (!k || !datasetCode) return ''
  const opts = joinSourceFieldsMap.value[datasetCode]
  if (!opts?.length) return ''
  const hit = opts.find((o) => o.code === k || o.name === k || o.fieldCode === k)
  return hit?.type ? String(hit.type) : ''
}

/** 从各分支已选字段推断输出列类型（取首个非空分支） */
function unionMappingColumnInferredType(rf: UnionResultField): string {
  const saved = String(rf.field_type ?? '').trim()
  if (saved) return saved
  const n = store.selectedNode
  if (!n || n.type !== 'union') return ''
  const k = String(rf.key ?? '').trim()
  if (!k) return ''
  const bc = incomingEdgesToNodeSorted(n.id).length
  for (let bi = 0; bi < bc; bi++) {
    const fk = String(unionBranchFieldMaps.value[bi]?.[k] ?? '').trim()
    if (!fk) continue
    const ds = unionBranchPrimaryDatasetCode(bi)
    const t = unionLookupFieldType(ds, fk)
    if (t) return t
  }
  return ''
}

function unionFieldTypeBadgeShort(rawType: string): string {
  if (!rawType) return 'abc'
  const t = rawType.toLowerCase()
  if (t.includes('array') || t.includes('json') || t.includes('[]') || t === 'arr') return 'ARR'
  if (t.includes('date') || t.includes('time')) return 'calendar'
  if (
    t.includes('int') ||
    t.includes('num') ||
    t.includes('decimal') ||
    t.includes('float') ||
    t.includes('double') ||
    t === 'number'
  ) {
    return '123'
  }
  if (t.includes('string') || t.includes('text') || t.includes('char')) return 'abc'
  return 'abc'
}

function unionFieldTypeDataKind(rawType: string): string {
  const s = unionFieldTypeBadgeShort(rawType)
  if (s === 'ARR') return 'arr'
  if (s === 'calendar') return 'calendar'
  if (s === '123') return '123'
  return 'abc'
}

function closeUnionBranchPicker(): void {
  unionBranchPicker.value = null
}

function openUnionBranchPicker(rf: UnionResultField, branchIndex: number, ev: MouseEvent | KeyboardEvent): void {
  if ((ev.target as HTMLElement).closest('.union-field-cell__delete, .union-field-cell__order-btn, .union-field-cell__drag')) return
  const resultKey = String(rf.key ?? '').trim()
  if (!resultKey) return
  if (unionBranchPicker.value?.rfId === rf.id && unionBranchPicker.value.branchIndex === branchIndex) {
    closeUnionBranchPicker()
    return
  }
  const el = ev.currentTarget as HTMLElement | null
  if (!el) return
  el.scrollIntoView({ block: 'nearest', inline: 'nearest' })
  const rect = el.getBoundingClientRect()
  const vw = window.innerWidth
  const vh = window.innerHeight
  const panelW = Math.min(280, Math.max(200, rect.width))
  let left = rect.left
  if (left + panelW > vw - 8) left = Math.max(8, vw - panelW - 8)

  const spaceBelow = vh - rect.bottom - UNION_PICKER_GAP - 12
  const spaceAbove = rect.top - UNION_PICKER_GAP - 12
  let placement: 'below' | 'above' = 'below'
  let maxHeight = Math.min(UNION_PICKER_MAX_H, Math.max(UNION_PICKER_MIN_H, spaceBelow))
  let top = rect.bottom + UNION_PICKER_GAP

  if (spaceBelow < UNION_PICKER_MIN_H && spaceAbove > spaceBelow) {
    placement = 'above'
    maxHeight = Math.min(UNION_PICKER_MAX_H, Math.max(UNION_PICKER_MIN_H, spaceAbove))
    top = Math.max(8, rect.top - UNION_PICKER_GAP - maxHeight)
  }

  unionBranchPicker.value = {
    rfId: rf.id,
    branchIndex,
    left,
    top,
    width: panelW,
    maxHeight,
    placement,
  }
}

function pickUnionBranchOption(value: string): void {
  const p = unionBranchPicker.value
  closeUnionBranchPicker()
  if (!p) return
  const rf = unionResultFields.value.find((x) => x.id === p.rfId)
  if (!rf) return
  const k = String(rf.key ?? '').trim()
  if (!k) return
  onUnionBranchFieldChange(k, p.branchIndex, value)
}

function clearUnionBranchMappingForCell(rf: UnionResultField, branchIndex: number): void {
  const k = String(rf.key ?? '').trim()
  if (!k) return
  onUnionBranchFieldChange(k, branchIndex, '')
}

function startUnionResultNameEdit(rf: UnionResultField, ev?: MouseEvent | KeyboardEvent): void {
  if (ev && (ev.target as HTMLElement).closest('.union-field-cell__delete, .union-field-cell__order-btn, .union-field-cell__drag')) return
  closeUnionBranchPicker()
  onUnionResultColumnFocus(rf)
  unionResultEditingId.value = rf.id
  nextTick(() => {
    unionResultNameEditInput.value?.focus()
    unionResultNameEditInput.value?.select()
  })
}

function finishUnionResultNameEdit(rf: UnionResultField): void {
  if (unionResultEditingId.value !== rf.id) return
  onUnionResultColumnBlur(rf)
  unionResultEditingId.value = null
}

function unionBranchCellFieldType(branchIndex: number, rf: UnionResultField): string {
  const saved = String(rf.field_type ?? '').trim()
  if (saved) return saved
  const k = String(rf.key ?? '').trim()
  if (!k) return ''
  const fk = String(unionBranchFieldMaps.value[branchIndex]?.[k] ?? '').trim()
  if (!fk) return ''
  return unionLookupFieldType(unionBranchPrimaryDatasetCode(branchIndex), fk)
}

function unionBranchCellTooltip(branchIndex: number, rf: UnionResultField): string {
  const fk = String(unionBranchFieldMaps.value[branchIndex]?.[String(rf.key ?? '').trim()] ?? '').trim()
  const type = unionBranchCellFieldType(branchIndex, rf)
  const lines: string[] = []
  if (fk) lines.push(`分支映射：${fk}`)
  const base = unionResultFieldTooltip(rf, type)
  if (base) lines.push(base)
  return lines.join('\n')
}

/** 配置区顶部：画布节点标题（与输出数据集等业务字段独立） */
const selectedNodeNameEdit = computed({
  get(): string {
    return store.selectedNode?.name ?? ''
  },
  set(v: string) {
    const n = store.selectedNode
    if (!n) return
    const slice = v.length > 128 ? v.slice(0, 128) : v
    n.name = slice.trim() === '' ? getDefaultNodeName(n.type) : slice
  },
})

/** 输出数据集 ↔ config（不修改节点主标题 name；副标题见 {@link nodeCanvasSubtitle}） */
const outputDatasetModel = computed({
  get(): string {
    const n = store.selectedNode
    if (!n || n.type !== 'output') return ''
    const c = n.config as Record<string, unknown>
    if (Object.prototype.hasOwnProperty.call(c, 'output_dataset_name') && typeof c.output_dataset_name === 'string') {
      return c.output_dataset_name
    }
    const camel = c.outputDatasetName
    if (typeof camel === 'string') return camel
    return ''
  },
  set(v: string) {
    const n = store.selectedNode
    if (!n || n.type !== 'output') return
    const t = v.trim()
    n.config = { ...n.config, output_dataset_name: t }
  },
})

function focusOutputDatasetInput(): void {
  nextTick(() => {
    outputDatasetInputRef.value?.focus()
    outputDatasetInputRef.value?.select()
  })
}

function isOutputVisible(code: string): boolean {
  return outputVisibleFieldCodes.value.includes(code)
}

function toggleOutputVisible(code: string): void {
  if (isOutputVisible(code)) {
    outputVisibleFieldCodes.value = outputVisibleFieldCodes.value.filter((x) => x !== code)
  } else {
    outputVisibleFieldCodes.value = [...outputVisibleFieldCodes.value, code]
  }
  syncOutputVisibleFieldsToNode()
}

function addJoinCondition(): void {
  const leftDefault = joinLeftFieldOptions.value[0]?.code ?? ''
  const rightDefault = joinRightFieldOptions.value[0]?.code ?? ''
  joinConditionRows.value.push({
    id: `jc_${Date.now()}_${Math.floor(Math.random() * 1000)}`,
    leftField: leftDefault,
    rightField: rightDefault,
  })
  syncJoinConditionsToNode()
}

function removeJoinCondition(id: string): void {
  if (joinConditionRows.value.length <= 1) return
  joinConditionRows.value = joinConditionRows.value.filter((x) => x.id !== id)
  syncJoinConditionsToNode()
}

/** 子组件 {@link JoinFieldMapper} 行内变更：写回 joinConditionRows 并同步节点 config（不改变保存管线） */
function onJoinRowPatch(p: { id: string; leftField?: string; rightField?: string }): void {
  const row = joinConditionRows.value.find((r) => r.id === p.id)
  if (!row) return
  if (p.leftField !== undefined) row.leftField = p.leftField
  if (p.rightField !== undefined) row.rightField = p.rightField
  syncJoinConditionsToNode()
}

const selectedFilterOutgoingCount = computed(() => {
  const selected = store.selectedNode
  if (!selected || selected.type !== 'filter') return 0
  return store.edges.filter((e) => e.from === selected.id).length
})

const selectedInputSourceCode = computed(() => {
  const node = store.selectedNode
  if (!node || node.type !== 'input') return ''
  const raw = node.config?.datasetCode
  return typeof raw === 'string' ? raw.trim() : ''
})

const selectedInputSourceName = computed(() => {
  const node = store.selectedNode
  if (!node || node.type !== 'input') return ''
  return node.name
})

const inspectorMainFieldItems = computed(() => inputFields.value.filter((f) => f.table_type !== 'sub'))
const inspectorSubFieldItems = computed(() => inputFields.value.filter((f) => f.table_type === 'sub'))
const showInspectorFieldGroups = computed(() => inspectorSubFieldItems.value.length > 0)

const inputPreviewDisplay = computed(() => {
  const code = selectedInputSourceCode.value
  if (!code) return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> }
  const entry = previewCache.value[code]
  if (!entry?.columns?.length) return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> }
  return buildInputSourcePreviewDisplay(entry, selectedFieldCodes.value, inputFields.value)
})

const inputPreviewColumnLabels = computed(() => {
  const byCode = new Map(inputFields.value.map((f) => [f.field_code, f.field_name]))
  return inputPreviewDisplay.value.columns.map((c) => byCode.get(c) ?? c)
})

const totalFieldCount = computed(() => inputFields.value.length)
const selectedFieldCount = computed(() => selectedFieldCodes.value.length)

/** 预览缓存是否与元数据列名对齐（旧接口曾返回键与 field_name 不一致的对象行） */
function joinPreviewRowsLookMisaligned(
  columns: string[],
  rows: Array<Record<string, unknown>>,
): boolean {
  if (rows.length === 0 || columns.length === 0) return false
  const first = rows[0]
  if (!first || typeof first !== 'object') return false
  const probe = columns.slice(0, Math.min(5, columns.length))
  let hits = 0
  for (const c of probe) {
    if (Object.prototype.hasOwnProperty.call(first, c)) hits++
  }
  return hits === 0
}

function shouldRefetchJoinSourcePreview(
  cached: { columns: string[]; rows: Array<Record<string, unknown>> } | undefined,
): boolean {
  if (!cached) return true
  if (cached.columns.length > 0 && cached.rows.length === 0) return true
  if (joinPreviewRowsLookMisaligned(cached.columns, cached.rows)) return true
  return false
}

function resolveAppId(): number {
  const q = route.query.app_id ?? route.query.appId
  if (q !== undefined && q !== null && String(q) !== '') {
    const n = parseInt(String(q), 10)
    if (Number.isInteger(n) && n > 0) return n
  }
  const raw = import.meta.env.VITE_DF_APP_ID
  const parsed = Number(raw)
  if (Number.isInteger(parsed) && parsed > 0) return parsed
  return 1
}

function goBackToList(): void {
  router.push({
    name: 'flow-list',
    query: { app_id: String(resolveAppId()) },
  })
}

const flowDetailLoading = ref(false)
const flowDetailError = ref('')

const routeFlowId = computed(() => {
  const r = route.query.flowId
  if (r === undefined || r === null || String(r) === '') return null
  const n = parseInt(String(r), 10)
  return Number.isInteger(n) && n > 0 ? n : null
})

function clearFlowEditorCaches(): void {
  rawFieldsCache.value = {}
  sourceTypeByCode.value = {}
  inspectorFieldsCache.value = {}
  fieldsCache.value = {}
  previewCache.value = {}
  joinSourcePreviewMap.value = {}
  joinSourceFieldsMap.value = {}
}

async function loadFlowFromServer(fid: number): Promise<void> {
  flowDetailLoading.value = true
  flowDetailError.value = ''
  validationMessage.value = ''
  try {
    const appId = resolveAppId()
    const { data } = await http.get(`/api/v1/flows/${fid}`, {
      params: { app_id: appId },
    })
    if (!data?.ok || !data?.data) {
      flowDetailError.value = typeof data?.message === 'string' ? data.message : '加载工作流失败'
      store.resetToNewFlow()
      selectedEdgeId.value = null
      hoveredEdgeId.value = null
      savedFlowId.value = null
      flowPublishStatus.value = 0
      flowPublishVersion.value = 0
      flowPublishedAtIso.value = null
      return
    }
    const d = data.data as {
      flow_id?: number
      flow_name?: string
      canvas_json?: { zoom?: number; pan?: { x?: number; y?: number } } | null
      nodes?: LoadedFlowNodeRow[]
      edges?: LoadedFlowEdgeRow[]
      publish_status?: number
      publish_version?: number
      published_at?: string | null
    }
    clearFlowEditorCaches()
    store.applyLoadedFlow({
      flow_name: String(d.flow_name ?? ''),
      nodes: Array.isArray(d.nodes) ? d.nodes : [],
      edges: Array.isArray(d.edges) ? d.edges : [],
    })
    selectedEdgeId.value = null
    hoveredEdgeId.value = null
    savedFlowId.value = typeof d.flow_id === 'number' && d.flow_id > 0 ? d.flow_id : fid
    flowPublishStatus.value = typeof d.publish_status === 'number' ? d.publish_status : 0
    flowPublishVersion.value = typeof d.publish_version === 'number' ? d.publish_version : 0
    flowPublishedAtIso.value = typeof d.published_at === 'string' ? d.published_at : null
    const cj = d.canvas_json
    let hasValidSavedZoom = false
    if (cj && typeof cj === 'object') {
      const rawZoom = typeof cj.zoom === 'number' ? cj.zoom : NaN
      const zoomInRange = Number.isFinite(rawZoom) && rawZoom >= MIN_ZOOM && rawZoom <= MAX_ZOOM
      if (zoomInRange && rawZoom <= RESTORED_VIEW_ZOOM_MAX) {
        zoom.value = rawZoom
        hasValidSavedZoom = true
        if (cj.pan && typeof cj.pan.x === 'number' && typeof cj.pan.y === 'number') {
          pan.value = { x: cj.pan.x, y: cj.pan.y }
        }
      }
    }
    await nextTick()
    await nextTick()
    // 无合法 zoom，或历史保存的放大比例过大（>100%）：用适配视口替代，且不高于 100%，与自动排版观感一致
    if (!hasValidSavedZoom) {
      fitView({ maxZoom: 1, padding: 96, centerYRatio: 0.5 })
    }
    validationMessage.value = '工作流已从服务器加载'
  } catch (e: unknown) {
    let msg = '加载工作流失败'
    if (axios.isAxiosError(e)) {
      const body = e.response?.data as { message?: string } | undefined
      if (typeof body?.message === 'string' && body.message) msg = body.message
      if (e.response?.status === 404) msg = body?.message || '数据流不存在'
    } else if (e instanceof Error) {
      msg = e.message
    }
    flowDetailError.value = msg
    store.resetToNewFlow()
    selectedEdgeId.value = null
    hoveredEdgeId.value = null
    savedFlowId.value = null
    flowPublishStatus.value = 0
    flowPublishVersion.value = 0
    flowPublishedAtIso.value = null
  } finally {
    flowDetailLoading.value = false
  }
}

watch(
  routeFlowId,
  (fid) => {
    savedFlowId.value = fid
    if (fid) {
      void loadFlowFromServer(fid)
    } else {
      clearFlowEditorCaches()
      store.resetToNewFlow()
      selectedEdgeId.value = null
      hoveredEdgeId.value = null
      flowDetailError.value = ''
      flowPublishStatus.value = 0
      flowPublishVersion.value = 0
      flowPublishedAtIso.value = null
      zoom.value = 1
      pan.value = { x: 80, y: 70 }
    }
  },
  { immediate: true },
)

function normalizePreviewRows(
  rows: unknown,
  columnsFromApi: string[],
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  if (!Array.isArray(rows) || rows.length === 0) {
    return { columns: columnsFromApi, rows: [] }
  }
  const first = rows[0]
  if (first && typeof first === 'object' && !Array.isArray(first)) {
    const objectRows = rows as Array<Record<string, unknown>>
    const columns = columnsFromApi.length > 0 ? columnsFromApi : Object.keys(objectRows[0] ?? {})
    return { columns, rows: objectRows }
  }
  if (Array.isArray(first)) {
    const matrixRows = rows as Array<unknown[]>
    const columns = columnsFromApi.length > 0
      ? columnsFromApi
      : matrixRows[0].map((_, idx) => `column_${idx + 1}`)
    const converted = matrixRows.map((row) => {
      const item: Record<string, unknown> = {}
      columns.forEach((col, idx) => {
        item[col] = row[idx] ?? ''
      })
      return item
    })
    return { columns, rows: converted }
  }
  return { columns: columnsFromApi, rows: [] }
}

async function fetchInputFields(sourceCode: string): Promise<void> {
  if (!sourceCode) return
  if (rawFieldsCache.value[sourceCode]) return
  fieldsLoading.value = true
  inspectorError.value = ''
  try {
    const appId = resolveAppId()
    const resp = await http.get(`/api/v1/data-sources/${encodeURIComponent(sourceCode)}/fields`, {
      params: { app_id: appId },
    })
    cacheSourceTypeFromFieldsPayload(sourceCode, resp?.data?.data)
    const fields = (Array.isArray(resp?.data?.data?.fields) ? resp.data.data.fields : [])
      .map((row: unknown) => normalizeApiFieldRow(row))
      .filter((x: InputSourceFieldItem | null): x is InputSourceFieldItem => x !== null)
    rawFieldsCache.value[sourceCode] = fields
  } catch (e: unknown) {
    inspectorError.value = e instanceof Error ? e.message : '字段加载失败'
    rawFieldsCache.value[sourceCode] = []
    if (selectedInputSourceCode.value === sourceCode) {
      inputFields.value = []
      selectedFieldCodes.value = []
    }
  } finally {
    fieldsLoading.value = false
  }
}

async function fetchInputPreview(sourceCode: string): Promise<void> {
  if (!sourceCode) return
  if (previewCache.value[sourceCode]) {
    if (selectedInputSourceCode.value === sourceCode) {
      const entry = previewCache.value[sourceCode]
      previewColumns.value = entry.columns
      previewRows.value = entry.rows
    }
    return
  }
  previewLoading.value = true
  inspectorError.value = ''
  try {
    const appId = resolveAppId()
    const entry = await fetchDataSourcePreviewEntry(sourceCode, appId)
    previewCache.value[sourceCode] = entry
    joinSourcePreviewMap.value[sourceCode] = entry
    if (selectedInputSourceCode.value === sourceCode) {
      previewColumns.value = entry.columns
      previewRows.value = entry.rows
    }
  } catch (e: unknown) {
    inspectorError.value = e instanceof Error ? e.message : '预览加载失败'
    if (selectedInputSourceCode.value === sourceCode) {
      previewColumns.value = []
      previewRows.value = []
    }
  } finally {
    previewLoading.value = false
  }
}

watch(
  () => [store.selectedNodeId, selectedInputSourceCode.value] as const,
  async ([, sourceCode], [, prevSourceCode]) => {
    inspectorError.value = ''
    if (!sourceCode) {
      inputFields.value = []
      previewColumns.value = []
      previewRows.value = []
      selectedFieldCodes.value = []
      return
    }
    if (sourceCode !== prevSourceCode) {
      inputFields.value = []
      previewColumns.value = []
      previewRows.value = []
    }
    await fetchInputFields(sourceCode)
    await fetchInputPreview(sourceCode)
    refreshInputInspectorFields(sourceCode)
  },
)

function isFieldSelected(code: string): boolean {
  return selectedFieldCodes.value.includes(code)
}

function toggleField(code: string): void {
  if (isFieldSelected(code)) {
    selectedFieldCodes.value = selectedFieldCodes.value.filter((x) => x !== code)
    syncInputFieldCodesToNode()
    return
  }
  selectedFieldCodes.value = [...selectedFieldCodes.value, code]
  syncInputFieldCodesToNode()
}

function selectAllFields(): void {
  selectedFieldCodes.value = inputFields.value.map((x) => x.field_code)
  syncInputFieldCodesToNode()
}

function clearAllFields(): void {
  selectedFieldCodes.value = []
  syncInputFieldCodesToNode()
}

function clearPlacementMode(): void {
  placementNodeType.value = null
}

function applyDefaultNodeConfig(node: FlowNode, type: FlowNodeType): void {
  if (type === 'output') {
    node.config = { ...node.config, output_dataset_name: '' }
  }
  if (type === 'aggregate') {
    node.config = { ...node.config, groupFields: [], metrics: [] }
  }
  if (type === 'row_filter') {
    node.config = {
      ...node.config,
      row_filter_logic: 'AND',
      row_filter_conditions: [],
    }
  }
  if (type === 'dedupe') {
    node.config = { ...node.config, dedupe_fields: [] }
  }
  if (type === 'field') {
    node.config = { ...node.config, selected_fields: [], formula_fields: [], filters: { logic: 'AND', children: [] } }
  }
}

/** 在画布世界坐标处创建节点；输入节点改为打开选源弹窗 */
function createNodeAt(type: FlowNodeType, worldX: number, worldY: number): FlowNode | null {
  if (type === 'output' && hasOutputNode()) {
    setConnectError('一个页面中只能存在一个输出组件')
    clearPlacementMode()
    return null
  }
  const x = Math.max(20, worldX - 80)
  const y = Math.max(20, worldY - 20)
  if (type === 'input') {
    pendingAddInputAt.value = { x, y }
    sourceModalVisible.value = true
    return null
  }
  const node = store.addNode(type, getDefaultNodeName(type), x, y)
  applyDefaultNodeConfig(node, type)
  return node
}

/** 左侧 palette：切换放置模式（再次点击同一项则取消） */
function onPaletteNodeClick(type: FlowNodeType): void {
  if (type === 'output' && hasOutputNode()) {
    setConnectError('一个页面中只能存在一个输出组件')
    return
  }
  if (placementNodeType.value === type) {
    clearPlacementMode()
    return
  }
  placementNodeType.value = type
  selectedEdgeId.value = null
  store.selectNode(null)
}

function handleCanvasBlankClick(clientX: number, clientY: number): void {
  const type = placementNodeType.value
  if (type) {
    const { x, y } = screenToWorld(clientX, clientY)
    createNodeAt(type, x, y)
    return
  }
  store.selectNode(null)
}

function onDragStart(event: DragEvent, type: FlowNodeType): void {
  if (!event.dataTransfer) return
  event.dataTransfer.setData('application/df-node-type', type)
}

function onCanvasDrop(event: DragEvent): void {
  event.preventDefault()
  const type = event.dataTransfer?.getData('application/df-node-type') as FlowNodeType | ''
  if (!type || !canvasRef.value) return
  const { x, y } = screenToWorld(event.clientX, event.clientY)
  createNodeAt(type, x, y)
  clearPlacementMode()
}

function onCanvasDragOver(event: DragEvent): void {
  event.preventDefault()
}

function screenToWorld(clientX: number, clientY: number): { x: number; y: number } {
  if (!canvasRef.value) return { x: 0, y: 0 }
  const rect = canvasRef.value.getBoundingClientRect()
  const x = (clientX - rect.left - pan.value.x) / zoom.value
  const y = (clientY - rect.top - pan.value.y) / zoom.value
  return { x, y }
}

function setConnectError(message: string): void {
  connectError.value = message
  if (connectErrorTimer) {
    window.clearTimeout(connectErrorTimer)
  }
  connectErrorTimer = window.setTimeout(() => {
    connectError.value = ''
  }, 1800)
}

function canStartLink(nodeId: string): boolean {
  const node = store.nodes.find((n) => n.id === nodeId)
  if (!node) return false
  return node.type !== 'output'
}

function hasOutputNode(): boolean {
  return store.nodes.some((n) => n.type === 'output')
}

function canNodeHaveSource(nodeType: FlowNodeType): boolean {
  return nodeType !== 'output'
}

function canNodeHaveTarget(nodeType: FlowNodeType): boolean {
  return nodeType !== 'input'
}

function canConnect(fromId: string, toId: string): { ok: boolean; message?: string } {
  if (fromId === toId) return { ok: false, message: '不能连接到自身节点' }
  const from = store.nodes.find((n) => n.id === fromId)
  const to = store.nodes.find((n) => n.id === toId)
  if (!from || !to) return { ok: false, message: '节点不存在，无法连线' }
  if (from.type === 'input' && to.type === 'input') return { ok: false, message: '禁止输入节点直接互连' }
  if (from.type === 'output') return { ok: false, message: '输出节点不能作为连线起点' }
  if (to.type === 'input') return { ok: false, message: '输入节点不能作为连线终点' }
  const existed = store.edges.some((e) => e.from === fromId && e.to === toId)
  if (existed) return { ok: false, message: '该连线已存在' }

  // join 节点一期最多允许两个上游来源
  if (to.type === 'join') {
    const incomingCount = store.edges.filter((e) => e.to === toId).length
    if (incomingCount >= 2) {
      return { ok: false, message: '关联节点最多允许两个输入来源' }
    }
  }

  // output / 聚合 / 清洗 / 筛选：仅允许一条入线
  if (
    to.type === 'output' ||
    to.type === 'aggregate' ||
    isColumnSettingNodeType(to.type) ||
    to.type === 'row_filter' ||
    to.type === 'dedupe'
  ) {
    const incomingCount = store.edges.filter((e) => e.to === toId).length
    if (incomingCount >= 1) {
      const label =
        to.type === 'output'
          ? '输出'
          : to.type === 'aggregate'
            ? '分组'
            : to.type === 'filter'
              ? '清洗'
              : to.type === 'field'
                ? '列设置'
                : to.type === 'row_filter'
                  ? '筛选'
                  : '去重'
      return { ok: false, message: `${label}节点只允许一个上游来源` }
    }
  }
  return { ok: true }
}

function onConfirmSource(payload: { sourceType: string; datasetCode: string; datasetName: string }): void {
  if (pendingReplaceInputNodeId.value) {
    const node = store.nodes.find((n) => n.id === pendingReplaceInputNodeId.value)
    pendingReplaceInputNodeId.value = null
    sourceModalVisible.value = false
    if (!node) return
    node.name = payload.datasetName
    node.config = {
      sourceType: payload.sourceType,
      datasetCode: payload.datasetCode,
    }
    store.selectNode(node.id)
    return
  }
  const point = pendingAddInputAt.value ?? { x: 260, y: 140 }
  const node = store.addNode('input', payload.datasetName, point.x, point.y)
  node.config = {
    sourceType: payload.sourceType,
    datasetCode: payload.datasetCode,
  }
  sourceModalVisible.value = false
  clearPlacementMode()
}

function onChangeInputSource(): void {
  const node = store.selectedNode
  if (!node || node.type !== 'input') return
  pendingReplaceInputNodeId.value = node.id
  sourceModalVisible.value = true
}

function closeSourceModal(): void {
  pendingReplaceInputNodeId.value = null
  pendingAddInputAt.value = null
  sourceModalVisible.value = false
  clearPlacementMode()
}

function startDragNode(event: MouseEvent, nodeId: string): void {
  const target = event.target as HTMLElement | null
  if (target?.closest('.node__handle')) return
  event.preventDefault()
  if (!canvasRef.value) return
  const targetNode = store.nodes.find((n) => n.id === nodeId)
  if (!targetNode) return
  const start = screenToWorld(event.clientX, event.clientY)
  const offsetX = start.x - targetNode.x
  const offsetY = start.y - targetNode.y

  const onMove = (moveEvent: MouseEvent) => {
    const point = screenToWorld(moveEvent.clientX, moveEvent.clientY)
    const x = Math.max(0, point.x - offsetX)
    const y = Math.max(0, point.y - offsetY)
    store.updateNodePosition(nodeId, x, y)
  }
  const onUp = () => {
    window.removeEventListener('mousemove', onMove)
    window.removeEventListener('mouseup', onUp)
  }
  window.addEventListener('mousemove', onMove)
  window.addEventListener('mouseup', onUp)
}

function onNodeClick(nodeId: string): void {
  selectedEdgeId.value = null
  clearPlacementMode()
  store.selectNode(nodeId)
}

function startLinkDrag(event: MouseEvent, fromId: string): void {
  event.stopPropagation()
  event.preventDefault()
  if (!canvasRef.value) return
  if (!canStartLink(fromId)) {
    setConnectError('该节点类型不允许作为起点')
    return
  }
  const start = screenToWorld(event.clientX, event.clientY)
  dragLinkFromId.value = fromId
  dragLinkToId.value = null
  dragLinkMouse.value = {
    x: start.x,
    y: start.y,
  }

  const onMove = (moveEvent: MouseEvent) => {
    if (!dragLinkFromId.value) return
    const point = screenToWorld(moveEvent.clientX, moveEvent.clientY)
    dragLinkMouse.value = {
      x: point.x,
      y: point.y,
    }
  }

  const onUp = (upEvent: MouseEvent) => {
    window.removeEventListener('mousemove', onMove)
    window.removeEventListener('mouseup', onUp)
    const from = dragLinkFromId.value
    const target = resolveNodeFromPoint(upEvent.clientX, upEvent.clientY)
    resetLinkDragState()
    if (!from || !target) return
    const result = canConnect(from, target)
    if (!result.ok) {
      setConnectError(result.message ?? '不合法的连线')
      return
    }
    store.linkNodes(from, target)
  }

  window.addEventListener('mousemove', onMove)
  window.addEventListener('mouseup', onUp)
}

function resolveNodeFromPoint(clientX: number, clientY: number): string | null {
  const el = document.elementFromPoint(clientX, clientY)
  const nodeEl = el?.closest('.node') as HTMLElement | null
  return nodeEl?.dataset.nodeId ?? null
}

function resetLinkDragState(): void {
  dragLinkFromId.value = null
  dragLinkToId.value = null
  dragLinkMouse.value = null
}

function onNodeMouseEnter(nodeId: string): void {
  if (!dragLinkFromId.value) return
  const check = canConnect(dragLinkFromId.value, nodeId)
  if (check.ok) {
    dragLinkToId.value = nodeId
    connectError.value = ''
  } else {
    dragLinkToId.value = null
    if (check.message) setConnectError(check.message)
  }
}

function onNodeMouseLeave(nodeId: string): void {
  if (dragLinkToId.value === nodeId) {
    dragLinkToId.value = null
  }
}

function onCanvasWheel(event: WheelEvent): void {
  if (!canvasRef.value) return
  event.preventDefault()
  const delta = event.deltaY > 0 ? -0.08 : 0.08
  const nextZoom = Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, zoom.value + delta))
  if (nextZoom === zoom.value) return
  const rect = canvasRef.value.getBoundingClientRect()
  const px = event.clientX - rect.left
  const py = event.clientY - rect.top
  const worldX = (px - pan.value.x) / zoom.value
  const worldY = (py - pan.value.y) / zoom.value
  zoom.value = nextZoom
  pan.value.x = px - worldX * zoom.value
  pan.value.y = py - worldY * zoom.value
}

function startPan(event: MouseEvent): void {
  const t = event.target as HTMLElement
  if (t.closest('.node')) return
  // 点在连线上时不拖动画布，且由连线自身处理选中
  if (t.closest('.canvas__edge-line')) return
  selectedEdgeId.value = null
  const sx = event.clientX
  const sy = event.clientY
  const baseX = pan.value.x
  const baseY = pan.value.y
  let moved = false
  const onMove = (moveEvent: MouseEvent) => {
    const dx = moveEvent.clientX - sx
    const dy = moveEvent.clientY - sy
    if (!moved && (Math.abs(dx) > PAN_CLICK_MOVE_THRESHOLD || Math.abs(dy) > PAN_CLICK_MOVE_THRESHOLD)) {
      moved = true
      isPanning.value = true
    }
    if (moved) {
      pan.value.x = baseX + dx
      pan.value.y = baseY + dy
    }
  }
  const onUp = (upEvent: MouseEvent) => {
    isPanning.value = false
    window.removeEventListener('mousemove', onMove)
    window.removeEventListener('mouseup', onUp)
    if (!moved) {
      handleCanvasBlankClick(upEvent.clientX, upEvent.clientY)
    }
  }
  window.addEventListener('mousemove', onMove)
  window.addEventListener('mouseup', onUp)
}

function zoomIn(): void {
  zoom.value = Math.min(MAX_ZOOM, zoom.value + 0.1)
}

function zoomOut(): void {
  zoom.value = Math.max(MIN_ZOOM, zoom.value - 0.1)
}

function centerView(): void {
  if (!canvasRef.value) return
  const centerX = canvasRef.value.clientWidth / 2
  const centerY = canvasRef.value.clientHeight / 2
  pan.value.x = centerX
  pan.value.y = centerY
}

/** 适配视口：可选限制「放大」上限（小图不必强行塞满视口导致 130%+），并微调垂直锚点。 */
function fitView(options?: { maxZoom?: number; padding?: number; centerYRatio?: number }): void {
  if (!canvasRef.value || !store.nodes.length) return
  const bounds = canvasBounds.value
  const padding = options?.padding ?? 80
  const scaleX = (canvasRef.value.clientWidth - padding) / bounds.width
  const scaleY = (canvasRef.value.clientHeight - padding) / bounds.height
  let z = Math.min(scaleX, scaleY)
  if (options?.maxZoom !== undefined) {
    z = Math.min(z, options.maxZoom)
  }
  zoom.value = Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, z))
  const cx = (bounds.minX + bounds.maxX) / 2
  const cy = (bounds.minY + bounds.maxY) / 2
  const cyRatio = options?.centerYRatio ?? 0.5
  pan.value.x = canvasRef.value.clientWidth / 2 - cx * zoom.value
  pan.value.y = canvasRef.value.clientHeight * cyRatio - cy * zoom.value
}

function autoLayout(): void {
  if (!store.nodes.length) return
  const positions = computeFlowAutoLayoutPositions(
    store.nodes.map((n) => ({ id: n.id, type: n.type })),
    store.edges.map((e) => ({ from: e.from, to: e.to })),
    { colGap: 220, rowGap: 76, originX: 80, originY: 80, nodeCenterYOffset: NODE_CENTER_Y },
  )
  for (const node of store.nodes) {
    const pos = positions.get(node.id)
    if (pos) store.updateNodePosition(node.id, pos.x, pos.y)
  }
  fitView({ maxZoom: 1, padding: 100, centerYRatio: 0.52 })
}

function validateFlow(): void {
  let errorCount = 0
  let warningCount = 0
  const incomingMap = new Map<string, number>()
  for (const edge of store.edges) {
    incomingMap.set(edge.to, (incomingMap.get(edge.to) ?? 0) + 1)
  }
  for (const node of store.nodes) {
    node.status = 'normal'
    const incoming = incomingMap.get(node.id) ?? 0
    const outgoing = store.edges.filter((e) => e.from === node.id).length
    if (node.type === 'join') {
      const joinConds = Array.isArray(node.config?.join_conditions)
        ? (node.config.join_conditions as Array<{ leftField?: string; rightField?: string }>)
        : []
      const joinFieldOk = joinConds.some((x) => x.leftField && x.rightField)
      if (incoming < 2 || incoming > 2 || outgoing < 1 || !joinFieldOk) {
        node.status = 'error'
        errorCount++
      }
    } else if (node.type === 'union') {
      const cfg = node.config as Record<string, unknown>
      const mapOk = isUnionClientConfigValid(cfg, incoming)
      if (incoming < 2 || outgoing < 1 || !mapOk) {
        node.status = 'error'
        errorCount++
      }
    } else if (node.type === 'aggregate') {
      const gf = Array.isArray(node.config?.groupFields) ? node.config.groupFields : []
      const mf = Array.isArray(node.config?.metrics) ? node.config.metrics : []
      const cfgOk = gf.length > 0 || mf.length > 0
      if (incoming !== 1 || outgoing < 1 || !cfgOk) {
        node.status = 'error'
        errorCount++
      }
    } else if (isColumnSettingNodeType(node.type)) {
      const norm = normalizeCleanConfig((node.config ?? {}) as Record<string, unknown>)
      const hasValidFormula = norm.formula_fields.some((ff) => {
        if (ff.name.trim() === '') return false
        const k = ff.calc_kind ?? 'formula'
        if (k === 'rank' || k === 'cumulative') return Boolean((ff.source_field ?? ff.expression).trim())
        return ff.expression.trim() !== ''
      })
      const hasEnabledField = norm.selected_fields.some((f) => f.enabled && f.name.trim() !== '')
      const fieldsOk = hasValidFormula || hasEnabledField
      if (incoming !== 1 || outgoing < 1 || !fieldsOk) {
        node.status = 'error'
        errorCount++
      }
    } else if (node.type === 'row_filter') {
      const p = incomingEdgesToNodeSorted(node.id)
      const upCols = p[0] ? buildUpstreamPreviewShape(p[0].from, new Set()).columns : []
      const rfErrs = collectRowFilterValidationErrors(readRowFilterConfig(node.config as Record<string, unknown>), upCols)
      if (incoming !== 1 || outgoing < 1 || rfErrs.length > 0) {
        node.status = 'error'
        errorCount++
      }
    } else if (node.type === 'dedupe') {
      const p = incomingEdgesToNodeSorted(node.id)
      const upCols = p[0] ? buildUpstreamPreviewShape(p[0].from, new Set()).columns : []
      const dErrs = collectDedupeValidationErrors(readDedupeConfig(node.config as Record<string, unknown>), upCols)
      if (incoming !== 1 || outgoing < 1 || dErrs.length > 0) {
        node.status = 'error'
        errorCount++
      }
    } else if (node.type === 'output' && incoming !== 1) {
      node.status = incoming === 0 ? 'warning' : 'error'
      incoming === 0 ? warningCount++ : errorCount++
    }
  }
  validationMessage.value = `校验完成：${errorCount} 个错误，${warningCount} 个警告`
}

function buildSavePayload(): Record<string, unknown> {
  const appId = resolveAppId()
  const payload: Record<string, unknown> = {
    app_id: appId,
    flow_name: store.flowName,
    canvas_json: {
      zoom: zoom.value,
      pan: { x: pan.value.x, y: pan.value.y },
    },
    nodes: store.nodes.map((n) => ({
      client_id: n.id,
      type: n.type,
      name: n.name,
      node_name: n.name,
      pos_x: n.x,
      pos_y: n.y,
      config: { ...n.config },
    })),
    edges: store.edges.map((e) => ({
      client_id: e.id,
      from_client_id: e.from,
      to_client_id: e.to,
    })),
  }
  if (savedFlowId.value !== null) {
    payload.flow_id = savedFlowId.value
  }
  return payload
}

/** 有向图环检测（用于发布前校验） */
function hasDirectedCycleClient(adj: Map<string, string[]>, nodeIds: string[]): boolean {
  const state = new Map<string, 0 | 1 | 2>()
  for (const id of nodeIds) state.set(id, 0)
  const dfs = (u: string): boolean => {
    state.set(u, 1)
    for (const v of adj.get(u) ?? []) {
      const s = state.get(v) ?? 0
      if (s === 1) return true
      if (s === 0 && dfs(v)) return true
    }
    state.set(u, 2)
    return false
  }
  for (const id of nodeIds) {
    if ((state.get(id) ?? 0) === 0 && dfs(id)) return true
  }
  return false
}

/**
 * 发布前前端校验（与后端 {@see FlowGraphPublishValidator} 语义对齐，便于即时高亮节点）。
 */
function validateFlowForPublish(): { ok: boolean; errors: string[]; highlightIds: Set<string> } {
  const errors: string[] = []
  const highlightIds = new Set<string>()
  const mark = (id: string) => highlightIds.add(id)

  if (!store.flowName.trim()) {
    errors.push('数据流名称不能为空')
  }

  const nodes = store.nodes
  const edges = store.edges
  const inputs = nodes.filter((n) => n.type === 'input')
  const outputs = nodes.filter((n) => n.type === 'output')
  if (inputs.length < 1) {
    errors.push('至少需要 1 个输入节点')
  }
  if (outputs.length !== 1) {
    errors.push('必须且只能有 1 个输出节点')
    outputs.forEach((n) => mark(n.id))
  }

  const inMap = new Map<string, number>()
  const outMap = new Map<string, number>()
  for (const n of nodes) {
    inMap.set(n.id, 0)
    outMap.set(n.id, 0)
  }
  const adj = new Map<string, string[]>()
  const rev = new Map<string, string[]>()
  for (const n of nodes) {
    adj.set(n.id, [])
    rev.set(n.id, [])
  }
  const pair = new Set<string>()
  for (const e of edges) {
    if (e.from === e.to) {
      errors.push('存在节点自环连线')
      mark(e.from)
      continue
    }
    const k = `${e.from}>${e.to}`
    if (pair.has(k)) {
      errors.push('存在重复连线')
      mark(e.from)
      mark(e.to)
      continue
    }
    pair.add(k)
    inMap.set(e.to, (inMap.get(e.to) ?? 0) + 1)
    outMap.set(e.from, (outMap.get(e.from) ?? 0) + 1)
    adj.get(e.from)!.push(e.to)
    rev.get(e.to)!.push(e.from)
  }

  const onEdge = new Set<string>()
  for (const e of edges) {
    onEdge.add(e.from)
    onEdge.add(e.to)
  }

  for (const node of nodes) {
    node.status = 'normal'
    const inc = inMap.get(node.id) ?? 0
    const outc = outMap.get(node.id) ?? 0
    if (!onEdge.has(node.id)) {
      errors.push(`孤立节点：${node.name}`)
      mark(node.id)
    }
    if (node.type === 'input') {
      if (inc > 0) {
        errors.push(`输入节点「${node.name}」不能有入线`)
        mark(node.id)
      }
      const ds = String(node.config?.datasetCode ?? node.config?.dataset_code ?? '').trim()
      if (!ds) {
        errors.push(`输入节点「${node.name}」须选择数据源`)
        mark(node.id)
      }
    }
    if (node.type === 'output') {
      if (outc > 0) {
        errors.push('输出节点不能再连接下游')
        mark(node.id)
      }
      if (inc !== 1) {
        errors.push('输出节点必须有且仅有 1 条入线')
        mark(node.id)
      }
    }
    if (node.type === 'join') {
      if (inc !== 2 || outc < 1) {
        errors.push(`关联节点「${node.name}」须 2 条入线且至少 1 条出线`)
        mark(node.id)
      }
      const conds = Array.isArray(node.config?.join_conditions)
        ? (node.config.join_conditions as Array<{ leftField?: string; rightField?: string }>)
        : []
      const ok = conds.some((x) => x?.leftField && x?.rightField)
      if (!ok) {
        errors.push(`关联节点「${node.name}」须配置连接字段`)
        mark(node.id)
      }
    }
    if (node.type === 'union') {
      if (inc < 2 || outc < 1) {
        errors.push(`合并节点「${node.name}」须至少 2 条入线且至少 1 条出线`)
        mark(node.id)
      }
      const cfg = node.config as Record<string, unknown>
      if (!isUnionClientConfigValid(cfg, inc)) {
        errors.push(`合并节点「${node.name}」须配置有效的 result_fields + source_mappings（或兼容旧 union_column_mappings）`)
        mark(node.id)
      }
    }
    if (node.type === 'aggregate') {
      if (outc < 1) {
        errors.push(`分组节点「${node.name}」至少需要 1 条出线`)
        mark(node.id)
      }
      const gf = Array.isArray(node.config?.groupFields) ? (node.config.groupFields as unknown[]) : []
      const mf = Array.isArray(node.config?.metrics) ? (node.config.metrics as unknown[]) : []
      if (gf.length === 0 && mf.length === 0) {
        errors.push(`分组节点「${node.name}」须配置至少一个分组字段或聚合指标`)
        mark(node.id)
      }
      const aliasCodes = new Set<string>()
      for (const raw of mf) {
        if (!raw || typeof raw !== 'object') continue
        const row = raw as Record<string, unknown>
        const ac = String(row.aliasCode ?? row.alias_code ?? '').trim()
        const an = String(row.aliasName ?? row.alias_name ?? '').trim()
        const fn = String(row.aggregateFunc ?? row.aggregate_func ?? '').trim().toLowerCase()
        if (ac === '' || an === '') {
          errors.push(`分组节点「${node.name}」聚合指标须填写输出别名与名称`)
          mark(node.id)
          break
        }
        if (aliasCodes.has(ac)) {
          errors.push(`分组节点「${node.name}」输出别名 code 重复：${ac}`)
          mark(node.id)
          break
        }
        aliasCodes.add(ac)
        if (!(AGGREGATE_FUNCS as readonly string[]).includes(fn)) {
          errors.push(`分组节点「${node.name}」存在无效聚合函数`)
          mark(node.id)
          break
        }
        const ft = String(row.fieldType ?? row.field_type ?? 'string').toLowerCase()
        const numeric = ['int', 'integer', 'bigint', 'decimal', 'float', 'double', 'number', 'numeric'].includes(ft)
        const needsNumeric = ['sum', 'avg', 'var_samp', 'stddev_samp', 'median'].includes(fn)
        if (needsNumeric && !numeric) {
          errors.push(`分组节点「${node.name}」指标「${an}」不能使用求和/平均值/方差/标准差/中位数（非数值类型）`)
          mark(node.id)
        }
      }
      const gNames = new Set<string>()
      for (const raw of gf) {
        if (!raw || typeof raw !== 'object') continue
        const row = raw as Record<string, unknown>
        const nm = String(row.fieldName ?? row.field_name ?? row.fieldCode ?? row.field_code ?? '').trim()
        if (nm === '') continue
        if (gNames.has(nm)) {
          errors.push(`分组节点「${node.name}」分组字段重复：${nm}`)
          mark(node.id)
          break
        }
        gNames.add(nm)
      }
    }
    if (isColumnSettingNodeType(node.type)) {
      if (inc !== 1) {
        errors.push(inc < 1 ? `「${node.name}」最少需要1条入线` : `「${node.name}」须仅有1条入线`)
        mark(node.id)
      }
      if (outc < 1) {
        errors.push(`「${node.name}」最少需要1条出线`)
        mark(node.id)
      }
      const norm = normalizeCleanConfig((node.config ?? {}) as Record<string, unknown>)
      const hasValidFormula = norm.formula_fields.some((ff) => {
        if (ff.name.trim() === '') return false
        const k = ff.calc_kind ?? 'formula'
        if (k === 'rank' || k === 'cumulative') return Boolean((ff.source_field ?? ff.expression).trim())
        return ff.expression.trim() !== ''
      })
      const hasEnabledField = norm.selected_fields.some((f) => f.enabled && f.name.trim() !== '')
      if (!hasValidFormula && !hasEnabledField) {
        errors.push(`「${node.name}」至少选择1个有效字段`)
        mark(node.id)
      }
      const outLabels = new Set<string>()
      for (const f of norm.selected_fields) {
        if (!f.enabled) continue
        const nm = f.name.trim()
        if (nm === '') {
          errors.push(`「${node.name}」已启用字段须填写输出名称`)
          mark(node.id)
          break
        }
        if (outLabels.has(nm)) {
          errors.push(`「${node.name}」输出列名重复：${nm}`)
          mark(node.id)
          break
        }
        outLabels.add(nm)
      }
      for (const ff of norm.formula_fields) {
        const nm = ff.name.trim()
        const k = ff.calc_kind ?? 'formula'
        const src = (ff.source_field ?? ff.expression).trim()
        if (nm === '') {
          errors.push(`「${node.name}」公式列须填写名称`)
          mark(node.id)
          break
        }
        if ((k === 'rank' || k === 'cumulative') && src === '') {
          errors.push(`「${node.name}」排名/累加列须选择引用字段`)
          mark(node.id)
          break
        }
        if (k === 'formula' && ff.expression.trim() === '') {
          errors.push(`「${node.name}」公式列须填写名称与表达式`)
          mark(node.id)
          break
        }
        if (outLabels.has(nm)) {
          errors.push(`「${node.name}」输出列名重复：${nm}`)
          mark(node.id)
          break
        }
        outLabels.add(nm)
      }
      if (node.type === 'filter') {
        const opErr = collectInvalidFilterOperators(norm.filters, FILTER_PUBLISH_ALLOWED_OPS)
        const filterMsgs = [...collectFilterTreeValidationErrors(norm.filters), ...(opErr ? [opErr] : [])]
        if (filterMsgs.length > 0) {
          errors.push(`「${node.name}」${filterMsgs[0]}`)
          mark(node.id)
        }
      }
    }
    if (node.type === 'row_filter') {
      if (inc !== 1) {
        errors.push(inc < 1 ? `「${node.name}」最少需要1条入线` : `「${node.name}」须仅有1条入线`)
        mark(node.id)
      }
      if (outc < 1) {
        errors.push(`「${node.name}」最少需要1条出线`)
        mark(node.id)
      }
      const p = incomingEdgesToNodeSorted(node.id)
      const upCols = p[0] ? buildUpstreamPreviewShape(p[0].from, new Set()).columns : []
      const rfMsgs = collectRowFilterValidationErrors(readRowFilterConfig(node.config as Record<string, unknown>), upCols)
      for (const m of rfMsgs) {
        errors.push(`「${node.name}」${m}`)
        mark(node.id)
      }
    }
    if (node.type === 'dedupe') {
      if (inc !== 1) {
        errors.push(inc < 1 ? `「${node.name}」最少需要1条入线` : `「${node.name}」须仅有1条入线`)
        mark(node.id)
      }
      if (outc < 1) {
        errors.push(`「${node.name}」最少需要1条出线`)
        mark(node.id)
      }
      const p = incomingEdgesToNodeSorted(node.id)
      const upCols = p[0] ? buildUpstreamPreviewShape(p[0].from, new Set()).columns : []
      const dMsgs = collectDedupeValidationErrors(readDedupeConfig(node.config as Record<string, unknown>), upCols)
      for (const m of dMsgs) {
        errors.push(`「${node.name}」${m}`)
        mark(node.id)
      }
    }
    if (node.type === 'aggregate' && inc !== 1) {
      errors.push(`分组节点「${node.name}」须仅有 1 条入线`)
      mark(node.id)
    }
  }

  if (hasDirectedCycleClient(adj, nodes.map((n) => n.id))) {
    errors.push('画布存在环形依赖')
  }

  if (outputs.length === 1) {
    const oid = outputs[0].id
    const seen = new Set<string>([oid])
    const q = [oid]
    while (q.length) {
      const u = q.shift()!
      for (const p of rev.get(u) ?? []) {
        if (!seen.has(p)) {
          seen.add(p)
          q.push(p)
        }
      }
    }
    for (const n of nodes) {
      if (!seen.has(n.id)) {
        errors.push('存在无法从输出沿连线回溯的节点（图不连通）')
        mark(n.id)
        break
      }
    }
  }

  for (const id of highlightIds) {
    const n = nodes.find((x) => x.id === id)
    if (n) n.status = 'error'
  }

  const uniq = [...new Set(errors)]
  return { ok: uniq.length === 0, errors: uniq, highlightIds }
}

async function onPublishFlow(): Promise<void> {
  flushInspectorToNodeConfigs()
  saveMessage.value = ''
  const pre = validateFlowForPublish()
  if (!pre.ok) {
    validationMessage.value = pre.errors.join('；')
    return
  }
  publishLoading.value = true
  validationMessage.value = ''
  const appId = resolveAppId()
  try {
    const payload = buildSavePayload()
    const { data: saveData } = await http.post('/api/v1/flows/save', payload)
    const fid = saveData?.data?.flow_id
    if (typeof fid === 'number' && Number.isInteger(fid) && fid > 0) {
      savedFlowId.value = fid
      await router.replace({
        name: 'flow-designer',
        query: { flowId: String(fid), app_id: String(resolveAppId()) },
      })
    }
    const flowId = savedFlowId.value
    if (flowId === null || flowId < 1) {
      throw new Error('保存后仍未获得有效的数据流 ID')
    }
    const { data: pubData } = await http.post(`/api/v1/flows/${flowId}/publish`, { app_id: appId })
    if (!pubData?.ok) {
      const msg = typeof pubData?.message === 'string' ? pubData.message : '发布失败'
      throw new Error(msg)
    }
    const pd = pubData.data as {
      publish_status?: number
      publish_version?: number
      published_at?: string | null
    }
    flowPublishStatus.value = typeof pd?.publish_status === 'number' ? pd.publish_status : 1
    flowPublishVersion.value = typeof pd?.publish_version === 'number' ? pd.publish_version : 0
    flowPublishedAtIso.value = typeof pd?.published_at === 'string' ? pd.published_at : null
    validationMessage.value = typeof pubData?.message === 'string' ? pubData.message : '发布成功'
  } catch (e: unknown) {
    let msg = '发布失败'
    if (axios.isAxiosError(e)) {
      const body = e.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined
      if (body?.errors?.publish?.length) {
        msg = body.errors.publish.join('；')
      } else if (body?.errors) {
        const flat = Object.values(body.errors).flat().filter(Boolean)
        if (flat.length) msg = flat.join('；')
      } else if (typeof body?.message === 'string' && body.message) {
        msg = body.message
      }
    } else if (e instanceof Error) {
      msg = e.message
    }
    validationMessage.value = msg
  } finally {
    publishLoading.value = false
  }
}

async function onSaveFlow(): Promise<void> {
  flushInspectorToNodeConfigs()
  saveMessage.value = ''
  validationMessage.value = ''
  saveLoading.value = true
  const payload = buildSavePayload()
  try {
    const { data } = await http.post('/api/v1/flows/save', payload)
    const fid = data?.data?.flow_id
    if (typeof fid === 'number' && Number.isInteger(fid) && fid > 0) {
      savedFlowId.value = fid
      await router.replace({
        name: 'flow-designer',
        query: { flowId: String(fid), app_id: String(resolveAppId()) },
      })
    }
    saveMessage.value = typeof data?.message === 'string' && data.message.trim() !== '' ? data.message : '保存成功'
    validationMessage.value = saveMessage.value
  } catch (e: unknown) {
    let msg = '保存失败'
    if (axios.isAxiosError(e)) {
      const body = e.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined
      if (body?.errors) {
        const flat = Object.values(body.errors).flat().filter(Boolean)
        if (flat.length) msg = flat.join('；')
      } else if (typeof body?.message === 'string' && body.message) {
        msg = body.message
      }
    } else if (e instanceof Error) {
      msg = e.message
    }
    saveMessage.value = msg
    validationMessage.value = msg
  } finally {
    saveLoading.value = false
  }
}

/** 阻止连线 mousedown 冒泡到画布，避免误触拖移视口 */
function blockEdgeMousedownBubbling(ev: MouseEvent): void {
  ev.stopPropagation()
}

function isEdgeActive(edge: { fromId: string; toId: string }): boolean {
  return store.selectedNodeId === edge.fromId || store.selectedNodeId === edge.toId
}

/** 连线是否被直接选中（用于高亮与 Delete 目标） */
function isEdgeLineSelected(line: { id: string }): boolean {
  return selectedEdgeId.value === line.id
}

/** 箭头 marker：选中 > 悬停/节点关联 > 默认 */
function edgeLineMarkerEnd(line: { id: string; fromId: string; toId: string }): string {
  if (isEdgeLineSelected(line)) return 'url(#df-arrow-selected)'
  if (hoveredEdgeId.value === line.id || isEdgeActive(line)) return 'url(#df-arrow-active)'

  return 'url(#df-arrow)'
}

/** 点击连线：进入选中态并取消节点选中，避免与拖动画布冲突需在 path 上 stop */
function onEdgeLineClick(event: MouseEvent, edgeId: string): void {
  event.stopPropagation()
  event.preventDefault()
  selectedEdgeId.value = edgeId
  store.selectNode(null)
}

/** 删除当前选中的边并防抖自动保存 */
let debouncedCanvasSaveTimer: number | null = null

function scheduleDebouncedCanvasSave(): void {
  if (debouncedCanvasSaveTimer !== null) {
    window.clearTimeout(debouncedCanvasSaveTimer)
  }
  debouncedCanvasSaveTimer = window.setTimeout(() => {
    debouncedCanvasSaveTimer = null
    void onSaveFlow()
  }, 550)
}

function deleteSelectedEdge(): void {
  const id = selectedEdgeId.value
  if (!id) return
  store.removeEdgeById(id)
  selectedEdgeId.value = null
  hoveredEdgeId.value = null
  scheduleDebouncedCanvasSave()
  ElMessage.success('连接线已删除')
}

/**
 * 全局 Delete / Backspace：删除选中连线（输入框、可编辑区域不拦截）。
 */
function handleDesignerKeydown(event: KeyboardEvent): void {
  if (event.key !== 'Delete' && event.key !== 'Backspace') return
  const el = event.target as HTMLElement | null
  if (!el) return
  const tag = el.tagName
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return
  if (el.isContentEditable) return
  if (el.closest('[contenteditable="true"]')) return
  if (!selectedEdgeId.value) return
  event.preventDefault()
  void deleteSelectedEdge()
}

onMounted(() => {
  store.registerNodeOutputSchemaResolver((nodeId) => {
    const node = store.nodes.find((x) => x.id === nodeId)
    if (!node) return []
    if (isColumnSettingNodeType(node.type)) {
      const inc = incomingEdgesToNodeSorted(nodeId)
      const parent = inc[0] ? store.nodes.find((x) => x.id === inc[0].from) : undefined
      const shape = getCleanDirectUpstreamShape(nodeId)
      const formulaNames = upstreamFormulaFieldNames(parent?.config ?? null)
      return buildFieldSchemasFromPreview(shape).map((s) => ({
        ...s,
        is_formula: formulaNames.has(s.name) ? true : s.is_formula,
      }))
    }
    return buildFieldSchemasFromPreview(buildUpstreamPreviewShape(nodeId, new Set()))
  })
  window.addEventListener('keydown', handleDesignerKeydown)
})
onUnmounted(() => {
  window.removeEventListener('keydown', handleDesignerKeydown)
  if (debouncedCanvasSaveTimer !== null) {
    window.clearTimeout(debouncedCanvasSaveTimer)
    debouncedCanvasSaveTimer = null
  }
  store.registerNodeOutputSchemaResolver(() => [])
})

function onDeleteNode(nodeId: string): void {
  const selEdge = selectedEdgeId.value
  store.removeNode(nodeId)
  if (selEdge && !store.edges.some((e) => e.id === selEdge)) {
    selectedEdgeId.value = null
  }
}

function startResizeInspector(event: MouseEvent): void {
  event.preventDefault()
  const startY = event.clientY
  const startHeight = inspectorHeight.value
  /** 底部配置区最大高度：与样式 max-height 一致，避免拖拽超出视口 */
  const maxHeight = Math.floor(window.innerHeight * 0.6)
  /** 最小可拖拽高度，保证预览区基本可用 */
  const minHeight = 260
  const onMove = (moveEvent: MouseEvent) => {
    const next = startHeight + (startY - moveEvent.clientY)
    inspectorHeight.value = Math.max(minHeight, Math.min(maxHeight, next))
  }
  const onUp = () => {
    window.removeEventListener('mousemove', onMove)
    window.removeEventListener('mouseup', onUp)
  }
  window.addEventListener('mousemove', onMove)
  window.addEventListener('mouseup', onUp)
}
</script>

<template>
  <!-- 数据工厂编排页：整页 flex + overflow 控制，避免预览宽表撑出横向滚动条 -->
  <div class="designer datafactory-designer-page">
    <div
      v-if="flowDetailLoading"
      class="designer__flow-status designer__flow-status--loading"
      role="status"
      aria-live="polite"
    >
      正在加载工作流…
    </div>
    <div
      v-else-if="flowDetailError"
      class="designer__flow-status designer__flow-status--error"
      role="alert"
    >
      {{ flowDetailError }}
    </div>
    <header class="designer__topbar">
      <div class="designer__topbar-start">
        <button
          type="button"
          class="designer__back"
          aria-label="返回工作流列表"
          title="返回列表"
          @click="goBackToList"
        >
          <svg class="designer__back-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path fill="currentColor" d="M15.41 7.41 14 6l-6 6 6 6 1.41-1.41L10.83 12z" />
          </svg>
        </button>
        <div class="designer__title-block">
        <p class="designer__meta">数据工厂 · 编排画布</p>
        <div class="designer__trail" role="group" aria-label="数据流标题">
          <h1 class="designer__trail-heading">
            <span class="designer__trail-root">数据准备</span>
            <span class="designer__trail-sep" aria-hidden="true">›</span>
            <template v-if="!titleEditing">
              <span
                class="designer__trail-current"
                title="点击修改标题"
                @click="startEditTitle"
              >{{ store.flowName }}</span>
              <span
                v-if="flowPublishStatus === 1"
                class="designer__publish-badge"
                :title="flowPublishedAtIso ? `最近发布：${flowPublishedAtIso}` : '已发布'"
              >已发布 v{{ flowPublishVersion }}</span>
              <button
                type="button"
                class="designer__trail-pencil"
                title="编辑标题"
                aria-label="编辑数据流标题"
                @click.stop="startEditTitle"
              >
                <svg class="designer__trail-pencil-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                  <path
                    fill="currentColor"
                    d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1.003 1.003 0 0 0 0-1.41l-2.34-2.34a1.003 1.003 0 0 0-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"
                  />
                </svg>
              </button>
            </template>
            <input
              v-else
              id="flow-title-input"
              ref="flowTitleInput"
              v-model="titleDraft"
              class="designer__trail-input"
              type="text"
              maxlength="128"
              autocomplete="off"
              aria-label="编辑数据流标题，失焦后保存"
              @blur="onTitleBlur"
              @keydown="onTitleKeydown"
            />
          </h1>
          <p v-if="titleRemoteHint" class="designer__trail-hint">{{ titleRemoteHint }}</p>
        </div>
        </div>
      </div>
      <div class="designer__toolbar">
        <button type="button" class="btn btn--ghost btn--sm" @click="autoLayout">自动排版</button>
        <button type="button" class="btn btn--ghost btn--sm" @click="validateFlow">流程校验</button>
        <button
          type="button"
          class="btn btn--secondary btn--sm"
          :disabled="saveLoading"
          @click="onSaveFlow"
        >
          {{ saveLoading ? '保存中…' : '保存' }}
        </button>
        <button
          type="button"
          class="btn btn--primary btn--sm"
          :disabled="publishLoading || saveLoading || flowDetailLoading"
          @click="onPublishFlow"
        >
          {{ publishLoading ? '发布中…' : '发布' }}
        </button>
      </div>
    </header>

    <div class="designer__body">
      <!-- 左侧节点栏：固定宽度，仅纵向滚动，不参与主区横向滚动 -->
      <aside class="palette designer-sidebar">
        <div class="palette__section">
          <h2 class="palette__heading">输入</h2>
          <button
            type="button"
            class="palette__node-item"
            :class="{ 'is-active': placementNodeType === 'input' }"
            draggable="true"
            @dragstart="onDragStart($event, 'input')"
            @click="onPaletteNodeClick('input')"
          >
            <span class="palette__node-icon palette__node-icon--input">I</span>
            输入
          </button>
        </div>
        <div class="palette__section">
          <h2 class="palette__heading">数据处理</h2>
          <button
            type="button"
            class="palette__node-item"
            :class="{ 'is-active': placementNodeType === 'join' }"
            draggable="true"
            @dragstart="onDragStart($event, 'join')"
            @click="onPaletteNodeClick('join')"
          >
            <span class="palette__node-icon palette__node-icon--join">J</span>
            关联
          </button>
          <button
            type="button"
            class="palette__node-item"
            :class="{ 'is-active': placementNodeType === 'union' }"
            draggable="true"
            @dragstart="onDragStart($event, 'union')"
            @click="onPaletteNodeClick('union')"
          >
            <span class="palette__node-icon palette__node-icon--union">U</span>
            合并
          </button>
          <button
            type="button"
            class="palette__node-item"
            :class="{ 'is-active': placementNodeType === 'aggregate' }"
            draggable="true"
            @dragstart="onDragStart($event, 'aggregate')"
            @click="onPaletteNodeClick('aggregate')"
          >
            <span class="palette__node-icon palette__node-icon--aggregate">A</span>
            分组
          </button>
          <button
            v-if="PALETTE_SHOW_CLEAN_NODE"
            type="button"
            class="palette__node-item"
            :class="{ 'is-active': placementNodeType === 'filter' }"
            draggable="true"
            @dragstart="onDragStart($event, 'filter')"
            @click="onPaletteNodeClick('filter')"
          >
            <span class="palette__node-icon palette__node-icon--filter">F</span>
            清洗
          </button>
          <button
            type="button"
            class="palette__node-item"
            :class="{ 'is-active': placementNodeType === 'field' }"
            draggable="true"
            @dragstart="onDragStart($event, 'field')"
            @click="onPaletteNodeClick('field')"
          >
            <span class="palette__node-icon palette__node-icon--field">列</span>
            列设置
          </button>
          <button
            type="button"
            class="palette__node-item"
            :class="{ 'is-active': placementNodeType === 'row_filter' }"
            draggable="true"
            @dragstart="onDragStart($event, 'row_filter')"
            @click="onPaletteNodeClick('row_filter')"
          >
            <span class="palette__node-icon palette__node-icon--row-filter">▼</span>
            筛选
          </button>
          <button
            type="button"
            class="palette__node-item"
            :class="{ 'is-active': placementNodeType === 'dedupe' }"
            draggable="true"
            @dragstart="onDragStart($event, 'dedupe')"
            @click="onPaletteNodeClick('dedupe')"
          >
            <span class="palette__node-icon palette__node-icon--dedupe">D</span>
            去重
          </button>
        </div>
        <div class="palette__section">
          <h2 class="palette__heading">输出</h2>
          <button
            type="button"
            class="palette__node-item"
            :class="{ 'is-active': placementNodeType === 'output', 'is-disabled': hasOutputNode() }"
            draggable="true"
            :disabled="hasOutputNode()"
            @dragstart="onDragStart($event, 'output')"
            @click="onPaletteNodeClick('output')"
          >
            <span class="palette__node-icon palette__node-icon--output">O</span>
            输出
          </button>
        </div>
      </aside>

      <!-- 右侧主区：画布 + 底部配置纵向排列，min-width:0 防止子元素撑破 flex -->
      <div class="designer-main">
      <div
        ref="canvasRef"
        class="canvas canvas-area"
        :class="{ 'canvas--panning': isPanning, 'canvas--placement': placementNodeType !== null }"
        @mousedown.left="startPan"
        @wheel="onCanvasWheel"
        @drop="onCanvasDrop"
        @dragover="onCanvasDragOver"
      >
        <div class="canvas__stage" :style="viewportTransform">
          <svg
            class="canvas__edges"
            aria-hidden="true"
            :style="{
              left: `${edgeLayerBox.left}px`,
              top: `${edgeLayerBox.top}px`,
              width: `${edgeLayerBox.width}px`,
              height: `${edgeLayerBox.height}px`,
            }"
          >
          <defs>
            <marker id="df-arrow" markerWidth="10" markerHeight="10" refX="7" refY="4" orient="auto">
              <path d="M0,0 L8,4 L0,8 Z" fill="var(--text-tertiary)" />
            </marker>
            <marker id="df-arrow-active" markerWidth="10" markerHeight="10" refX="7" refY="4" orient="auto">
              <path d="M0,0 L8,4 L0,8 Z" fill="var(--primary-color)" />
            </marker>
            <marker id="df-arrow-selected" markerWidth="10" markerHeight="10" refX="7" refY="4" orient="auto">
              <path d="M0,0 L8,4 L0,8 Z" fill="#f56c6c" />
            </marker>
          </defs>
          <path
            v-for="line in persistedEdgeLines"
            :key="line.id"
            :d="buildFlowOrthogonalPath(line.x1, line.y1, line.x2, line.y2)"
            class="canvas__edge-line"
            :class="{
              'canvas__edge-line--hover': hoveredEdgeId === line.id && selectedEdgeId !== line.id,
              'canvas__edge-line--active': !isEdgeLineSelected(line) && isEdgeActive(line),
              'canvas__edge-line--selected': isEdgeLineSelected(line),
            }"
            :marker-end="edgeLineMarkerEnd(line)"
            @mousedown.stop="blockEdgeMousedownBubbling"
            @mouseenter="hoveredEdgeId = line.id"
            @mouseleave="hoveredEdgeId = null"
            @click.stop="onEdgeLineClick($event, line.id)"
          />
          <path
            v-if="transientEdgeLine"
            :d="transientEdgeLine.path"
            class="canvas__edge-line canvas__edge-line--temp"
            marker-end="url(#df-arrow-active)"
          />
          </svg>

          <div
            v-for="node in store.nodes"
            :key="node.id"
            class="node"
            :class="[
              `node--${node.type}`,
              `node--status-${node.status ?? 'normal'}`,
              {
                'node--selected': store.selectedNodeId === node.id,
                'node--linking': dragLinkFromId === node.id,
                'node--drop-target': dragLinkToId === node.id,
              },
            ]"
            :data-node-id="node.id"
            :style="{ left: `${node.x}px`, top: `${node.y}px` }"
            @mousedown="startDragNode($event, node.id)"
            @click.stop="onNodeClick(node.id)"
            @mouseenter="onNodeMouseEnter(node.id)"
            @mouseleave="onNodeMouseLeave(node.id)"
          >
            <div class="node__name">{{ displayNodeTitle(node) }}</div>
            <div class="node__sub" :title="nodeCanvasSubtitle(node)">{{ nodeCanvasSubtitle(node) }}</div>
            <button
              v-if="store.selectedNodeId === node.id"
              type="button"
              class="node__delete-btn"
              title="删除节点"
              @click.stop="onDeleteNode(node.id)"
            >
              <el-icon :size="14"><Delete /></el-icon>
            </button>
            <button
              v-if="canNodeHaveTarget(node.type)"
              type="button"
              class="node__handle node__handle--target"
              :title="node.type === 'output' ? '结果节点输入点' : '上游输入点'"
              tabindex="-1"
            />
            <button
              v-if="canNodeHaveSource(node.type)"
              type="button"
              class="node__handle node__handle--source"
              :class="{ 'node__handle--draggable': store.selectedNodeId === node.id && canStartLink(node.id) }"
              title="拖拽以连接下游节点"
              @mousedown.stop="store.selectedNodeId === node.id && canStartLink(node.id) ? startLinkDrag($event, node.id) : null"
            />
          </div>
        </div>
        <div class="canvas__tools">
          <button type="button" class="tool-btn" @click="zoomOut">-</button>
          <div class="tool-zoom">{{ Math.round(zoom * 100) }}%</div>
          <button type="button" class="tool-btn" @click="zoomIn">+</button>
          <button type="button" class="tool-btn tool-btn--wide" @click="() => fitView()">适配</button>
          <button type="button" class="tool-btn tool-btn--wide" @click="centerView">居中</button>
        </div>

        <!--<div class="minimap">
          <svg :viewBox="`0 0 ${minimap.W} ${minimap.H}`">
            <rect x="0" y="0" :width="minimap.W" :height="minimap.H" class="minimap__bg" />
            <rect
              v-for="n in minimapNodes"
              :key="n.id"
              :x="n.x"
              :y="n.y"
              :width="n.w"
              :height="n.h"
              class="minimap__node"
              :class="{ 'minimap__node--selected': n.selected }"
            />
            <rect :x="minimapViewport.x" :y="minimapViewport.y" :width="minimapViewport.w" :height="minimapViewport.h" class="minimap__viewport" />
          </svg>
        </div>-->

        <div v-if="connectError" class="canvas__toast">{{ connectError }}</div>
        <div v-if="validationMessage" class="canvas__toast canvas__toast--success">{{ validationMessage }}</div>
      </div>

      <!-- 底部节点配置 / 数据预览：固定高度带上下限，内部各自滚动 -->
      <section class="inspector bottom-config-panel" :style="{ height: `${inspectorHeight}px` }">
      <div class="inspector__resize-handle" @mousedown="startResizeInspector">
        <span class="inspector__resize-grip" />
      </div>
      <div class="node-config-header">
        <div class="node-config-header__left">
          <div class="inspector__tabs" role="tablist">
            <button
              v-if="store.selectedNode?.type !== 'input'"
              type="button"
              role="tab"
              :aria-selected="bottomTab === 'config'"
              class="inspector__tab"
              :class="{ 'inspector__tab--active': bottomTab === 'config' }"
              @click="bottomTab = 'config'"
            >
              节点配置
            </button>
            <button
              type="button"
              role="tab"
              :aria-selected="bottomTab === 'fields'"
              class="inspector__tab"
              :class="{ 'inspector__tab--active': bottomTab === 'fields' }"
              @click="bottomTab = 'fields'"
            >
              数据预览
            </button>
            <div class="inspector__tabs-spacer" aria-hidden="true" />
            <div
              v-if="store.selectedNode?.type === 'union' && selectedUnionIncomingCount >= 2 && selectedUnionOutgoingCount < 1"
              class="inspector-tab-warn-fab"
            >
              <button
                type="button"
                class="inspector-err-fab__btn inspector-err-fab__btn--compact"
                :aria-expanded="inspectorTabUnionOutgoingOpen"
                aria-label="出线不足，点击查看说明"
                title="最少需要1条出线"
                @click="inspectorTabUnionOutgoingOpen = !inspectorTabUnionOutgoingOpen"
              >
                <span class="inspector-err-fab__glyph" aria-hidden="true">!</span>
              </button>
              <div
                v-show="inspectorTabUnionOutgoingOpen"
                class="inspector-err-fab__panel inspector-err-fab__panel--solo"
                role="region"
              >
                <p class="inspector-err-fab__solo">最少需要1条出线</p>
              </div>
            </div>
          </div>
        </div>
        <div v-if="store.selectedNode" class="node-config-header__right">
          <span class="node-config-header__label">节点名称：</span>
          <input
            v-model="selectedNodeNameEdit"
            class="node-config-header__name-input"
            type="text"
            maxlength="128"
            autocomplete="off"
            placeholder="请输入节点名称"
          />
        </div>
      </div>
      <div class="inspector__body">
        <template v-if="store.selectedNode">
          <template v-if="bottomTab === 'config'">
            <template v-if="store.selectedNode.type === 'output'">
              <p class="inspector__label">输出数据集</p>
              <div class="inspector-output-ds">
                <input
                  ref="outputDatasetInput"
                  v-model="outputDatasetModel"
                  class="inspector-output-ds__input"
                  type="text"
                  maxlength="128"
                  autocomplete="off"
                  placeholder="留空则保存时按规则自动生成名称与物理表"
                />
                <button
                  type="button"
                  class="inspector-output-ds__edit"
                  title="聚焦输出数据集名称"
                  aria-label="聚焦输出数据集名称"
                  @click="focusOutputDatasetInput"
                >
                  <svg class="inspector-output-ds__edit-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path
                      fill="currentColor"
                      d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1.003 1.003 0 0 0 0-1.41l-2.34-2.34a1.003 1.003 0 0 0-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"
                    />
                  </svg>
                </button>
              </div>
              <p class="inspector-output-ds__hint">
                可填写业务可见的结果集名称；未填写时保存将生成「数据集_日期_flowId_随机」及物理表名「df_rt_…」（≤64 字符）。
                点击「保存」画布且事务成功时：若该物理表尚不存在，会在库中 CREATE 空表（含 id、输出列或 df_row、df_created_at），并写入 df_result_tables / df_result_table_fields；若表已存在则跳过建表，仅更新登记元数据。
              </p>
            </template>
            <template v-else>
              <div v-if="store.selectedNode.type === 'join'" class="inspector-join-wrap">
              <div class="inspector-join-wrap__body">
                <div v-if="selectedJoinIncomingCount >= 2" class="inspector-join-layout">
                  <JoinConfigPanel
                    :join-type="joinType"
                    :rows="joinConditionRows"
                    :left-field-options="joinLeftFieldOptions"
                    :right-field-options="joinRightFieldOptions"
                    :left-source-name="joinIncomingNodeNames.left"
                    :right-source-name="joinIncomingNodeNames.right"
                    @update:join-type="setJoinType($event)"
                    @patch-row="onJoinRowPatch"
                    @add="addJoinCondition"
                    @remove="removeJoinCondition"
                  />
                  <JoinExamplePanel :join-type="joinType" class="inspector-join-example" />
                </div>
                <p v-else class="inspector__placeholder inspector-join-placeholder">
                  连接 2 条入线后，才可添加连接字段。
                </p>
              </div>
              <div v-if="joinValidationErrors.length > 0" class="inspector-err-fab">
                <button
                  type="button"
                  class="inspector-err-fab__btn"
                  :aria-expanded="joinErrorsFabOpen"
                  aria-label="查看关联节点校验错误"
                  title="校验错误"
                  @click="joinErrorsFabOpen = !joinErrorsFabOpen"
                >
                  <span class="inspector-err-fab__glyph" aria-hidden="true">!</span>
                  <span class="inspector-err-fab__badge">{{ joinValidationErrors.length }}</span>
                </button>
                <div v-show="joinErrorsFabOpen" class="inspector-err-fab__panel" role="region" aria-label="错误详情">
                  <ul class="inspector-err-fab__list">
                    <li v-for="(msg, idx) in joinValidationErrors" :key="idx" class="inspector-err-fab__item">
                      <span class="inspector-err-fab__ico" aria-hidden="true">!</span>
                      <span>{{ msg }}</span>
                    </li>
                  </ul>
                </div>
              </div>
            </div>
            <div v-if="store.selectedNode.type === 'union'" class="union-merge-panel">
              <aside class="union-merge-panel__nav" aria-label="合并配置分区">
                <div class="union-merge-panel__nav-item union-merge-panel__nav-item--active">
                  <span class="union-merge-panel__nav-bar" />
                  合并结果
                </div>
              </aside>
              <div class="union-merge-panel__body">
                <template v-if="selectedUnionIncomingCount < 2">
                  <div class="union-merge-empty">
                    <p class="union-merge-empty__title">至少需要2个前置节点连接至本节点</p>
                    <p class="union-merge-empty__desc">
                      合并用于将多张结构相似的数据表按字段对应关系上下拼接。请在画布上从至少两个上游节点向本节点连线，再配置各分支字段与合并结果列的对应关系。
                    </p>
                  </div>
                  <div v-if="unionValidationErrors.length > 0" class="inspector-err-fab">
                    <button
                      type="button"
                      class="inspector-err-fab__btn"
                      :aria-expanded="unionErrorsFabOpen"
                      aria-label="查看合并节点校验错误"
                      title="校验错误"
                      @click="unionErrorsFabOpen = !unionErrorsFabOpen"
                    >
                      <span class="inspector-err-fab__glyph" aria-hidden="true">!</span>
                      <span class="inspector-err-fab__badge">{{ unionValidationErrors.length }}</span>
                    </button>
                    <div v-show="unionErrorsFabOpen" class="inspector-err-fab__panel" role="region" aria-label="错误详情">
                      <ul class="inspector-err-fab__list">
                        <li v-for="(msg, idx) in unionValidationErrors" :key="idx" class="inspector-err-fab__item">
                          <span class="inspector-err-fab__ico" aria-hidden="true">!</span>
                          <span>{{ msg }}</span>
                        </li>
                      </ul>
                    </div>
                  </div>
                </template>
                <template v-else>
                  <p class="union-merge-panel__hint">
                    合并结果列为输出字段名（点击可编辑，↑↓ 调整顺序）；各分支行展示来源字段映射（别名即输出列名）。点击单元格选择上游字段；预览区可确认合并结果。
                  </p>
                  <div class="union-merge-options">
                    <label class="union-merge-options__item">
                      <span class="union-merge-options__label">空值填充</span>
                      <select
                        v-model="unionEmptyFill"
                        class="union-merge-options__select"
                        @change="onUnionPostProcessChange"
                      >
                        <option value="null">NULL</option>
                        <option value="empty_string">空字符串</option>
                      </select>
                    </label>
                    <label class="union-merge-options__item union-merge-options__item--check">
                      <input
                        v-model="unionDedupeEnabled"
                        type="checkbox"
                        @change="onUnionPostProcessChange"
                      />
                      <span>输出去重（按选定输出列保留首行）</span>
                    </label>
                    <div
                      v-if="unionDedupeEnabled && unionDedupeFieldOptions.length > 0"
                      class="union-merge-options__dedupe-fields"
                    >
                      <span class="union-merge-options__label">去重字段</span>
                      <label
                        v-for="col in unionDedupeFieldOptions"
                        :key="'dedupe_' + col"
                        class="union-merge-options__dedupe-chip"
                      >
                        <input
                          type="checkbox"
                          :checked="unionDedupeFieldKeys.includes(col)"
                          @change="toggleUnionDedupeField(col, ($event.target as HTMLInputElement).checked)"
                        />
                        {{ col }}
                      </label>
                    </div>
                  </div>
                  <div class="union-merge-grid-wrap">
                    <table class="union-merge-grid" cellspacing="0">
                      <tbody>
                        <tr class="union-merge-grid__row union-merge-grid__row--result">
                          <th scope="row" class="union-merge-grid__row-label">
                            <span class="union-merge-grid__row-label-inner union-merge-grid__row-label-inner--result">合并结果</span>
                          </th>
                          <td
                            v-for="rf in unionResultFields"
                            :key="rf.id"
                            class="union-merge-grid__cell union-merge-grid__cell--header union-merge-grid__cell--field-cell"
                            :class="{ 'union-merge-grid__cell--drag-target': unionColumnDragId && unionColumnDragId !== rf.id }"
                            @dragover="onUnionColumnDragOver"
                            @drop="onUnionColumnDrop(rf.id, $event)"
                          >
                            <div
                              v-if="unionResultEditingId === rf.id"
                              class="union-field-cell union-field-cell--result union-field-cell--editing"
                              @mousedown.stop
                            >
                              <span
                                v-if="unionMappingColumnInferredType(rf)"
                                class="union-ft-badge"
                                :data-kind="unionFieldTypeDataKind(unionMappingColumnInferredType(rf))"
                                :title="unionResultFieldTooltip(rf, unionMappingColumnInferredType(rf))"
                              >{{ unionFieldTypeBadgeShort(unionMappingColumnInferredType(rf)) }}</span>
                              <input
                                ref="unionResultNameEditInput"
                                v-model="rf.key"
                                class="union-field-cell__input"
                                type="text"
                                maxlength="128"
                                placeholder="输出列名"
                                @blur="finishUnionResultNameEdit(rf)"
                                @keydown.enter.prevent="finishUnionResultNameEdit(rf)"
                              />
                            </div>
                            <div
                              v-else
                              class="union-field-cell union-field-cell--result"
                              :class="{
                                empty: !String(rf.key ?? '').trim(),
                                'union-field-cell--dragging': unionColumnDragId === rf.id,
                              }"
                              :title="unionResultFieldTooltip(rf, unionMappingColumnInferredType(rf))"
                              role="button"
                              tabindex="0"
                              @click="startUnionResultNameEdit(rf, $event)"
                              @keydown.enter.prevent="startUnionResultNameEdit(rf, $event)"
                            >
                              <span
                                class="union-field-cell__drag"
                                draggable="true"
                                title="拖动调整列顺序"
                                aria-label="拖动调整列顺序"
                                @dragstart.stop="onUnionColumnDragStart(rf.id, $event)"
                                @dragend="onUnionColumnDragEnd"
                                @click.stop
                              >⋮⋮</span>
                              <span
                                v-if="unionMappingColumnInferredType(rf)"
                                class="union-ft-badge"
                                :data-kind="unionFieldTypeDataKind(unionMappingColumnInferredType(rf))"
                                :title="unionResultFieldTooltip(rf, unionMappingColumnInferredType(rf))"
                              >{{ unionFieldTypeBadgeShort(unionMappingColumnInferredType(rf)) }}</span>
                              <span class="union-field-cell__name">{{ String(rf.key ?? '').trim() || '空' }}</span>
                              <span class="union-field-cell__order">
                                <button
                                  type="button"
                                  class="union-field-cell__order-btn"
                                  title="左移（提前）"
                                  aria-label="左移合并列"
                                  :disabled="unionResultFields.findIndex((x) => x.id === rf.id) <= 0"
                                  @click.stop="moveUnionResultColumn(rf.id, -1)"
                                >
                                  ↑
                                </button>
                                <button
                                  type="button"
                                  class="union-field-cell__order-btn"
                                  title="右移（靠后）"
                                  aria-label="右移合并列"
                                  :disabled="unionResultFields.findIndex((x) => x.id === rf.id) >= unionResultFields.length - 1"
                                  @click.stop="moveUnionResultColumn(rf.id, 1)"
                                >
                                  ↓
                                </button>
                              </span>
                              <button
                                type="button"
                                class="union-field-cell__delete"
                                title="删除该合并列及全部映射"
                                aria-label="删除该合并列及全部映射"
                                @click.stop="removeUnionColumnMappingRow(rf.id)"
                              >
                                🗑
                              </button>
                            </div>
                          </td>
                          <td class="union-merge-grid__cell union-merge-grid__cell--add">
                            <button type="button" class="union-merge-add-col" title="添加合并列" @click="addUnionColumnMappingRow">+</button>
                          </td>
                        </tr>
                        <tr
                          v-for="(branchName, bi) in unionBranchHeaders"
                          :key="branchName + '_' + bi"
                          class="union-merge-grid__row"
                        >
                          <th scope="row" class="union-merge-grid__row-label">
                            <span class="union-merge-grid__row-label-inner union-merge-grid__row-label-inner--branch">{{ branchName }}</span>
                          </th>
                          <td
                            v-for="rf in unionResultFields"
                            :key="rf.id + '_' + bi"
                            class="union-merge-grid__cell union-merge-grid__cell--field-cell"
                          >
                            <div
                              class="union-field-cell"
                              :class="{ empty: !String(unionBranchFieldMaps[bi]?.[String(rf.key).trim()] ?? '').trim() }"
                              :title="unionBranchCellTooltip(bi, rf)"
                              role="button"
                              tabindex="0"
                              @click="openUnionBranchPicker(rf, bi, $event)"
                              @keydown.enter.prevent="openUnionBranchPicker(rf, bi, $event)"
                            >
                              <span
                                v-if="unionBranchCellFieldType(bi, rf)"
                                class="union-ft-badge"
                                :data-kind="unionFieldTypeDataKind(unionBranchCellFieldType(bi, rf))"
                                :title="unionBranchCellTooltip(bi, rf)"
                              >{{ unionFieldTypeBadgeShort(unionBranchCellFieldType(bi, rf)) }}</span>
                              <span class="union-field-cell__name">{{ String(unionBranchFieldMaps[bi]?.[String(rf.key).trim()] ?? '').trim() || '空' }}</span>
                              <button
                                type="button"
                                class="union-field-cell__delete"
                                title="清空该分支在此列的映射"
                                aria-label="清空该分支在此列的映射"
                                @click.stop="clearUnionBranchMappingForCell(rf, bi)"
                              >
                                🗑
                              </button>
                            </div>
                          </td>
                          <td class="union-merge-grid__cell union-merge-grid__cell--pad" />
                        </tr>
                      </tbody>
                    </table>
                  </div>
                  <div v-if="unionValidationErrors.length > 0" class="inspector-err-fab inspector-err-fab--merge">
                    <button
                      type="button"
                      class="inspector-err-fab__btn"
                      :aria-expanded="unionErrorsFabOpen"
                      aria-label="查看合并节点校验错误"
                      title="校验错误"
                      @click="unionErrorsFabOpen = !unionErrorsFabOpen"
                    >
                      <span class="inspector-err-fab__glyph" aria-hidden="true">!</span>
                      <span class="inspector-err-fab__badge">{{ unionValidationErrors.length }}</span>
                    </button>
                    <div v-show="unionErrorsFabOpen" class="inspector-err-fab__panel" role="region" aria-label="错误详情">
                      <ul class="inspector-err-fab__list">
                        <li v-for="(msg, idx) in unionValidationErrors" :key="idx" class="inspector-err-fab__item">
                          <span class="inspector-err-fab__ico" aria-hidden="true">!</span>
                          <span>{{ msg }}</span>
                        </li>
                      </ul>
                    </div>
                  </div>
                </template>
              </div>
            </div>
            <div v-if="store.selectedNode.type === 'aggregate'" class="inspector-aggregate-wrap">
              <AggregateConfigForm v-model="aggregateConfigView" :upstream-fields="aggregateUpstreamFieldOptions" />
            </div>
            <Teleport to="body">
              <template v-if="unionBranchPicker && store.selectedNode?.type === 'union'">
                <div class="union-picker-backdrop" @mousedown="closeUnionBranchPicker" />
                <div
                  class="union-picker-panel"
                  :class="{ 'union-picker-panel--above': unionBranchPicker.placement === 'above' }"
                  role="listbox"
                  :style="{
                    position: 'fixed',
                    left: unionBranchPicker.left + 'px',
                    top: unionBranchPicker.top + 'px',
                    width: unionBranchPicker.width + 'px',
                    maxHeight: unionBranchPicker.maxHeight + 'px',
                    zIndex: '12050',
                  }"
                  @mousedown.stop
                >
                  <button type="button" class="union-picker-item union-picker-item--muted" role="option" @click="pickUnionBranchOption('')">空</button>
                  <button
                    v-for="opt in unionBranchColumnOptions(unionBranchPicker.branchIndex)"
                    :key="'pick_' + String(opt)"
                    type="button"
                    class="union-picker-item"
                    role="option"
                    @click="pickUnionBranchOption(String(opt))"
                  >{{ opt }}</button>
                </div>
              </template>
            </Teleport>
            <div v-if="isColumnSettingNodeType(store.selectedNode.type)" class="inspector-clean-wrap">
              <div v-if="columnSettingIncomingCount < 1" class="row-filter-upstream-empty">
                <p class="row-filter-upstream-empty__hint">请连接上游节点</p>
              </div>
              <CleanNodeConfigForm
                v-else
                v-model="cleanConfigView"
                :variant="store.selectedNode.type === 'field' ? 'field' : 'clean'"
                :upstream-columns="cleanUpstreamColumns"
                :canvas-node-id="store.selectedNode?.id ?? ''"
                :validation-messages="cleanValidationErrors"
              />
            </div>
            <div v-if="store.selectedNode.type === 'row_filter'" class="inspector-row-filter-wrap">
              <div v-if="selectedRowFilterIncomingCount < 1" class="row-filter-upstream-empty">
                <div class="row-filter-upstream-empty__illu" aria-hidden="true">
                  <svg class="row-filter-upstream-empty__svg" viewBox="0 0 288 76" xmlns="http://www.w3.org/2000/svg">
                    <rect x="10" y="18" width="76" height="44" rx="8" fill="#f8fafc" stroke="#cbd5e1" stroke-width="1.5" />
                    <rect x="202" y="18" width="76" height="44" rx="8" fill="#f8fafc" stroke="#cbd5e1" stroke-width="1.5" />
                    <path
                      d="M94 40 C130 40 130 40 144 40 C158 40 158 40 194 40"
                      fill="none"
                      stroke="#ef4444"
                      stroke-width="2"
                      stroke-dasharray="7 5"
                      stroke-linecap="round"
                    />
                    <circle cx="94" cy="40" r="6" fill="#fff" stroke="#ef4444" stroke-width="2" />
                    <circle cx="194" cy="40" r="6" fill="#fff" stroke="#ef4444" stroke-width="2" />
                  </svg>
                </div>
                <p class="row-filter-upstream-empty__hint">请将 1 个节点连接至本节点</p>
              </div>
              <template v-else>
                <FilterConfigPanel v-model="rowFilterConfigView" :upstream-fields="rowFilterUpstreamFieldOptions" />
                <div v-if="rowFilterValidationErrors.length > 0" class="inspector-row-filter-wrap__errs">
                  <p v-for="(msg, ei) in rowFilterValidationErrors" :key="ei" class="inspector-row-filter-wrap__err">{{ msg }}</p>
                </div>
              </template>
            </div>
            <div v-else-if="store.selectedNode.type === 'dedupe'" class="inspector-dedupe-wrap">
              <div v-if="selectedDedupeIncomingCount < 1" class="row-filter-upstream-empty">
                <div class="row-filter-upstream-empty__illu" aria-hidden="true">
                  <svg class="row-filter-upstream-empty__svg" viewBox="0 0 288 76" xmlns="http://www.w3.org/2000/svg">
                    <rect x="10" y="18" width="76" height="44" rx="8" fill="#f8fafc" stroke="#cbd5e1" stroke-width="1.5" />
                    <rect x="202" y="18" width="76" height="44" rx="8" fill="#f8fafc" stroke="#cbd5e1" stroke-width="1.5" />
                    <path
                      d="M94 40 C130 40 130 40 144 40 C158 40 158 40 194 40"
                      fill="none"
                      stroke="#ef4444"
                      stroke-width="2"
                      stroke-dasharray="7 5"
                      stroke-linecap="round"
                    />
                    <circle cx="94" cy="40" r="6" fill="#fff" stroke="#ef4444" stroke-width="2" />
                    <circle cx="194" cy="40" r="6" fill="#fff" stroke="#ef4444" stroke-width="2" />
                  </svg>
                </div>
                <p class="row-filter-upstream-empty__hint">请将 1 个节点连接至本节点</p>
              </div>
              <template v-else>
                <DedupeConfigPanel v-model="dedupeConfigView" :upstream-fields="dedupeUpstreamFieldOptions" />
                <div v-if="dedupeValidationErrors.length > 0" class="inspector-row-filter-wrap__errs">
                  <p v-for="(msg, ei) in dedupeValidationErrors" :key="ei" class="inspector-row-filter-wrap__err">{{ msg }}</p>
                </div>
              </template>
            </div>
            <pre
              v-if="
                store.selectedNode.type !== 'input' &&
                store.selectedNode.type !== 'join' &&
                store.selectedNode.type !== 'union' &&
                store.selectedNode.type !== 'aggregate' &&
                !isColumnSettingNodeType(store.selectedNode.type) &&
                store.selectedNode.type !== 'row_filter' &&
                store.selectedNode.type !== 'dedupe'
              "
              class="inspector__json"
            >{{ JSON.stringify(store.selectedNode.config, null, 2) }}</pre>
          </template>
          </template>
          <template v-else-if="bottomTab === 'fields'">
            <template v-if="store.selectedNode.type === 'input'">
              <p v-if="inspectorError" class="inspector__error">{{ inspectorError }}</p>
              <p v-else-if="fieldsLoading || previewLoading" class="inspector__placeholder">数据加载中...</p>
              <div v-else-if="inputFields.length > 0" class="inspector-merge preview-layout">
                <aside class="inspector-merge__left preview-fields-panel">
                  <div class="inspector-merge__source-row">
                    <p class="inspector-merge__source">{{ selectedInputSourceName }}</p>
                    <button type="button" class="inspector-link-btn" @click="onChangeInputSource">更换输入源</button>
                  </div>
                  <p class="inspector-merge__count">共{{ totalFieldCount }}个字段，已选{{ selectedFieldCount }}个字段</p>
                  <div class="inspector-merge__toolbar">
                    <button type="button" class="btn btn--ghost inspector-mini-btn" @click="selectAllFields">全选</button>
                    <button type="button" class="btn btn--ghost inspector-mini-btn" @click="clearAllFields">清空</button>
                  </div>
                  <ul v-if="showInspectorFieldGroups" class="inspector-field-list">
                    <li class="inspector-field-group-title">主表字段</li>
                    <li v-for="field in inspectorMainFieldItems" :key="field.field_code" class="inspector-field-item">
                      <label class="inspector-field-check">
                        <input
                          type="checkbox"
                          :checked="isFieldSelected(field.field_code)"
                          @change="toggleField(field.field_code)"
                        />
                        <span>{{ field.field_name }}</span>
                      </label>
                    </li>
                    <li class="inspector-field-group-title">子表字段</li>
                    <li v-for="field in inspectorSubFieldItems" :key="field.field_code" class="inspector-field-item">
                      <label class="inspector-field-check">
                        <input
                          type="checkbox"
                          :checked="isFieldSelected(field.field_code)"
                          @change="toggleField(field.field_code)"
                        />
                        <span>{{ field.field_name }}</span>
                      </label>
                    </li>
                  </ul>
                  <ul v-else class="inspector-field-list">
                    <li v-for="field in inputFields" :key="field.field_code" class="inspector-field-item">
                      <label class="inspector-field-check">
                        <input
                          type="checkbox"
                          :checked="isFieldSelected(field.field_code)"
                          @change="toggleField(field.field_code)"
                        />
                        <span>{{ field.field_name }}</span>
                      </label>
                    </li>
                  </ul>
                </aside>
                <section class="inspector-merge__right">
                  <FlatDataPreviewTable
                    :columns="inputPreviewDisplay.columns"
                    :column-labels="inputPreviewColumnLabels"
                    :rows="inputPreviewDisplay.rows"
                  />
                </section>
              </div>
              <p v-else class="inspector__placeholder">暂无字段信息</p>
            </template>
            <template v-else-if="store.selectedNode.type === 'join'">
              <div v-if="joinAvailableColumns.length > 0" class="inspector-merge preview-layout">
                <aside class="inspector-merge__left preview-fields-panel">
                  <p class="inspector-merge__source">关联字段可见性</p>
                  <p class="inspector-merge__count">共{{ joinAvailableColumns.length }}个字段，已选{{ joinPreviewVisibleColumns.length }}个字段</p>
                  <ul class="inspector-field-list">
                    <li v-for="col in joinAvailableColumns" :key="col" class="inspector-field-item">
                      <label class="inspector-field-check">
                        <input type="checkbox" :checked="isJoinVisible(col)" @change="toggleJoinVisible(col)" />
                        <span>{{ col }}</span>
                      </label>
                    </li>
                  </ul>
                </aside>
                <section class="inspector-merge__right">
                  <p
                    v-if="joinPreviewVisibleColumns.length > 0 && joinPreviewData.rows.length === 0"
                    class="inspector-join-preview-hint"
                  >
                    当前关联类型下无合并结果行。请确认两侧数据源预览中有样例行、且连接字段取值可匹配；左关联在右表无样例行时仍可能展示左表行。
                  </p>
                  <div class="inspector-table-wrap">
                    <table class="inspector-table">
                      <thead>
                        <tr>
                          <th v-for="col in joinPreviewVisibleColumns" :key="col">{{ col }}</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-for="(row, idx) in joinPreviewData.rows" :key="idx">
                          <td v-for="col in joinPreviewVisibleColumns" :key="col">{{ row[col] }}</td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </section>
              </div>
              <p v-else class="inspector__placeholder">请先完成两条入线和连接条件，才能展示关联字段。</p>
            </template>
            <template v-else-if="store.selectedNode.type === 'union'">
              <div v-if="unionPreviewData.columns.length > 0" class="inspector-merge inspector-merge--union-preview">
                <section class="inspector-merge__right inspector-merge__right--stack">
                  <p class="inspector-merge__source">合并结果预览（上下拼接）</p>
                  <div class="inspector-table-wrap inspector-table-wrap--union">
                    <table class="inspector-table inspector-table--union">
                      <thead>
                        <tr>
                          <th v-for="col in unionPreviewData.columns" :key="col">{{ col }}</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-for="(row, idx) in unionPreviewData.rows" :key="idx">
                          <td v-for="col in unionPreviewData.columns" :key="col">{{ row[col] }}</td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </section>
              </div>
              <p v-else class="inspector__placeholder">请至少连接 2 条入线并配置字段映射，或等待上游预览加载完成。</p>
            </template>
            <template v-else-if="store.selectedNode.type === 'output'">
              <div v-if="outputPreviewData.columns.length > 0" class="inspector-merge preview-layout">
                <aside class="inspector-merge__left preview-fields-panel">
                  <p class="inspector-merge__source">输出字段可见性</p>
                  <p class="inspector-merge__count">共{{ outputPreviewData.columns.length }}个字段，已选{{ outputPreviewVisibleColumns.length }}个字段</p>
                  <ul class="inspector-field-list">
                    <li v-for="col in outputPreviewData.columns" :key="col" class="inspector-field-item">
                      <label class="inspector-field-check">
                        <input type="checkbox" :checked="isOutputVisible(col)" @change="toggleOutputVisible(col)" />
                        <span>{{ col }}</span>
                      </label>
                    </li>
                  </ul>
                </aside>
                <section class="inspector-merge__right">
                  <div class="inspector-table-wrap">
                    <table class="inspector-table">
                      <thead>
                        <tr>
                          <th v-for="col in outputPreviewVisibleColumns" :key="col">{{ col }}</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-for="(row, idx) in outputPreviewData.rows" :key="idx">
                          <td v-for="col in outputPreviewVisibleColumns" :key="col">{{ row[col] }}</td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </section>
              </div>
              <p v-else class="inspector__placeholder">请先连接上游节点并完成字段配置，才能查看输出预览。</p>
            </template>
            <template v-else-if="store.selectedNode.type === 'aggregate'">
              <div v-if="aggregatePreviewData.columns.length > 0" class="inspector-merge inspector-merge--union-preview">
                <section class="inspector-merge__right inspector-merge__right--stack">
                  <div class="inspector-table-wrap">
                    <table class="inspector-table">
                      <thead>
                        <tr>
                          <th v-for="col in aggregatePreviewData.columns" :key="col">{{ col }}</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-for="(row, idx) in aggregatePreviewData.rows" :key="idx">
                          <td v-for="col in aggregatePreviewData.columns" :key="col">{{ row[col] }}</td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </section>
              </div>
              <p v-else class="inspector__placeholder">请连接 1 条上游并配置分组/聚合字段。</p>
            </template>
            <template v-else-if="isColumnSettingNodeType(store.selectedNode.type)">
              <div v-if="columnSettingIncomingCount < 1" class="row-filter-upstream-empty row-filter-upstream-empty--in-preview-tab">
                <p class="row-filter-upstream-empty__hint">请连接上游节点</p>
              </div>
              <div v-else-if="cleanPreviewFull.columns.length > 0" class="inspector-merge inspector-merge--union-preview">
                <section class="inspector-merge__right inspector-merge__right--stack">
                  <p class="inspector-merge__source">
                    {{ store.selectedNode.type === 'field' ? '列设置' : '清洗' }}结果预览（每页 {{ cleanPreviewPageSize }} 条）
                  </p>
                  <div class="clean-preview-pager">
                    <button
                      type="button"
                      class="btn btn--ghost inspector-mini-btn"
                      :disabled="cleanPreviewPage <= 1"
                      @click="cleanPreviewPage = Math.max(1, cleanPreviewPage - 1)"
                    >
                      上一页
                    </button>
                    <span class="clean-preview-pager__meta">
                      第 {{ cleanPreviewPage }} / {{ cleanPreviewTotalPages }} 页 · 共 {{ cleanPreviewFull.rows.length }} 行
                    </span>
                    <button
                      type="button"
                      class="btn btn--ghost inspector-mini-btn"
                      :disabled="cleanPreviewPage >= cleanPreviewTotalPages"
                      @click="cleanPreviewPage = Math.min(cleanPreviewTotalPages, cleanPreviewPage + 1)"
                    >
                      下一页
                    </button>
                  </div>
                  <div class="inspector-table-wrap">
                    <table class="inspector-table">
                      <thead>
                        <tr>
                          <th v-for="col in cleanPreviewFull.columns" :key="col">{{ col }}</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-for="(row, idx) in cleanPreviewPageRows" :key="idx">
                          <td v-for="col in cleanPreviewFull.columns" :key="col">{{ row[col] }}</td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </section>
              </div>
              <p v-else class="inspector__placeholder">请连接上游并等待预览数据加载，或先在「节点配置」中完成字段设置。</p>
            </template>
            <template v-else-if="store.selectedNode.type === 'row_filter'">
              <div v-if="selectedRowFilterIncomingCount < 1" class="row-filter-upstream-empty row-filter-upstream-empty--in-preview-tab">
                <div class="row-filter-upstream-empty__illu" aria-hidden="true">
                  <svg class="row-filter-upstream-empty__svg" viewBox="0 0 288 76" xmlns="http://www.w3.org/2000/svg">
                    <rect x="10" y="18" width="76" height="44" rx="8" fill="#f8fafc" stroke="#cbd5e1" stroke-width="1.5" />
                    <rect x="202" y="18" width="76" height="44" rx="8" fill="#f8fafc" stroke="#cbd5e1" stroke-width="1.5" />
                    <path
                      d="M94 40 C130 40 130 40 144 40 C158 40 158 40 194 40"
                      fill="none"
                      stroke="#ef4444"
                      stroke-width="2"
                      stroke-dasharray="7 5"
                      stroke-linecap="round"
                    />
                    <circle cx="94" cy="40" r="6" fill="#fff" stroke="#ef4444" stroke-width="2" />
                    <circle cx="194" cy="40" r="6" fill="#fff" stroke="#ef4444" stroke-width="2" />
                  </svg>
                </div>
                <p class="row-filter-upstream-empty__hint">请将 1 个节点连接至本节点</p>
              </div>
              <template v-else>
                <div v-if="rowFilterPreviewFull.columns.length > 0" class="inspector-merge inspector-merge--union-preview">
                  <section class="inspector-merge__right inspector-merge__right--stack">
                    <div class="inspector-table-wrap">
                      <table class="inspector-table">
                        <thead>
                          <tr>
                            <th v-for="col in rowFilterPreviewFull.columns" :key="col">{{ col }}</th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr v-for="(row, idx) in rowFilterPreviewFull.rows" :key="idx">
                            <td v-for="col in rowFilterPreviewFull.columns" :key="col">{{ row[col] }}</td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </section>
                </div>
                <p v-else class="inspector__placeholder">请等待上游预览数据加载，或先在「节点配置」中添加筛选条件。</p>
              </template>
            </template>
            <template v-else-if="store.selectedNode.type === 'dedupe'">
              <div v-if="selectedDedupeIncomingCount < 1" class="row-filter-upstream-empty row-filter-upstream-empty--in-preview-tab">
                <div class="row-filter-upstream-empty__illu" aria-hidden="true">
                  <svg class="row-filter-upstream-empty__svg" viewBox="0 0 288 76" xmlns="http://www.w3.org/2000/svg">
                    <rect x="10" y="18" width="76" height="44" rx="8" fill="#f8fafc" stroke="#cbd5e1" stroke-width="1.5" />
                    <rect x="202" y="18" width="76" height="44" rx="8" fill="#f8fafc" stroke="#cbd5e1" stroke-width="1.5" />
                    <path
                      d="M94 40 C130 40 130 40 144 40 C158 40 158 40 194 40"
                      fill="none"
                      stroke="#ef4444"
                      stroke-width="2"
                      stroke-dasharray="7 5"
                      stroke-linecap="round"
                    />
                    <circle cx="94" cy="40" r="6" fill="#fff" stroke="#ef4444" stroke-width="2" />
                    <circle cx="194" cy="40" r="6" fill="#fff" stroke="#ef4444" stroke-width="2" />
                  </svg>
                </div>
                <p class="row-filter-upstream-empty__hint">请将 1 个节点连接至本节点</p>
              </div>
              <template v-else>
                <div v-if="dedupePreviewFull.columns.length > 0" class="inspector-merge inspector-merge--union-preview">
                  <section class="inspector-merge__right inspector-merge__right--stack">
                    <div class="inspector-table-wrap">
                      <table class="inspector-table">
                        <thead>
                          <tr>
                            <th v-for="col in dedupePreviewFull.columns" :key="col">{{ col }}</th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr v-for="(row, idx) in dedupePreviewFull.rows" :key="idx">
                            <td v-for="col in dedupePreviewFull.columns" :key="col">{{ row[col] }}</td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </section>
                </div>
                <p v-else class="inspector__placeholder">请等待上游预览数据加载，或先在「节点配置」中添加去重字段。</p>
              </template>
            </template>
            <p v-else class="inspector__placeholder">当前节点暂不支持数据预览</p>
          </template>
        </template>
        <p v-else class="inspector__empty">请选择一个节点以查看配置</p>
      </div>
      </section>
      </div>
    </div>

    <SourceSelectModal
      :visible="sourceModalVisible"
      :app-id="resolveAppId()"
      @close="closeSourceModal"
      @confirm="onConfirmSource"
    />
  </div>
</template>

<style scoped>
/*
 * 数据工厂编排画布页布局说明（验收：左侧栏不随预览表横向滚动；整页无横向滚动条）：
 * - .datafactory-designer-page：占满视口高度，禁止溢出到 body 产生整页横向滚动
 * - .designer__body：横向 flex，左侧固定宽侧栏 + 右侧 flex:1 主区（min-width:0 关键）
 * - .designer-main：主区纵向 flex，画布吃掉剩余高度，底部配置区固定像素高度可拖拽
 * - .preview-layout：数据预览「左字段 + 右表格」；右侧 .inspector-table-wrap 负责横向/纵向滚动
 */
.designer.datafactory-designer-page {
  display: flex;
  flex-direction: column;
  width: 100%;
  max-width: 100%;
  height: 100vh;
  max-height: 100vh;
  min-height: 0;
  overflow: hidden;
  background: var(--bg-color);
}

.designer__flow-status {
  padding: 8px 20px;
  font-size: 13px;
  line-height: 1.4;
}

.designer__flow-status--loading {
  color: var(--text-secondary);
  background: color-mix(in srgb, var(--primary-color, #3b82f6) 8%, var(--card-bg));
  border-bottom: 1px solid var(--border-color);
}

.designer__flow-status--error {
  color: #b91c1c;
  background: #fef2f2;
  border-bottom: 1px solid #fecaca;
}

.designer__topbar {
  flex: 0 0 auto;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  flex-wrap: wrap;
  min-width: 0;
  width: 100%;
  max-width: 100%;
  padding: 14px 20px;
  background: var(--card-bg);
  border-bottom: 1px solid var(--border-color);
  box-shadow: var(--shadow-sm);
}

.designer__topbar-start {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  min-width: 0;
  flex: 1;
}

.designer__back {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  width: 32px;
  height: 32px;
  margin-top: 2px;
  padding: 0;
  border: none;
  border-radius: 6px;
  background: transparent;
  color: var(--text-secondary);
  cursor: pointer;
  transition: background 0.15s ease, color 0.15s ease;
}

.designer__back:hover {
  background: var(--bg-color);
  color: var(--text-primary);
}

.designer__back-icon {
  width: 22px;
  height: 22px;
}

.designer__title-block {
  min-width: 0;
}

.designer__meta {
  margin: 0 0 6px;
  font-size: 12px;
  color: var(--text-secondary);
  letter-spacing: 0.02em;
}

.designer__trail {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.designer__trail-heading {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px 8px;
  margin: 0;
  min-width: 0;
  font-size: inherit;
  font-weight: inherit;
}

.designer__trail-root {
  font-size: 15px;
  font-weight: 500;
  color: var(--text-secondary);
}

.designer__trail-sep {
  font-size: 15px;
  font-weight: 500;
  color: var(--text-secondary);
  opacity: 0.65;
  user-select: none;
}

.designer__trail-current {
  font-size: 18px;
  font-weight: 600;
  color: var(--text-primary);
  letter-spacing: -0.02em;
  max-width: min(420px, 52vw);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: text;
  padding: 2px 4px;
  margin: -2px -4px;
  border-radius: 6px;
  border-bottom: 1px dashed color-mix(in srgb, var(--text-secondary) 45%, transparent);
  transition: background 0.15s ease, border-color 0.15s ease;
}

.designer__trail-current:hover {
  background: var(--bg-color);
  border-bottom-color: color-mix(in srgb, var(--primary-color, #3b82f6) 55%, transparent);
}

.designer__publish-badge {
  display: inline-block;
  margin-left: 10px;
  padding: 2px 10px;
  font-size: 12px;
  font-weight: 600;
  color: #fff;
  vertical-align: middle;
  background: var(--primary-color, #3b82f6);
  border-radius: 999px;
  user-select: none;
}

.designer__trail-pencil {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  margin: 0;
  padding: 0;
  border: none;
  border-radius: 8px;
  background: transparent;
  color: var(--text-secondary);
  cursor: pointer;
  transition: background 0.15s ease, color 0.15s ease;
}

.designer__trail-pencil:hover {
  background: var(--bg-color);
  color: var(--text-primary);
}

.designer__trail-pencil-icon {
  width: 18px;
  height: 18px;
}

.designer__trail-input {
  flex: 1;
  min-width: 140px;
  max-width: min(480px, 60vw);
  margin: 0;
  padding: 5px 10px;
  font-size: 18px;
  font-weight: 600;
  font-family: inherit;
  letter-spacing: -0.02em;
  color: var(--text-primary);
  background: var(--card-bg);
  border: 1px solid var(--border-color);
  border-radius: 8px;
  outline: none;
  box-shadow: 0 0 0 2px color-mix(in srgb, var(--primary-color, #3b82f6) 22%, transparent);
}

.designer__trail-input:focus {
  border-color: color-mix(in srgb, var(--primary-color, #3b82f6) 50%, var(--border-color));
}

.designer__trail-hint {
  margin: 0;
  font-size: 12px;
  color: var(--text-secondary);
  max-width: 520px;
  line-height: 1.45;
}

.designer__toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 34px;
  padding: 0 14px;
  font-size: 13px;
  font-weight: 500;
  border-radius: var(--radius-md);
  border: 1px solid transparent;
  cursor: pointer;
  transition:
    background 0.15s ease,
    border-color 0.15s ease,
    color 0.15s ease;
}

.btn--sm {
  height: 32px;
  padding: 0 12px;
  font-size: 13px;
}

.btn--primary {
  background: var(--primary-color);
  border-color: var(--primary-color);
  color: #fff;
  box-shadow: 0 2px 6px rgba(22, 119, 255, 0.3);
}

.btn--primary:hover {
  background: var(--primary-hover);
  border-color: var(--primary-hover);
}

.btn--secondary {
  background: var(--card-bg);
  border-color: var(--border-color);
  color: var(--text-primary);
}

.btn--secondary:hover {
  border-color: var(--primary-color);
  color: var(--primary-color);
  background: var(--primary-soft);
}

.btn--ghost {
  background: transparent;
  border-color: var(--border-color);
  color: var(--text-secondary);
}

.btn--ghost:hover {
  border-color: var(--primary-color);
  color: var(--primary-color);
  background: var(--primary-soft);
}

.designer__body {
  display: flex;
  flex: 1;
  min-height: 0;
  min-width: 0;
  width: 100%;
  overflow: hidden;
  gap: 0;
}

/* 左侧节点工具栏：固定宽度，仅纵向滚动，不参与主区横向滚动 */
.designer-sidebar.palette,
.palette.designer-sidebar {
  flex: 0 0 180px;
  width: 180px;
  min-width: 180px;
  max-width: 180px;
  align-self: stretch;
  min-height: 0;
  padding: 14px 12px;
  background: #ffffff;
  border-right: 1px solid #e5e7eb;
  overflow-x: hidden;
  overflow-y: auto;
  position: relative;
  z-index: 10;
}

/* 右侧主工作区：画布 + 底部面板纵向排列 */
.designer-main {
  flex: 1;
  min-width: 0;
  min-height: 0;
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.palette__section + .palette__section {
  margin-top: 10px;
  padding-top: 2px;
}

.palette__heading {
  margin: 14px 0 8px;
  font-size: 12px;
  font-weight: 600;
  color: #8a94a6;
}

.palette__section {
  padding-bottom: 8px;
  border-bottom: 1px solid #eef1f5;
}

.palette__node-item {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  margin-bottom: 8px;
  height: 34px;
  padding: 0 12px;
  font-size: 13px;
  font-weight: 500;
  color: #1f2937;
  text-align: left;
  background: #ffffff;
  border: 1px solid #dfe5ee;
  border-radius: 7px;
  cursor: grab;
  user-select: none;
  transition:
    all 0.16s ease;
}

.palette__node-item:last-child {
  margin-bottom: 0;
}

.palette__node-item:hover {
  border-color: #1677ff;
  background: #f0f7ff;
  color: #1677ff;
  box-shadow: 0 2px 8px rgba(22, 119, 255, 0.12);
}

.palette__node-item:active {
  cursor: grabbing;
}

.palette__node-item.is-active {
  border-color: #1677ff;
  background: #eff6ff;
  color: #1677ff;
  box-shadow: inset 0 0 0 1px rgba(22, 119, 255, 0.12);
}

.palette__node-item.is-disabled {
  color: #a8b0bd;
  background: #f7f9fc;
  cursor: not-allowed;
  border-color: #e5e7eb;
  box-shadow: none;
}

.palette__node-icon {
  width: 16px;
  height: 16px;
  flex-shrink: 0;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: 4px;
  font-size: 10px;
  font-weight: 700;
  background: #f8fafc;
}

.palette__node-icon--input {
  color: #1677ff;
}
.palette__node-icon--output {
  color: #10b981;
}
.palette__node-icon--join {
  color: #f97316;
}
.palette__node-icon--union {
  color: #ec4899;
}
.palette__node-icon--aggregate {
  color: #f59e0b;
}
.palette__node-icon--filter {
  color: #8b5cf6;
}
.palette__node-icon--row-filter {
  color: #7c3aed;
  font-size: 9px;
}

.canvas {
  flex: 1;
  min-height: 0;
  min-width: 0;
  width: 100%;
  max-width: 100%;
  position: relative;
  overflow: hidden;
  background-color: var(--bg-color);
  background-image:
    linear-gradient(var(--border-subtle) 1px, transparent 1px),
    linear-gradient(90deg, var(--border-subtle) 1px, transparent 1px);
  background-size: 24px 24px;
  background-position: -1px -1px;
}

.canvas--panning {
  cursor: grabbing;
}

.canvas--placement {
  cursor: crosshair;
}

.canvas--placement.canvas--panning {
  cursor: grabbing;
}

.canvas__stage {
  position: absolute;
  inset: 0;
  transform-origin: 0 0;
}

.canvas__edges {
  position: absolute;
  overflow: visible;
  pointer-events: auto;
}

.canvas__edge-line {
  stroke: #94a3b8;
  stroke-width: 2.2;
  fill: none;
  pointer-events: stroke;
  transition:
    stroke 0.16s ease,
    stroke-width 0.16s ease,
    filter 0.16s ease;
}

.canvas__edge-line--active {
  stroke: var(--primary-color);
  stroke-width: 2.5;
}

.canvas__edge-line--hover {
  stroke: var(--primary-color);
  stroke-width: 2.8;
  filter: drop-shadow(0 0 2px rgba(22, 119, 255, 0.32));
}

.canvas__edge-line--selected {
  stroke: #f56c6c;
  stroke-width: 3.2;
  filter: drop-shadow(0 0 3px rgba(245, 108, 108, 0.45));
}

.canvas__edge-line--temp {
  stroke: var(--primary-color);
  stroke-width: 2.6;
  stroke-dasharray: 5 4;
}

.node {
  position: absolute;
  overflow: visible;
  --node-anchor-y: 26px;
  width: 160px;
  min-height: 52px;
  padding: 8px 10px 7px;
  background: var(--card-bg);
  border: 1px solid #dfe5ee;
  border-radius: 8px;
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.08);
  cursor: move;
  transition:
    box-shadow 0.15s ease,
    border-color 0.15s ease;
}

.node::before {
  content: '';
  position: absolute;
  left: 0;
  top: 6px;
  bottom: 6px;
  width: 3px;
  border-radius: 0 2px 2px 0;
  background: var(--primary-color);
  opacity: 0.85;
}

.node--join::before {
  background: #8b5cf6;
}
.node--union::before {
  background: #6366f1;
}
.node--aggregate::before {
  background: var(--warning-color);
}
.node--filter::before {
  background: #06b6d4;
}
.node--field::before {
  background: #14b8a6;
}
.palette__node-icon--field {
  color: #0d9488;
  font-size: 11px;
  font-weight: 700;
}
.node--row_filter::before {
  background: linear-gradient(180deg, #8b5cf6 0%, #6366f1 100%);
}
.node--dedupe::before {
  background: #0ea5e9;
}
.palette__node-icon--dedupe {
  color: #0284c7;
  font-size: 10px;
  font-weight: 700;
}
.node--output::before {
  background: var(--success-color);
}

.node:hover {
  box-shadow: var(--shadow-md);
}

.node--selected {
  border-color: var(--primary-color);
  box-shadow: 0 0 0 2px var(--primary-soft-strong);
}

.node--linking {
  border-style: dashed;
  border-color: var(--primary-color);
}

.node--drop-target {
  border-color: var(--success-color);
  box-shadow: 0 0 0 2px rgba(16, 185, 129, 0.18);
}

.node__name {
  font-size: 14px;
  font-weight: 600;
  color: var(--text-primary);
  line-height: 1.28;
  word-break: break-word;
}

.node__sub {
  margin-top: 3px;
  font-size: 12px;
  color: #a0a9b8;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.node__delete-btn {
  position: absolute;
  top: -10px;
  right: -10px;
  z-index: 25;
  width: 22px;
  height: 22px;
  padding: 0;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border: none;
  border-radius: 4px;
  background: var(--primary-color);
  color: #fff;
  cursor: pointer;
  box-shadow: 0 2px 8px rgba(22, 119, 255, 0.45);
  transition:
    background 0.15s ease,
    box-shadow 0.15s ease,
    transform 0.12s ease;
}

.node__delete-btn:hover {
  background: var(--primary-hover);
  box-shadow: 0 3px 10px rgba(22, 119, 255, 0.55);
}

.node__delete-btn:active {
  background: var(--primary-active);
  transform: scale(0.96);
}

.node__delete-btn:focus-visible {
  outline: 2px solid var(--primary-color);
  outline-offset: 2px;
}

.node__handle {
  position: absolute;
  top: var(--node-anchor-y);
  transform: translateY(-50%);
  width: 12px;
  height: 12px;
  padding: 0;
  border: 2px solid #1677ff;
  border-radius: 999px;
  background: #ffffff;
  box-sizing: border-box;
  z-index: 20;
  cursor: default;
}

.node__handle--source {
  right: -6px;
}

.node__handle--target {
  left: -6px;
}

.node__handle--draggable {
  cursor: crosshair;
}

.node__handle--draggable:hover {
  background: #1677ff;
  box-shadow: 0 0 0 4px rgba(22, 119, 255, 0.16);
}

.canvas__toast {
  position: absolute;
  left: 50%;
  top: 18px;
  transform: translateX(-50%);
  z-index: 4;
  padding: 8px 12px;
  border-radius: var(--radius-md);
  background: rgba(239, 68, 68, 0.92);
  color: #fff;
  font-size: 12px;
  box-shadow: var(--shadow-md);
}

.canvas__toast--success {
  top: 58px;
  background: rgba(16, 185, 129, 0.92);
}

.canvas__tools {
  position: absolute;
  right: 14px;
  top: 14px;
  z-index: 5;
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 6px;
  border: 1px solid var(--border-color);
  border-radius: var(--radius-md);
  background: rgba(255, 255, 255, 0.95);
  box-shadow: var(--shadow-sm);
}

.tool-btn {
  min-width: 30px;
  height: 28px;
  border: 1px solid var(--border-color);
  border-radius: 6px;
  background: #fff;
  cursor: pointer;
}

.tool-btn--wide {
  min-width: 40px;
  padding: 0 8px;
}

.tool-btn:hover {
  border-color: var(--primary-color);
  color: var(--primary-color);
}

.tool-zoom {
  min-width: 52px;
  text-align: center;
  font-size: 12px;
  color: var(--text-secondary);
}

.minimap {
  position: absolute;
  right: 14px;
  bottom: 14px;
  z-index: 5;
  width: 190px;
  height: 130px;
  border: 1px solid var(--border-color);
  border-radius: var(--radius-md);
  background: rgba(255, 255, 255, 0.95);
  box-shadow: var(--shadow-sm);
  overflow: hidden;
}

.minimap svg {
  width: 100%;
  height: 100%;
}

.minimap__bg {
  fill: #f8fafc;
}

.minimap__node {
  fill: #cbd5e1;
  rx: 2;
}

.minimap__node--selected {
  fill: #60a5fa;
}

.minimap__viewport {
  fill: rgba(22, 119, 255, 0.08);
  stroke: var(--primary-color);
  stroke-width: 1;
  display:none;
}

.inspector {
  flex: 0 0 auto;
  flex-shrink: 0;
  display: flex;
  flex-direction: column;
  min-width: 0;
  width: 100%;
  max-width: 100%;
  overflow: hidden;
  background: var(--card-bg);
  border-top: 1px solid var(--border-color);
  box-shadow: 0 -4px 18px rgba(17, 24, 39, 0.06);
  min-height: 260px;
  max-height: 60vh;
  position: relative;
  z-index: 1;
}

.inspector__resize-handle {
  height: 10px;
  cursor: ns-resize;
  display: flex;
  align-items: center;
  justify-content: center;
  border-bottom: 1px solid var(--border-subtle);
  background: #f8fafc;
}

.inspector__resize-grip {
  width: 56px;
  height: 4px;
  border-radius: 999px;
  background: #cbd5e1;
}

.inspector__tabs {
  display: flex;
  align-items: flex-end;
  flex-wrap: wrap;
  gap: 4px;
  padding: 10px 16px 0;
  border-bottom: 1px solid var(--border-subtle);
}

.inspector__tabs-spacer {
  flex: 1;
  min-width: 8px;
  height: 1px;
}

.inspector__tab {
  position: relative;
  height: 36px;
  padding: 0 14px;
  margin-bottom: -1px;
  font-size: 13px;
  font-weight: 500;
  color: var(--text-secondary);
  background: transparent;
  border: 1px solid transparent;
  border-radius: var(--radius-md) var(--radius-md) 0 0;
  cursor: pointer;
  transition: color 0.15s ease, background 0.15s ease;
}

.inspector__tab:hover {
  color: var(--text-primary);
  background: var(--bg-color);
}

.inspector__tab--active {
  color: var(--primary-color);
  background: var(--card-bg);
  border-color: var(--border-color);
  border-bottom-color: var(--card-bg);
}

.node-config-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-end;
  gap: 16px;
  flex-wrap: wrap;
  margin-bottom: 0;
  padding: 10px 16px 0;
  border-bottom: 1px solid var(--border-subtle);
}

.node-config-header__left {
  flex: 1;
  min-width: 0;
}

.node-config-header__left .inspector__tabs {
  padding: 0;
  border-bottom: none;
}

.node-config-header__right {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
  margin-bottom: 8px;
}

.node-config-header__label {
  font-size: 14px;
  color: #606266;
  white-space: nowrap;
}

.node-config-header__name-input {
  width: 220px;
  max-width: min(220px, 40vw);
  height: 32px;
  padding: 0 10px;
  font-size: 13px;
  border: 1px solid var(--border-color);
  border-radius: var(--radius-md, 6px);
  box-sizing: border-box;
  background: var(--card-bg);
}

.node-config-header__name-input:focus {
  outline: none;
  border-color: var(--primary-color);
  box-shadow: 0 0 0 2px color-mix(in srgb, var(--primary-color) 18%, transparent);
}

.inspector__body {
  flex: 1;
  min-height: 0;
  min-width: 0;
  padding: 14px 18px;
  overflow-x: hidden;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
}

.inspector__label {
  margin: 0 0 4px;
  font-size: 12px;
  font-weight: 500;
  color: var(--text-tertiary);
}

.inspector__value {
  margin: 0 0 12px;
  font-size: 14px;
  font-weight: 600;
  color: var(--text-primary);
}

.inspector-output-ds {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0 0 8px;
}

.inspector-output-ds__input {
  flex: 1;
  min-width: 0;
  height: 36px;
  padding: 0 12px;
  font-size: 14px;
  font-weight: 600;
  color: var(--text-primary);
  border: 1px solid var(--border-color);
  border-radius: 8px;
  background: var(--card-bg);
  outline: none;
}

.inspector-output-ds__input:focus {
  border-color: color-mix(in srgb, var(--primary-color, #3b82f6) 55%, var(--border-color));
  box-shadow: 0 0 0 2px color-mix(in srgb, var(--primary-color, #3b82f6) 18%, transparent);
}

.inspector-output-ds__edit {
  flex-shrink: 0;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  padding: 0;
  border: 1px solid var(--border-color);
  border-radius: 8px;
  background: var(--bg-color);
  color: var(--text-secondary);
  cursor: pointer;
}

.inspector-output-ds__edit:hover {
  color: var(--text-primary);
  border-color: color-mix(in srgb, var(--primary-color, #3b82f6) 35%, var(--border-color));
}

.inspector-output-ds__edit-icon {
  width: 16px;
  height: 16px;
}

.inspector-output-ds__hint {
  margin: 0 0 14px;
  font-size: 12px;
  line-height: 1.5;
  color: var(--text-secondary);
}

.inspector__join-tip {
  margin: 0 0 12px;
  padding: 10px 12px;
  border-radius: 8px;
  border: 1px solid #fee2e2;
  background: #fff7f7;
}

.inspector__join-title {
  margin: 0;
  font-size: 12px;
  font-weight: 600;
  color: #b91c1c;
}

.inspector__join-desc {
  margin: 4px 0 0;
  font-size: 12px;
  color: #b91c1c;
}

.inspector__join-count {
  margin: 6px 0 0;
  font-size: 12px;
  color: #334155;
}

.inspector__join-count--warn {
  color: #dc2626;
}

.inspector__join-count--ok {
  color: #16a34a;
}

.inspector-clean-wrap {
  display: flex;
  flex-direction: column;
  gap: 0;
  position: relative;
  min-height: 0;
}

.inspector-row-filter-wrap {
  position: relative;
  min-height: 0;
}

.inspector-row-filter-wrap__errs {
  margin-top: 10px;
}

.inspector-row-filter-wrap__err {
  margin: 0 0 6px;
  font-size: 13px;
  color: #dc2626;
}

/** 筛选节点：无上游入线时的引导占位（对齐产品参考稿） */
.row-filter-upstream-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 36px 20px 48px;
  text-align: center;
}

.row-filter-upstream-empty--in-preview-tab {
  padding: 28px 16px 40px;
}

.row-filter-upstream-empty__illu {
  margin-bottom: 14px;
}

.row-filter-upstream-empty__svg {
  display: block;
  width: 220px;
  max-width: 100%;
  height: auto;
}

.row-filter-upstream-empty__hint {
  margin: 0;
  font-size: 14px;
  color: #dc2626;
  font-weight: 500;
  letter-spacing: 0.02em;
}

.clean-preview-pager {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 10px;
}

.clean-preview-pager__meta {
  font-size: 12px;
  color: var(--text-secondary);
}

.inspector__json {
  margin: 0;
  padding: 12px 14px;
  font-size: 12px;
  line-height: 1.45;
  color: #e5e7eb;
  background: #111827;
  border: 1px solid #1f2937;
  border-radius: var(--radius-md);
  overflow: auto;
}

.inspector__placeholder,
.inspector__empty {
  margin: 0;
  font-size: 13px;
  color: var(--text-secondary);
}

/* —— 合并节点：参考产品稿「合并结果 + 横向字段对齐」—— */
.union-merge-panel {
  display: grid;
  grid-template-columns: 120px 1fr;
  gap: 0;
  min-height: 200px;
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-md, 8px);
  overflow: visible;
  background: var(--card-bg);
  position: relative;
}

.union-merge-panel__nav {
  border-right: 1px solid var(--border-subtle);
  background: color-mix(in srgb, var(--primary-color, #6366f1) 6%, var(--card-bg));
  padding: 12px 0;
}

.union-merge-panel__nav-item {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 10px 12px;
  font-size: 13px;
  font-weight: 600;
  color: var(--text-primary);
}

.union-merge-panel__nav-item--active {
  background: color-mix(in srgb, var(--primary-color, #ec4899) 12%, transparent);
  color: var(--primary-color, #db2777);
}

.union-merge-panel__nav-bar {
  width: 3px;
  height: 18px;
  border-radius: 2px;
  background: var(--primary-color, #ec4899);
  flex-shrink: 0;
}

.union-merge-panel__body {
  padding: 12px 14px;
  min-width: 0;
  min-height: 0;
  overflow: visible;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.union-merge-panel__hint {
  margin: 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--text-secondary);
}

.union-merge-options {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px 16px;
  padding: 8px 10px;
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-sm, 6px);
  background: color-mix(in srgb, var(--card-bg) 92%, #f3f4f6);
}

.union-merge-options__item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  color: var(--text-primary);
}

.union-merge-options__item--check {
  cursor: pointer;
}

.union-merge-options__label {
  color: var(--text-secondary);
  white-space: nowrap;
}

.union-merge-options__select {
  font-size: 12px;
  padding: 2px 6px;
  border-radius: 4px;
  border: 1px solid var(--border-subtle);
}

.union-merge-options__dedupe-fields {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px 10px;
  width: 100%;
}

.union-merge-options__dedupe-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 12px;
  padding: 2px 8px;
  border-radius: 999px;
  border: 1px solid var(--border-subtle);
  background: var(--card-bg);
  cursor: pointer;
}

.union-merge-empty {
  padding: 20px 8px 12px;
  text-align: center;
}

.union-merge-empty__title {
  margin: 0 0 8px;
  font-size: 15px;
  font-weight: 600;
  color: #dc2626;
}

.union-merge-empty__desc {
  margin: 0 auto;
  max-width: 420px;
  font-size: 13px;
  line-height: 1.55;
  color: var(--text-secondary);
}

.union-merge-grid-wrap {
  overflow-x: auto;
  overflow-y: visible;
  padding-bottom: 8px;
  border: 1px solid var(--border-subtle);
  border-radius: 8px;
  background: var(--bg-color);
}

.union-merge-grid {
  border-collapse: separate;
  border-spacing: 0;
  min-width: max-content;
}

.union-merge-grid__row-label {
  position: sticky;
  left: 0;
  z-index: 2;
  width: 148px;
  min-width: 148px;
  padding: 8px 10px;
  text-align: left;
  font-weight: 600;
  font-size: 12px;
  vertical-align: middle;
  background: var(--card-bg);
  border-right: 1px solid var(--border-subtle);
  border-bottom: 1px solid var(--border-subtle);
  box-shadow: 2px 0 6px rgba(15, 23, 42, 0.04);
}

.union-merge-grid__row-label-inner {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 4px 0 4px 8px;
  border-radius: 4px;
}

.union-merge-grid__row-label-inner--result {
  border-left: 3px solid #ec4899;
  color: #9d174d;
}

.union-merge-grid__row-label-inner--branch {
  border-left: 3px solid #3b82f6;
  color: #1e40af;
}

.union-merge-grid__row--result .union-merge-grid__row-label {
  background: color-mix(in srgb, #fce7f3 35%, var(--card-bg));
}

.union-merge-grid__cell {
  padding: 6px 8px;
  vertical-align: middle;
  border-right: 1px solid var(--border-subtle);
  border-bottom: 1px solid var(--border-subtle);
  min-width: 140px;
  max-width: 220px;
  background: var(--card-bg);
}

.union-merge-grid__cell--header {
  background: color-mix(in srgb, #fce7f3 25%, var(--card-bg));
}

.union-merge-grid__cell--add {
  min-width: 48px;
  max-width: 48px;
  text-align: center;
  vertical-align: middle;
  background: var(--card-bg);
}

.union-merge-grid__cell--pad {
  border-right: none;
  background: transparent;
}

.union-merge-grid__cell--field-cell {
  padding: 0;
  vertical-align: stretch;
  min-width: 150px;
  max-width: none;
}

.union-field-cell {
  position: relative;
  box-sizing: border-box;
  min-height: 40px;
  min-width: 150px;
  padding: 0 28px 0 10px;
  display: flex;
  align-items: center;
  gap: 6px;
  background: #fff;
  border-right: 1px solid #eef1f5;
  border-bottom: 1px solid #eef1f5;
  cursor: pointer;
}

.union-field-cell:hover {
  background: #f8fafc;
}

.union-field-cell.empty .union-field-cell__name {
  color: #b5bdc9;
}

.union-field-cell.empty:not(.union-field-cell--result) {
  background: #fafafa;
}

.union-field-cell--result.union-field-cell.empty .union-field-cell__name {
  color: #b5bdc9;
}

.union-field-cell--editing {
  cursor: default;
  padding-right: 10px;
  gap: 8px;
}

.union-field-cell--editing:hover {
  background: #fff;
}

.union-field-cell__input {
  flex: 1;
  min-width: 0;
  height: 28px;
  padding: 0 8px;
  font-size: 12px;
  border: 1px solid var(--border-color, #e2e8f0);
  border-radius: 6px;
  background: #fff;
}

.union-field-cell__name {
  flex: 1;
  min-width: 0;
  font-size: 13px;
  color: var(--text-primary, #0f172a);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.union-field-cell__drag {
  position: absolute;
  left: 4px;
  top: 50%;
  transform: translateY(-50%);
  width: 14px;
  font-size: 10px;
  line-height: 1;
  color: #94a3b8;
  cursor: grab;
  user-select: none;
  letter-spacing: -2px;
}

.union-field-cell__drag:active {
  cursor: grabbing;
}

.union-field-cell--dragging {
  opacity: 0.55;
}

.union-merge-grid__cell--drag-target {
  outline: 1px dashed var(--primary-color, #6366f1);
  outline-offset: -2px;
}

.union-field-cell--result .union-field-cell__name {
  padding-left: 16px;
}

.union-field-cell__order {
  position: absolute;
  right: 30px;
  top: 50%;
  transform: translateY(-50%);
  display: none;
  gap: 2px;
}

.union-field-cell__order-btn {
  width: 18px;
  height: 18px;
  padding: 0;
  border: none;
  background: transparent;
  font-size: 11px;
  line-height: 1;
  color: #64748b;
  cursor: pointer;
  border-radius: 3px;
}

.union-field-cell__order-btn:disabled {
  opacity: 0.35;
  cursor: not-allowed;
}

.union-field-cell__order-btn:hover:not(:disabled) {
  color: var(--primary-color, #6366f1);
  background: color-mix(in srgb, var(--primary-color, #6366f1) 12%, transparent);
}

.union-field-cell:hover .union-field-cell__order {
  display: inline-flex;
}

.union-field-cell__delete {
  position: absolute;
  right: 6px;
  top: 50%;
  transform: translateY(-50%);
  display: none;
  width: 22px;
  height: 22px;
  padding: 0;
  align-items: center;
  justify-content: center;
  border: none;
  background: transparent;
  font-size: 12px;
  line-height: 1;
  color: #94a3b8;
  cursor: pointer;
  border-radius: 4px;
}

.union-field-cell:hover .union-field-cell__delete {
  display: inline-flex;
}

.union-field-cell__delete:hover {
  color: #ef4444;
  background: rgba(239, 68, 68, 0.08);
}

.union-ft-badge {
  width: 28px;
  height: 20px;
  flex-shrink: 0;
  border-radius: 4px;
  background: #f3f6fa;
  color: #8a94a6;
  font-size: 10px;
  font-weight: 600;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  user-select: none;
}

.union-ft-badge[data-kind='calendar'] {
  font-size: 9px;
}

.union-picker-backdrop {
  position: fixed;
  inset: 0;
  z-index: 12040;
  background: transparent;
}

.union-picker-panel {
  box-sizing: border-box;
  overflow-x: hidden;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding: 4px;
  margin: 0;
  list-style: none;
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  box-shadow: 0 10px 40px rgba(15, 23, 42, 0.14);
  display: flex;
  flex-direction: column;
  gap: 2px;
  -webkit-overflow-scrolling: touch;
}

.union-picker-panel--above {
  box-shadow: 0 -8px 32px rgba(15, 23, 42, 0.12);
}

.union-picker-item {
  display: block;
  width: 100%;
  text-align: left;
  padding: 8px 10px;
  font-size: 13px;
  color: #0f172a;
  border: none;
  border-radius: 6px;
  background: transparent;
  cursor: pointer;
}

.union-picker-item:hover {
  background: #f1f5f9;
}

.union-picker-item--muted {
  color: #94a3b8;
}

.union-merge-add-col {
  width: 32px;
  height: 32px;
  padding: 0;
  font-size: 20px;
  line-height: 1;
  color: var(--primary-color);
  background: color-mix(in srgb, var(--primary-color) 10%, transparent);
  border: 1px dashed var(--primary-color);
  border-radius: 8px;
  cursor: pointer;
}

.union-merge-add-col:hover {
  background: color-mix(in srgb, var(--primary-color) 18%, transparent);
}

.inspector__error {
  margin: 0;
  font-size: 13px;
  color: #dc2626;
}

.inspector__empty {
  padding: 24px 8px;
  text-align: center;
}

.inspector-table-wrap {
  /* 数据表格滚动容器：横向滚动发生在此层，不撑开整页 */
  flex: 1;
  min-height: 0;
  min-width: 0;
  border: 1px solid var(--border-subtle);
  border-radius: 8px;
  overflow: auto;
  -webkit-overflow-scrolling: touch;
}

.inspector-table {
  border-collapse: collapse;
  font-size: 12px;
  table-layout: auto;
}

/* 普通预览表：按列宽展开，由外层 wrapper 滚动 */
.inspector-table:not(.inspector-table--union) {
  min-width: max-content;
  width: max-content;
}

.inspector-table:not(.inspector-table--union) th,
.inspector-table:not(.inspector-table--union) td {
  min-width: 160px;
  padding: 8px 10px;
  border-bottom: 1px solid var(--border-subtle);
  vertical-align: top;
  white-space: nowrap;
}

.inspector-table:not(.inspector-table--union) th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #f8fafc;
  font-weight: 600;
  text-align: left;
}

.inspector-merge {
  flex: 1;
  min-height: 0;
  min-width: 0;
  width: 100%;
  max-width: 100%;
  display: flex;
  flex-direction: row;
  align-items: stretch;
  gap: 12px;
  overflow: hidden;
}

/* 与需求文档「preview-layout」对应：左字段面板 + 右表格滚动区 */
.inspector-merge.preview-layout {
  min-width: 0;
}

/* 合并/清洗/分组等仅右侧预览：纵向堆叠，避免 flex 行布局压扁 */
.inspector-merge.inspector-merge--union-preview {
  flex-direction: column;
}

.inspector-merge.inspector-merge--union-preview .inspector-merge__right {
  flex: 1;
  min-width: 0;
  min-height: 0;
}

.inspector-merge__right--stack {
  flex: 1;
  flex-direction: column;
  align-items: stretch;
  gap: 10px;
}

.inspector-table-wrap--union {
  width: 100%;
  min-height: 180px;
}

.inspector-table--union {
  width: max-content;
  min-width: 100%;
}

.inspector-table--union th,
.inspector-table--union td {
  min-width: 100px;
  padding: 8px 12px;
  white-space: nowrap;
}

.inspector-table--union th {
  position: sticky;
  top: 0;
  z-index: 1;
  background: var(--card-bg, #f8fafc);
  font-weight: 600;
  border-bottom: 1px solid var(--border-subtle);
}

.inspector-table--union td {
  border-bottom: 1px solid var(--border-subtle);
}

.inspector-merge__left {
  flex: 0 0 220px;
  width: 220px;
  min-width: 220px;
  max-width: 220px;
  min-height: 0;
  overflow-x: hidden;
  overflow-y: auto;
  border: 1px solid var(--border-subtle);
  border-radius: 8px;
  padding: 10px;
  display: flex;
  flex-direction: column;
}

.preview-fields-panel {
  position: relative;
  z-index: 5;
}

.inspector-merge__right {
  flex: 1;
  min-width: 0;
  min-height: 0;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  overflow: hidden;
}

.inspector-merge__source {
  margin: 0;
  font-size: 14px;
  font-weight: 600;
  color: var(--text-primary);
}

.inspector-merge__source-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.inspector-link-btn {
  border: 0;
  background: transparent;
  color: var(--primary-color);
  font-size: 13px;
  cursor: pointer;
  padding: 0;
}

.inspector-link-btn:hover {
  text-decoration: underline;
}

.inspector-merge__count {
  margin: 6px 0 8px;
  font-size: 12px;
  color: var(--text-secondary);
}

.inspector-merge__toolbar {
  display: flex;
  gap: 6px;
  margin-bottom: 8px;
}

.inspector-mini-btn {
  height: 28px;
  padding: 0 10px;
  font-size: 12px;
}

.inspector-field-list {
  list-style: none;
  margin: 0;
  padding: 0;
  overflow: auto;
  min-height: 0;
}

.inspector-field-group-title {
  margin: 10px 0 6px;
  font-size: 11px;
  font-weight: 600;
  color: #64748b;
  list-style: none;
}

.inspector-field-group-title:first-child {
  margin-top: 0;
}

.inspector-field-item + .inspector-field-item {
  margin-top: 6px;
}

.inspector-field-check {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
  color: var(--text-primary);
}

.inspector-aggregate-wrap {
  flex: 1;
  min-height: 0;
  margin-bottom: 10px;
  overflow: hidden;
}

.inspector-join-wrap {
  position: relative;
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
  margin-bottom: 10px;
}

.inspector-join-wrap__body {
  flex: 1;
  min-height: 180px;
  display: block;
  border: 1px solid var(--border-subtle);
  border-radius: 8px;
  overflow: auto;
  background: #fff;
}

/** 左配置 + 右固定宽度示例说明 */
.inspector-join-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 520px;
  gap: 16px;
  padding: 16px 18px;
  align-items: start;
}

.inspector-join-example {
  min-width: 0;
}

.inspector-join-placeholder {
  padding: 20px 18px;
}

@media (max-width: 1100px) {
  .inspector-join-layout {
    grid-template-columns: 1fr;
  }
  .inspector-join-example {
    max-width: none;
  }
}

.inspector-join-preview-hint {
  margin: 0 0 10px;
  padding: 8px 10px;
  font-size: 12px;
  line-height: 1.5;
  color: var(--text-secondary);
  background: color-mix(in srgb, var(--primary-color, #3b82f6) 6%, var(--card-bg, #fff));
  border-radius: 6px;
  border: 1px solid var(--border-subtle);
}

/** 页签行：出线不足等提示，改为紧凑图标 + 点击展开 */
.inspector-tab-warn-fab {
  position: relative;
  align-self: center;
  margin: 0 0 6px 8px;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
  z-index: 3;
}

/** 关联 / 合并：右上角校验错误图标 + 下拉详情（不再使用底部绝对定位条，避免遮挡编辑区） */
.inspector-err-fab {
  position: absolute;
  top: 8px;
  right: 10px;
  z-index: 6;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 6px;
  pointer-events: none;
}

.inspector-err-fab > * {
  pointer-events: auto;
}

.inspector-err-fab--merge {
  top: 6px;
  right: 8px;
}

.inspector-err-fab__btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  min-height: 28px;
  padding: 0 10px;
  border-radius: 999px;
  border: 1px solid #fecaca;
  background: #fff1f2;
  color: #b91c1c;
  cursor: pointer;
  font-size: 12px;
  font-weight: 600;
  box-shadow: 0 1px 3px rgba(220, 38, 38, 0.12);
}

.inspector-err-fab__btn--compact {
  min-width: 28px;
  width: 28px;
  height: 28px;
  padding: 0;
}

.inspector-err-fab__btn:hover {
  background: #ffe4e6;
  border-color: #f87171;
}

.inspector-err-fab__glyph {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
  border-radius: 999px;
  border: 1px solid #f87171;
  font-size: 11px;
  font-weight: 800;
  line-height: 1;
}

.inspector-err-fab__badge {
  font-size: 11px;
  font-weight: 700;
}

.inspector-err-fab__panel {
  min-width: 200px;
  max-width: min(320px, 90vw);
  border: 1px solid #fecaca;
  border-radius: 8px;
  background: #fff7f7;
  box-shadow: 0 8px 24px rgba(15, 23, 42, 0.12);
}

.inspector-err-fab__panel--solo {
  padding: 8px 12px;
}

.inspector-err-fab__panel--tabs {
  position: absolute;
  right: 0;
  top: 100%;
  margin-top: 4px;
}

.inspector-err-fab__solo {
  margin: 0;
  font-size: 12px;
  font-weight: 500;
  color: #991b1b;
  line-height: 1.45;
}

.inspector-err-fab__list {
  margin: 0;
  padding: 8px 10px 10px;
  list-style: none;
}

.inspector-err-fab__item {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  font-size: 12px;
  color: #991b1b;
  line-height: 1.45;
}

.inspector-err-fab__item + .inspector-err-fab__item {
  margin-top: 6px;
}

.inspector-err-fab__ico {
  flex-shrink: 0;
  width: 16px;
  height: 16px;
  margin-top: 1px;
  border-radius: 999px;
  border: 1px solid #f87171;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 10px;
  font-weight: 700;
  color: #dc2626;
  background: #fff;
}

.inspector-table th,
.inspector-table td {
  padding: 8px 10px;
  border-bottom: 1px solid var(--border-subtle);
  text-align: left;
  white-space: nowrap;
}

.inspector-table thead th {
  position: sticky;
  top: 0;
  background: #f8fafc;
  z-index: 1;
}
</style>

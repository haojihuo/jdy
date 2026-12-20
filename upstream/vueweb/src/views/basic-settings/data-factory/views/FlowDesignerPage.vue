<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, useTemplateRef, watch } from 'vue';
import { useFlowDesignerStore } from '../stores/flowDesigner';
import type { FlowNode, FlowNodeType } from '../types/flow';
import { isSupportedFlowNodeType, unsupportedFlowNodeMessage } from '../types/flow';
import {
  AGGREGATE_FUNCS,
  type AggregateGroupField,
  type AggregateMetricField,
} from '../types/flowAggregate';
import JoinConfigPanel from '../components/data-factory/join/JoinConfigPanel.vue';
import UnionMergePanel from '../components/data-factory/union/UnionMergePanel.vue';
import UnionPreviewPanel from '../components/data-factory/union/UnionPreviewPanel.vue';
import MultiJoinConfigPanel from '../components/data-factory/multi-join/MultiJoinConfigPanel.vue';
import MultiJoinMeasureDialog from '../components/data-factory/multi-join/MultiJoinMeasureDialog.vue';
import type {
  MultiJoinSourceRow,
  MultiJoinUiLabels,
} from '../components/data-factory/multi-join/MultiJoinConfigPanel.vue';
import type { MultiJoinMeasureDialogLabels } from '../components/data-factory/multi-join/MultiJoinMeasureDialog.vue';
import JoinExamplePanel from '../components/data-factory/join/JoinExamplePanel.vue';
import SourceSelectModal from '../components/SourceSelectModal.vue';
import DesignerTopbar from '../components/designer/shell/DesignerTopbar.vue';
import DesignerPalette from '../components/designer/shell/DesignerPalette.vue';
import DesignerCanvas from '../components/designer/shell/DesignerCanvas.vue';
import DesignerInspectorShell from '../components/designer/shell/DesignerInspectorShell.vue';
import FlatDataPreviewTable from '../components/data-factory/preview/FlatDataPreviewTable.vue';
import AggregateConfigForm from '../components/designer/config/AggregateConfigForm.vue';
import CleanNodeConfigForm from '../components/designer/config/CleanNodeConfigForm.vue';
import type { CleanNodeConfig } from '../types/cleanNode';
import { http } from '../api/http';
import { useDesignerAppId } from '../composables/useDesignerAppId';
import { useDesignerTitle } from '../composables/useDesignerTitle';
import { useDesignerCanvas } from '../composables/useDesignerCanvas';
import { useDesignerInspectorChrome } from '../composables/useDesignerInspectorChrome';
import { useDesignerPersist } from '../composables/useDesignerPersist';
// jdy2-audit: Z-110 Z-174 import
import Jdy2DesktopOnly from '@/components/jdy2-ui/jdy2-desktop-only.vue';
import { useJdy2UnsavedGuard } from '@/components/jdy2-ui/use-unsaved-guard';
import { isColumnSettingNodeType } from '../utils/columnSettingNodeType';
import {
  type MultiJoinDimension,
  type MultiJoinMeasure,
  type MultiJoinStrategy,
  addMultiJoinDimension,
  collectMultiJoinConfigErrors,
  isMultiJoinClientConfigValid,
  measureExpressionForEditor,
  multiJoinWarnings,
  padMultiJoinBranchFields,
  parseMultiJoinConfig,
  serializeMultiJoinConfig,
} from '../utils/multiJoinNodeConfig';
import {
  buildMultiJoinPreview,
  collectMultiJoinFormulaReferenceErrors,
} from '../utils/multiJoinPreview';
import { buildAggregatePreview } from '../utils/aggregatePreview';
import {
  buildCleanPreviewShape,
  collectCleanFormulaReferenceErrors,
  normalizeCleanConfig,
} from '../utils/cleanNodePreview';
import {
  FormulaReferenceError,
  OUTPUT_VISIBLE_NONE_MATCHED_MESSAGE,
  hydrateVisiblePreviewColumns,
  normalizeOutputVisibleFieldsForSave,
  remapPreviewColumnToken,
  remapPreviewColumnTokens,
} from '../utils/previewColumnTokens';
import {
  buildSelectedFieldsFromUpstreamOutput,
  defaultCleanConfigFromUpstreamShape,
  mergeSelectedFieldsFromUpstream,
  upstreamFormulaFieldNames,
} from '../utils/columnSettingOutput';
import {
  FILTER_PUBLISH_ALLOWED_OPS,
  collectFilterTreeValidationErrors,
  collectInvalidFilterOperators,
} from '../utils/filterTree';
import { buildFieldSchemasFromPreview } from '../utils/cleanUpstreamFieldSchema';
import FilterConfigPanel from '../components/data-factory/filter/FilterConfigPanel.vue';
import DedupeConfigPanel from '../components/data-factory/dedupe/DedupeConfigPanel.vue';
import {
  type RowFilterConfig,
  applyRowFilterPreview,
  collectRowFilterValidationErrors,
  readRowFilterConfig,
  remapRowFilterConditions,
} from '../utils/rowFilterPreview';
import {
  type DedupeConfig,
  applyDedupePreview,
  collectDedupeValidationErrors,
  readDedupeConfig,
} from '../utils/dedupePreview';
import { inputSelectFieldCodesFingerprint } from '../utils/inputNodeOutputFields';
import {
  type PreviewShape,
  attachPreviewLabels,
  buildDfJoinPreview,
  columnLabelList,
  displayColumnLabel,
  emptyPreviewShape,
  labelsForAggregateOutput,
  labelsForCleanOutput,
  labelsForUnionOutput,
  labelsFromFieldMeta,
  mergeJoinPreviewLabels,
  mergeShapeLabelMaps,
} from '../utils/previewShape';
import { withPreviewVisit } from '../utils/previewVisit';
import {
  type InputSourceFieldItem,
  buildInputFieldsForInspector,
  normalizeApiFieldRow,
} from '../utils/inputSourceFields';
import {
  type JoinSourcePreviewEntry,
  buildInputSourcePreviewDisplay,
  parseDataSourcePreviewPayload,
} from '../utils/previewSubtableJoin';
import { getDefaultNodeName } from '../utils/nodeDefaultNames';
import {
  type UnionBranchUpstreamMeta,
  type UnionEmptyFillMode,
  type UnionPostProcessOptions,
  type UnionResultField,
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
  syncUnionSchemaFromBranches,
  unionNormRowsFromSavedConfig,
  unionResultFieldTooltip,
  unionSchemaSignature,
} from '../utils/unionNodeConfig';

const store = useFlowDesignerStore();
const { resolveAppId } = useDesignerAppId();

/** 左侧 palette 是否展示「清洗」节点（临时隐藏入口；画布已有 filter 节点与保存逻辑不受影响） */
const PALETTE_SHOW_CLEAN_NODE = false;

const outputDatasetInputRef = useTemplateRef<HTMLInputElement>('outputDatasetInput');

const bottomTab = ref<'config' | 'fields'>('config');
const {
  canvasRef,
  placementNodeType,
  isPanning,
  viewportTransform,
  edgeLayerBox,
  persistedEdgeLines,
  transientEdgeLine,
  selectedEdgeId,
  hoveredEdgeId,
  dragLinkFromId,
  dragLinkToId,
  zoom,
  pan,
  MIN_ZOOM,
  MAX_ZOOM,
  RESTORED_VIEW_ZOOM_MAX,
  displayNodeTitle,
  nodeCanvasSubtitle,
  canNodeHaveTarget,
  canNodeHaveSource,
  canStartLink,
  startPan,
  onCanvasWheel,
  onCanvasDrop,
  onCanvasDragOver,
  onEdgeLineClick,
  startDragNode,
  onNodeClick,
  onNodeMouseEnter,
  onNodeMouseLeave,
  onDeleteNode,
  startLinkDrag,
  zoomIn,
  zoomOut,
  fitView,
  centerView,
  autoLayout,
  onDragStart,
  onPaletteNodeClick,
  hasOutputNode,
  sourceModalVisible,
  closeSourceModal,
  onConfirmSource,
  onChangeInputSource,
} = useDesignerCanvas({
  onSaveFlow: () => onSaveFlow(),
  onInputSourceConfirmed: (payload) => {
    void reloadBoundInputSource(payload.prevCode, payload.nextCode);
  },
});
const inspectorError = ref('');
const fieldsLoading = ref(false);
const previewLoading = ref(false);
const inputFields = ref<InputSourceFieldItem[]>([]);
const previewColumns = ref<string[]>([]);
const previewRows = ref<Array<Record<string, unknown>>>([]);
/** /fields 接口原始元数据（未与 preview 合并） */
const rawFieldsCache = ref<Record<string, InputSourceFieldItem[]>>({});
/** df_data_sources.source_type，供 mysql 扁平原表字段展示策略 */
const sourceTypeByCode = ref<Record<string, string>>({});
/** 检查器合并字段（fields + preview + layout），供勾选与下游 meta 共用 */
const inspectorFieldsCache = ref<Record<string, InputSourceFieldItem[]>>({});
const fieldsCache = ref<Record<string, InputSourceFieldItem[]>>({});
const previewCache = ref<Record<string, JoinSourcePreviewEntry>>({});
/** 清洗节点「数据预览」分页：默认每页 100 条 */
const cleanPreviewPage = ref(1);
const cleanPreviewPageSize = ref(100);
const selectedFieldCodes = ref<string[]>([]);
/** 底部配置/预览面板高度（可拖拽调节），默认略大于最小高度以符合「预览为主」的交互 */
const { inspectorHeight, startResizeInspector } = useDesignerInspectorChrome();

const selectedJoinIncomingCount = computed(() => {
  const selected = store.selectedNode;
  if (!selected || selected.type !== 'join') return 0;
  return store.edges.filter((e) => e.to === selected.id).length;
});

/** 关联节点出线数（进入下一环节） */
const selectedJoinOutgoingCount = computed(() => {
  const selected = store.selectedNode;
  if (!selected || selected.type !== 'join') return 0;
  return store.edges.filter((e) => e.from === selected.id).length;
});

/** 多表联查编辑态：须在选中节点 watch(immediate) 之前声明，供 hydrate 首次写入 */
const multiJoinStrategy = ref<MultiJoinStrategy>('full_dimension');
const multiJoinDimensions = ref<MultiJoinDimension[]>([]);
const multiJoinMeasures = ref<MultiJoinMeasure[]>([]);
const multiJoinFilterEmpty = ref(false);
const multiJoinMeasureDialogOpen = ref(false);
const multiJoinMeasureDialogMode = ref<'create' | 'edit'>('create');
const multiJoinMeasureEditing = ref<MultiJoinMeasure | null>(null);
/** Skip writing empty editor state back onto node.config while hydrating. */
let multiJoinSyncPaused = false;

const selectedUnionIncomingCount = computed(() => {
  const selected = store.selectedNode;
  if (!selected || selected.type !== 'union') return 0;
  return incomingEdgesToNodeSorted(selected.id).length;
});

const selectedUnionOutgoingCount = computed(() => {
  const selected = store.selectedNode;
  if (!selected || selected.type !== 'union') return 0;
  return store.edges.filter((e) => e.from === selected.id).length;
});

const unionIncomingFromKey = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return '';
  return incomingEdgesToNodeSorted(n.id)
    .map((e) => e.from)
    .join(',');
});

const unionPreviewReadinessKey = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return '';
  const codes = collectLeafDatasetCodes(n.id);
  return codes.map((c) => `${c}:${joinSourcePreviewMap.value[c]?.columns?.length ?? 0}`).join('|');
});

/** 关联 / 合并 / 页签提示：右上角图标展开错误详情，避免遮挡操作区 */
const joinErrorsFabOpen = ref(false);
const unionErrorsFabOpen = ref(false);
const inspectorTabUnionOutgoingOpen = ref(false);
/** 最近一次流程校验：节点 id → 该节点错误文案（不写入 node.config） */
const flowValidationErrorsByNodeId = ref<Record<string, string[]>>({});
const nodeValidationFabOpen = ref(false);
const selectedNodeValidationErrors = computed(() => {
  const id = store.selectedNodeId;
  if (!id) return [];
  return flowValidationErrorsByNodeId.value[id] ?? [];
});
/** 画布侧可选左/内/右；旧数据 full 在加载时映射为 inner 以便与三档 UI 一致 */
const joinType = ref<'inner' | 'left' | 'right'>('inner');
/** code 与预览行键一致（CUBE 为 field_code；文件/库为 field_name） */
const joinSourceFieldsMap = ref<
  Record<string, Array<{ code: string; name: string; fieldCode: string; type: string }>>
>({});
const joinSourcePreviewMap = ref<Record<string, JoinSourcePreviewEntry>>({});
function clearFlowEditorCaches(): void {
  rawFieldsCache.value = {};
  sourceTypeByCode.value = {};
  inspectorFieldsCache.value = {};
  fieldsCache.value = {};
  previewCache.value = {};
  joinSourcePreviewMap.value = {};
  joinSourceFieldsMap.value = {};
  flowValidationErrorsByNodeId.value = {};
  nodeValidationFabOpen.value = false;
}

function forgetSourceCaches(sourceCode: string): void {
  const code = sourceCode.trim();
  if (!code) return;
  delete rawFieldsCache.value[code];
  delete sourceTypeByCode.value[code];
  delete inspectorFieldsCache.value[code];
  delete fieldsCache.value[code];
  delete previewCache.value[code];
  delete joinSourcePreviewMap.value[code];
  delete joinSourceFieldsMap.value[code];
}
const joinVisibleFieldCodes = ref<string[]>([]);
const outputVisibleFieldCodes = ref<string[]>([]);
/** 合并结果列（并集顺序）；source 映射在 unionBranchFieldMaps[branchIndex][key] */
const unionResultFields = ref<UnionResultField[]>([]);
const unionBranchFieldMaps = ref<Record<string, string>[]>([]);
const unionEmptyFill = ref<UnionEmptyFillMode>('null');
const unionDedupeEnabled = ref(false);
const unionDedupeFieldKeys = ref<string[]>([]);
/** 上次已同步的上游列签名，避免重复写回 config */
const unionLastSyncedSchemaSig = ref('');
/** 合并结果列拖拽排序 */
const unionColumnDragId = ref<string | null>(null);
/** 合并结果列名编辑前快照（按列 id），blur 时迁移各分支 field_map 的键，避免与 v-model 不同步 */
const unionResultKeySnapshotById = ref<Record<string, string>>({});
/** 合并结果列：点击后进入列名编辑态（仅一列） */
const unionResultEditingId = ref<string | null>(null);
/** 分支字段映射：点击单元格后弹出的选择器（固定定位，可向上翻转避免被裁切） */
type UnionBranchPickerState = {
  rfId: string;
  branchIndex: number;
  left: number;
  top: number;
  width: number;
  maxHeight: number;
  placement: 'below' | 'above';
};
const unionBranchPicker = ref<UnionBranchPickerState | null>(null);

const UNION_PICKER_GAP = 6;
const UNION_PICKER_MAX_H = 320;
const UNION_PICKER_MIN_H = 140;

watch(unionBranchPicker, (v, _old, onCleanup) => {
  if (!v) return;
  const onKey = (e: KeyboardEvent): void => {
    if (e.key === 'Escape') {
      unionBranchPicker.value = null;
    }
  };
  window.addEventListener('keydown', onKey, true);
  onCleanup(() => window.removeEventListener('keydown', onKey, true));
});

watch(bottomTab, () => {
  closeUnionBranchPicker();
  unionResultEditingId.value = null;
});

const joinConditionRows = ref<
  Array<{
    id: string;
    leftField: string;
    rightField: string;
  }>
>([]);

const joinIncomingNodeNames = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'join') return { left: '-', right: '-' };
  const inc = incomingEdgesToNodeSorted(n.id);
  const leftNode = store.nodes.find((x) => x.id === inc[0]?.from);
  const rightNode = store.nodes.find((x) => x.id === inc[1]?.from);
  return {
    left: leftNode?.name ?? '-',
    right: rightNode?.name ?? '-',
  };
});

/** 关联入线两侧直接上游节点 id（与落库边排序一致） */
const joinIncomingUpstreamNodeIds = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'join') return { left: '', right: '' };
  return getJoinIncomingUpstreamNodeIds(n.id);
});

const joinIncomingSourceCodes = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'join') return { left: '', right: '' };
  return getJoinIncomingSourceCodesByNodeId(n.id);
});

/** 驱动关联字段下拉：上游 preview 就绪后刷新列选项 */
const joinUpstreamPreviewKey = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'join') return '';
  const inc = incomingEdgesToNodeSorted(n.id);
  const codes = new Set<string>();
  for (const e of inc) {
    for (const c of collectLeafDatasetCodes(e.from)) {
      if (c) codes.add(c);
    }
  }
  const shapeSig = inc
    .map((e) => {
      const shape = buildUpstreamPreviewShape(e.from, new Set());
      return `${e.from}:${shape.columns.join(',')}`;
    })
    .join('|');
  const mapSig = [...codes]
    .map((c) => `${c}:${joinSourcePreviewMap.value[c]?.columns?.length ?? 0}`)
    .join(';');
  return `${shapeSig}::${mapSig}`;
});

const joinLeftFieldOptions = computed(() => {
  void joinUpstreamPreviewKey.value;
  const { left: leftNodeId } = joinIncomingUpstreamNodeIds.value;
  if (!leftNodeId) return [];
  const shape = buildUpstreamPreviewShape(leftNodeId, new Set());
  const ds = getJoinIncomingSourceCodesByNodeId(store.selectedNode?.id ?? '').left;
  return fieldOptionsFromPreviewColumns(shape.columns, ds, shape.labels);
});

const joinRightFieldOptions = computed(() => {
  void joinUpstreamPreviewKey.value;
  const { right: rightNodeId } = joinIncomingUpstreamNodeIds.value;
  if (!rightNodeId) return [];
  const shape = buildUpstreamPreviewShape(rightNodeId, new Set());
  const ds = getJoinIncomingSourceCodesByNodeId(store.selectedNode?.id ?? '').right;
  return fieldOptionsFromPreviewColumns(shape.columns, ds, shape.labels);
});

const joinAvailableColumns = computed(() => {
  void joinUpstreamPreviewKey.value;
  const { left: leftNodeId, right: rightNodeId } = joinIncomingUpstreamNodeIds.value;
  const leftCols = leftNodeId ? buildUpstreamPreviewShape(leftNodeId, new Set()).columns : [];
  const rightCols = rightNodeId ? buildUpstreamPreviewShape(rightNodeId, new Set()).columns : [];
  return mergeJoinPreviewColumnNames(leftCols, rightCols);
});

const joinPreviewLabels = computed(() => {
  void joinUpstreamPreviewKey.value;
  const { left: leftNodeId, right: rightNodeId } = joinIncomingUpstreamNodeIds.value;
  const leftShape = leftNodeId
    ? buildUpstreamPreviewShape(leftNodeId, new Set())
    : emptyPreviewShape();
  const rightShape = rightNodeId
    ? buildUpstreamPreviewShape(rightNodeId, new Set())
    : emptyPreviewShape();
  return mergeJoinPreviewLabels(
    leftShape.columns,
    rightShape.columns,
    leftShape.labels,
    rightShape.labels,
  );
});

function joinColumnLabel(col: string): string {
  return displayColumnLabel(col, joinPreviewLabels.value);
}

const joinPreviewVisibleColumns = computed(() => {
  if (!joinAvailableColumns.value.length) return [];
  const picked = new Set(joinVisibleFieldCodes.value);
  return joinAvailableColumns.value.filter((c) => picked.has(c));
});

function setJoinType(t: 'inner' | 'left' | 'right'): void {
  joinType.value = t;
  syncJoinConditionsToNode();
}

function getJoinIncomingUpstreamNodeIds(joinNodeId: string): { left: string; right: string } {
  const inc = incomingEdgesToNodeSorted(joinNodeId);
  return { left: inc[0]?.from ?? '', right: inc[1]?.from ?? '' };
}

/** 关联左右侧用于拉取数据源 preview/fields 的叶子 source_code（处理节点无 datasetCode） */
function getJoinIncomingSourceCodesByNodeId(joinNodeId: string): { left: string; right: string } {
  const { left, right } = getJoinIncomingUpstreamNodeIds(joinNodeId);
  const leftCodes = left ? collectLeafDatasetCodes(left) : [];
  const rightCodes = right ? collectLeafDatasetCodes(right) : [];
  return { left: leftCodes[0] ?? '', right: rightCodes[0] ?? '' };
}

/** 与落库边顺序一致：按 from 节点 id 排序，便于合并分支下标稳定 */
function incomingEdgesToNodeSorted(nodeId: string): Array<{ from: string; to: string }> {
  return store.edges
    .filter((e) => e.to === nodeId)
    .sort((a, b) => (a.from < b.from ? -1 : a.from > b.from ? 1 : 0));
}

/** 收集节点子图内所有输入数据源的 source_code（用于拉取 preview） */
function collectLeafDatasetCodes(nodeId: string, visited: Set<string> = new Set()): string[] {
  if (visited.has(nodeId)) return [];
  visited.add(nodeId);
  const n = store.nodes.find((x) => x.id === nodeId);
  if (!n) return [];
  if (n.type === 'input') {
    const code = typeof n.config?.datasetCode === 'string' ? n.config.datasetCode : '';
    return code ? [code] : [];
  }
  if (n.type === 'join' || n.type === 'union' || n.type === 'multi_join') {
    const inc = incomingEdgesToNodeSorted(n.id);
    const acc: string[] = [];
    for (const e of inc) {
      acc.push(...collectLeafDatasetCodes(e.from, visited));
    }
    return [...new Set(acc)];
  }
  if (n.type === 'aggregate') {
    const inc = incomingEdgesToNodeSorted(n.id);
    if (inc[0]) {
      return collectLeafDatasetCodes(inc[0].from, visited);
    }
    return [];
  }
  if (isColumnSettingNodeType(n.type) || n.type === 'row_filter' || n.type === 'dedupe') {
    const inc = incomingEdgesToNodeSorted(n.id);
    if (inc[0]) {
      return collectLeafDatasetCodes(inc[0].from, visited);
    }
    return [];
  }
  return [];
}

/** 从任意上游节点解析需拉取 /api/.../preview 的数据源 source_code 列表 */
function collectPreviewSourceCodesFromUpstreamNode(upNode: FlowNode | undefined): string[] {
  if (!upNode) return [];
  if (upNode.type === 'input') {
    const code = typeof upNode.config?.datasetCode === 'string' ? upNode.config.datasetCode : '';
    return code ? [code] : [];
  }
  if (upNode.type === 'join' || upNode.type === 'union' || upNode.type === 'multi_join') {
    return collectLeafDatasetCodes(upNode.id);
  }
  if (upNode.type === 'aggregate') {
    return collectLeafDatasetCodes(upNode.id);
  }
  if (isColumnSettingNodeType(upNode.type)) {
    return collectLeafDatasetCodes(upNode.id);
  }
  if (upNode.type === 'row_filter' || upNode.type === 'dedupe') {
    return collectLeafDatasetCodes(upNode.id);
  }
  return [];
}

async function fetchDataSourcePreviewEntry(
  sourceCode: string,
  appId: number,
): Promise<JoinSourcePreviewEntry> {
  try {
    const resp = await http.get(`/api/v1/data-sources/${encodeURIComponent(sourceCode)}/preview`, {
      params: { app_id: appId },
    });
    return parseDataSourcePreviewPayload(resp?.data?.data, normalizePreviewRows);
  } catch {
    return { columns: [], rows: [] };
  }
}

async function ensureSourcePreviewEntry(sourceCode: string, appId: number): Promise<void> {
  await ensureSourceFieldsMeta(sourceCode, appId);
  const prev = joinSourcePreviewMap.value[sourceCode];
  if (!shouldRefetchJoinSourcePreview(prev)) return;
  const entry = await fetchDataSourcePreviewEntry(sourceCode, appId);
  joinSourcePreviewMap.value[sourceCode] = entry;
  previewCache.value[sourceCode] = entry;
  syncInspectorFieldsForSource(sourceCode);
}

function cacheSourceTypeFromFieldsPayload(sourceCode: string, payload: unknown): void {
  const data = payload as { source_type?: unknown; sourceType?: unknown } | null | undefined;
  const t = String(data?.source_type ?? data?.sourceType ?? '').trim();
  if (t !== '') {
    sourceTypeByCode.value[sourceCode] = t;
  }
}

function syncInspectorFieldsForSource(sourceCode: string): void {
  const raw = rawFieldsCache.value[sourceCode] ?? [];
  const entry = joinSourcePreviewMap.value[sourceCode];
  let items: InputSourceFieldItem[] = raw;
  if (entry?.columns?.length) {
    items = buildInputFieldsForInspector(
      raw,
      entry.columns,
      entry.rows_before_expand ?? entry.rows,
      entry.preview_layout,
      { sourceType: sourceTypeByCode.value[sourceCode] ?? null },
    );
  }
  inspectorFieldsCache.value[sourceCode] = items;
  fieldsCache.value[sourceCode] = items;
  joinSourceFieldsMap.value[sourceCode] = items.map((f) => ({
    code: f.field_code,
    name: f.field_name,
    fieldCode: f.field_code,
    type: f.field_type,
  }));
}

/** 输入节点：合并 fields + preview 后回显勾选（保留 hydrateInputSelectedFieldCodes 语义） */
function refreshInputInspectorFields(sourceCode: string): void {
  syncInspectorFieldsForSource(sourceCode);
  if (selectedInputSourceCode.value !== sourceCode) return;
  const items = inspectorFieldsCache.value[sourceCode] ?? [];
  inputFields.value = items;
  hydrateInputSelectedFieldCodes(items.map((f) => f.field_code));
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
    return;
  }
  const appId = resolveAppId();
  let needCodes: string[] = [];
  if (targetNode.type === 'output') {
    const inEdge = store.edges.find((e) => e.to === targetNode.id);
    const up = inEdge ? store.nodes.find((n) => n.id === inEdge.from) : undefined;
    needCodes = collectPreviewSourceCodesFromUpstreamNode(up);
  } else if (
    isColumnSettingNodeType(targetNode.type) ||
    targetNode.type === 'row_filter' ||
    targetNode.type === 'dedupe'
  ) {
    const inc = incomingEdgesToNodeSorted(targetNode.id);
    const up = inc[0] ? store.nodes.find((n) => n.id === inc[0].from) : undefined;
    needCodes = collectPreviewSourceCodesFromUpstreamNode(up);
    needCodes = [...new Set(needCodes)].filter(Boolean);
  } else {
    for (const e of incomingEdgesToNodeSorted(targetNode.id)) {
      const up = store.nodes.find((n) => n.id === e.from);
      needCodes.push(...collectPreviewSourceCodesFromUpstreamNode(up));
    }
    needCodes = [...new Set(needCodes)].filter(Boolean);
  }
  for (const sourceCode of needCodes) {
    await ensureSourcePreviewEntry(sourceCode, appId);
  }
}

async function ensureSourceFieldsMeta(
  sourceCode: string,
  appId: number,
  force = false,
): Promise<void> {
  if (!force && rawFieldsCache.value[sourceCode]?.length) {
    syncInspectorFieldsForSource(sourceCode);
    return;
  }
  try {
    const resp = await http.get(`/api/v1/data-sources/${encodeURIComponent(sourceCode)}/fields`, {
      params: { app_id: appId },
    });
    cacheSourceTypeFromFieldsPayload(sourceCode, resp?.data?.data);
    const fields = (Array.isArray(resp?.data?.data?.fields) ? resp.data.data.fields : [])
      .map((row: unknown) => normalizeApiFieldRow(row))
      .filter((x: InputSourceFieldItem | null): x is InputSourceFieldItem => x !== null);
    rawFieldsCache.value[sourceCode] = fields;
    syncInspectorFieldsForSource(sourceCode);
  } catch {
    rawFieldsCache.value[sourceCode] = [];
    inspectorFieldsCache.value[sourceCode] = [];
    fieldsCache.value[sourceCode] = [];
    joinSourceFieldsMap.value[sourceCode] = [];
  }
}

/**
 * 输出节点按「当前预览列」过滤勾选字段时，必须先确认上游预览已就绪。
 * join 两侧 data-source 的 preview 异步回填时，会先出现仅左表列的中间态，此时 merged 列不全，
 * 若立刻 filter 会永久丢掉 学号_right 等需右表参与合并后的列名（刷新后勾选与预览不一致）。
 */
function isOutputPreviewColumnListTrustworthy(): boolean {
  const selected = store.selectedNode;
  if (!selected || selected.type !== 'output') return false;
  if (!outputPreviewData.value.columns.length) return false;
  const inEdge = store.edges.find((e) => e.to === selected.id);
  const upNode = inEdge ? store.nodes.find((x) => x.id === inEdge.from) : undefined;
  if (!upNode) return false;
  const map = joinSourcePreviewMap.value;
  if (upNode.type === 'input') {
    const code = typeof upNode.config?.datasetCode === 'string' ? upNode.config.datasetCode : '';
    if (code && !Object.hasOwn(map, code)) return false;
    return true;
  }
  if (upNode.type === 'join') {
    const codes = getJoinIncomingSourceCodesByNodeId(upNode.id);
    if (codes.left && !Object.hasOwn(map, codes.left)) return false;
    if (codes.right && !Object.hasOwn(map, codes.right)) return false;
    return true;
  }
  if (upNode.type === 'union' || upNode.type === 'multi_join') {
    const codes = collectLeafDatasetCodes(upNode.id);
    for (const c of codes) {
      if (c && !Object.hasOwn(map, c)) return false;
    }
    return true;
  }
  if (upNode.type === 'aggregate') {
    const codes = collectLeafDatasetCodes(upNode.id);
    for (const c of codes) {
      if (c && !Object.hasOwn(map, c)) return false;
    }
    return true;
  }
  if (
    isColumnSettingNodeType(upNode.type) ||
    upNode.type === 'row_filter' ||
    upNode.type === 'dedupe'
  ) {
    const codes = collectLeafDatasetCodes(upNode.id);
    for (const c of codes) {
      if (c && !Object.hasOwn(map, c)) return false;
    }
    return true;
  }
  return true;
}

/** 读取单元格原始值（JOIN key 与行展示共用同一取格规则；missing/null 由 encodeDfJoinRowKeyFromValues 处理） */
function joinPreviewRowValue(
  row: Record<string, unknown>,
  colKey: string,
  opts: Array<{ code: string; name: string; fieldCode: string; type: string }>,
): unknown {
  const k = String(colKey ?? '').trim();
  if (!k) return null;
  if (Object.hasOwn(row, k)) return row[k];
  const hit = opts.find((o) => o.fieldCode === k || o.code === k || o.name === k);
  if (hit) {
    if (Object.hasOwn(row, hit.code)) return row[hit.code];
    if (Object.hasOwn(row, hit.name)) return row[hit.name];
    if (Object.hasOwn(row, hit.fieldCode)) return row[hit.fieldCode];
  }
  for (const rk of Object.keys(row)) {
    if (String(rk).trim() === k) return row[rk];
  }
  return null;
}

function applyJoinPreviewColumnProjection(
  mergedColumns: string[],
  rows: Array<Record<string, unknown>>,
  visibleFields?: string[],
  labels?: PreviewShape['labels'] | null,
  opts?: Array<{ code: string; name: string; fieldCode: string }>,
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  if (!visibleFields || visibleFields.length === 0) {
    return { columns: mergedColumns, rows };
  }
  const visibleCols = remapPreviewColumnTokens(visibleFields, mergedColumns, labels, opts);
  const narrowed = rows.map((row) => {
    const line: Record<string, unknown> = {};
    for (const c of visibleCols) line[c] = row[c] ?? null;
    return line;
  });
  return { columns: visibleCols, rows: narrowed };
}

/** 关联预览合并后的输出列名（右表重名列加 _right 后缀） */
function mergeJoinPreviewColumnNames(leftCols: string[], rightCols: string[]): string[] {
  const rightRenameMap = new Map<string, string>();
  for (const c of rightCols) {
    rightRenameMap.set(c, leftCols.includes(c) ? `${c}_right` : c);
  }
  return [...leftCols, ...rightCols.map((c) => rightRenameMap.get(c) ?? c)];
}

/** 将上游预览列转为连接字段下拉项（code 与预览行键一致，name 为展示名） */
function fieldOptionsFromPreviewColumns(
  columns: string[],
  datasetCode?: string,
  labels?: PreviewShape['labels'],
): Array<{ code: string; name: string; fieldCode: string; type: string }> {
  const meta = datasetCode ? (joinSourceFieldsMap.value[datasetCode] ?? []) : [];
  return columns
    .map((col) => {
      const k = String(col ?? '').trim();
      if (!k) return null;
      const hit = meta.find((o) => o.code === k || o.name === k || o.fieldCode === k);
      const fromHit = String(hit?.name ?? '').trim();
      const fromLabels = displayColumnLabel(k, labels);
      let name = k;
      if (fromHit && fromHit !== k) name = fromHit;
      else if (fromLabels && fromLabels !== k) name = fromLabels;
      else if (fromHit) name = fromHit;
      return {
        code: k,
        name,
        fieldCode: String(hit?.fieldCode ?? k),
        type: String(hit?.type ?? 'string'),
      };
    })
    .filter(
      (x): x is { code: string; name: string; fieldCode: string; type: string } => x !== null,
    );
}

function remapJoinFieldToPreviewCode(
  raw: string,
  opts: Array<{ code: string; name: string; fieldCode: string }>,
): string {
  const k = String(raw ?? '').trim();
  if (!k || opts.length === 0) return k;
  const cols = opts.map((o) => o.code);
  const labels: Record<string, string> = {};
  for (const o of opts) {
    const name = String(o.name ?? '').trim();
    if (o.code && name) labels[o.code] = name;
  }
  return remapPreviewColumnToken(k, cols, labels, opts);
}

watch([joinLeftFieldOptions, joinRightFieldOptions], ([leftOpts, rightOpts]) => {
  if (store.selectedNode?.type !== 'join') return;
  if (joinConditionRows.value.length === 0) return;
  let changed = false;
  for (const row of joinConditionRows.value) {
    const lf = remapJoinFieldToPreviewCode(row.leftField, leftOpts);
    const rf = remapJoinFieldToPreviewCode(row.rightField, rightOpts);
    if (lf !== row.leftField) {
      row.leftField = lf;
      changed = true;
    }
    if (rf !== row.rightField) {
      row.rightField = rf;
      changed = true;
    }
  }
  if (changed) syncJoinConditionsToNode();
});

function buildJoinPreviewByConfig(params: {
  leftCode?: string;
  rightCode?: string;
  leftShape?: {
    columns: string[];
    rows: Array<Record<string, unknown>>;
    labels?: PreviewShape['labels'];
  };
  rightShape?: {
    columns: string[];
    rows: Array<Record<string, unknown>>;
    labels?: PreviewShape['labels'];
  };
  joinType: 'inner' | 'full' | 'left' | 'right';
  conds: Array<{ leftField: string; rightField: string }>;
  visibleFields?: string[];
  leftFieldOpts?: Array<{ code: string; name: string; fieldCode: string; type: string }>;
  rightFieldOpts?: Array<{ code: string; name: string; fieldCode: string; type: string }>;
}): { columns: string[]; rows: Array<Record<string, unknown>> } {
  if (!params.conds.length) {
    return { columns: [], rows: [] };
  }
  const leftPreview =
    params.leftShape ?? (params.leftCode ? joinSourcePreviewMap.value[params.leftCode] : undefined);
  const rightPreview =
    params.rightShape ??
    (params.rightCode ? joinSourcePreviewMap.value[params.rightCode] : undefined);
  const leftRows = leftPreview?.rows ?? [];
  const rightRows = rightPreview?.rows ?? [];
  const leftCols = leftPreview?.columns ?? [];
  const rightCols = rightPreview?.columns ?? [];
  if (!leftCols.length && !rightCols.length) {
    return { columns: [], rows: [] };
  }
  const leftOpts = params.leftFieldOpts ?? [];
  const rightOpts = params.rightFieldOpts ?? [];
  const mergedColumns = mergeJoinPreviewColumnNames(leftCols, rightCols);
  const mergedLabels = mergeJoinPreviewLabels(
    leftCols,
    rightCols,
    (leftPreview as { labels?: PreviewShape['labels'] } | undefined)?.labels,
    (rightPreview as { labels?: PreviewShape['labels'] } | undefined)?.labels,
  );
  const visOpts = [...leftOpts, ...rightOpts];
  const remappedConds = params.conds.map((c) => ({
    leftField: remapJoinFieldToPreviewCode(c.leftField, leftOpts),
    rightField: remapJoinFieldToPreviewCode(c.rightField, rightOpts),
  }));

  const projectVisible = (rows: Array<Record<string, unknown>>) =>
    applyJoinPreviewColumnProjection(
      mergedColumns,
      rows,
      params.visibleFields,
      mergedLabels,
      visOpts,
    );

  if (leftRows.length === 0 && rightRows.length === 0) {
    return projectVisible([]);
  }

  const built = buildDfJoinPreview({
    leftCols,
    leftRows,
    rightCols,
    rightRows,
    joinType: params.joinType,
    conds: remappedConds,
    getCell: (row, field, side) =>
      joinPreviewRowValue(row, field, side === 'left' ? leftOpts : rightOpts),
    getDisplayCell: (row, col, side) =>
      joinPreviewRowValue(row, col, side === 'left' ? leftOpts : rightOpts),
  });
  return projectVisible(built.rows);
}

/** 各合并入线分支：上游预览列（含列设置重命名）+ 重命名别名表 */
function unionDatasetTypeLookup(datasetCode: string): Record<string, string> {
  const out: Record<string, string> = {};
  const opts = joinSourceFieldsMap.value[datasetCode] ?? [];
  for (const o of opts) {
    const name = String(o.name ?? o.code ?? '').trim();
    if (name) out[name] = String(o.type ?? 'string');
  }
  return out;
}

function buildSingleUnionBranchMeta(
  fromNodeId: string,
  shape: { columns: string[] },
): UnionBranchUpstreamMeta {
  const parent = store.nodes.find((x) => x.id === fromNodeId);
  const isField = parent && isColumnSettingNodeType(parent.type);
  const ds = unionBranchPrimaryDatasetCodeByFromNode(fromNodeId);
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
  };
}

function buildUnionBranchUpstreamMeta(unionNodeId: string): UnionBranchUpstreamMeta[] {
  const inc = incomingEdgesToNodeSorted(unionNodeId);
  const vis = new Set<string>();
  return inc.map((e) => {
    const shape = buildUpstreamPreviewShape(e.from, vis);
    return buildSingleUnionBranchMeta(e.from, shape);
  });
}

function unionBranchPrimaryDatasetCodeByFromNode(fromNodeId: string): string {
  const codes = collectLeafDatasetCodes(fromNodeId);
  return codes[0] ?? '';
}

function normalizeUnionEditorState(): void {
  const deduped = dedupeUnionResultFieldsByKey(unionResultFields.value, unionBranchFieldMaps.value);
  unionResultFields.value = deduped.resultFields;
  unionBranchFieldMaps.value = deduped.branchMaps;
}

function applyUnionSchemaSyncFromUpstream(force = false): void {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return;
  const inc = incomingEdgesToNodeSorted(n.id);
  if (inc.length < 2) return;
  const branches = buildUnionBranchUpstreamMeta(n.id);
  const codes = collectLeafDatasetCodes(n.id);
  if (codes.some((c) => !joinSourcePreviewMap.value[c]?.columns?.length)) return;
  if (branches.every((b) => b.columns.length === 0)) return;
  const sig = unionSchemaSignature(branches);
  if (!force && sig === unionLastSyncedSchemaSig.value && unionResultFields.value.length > 0)
    return;
  unionLastSyncedSchemaSig.value = sig;
  const cfg = n.config as Record<string, unknown>;
  const preserveResultKeysOnly =
    hasUnionSavedResultFields(cfg) &&
    unionResultFields.value.some((r) => String(r.key ?? '').trim() !== '');
  const synced = syncUnionSchemaFromBranches(
    branches,
    {
      resultFields: unionResultFields.value,
      branchMaps: unionBranchFieldMaps.value,
    },
    { preserveResultKeysOnly },
  );
  unionResultFields.value = synced.resultFields;
  unionBranchFieldMaps.value = synced.branchMaps;
  const validKeys = new Set(
    synced.resultFields.map((r) => String(r.key ?? '').trim()).filter(Boolean),
  );
  unionDedupeFieldKeys.value = unionDedupeFieldKeys.value.filter((k) => validKeys.has(k));
  syncUnionConfigToNode();
}

function unionPostProcessOptionsFromEditor(): UnionPostProcessOptions {
  return {
    emptyFill: unionEmptyFill.value,
    dedupeEnabled: unionDedupeEnabled.value,
    dedupeFields: unionDedupeFieldKeys.value.map((k) => String(k).trim()).filter(Boolean),
  };
}

function hydrateUnionEditorFromNodeConfig(): void {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') {
    unionResultFields.value = [];
    unionBranchFieldMaps.value = [];
    unionEmptyFill.value = 'null';
    unionDedupeEnabled.value = false;
    unionDedupeFieldKeys.value = [];
    return;
  }
  const bc = incomingEdgesToNodeSorted(n.id).length;
  const cfg = n.config as Record<string, unknown>;
  const rows = nodeConfigToNormRows(cfg, Math.max(bc, 1));
  const rfRaw = cfg.result_fields ?? cfg.resultFields;
  const rfByKey = new Map<string, Record<string, unknown>>();
  if (Array.isArray(rfRaw)) {
    for (const row of rfRaw as Array<Record<string, unknown>>) {
      if (!row || typeof row !== 'object') continue;
      const k = String(row.key ?? row.output_key ?? '').trim();
      if (k) rfByKey.set(k, row);
    }
  }
  unionResultFields.value = rows.map((r) =>
    parseUnionResultFieldRow(
      rfByKey.get(r.output_key) ?? { id: r.id, key: r.output_key },
      r.output_key,
      r.id,
    ),
  );
  unionBranchFieldMaps.value =
    bc > 0
      ? Array.from({ length: bc }, (_, bi) => {
          const o: Record<string, string> = {};
          for (const r of rows) o[r.output_key] = r.branch_fields[bi] ?? '';
          return o;
        })
      : [];
  normalizeUnionEditorState();
  const post = readUnionPostProcessOptions(cfg);
  unionEmptyFill.value = post.emptyFill;
  unionDedupeEnabled.value = post.dedupeEnabled;
  unionDedupeFieldKeys.value = [...post.dedupeFields];
}

/** 发布/画布校验：合并映射是否可用于 UNION ALL（兼容新旧 config） */
function isUnionClientConfigValid(cfg: Record<string, unknown>, inc: number): boolean {
  if (inc < 2) return false;
  const norm = nodeConfigToNormRows(cfg, inc);
  if (!norm.length) return false;
  return norm.every((row) =>
    row.branch_fields.slice(0, inc).some((x) => String(x ?? '').trim() !== ''),
  );
}

/** 多条入线时纵向合并上游预览行（列取并集），与左侧字段列表合并规则一致，便于聚合预览与拖拽配置一致 */
function mergeAggregateUpstreamPreviewShapes(shapes: PreviewShape[]): PreviewShape {
  const nonEmpty = shapes.filter((s) => s.columns.length > 0 || s.rows.length > 0);
  if (nonEmpty.length === 0) return emptyPreviewShape();
  if (nonEmpty.length === 1) {
    const s = nonEmpty[0];
    return attachPreviewLabels(
      { columns: [...s.columns], rows: s.rows.map((r) => ({ ...r })) },
      s.labels,
    );
  }
  const columnOrder: string[] = [];
  const seen = new Set<string>();
  for (const sh of nonEmpty) {
    for (const c of sh.columns) {
      if (!seen.has(c)) {
        seen.add(c);
        columnOrder.push(c);
      }
    }
  }
  const rows: Array<Record<string, unknown>> = [];
  for (const sh of nonEmpty) {
    for (const r of sh.rows) {
      const line: Record<string, unknown> = {};
      for (const c of columnOrder) {
        line[c] = Object.hasOwn(r, c) ? r[c] : null;
      }
      rows.push(line);
    }
  }

  return attachPreviewLabels({ columns: columnOrder, rows }, mergeShapeLabelMaps(nonEmpty));
}

export type BuildUpstreamPreviewOptions = {
  /** 清洗节点：仅取直接上游原始形状，避免在预览区二次套用清洗导致重命名后取不到列 */
  rawUpstreamOnly?: boolean;
};

/** 为合并/输出预览解析任意上游节点形状（input / join / union） */
function buildUpstreamPreviewShape(
  nodeId: string,
  visited: Set<string> = new Set(),
  options?: BuildUpstreamPreviewOptions,
): PreviewShape {
  // visited 只表示当前递归路径。命中即环且不删除；离开当前节点后释放，兄弟分支可再次进入同一上游。
  return withPreviewVisit(
    visited,
    nodeId,
    () => buildUpstreamPreviewShapeOnPath(nodeId, visited, options),
    emptyPreviewShape,
  );
}

function buildUpstreamPreviewShapeOnPath(
  nodeId: string,
  visited: Set<string>,
  options?: BuildUpstreamPreviewOptions,
): PreviewShape {
  const n = store.nodes.find((x) => x.id === nodeId);
  if (!n) return emptyPreviewShape();
  if (!isSupportedFlowNodeType(n.type)) {
    return emptyPreviewShape();
  }
  if (n.type === 'input') {
    const code = typeof n.config?.datasetCode === 'string' ? n.config.datasetCode : '';
    const entry = code ? joinSourcePreviewMap.value[code] : undefined;
    if (!entry?.columns?.length) return emptyPreviewShape();
    const cfg = (n.config ?? {}) as Record<string, unknown>;
    const rawSel = cfg.select_field_codes ?? cfg.selectFieldCodes;
    if (Array.isArray(rawSel) && rawSel.length === 0) {
      return emptyPreviewShape();
    }
    const selectedCodes = Array.isArray(rawSel) ? rawSel.map(String) : null;
    const fieldItems = inspectorFieldsCache.value[code];
    const display = buildInputSourcePreviewDisplay(entry, selectedCodes, fieldItems);
    return attachPreviewLabels(
      display,
      labelsFromFieldMeta(
        display.columns,
        fieldItems,
        entry.preview_layout?.column_display_names ?? null,
      ),
    );
  }
  if (n.type === 'join') {
    const inc = incomingEdgesToNodeSorted(n.id);
    if (inc.length < 2) return emptyPreviewShape();
    const codes = getJoinIncomingSourceCodesByNodeId(n.id);
    const leftShape = buildUpstreamPreviewShape(inc[0].from, visited);
    const rightShape = buildUpstreamPreviewShape(inc[1].from, visited);
    const conds = Array.isArray(n.config?.join_conditions)
      ? (n.config.join_conditions as Array<{ leftField: string; rightField: string }>).filter(
          (x) => x.leftField && x.rightField,
        )
      : [];
    const jt = n.config?.join_type;
    const type: 'inner' | 'full' | 'left' | 'right' =
      jt === 'full' || jt === 'left' || jt === 'right' ? jt : 'inner';
    const joinVis = Array.isArray(n.config?.join_visible_fields)
      ? (n.config.join_visible_fields as string[])
      : undefined;
    const built = buildJoinPreviewByConfig({
      leftShape,
      rightShape,
      leftCode: codes.left,
      rightCode: codes.right,
      joinType: type,
      conds,
      visibleFields: joinVis,
      leftFieldOpts: fieldOptionsFromPreviewColumns(
        leftShape.columns,
        codes.left,
        leftShape.labels,
      ),
      rightFieldOpts: fieldOptionsFromPreviewColumns(
        rightShape.columns,
        codes.right,
        rightShape.labels,
      ),
    });
    return attachPreviewLabels(
      built,
      mergeJoinPreviewLabels(
        leftShape.columns,
        rightShape.columns,
        leftShape.labels,
        rightShape.labels,
      ),
    );
  }
  if (n.type === 'multi_join') {
    const inc = incomingEdgesToNodeSorted(n.id);
    if (inc.length < 2) return emptyPreviewShape();
    const shapes = inc.map((e) => buildUpstreamPreviewShape(e.from, visited));
    const branchTypes = inc.map((e, i) => {
      const code = primaryDatasetCodeFromNodeId(e.from);
      const types: Record<string, string> = {};
      if (!code) return types;
      for (const col of shapes[i]?.columns ?? []) {
        const t = unionLookupFieldType(code, col);
        if (t) types[col] = t;
      }
      return types;
    });
    const names = inc.map((e, i) => {
      const from = store.nodes.find((x) => x.id === e.from);
      return from ? displayNodeTitle(from) : `输入${i + 1}`;
    });
    let built;
    try {
      built = buildMultiJoinPreview(
        shapes,
        n.config as Record<string, unknown>,
        branchTypes,
        names,
        n.name,
        n.id,
      );
    } catch (error) {
      if (error instanceof FormulaReferenceError) return emptyPreviewShape();
      throw error;
    }
    return attachPreviewLabels(built);
  }
  if (n.type === 'union') {
    const inc = incomingEdgesToNodeSorted(n.id);
    if (inc.length < 2) return emptyPreviewShape();
    const branches: UnionBranchUpstreamMeta[] = [];
    const shapes: PreviewShape[] = [];
    for (const e of inc) {
      const shape = buildUpstreamPreviewShape(e.from, visited);
      shapes.push(shape);
      branches.push(buildSingleUnionBranchMeta(e.from, shape));
    }
    const maps = resolveUnionNormRowsFromBranches(branches, n.config as Record<string, unknown>);
    const normMaps = normalizeUnionMappingRows(maps, inc.length);
    const built = buildUnionStack(
      shapes,
      normMaps,
      readUnionPostProcessOptions(n.config as Record<string, unknown>),
    );
    return attachPreviewLabels(built, labelsForUnionOutput(normMaps, shapes));
  }
  if (n.type === 'aggregate') {
    const inc = incomingEdgesToNodeSorted(n.id);
    if (inc.length < 1) return emptyPreviewShape();
    const cfg = (n.config ?? {}) as Record<string, unknown>;
    const up =
      inc.length === 1
        ? buildUpstreamPreviewShape(inc[0].from, visited)
        : mergeAggregateUpstreamPreviewShapes(
            inc.map((e) => buildUpstreamPreviewShape(e.from, visited)),
          );
    const built = buildAggregatePreview(up, cfg);
    const groups = Array.isArray(cfg.groupFields)
      ? (cfg.groupFields as Array<{ fieldName: string; fieldCode: string }>)
      : Array.isArray(cfg.group_fields)
        ? (cfg.group_fields as Array<{ fieldName: string; fieldCode: string }>)
        : [];
    const metrics = Array.isArray(cfg.metrics)
      ? (cfg.metrics as Array<{ aliasName: string }>)
      : Array.isArray(cfg.aggregate_fields)
        ? (cfg.aggregate_fields as Array<{ aliasName?: string; alias_name?: string }>).map((m) => ({
            aliasName: String(m.aliasName ?? m.alias_name ?? ''),
          }))
        : [];
    return attachPreviewLabels(
      built,
      labelsForAggregateOutput(built.columns, groups, metrics, up.labels),
    );
  }
  if (isColumnSettingNodeType(n.type)) {
    const inc = incomingEdgesToNodeSorted(n.id);
    if (inc.length < 1) return emptyPreviewShape();
    const up = buildUpstreamPreviewShape(inc[0].from, visited, options);
    if (options?.rawUpstreamOnly) return up;
    const cfg = (n.config ?? {}) as Record<string, unknown>;
    let built;
    try {
      built = buildCleanPreviewShape(up.columns, up.rows, cfg, up.labels ?? {});
    } catch (error) {
      if (error instanceof FormulaReferenceError) return emptyPreviewShape();
      throw error;
    }
    const norm = normalizeCleanConfig(cfg);
    return attachPreviewLabels(
      built,
      labelsForCleanOutput(
        built.columns,
        norm.selected_fields,
        norm.formula_fields.map((f) => f.name),
        up.labels,
      ),
    );
  }
  if (n.type === 'row_filter') {
    const inc = incomingEdgesToNodeSorted(n.id);
    if (inc.length < 1) return emptyPreviewShape();
    const up = buildUpstreamPreviewShape(inc[0].from, visited);
    const built = applyRowFilterPreview(
      up.columns,
      up.rows,
      readRowFilterConfig((n.config ?? {}) as Record<string, unknown>),
      up.labels,
    );
    return attachPreviewLabels(built, up.labels);
  }
  if (n.type === 'dedupe') {
    const inc = incomingEdgesToNodeSorted(n.id);
    if (inc.length < 1) return emptyPreviewShape();
    const up = buildUpstreamPreviewShape(inc[0].from, visited);
    const built = applyDedupePreview(
      up.columns,
      up.rows,
      readDedupeConfig((n.config ?? {}) as Record<string, unknown>),
    );
    return attachPreviewLabels(built, up.labels);
  }
  return emptyPreviewShape();
}

/** 列设置/清洗：直接上游节点的完整输出（含上游公式列与重命名），非 raw 原始列 */
function getCleanDirectUpstreamShape(nodeId: string): PreviewShape {
  const inc = incomingEdgesToNodeSorted(nodeId);
  if (!inc[0]) return emptyPreviewShape();
  return buildUpstreamPreviewShape(inc[0].from, new Set());
}

const joinPreviewData = computed(() => {
  void joinUpstreamPreviewKey.value;
  if (selectedJoinIncomingCount.value < 2 || !joinConditionRows.value.length) {
    return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> };
  }
  const { left: leftNodeId, right: rightNodeId } = joinIncomingUpstreamNodeIds.value;
  const leftShape = leftNodeId
    ? buildUpstreamPreviewShape(leftNodeId, new Set())
    : { columns: [], rows: [] };
  const rightShape = rightNodeId
    ? buildUpstreamPreviewShape(rightNodeId, new Set())
    : { columns: [], rows: [] };
  const conds = joinConditionRows.value.filter((x) => x.leftField && x.rightField);
  const built = buildJoinPreviewByConfig({
    leftShape,
    rightShape,
    leftCode: joinIncomingSourceCodes.value.left,
    rightCode: joinIncomingSourceCodes.value.right,
    joinType: joinType.value,
    conds,
    leftFieldOpts: joinLeftFieldOptions.value,
    rightFieldOpts: joinRightFieldOptions.value,
  });
  return attachPreviewLabels(built, joinPreviewLabels.value);
});

const outputPreviewData = computed(() => {
  const selected = store.selectedNode;
  if (!selected || selected.type !== 'output')
    return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> };
  const inEdge = store.edges.find((e) => e.to === selected.id);
  if (!inEdge) return { columns: [], rows: [] };
  const upNode = store.nodes.find((n) => n.id === inEdge.from);
  if (!upNode) return { columns: [], rows: [] };
  if (upNode.type === 'input') {
    return buildUpstreamPreviewShape(upNode.id, new Set());
  }
  if (upNode.type === 'join') {
    // 与筛选/分组/合并一致：候选列继承关联 join_visible_fields，本节点再做 output_visible_fields
    return buildUpstreamPreviewShape(upNode.id, new Set());
  }
  if (upNode.type === 'union' || upNode.type === 'multi_join') {
    return buildUpstreamPreviewShape(upNode.id, new Set());
  }
  if (upNode.type === 'aggregate') {
    return buildUpstreamPreviewShape(upNode.id, new Set());
  }
  if (isColumnSettingNodeType(upNode.type)) {
    return buildUpstreamPreviewShape(upNode.id, new Set());
  }
  if (upNode.type === 'row_filter' || upNode.type === 'dedupe') {
    return buildUpstreamPreviewShape(upNode.id, new Set());
  }
  return { columns: [], rows: [] };
});

/** 合并预览映射：优先节点配置区「合并结果」列（编辑器状态 → 已保存 config） */
function buildUnionPreviewNormRows(): Array<{ output_key: string; branch_fields: string[] }> {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return [];
  const bc = incomingEdgesToNodeSorted(n.id).length;
  if (bc < 1) return [];

  const fromEditor = unionResultFields.value
    .map((rf) => String(rf.key ?? '').trim())
    .filter(Boolean)
    .map((key) => ({
      output_key: key,
      branch_fields: Array.from({ length: bc }, (_, bi) =>
        String(unionBranchFieldMaps.value[bi]?.[key] ?? '').trim(),
      ),
    }));
  if (fromEditor.length > 0) {
    return fromEditor;
  }

  return unionNormRowsFromSavedConfig(n.config as Record<string, unknown>, bc);
}

const unionPreviewMappingKey = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return '';
  const bc = incomingEdgesToNodeSorted(n.id).length;
  return unionResultFields.value
    .map((rf) => {
      const k = String(rf.key ?? '').trim();
      const maps = Array.from({ length: bc }, (_, bi) =>
        String(unionBranchFieldMaps.value[bi]?.[k] ?? '').trim(),
      ).join('|');
      return `${k}:${maps}`;
    })
    .join(';;');
});

const unionPreviewData = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return emptyPreviewShape();
  void unionPreviewMappingKey.value;
  const inc = incomingEdgesToNodeSorted(n.id);
  if (inc.length < 2) return emptyPreviewShape();
  const vis = new Set<string>();
  const shapes = inc.map((e) => buildUpstreamPreviewShape(e.from, vis));
  let maps = buildUnionPreviewNormRows();
  if (!maps.length) {
    const branches = buildUnionBranchUpstreamMeta(n.id);
    maps = resolveUnionNormRowsFromBranches(branches, n.config as Record<string, unknown>);
  }
  const normMaps = normalizeUnionMappingRows(maps, inc.length);
  const built = buildUnionStack(shapes, normMaps, unionPostProcessOptionsFromEditor());
  return attachPreviewLabels(built, labelsForUnionOutput(normMaps, shapes));
});

const unionDedupeFieldOptions = computed(() =>
  unionResultFields.value.map((rf) => String(rf.key ?? '').trim()).filter(Boolean),
);

function slugifyAggregateCode(label: string): string {
  const s = label
    .trim()
    .toLowerCase()
    .replace(/[^a-z0-9_]+/g, '_')
    .replace(/^_+|_+$/g, '');
  return s || 'field';
}

function inferAggregateColumnType(col: string, rows: Array<Record<string, unknown>>): string {
  for (const r of rows.slice(0, 40)) {
    const v = r[col];
    if (v === null || v === undefined) continue;
    if (typeof v === 'number') return 'decimal';
    if (typeof v === 'boolean') return 'boolean';
    if (
      typeof v === 'string' &&
      v.trim() !== '' &&
      !Number.isNaN(Number(v)) &&
      Number.isFinite(Number(v))
    )
      return 'decimal';
  }
  return 'string';
}

/** 聚合字段列表随各上游数据源 preview 就绪情况变化，驱动计算属性刷新 */
const aggregateFieldListReadinessKey = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'aggregate') return '';
  const parts: string[] = [];
  for (const e of incomingEdgesToNodeSorted(n.id)) {
    const codes = collectLeafDatasetCodes(e.from);
    for (const c of codes) {
      parts.push(`${c}:${joinSourcePreviewMap.value[c]?.columns?.length ?? 0}`);
    }
  }
  return parts.join('::');
});

/** 上游父节点关键配置变化（如输入换源）时触发重新预拉 preview */
const aggregateUpstreamParentsFingerprint = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'aggregate') return '';
  return incomingEdgesToNodeSorted(n.id)
    .map((e) => {
      const p = store.nodes.find((x) => x.id === e.from);
      if (!p) return `missing:${e.from}`;
      const c = (p.config ?? {}) as Record<string, unknown>;
      if (p.type === 'input') {
        return `in:${e.from}:${String(c.datasetCode ?? c.dataset_code ?? '')}:${inputSelectFieldCodesFingerprint(c)}`;
      }
      return `${p.type}:${e.from}`;
    })
    .join('|');
});

/**
 * 聚合左侧字段列表：合并所有直接上游节点的预览列（等价于各分支 outputSchema / 列名），
 * 按 slug(fieldName) 去重；多上游同名列保留首条。
 */
const aggregateUpstreamFieldOptions = computed(
  (): Array<{
    fieldCode: string;
    fieldName: string;
    fieldType: string;
    sourceNodeId?: string;
    originFieldCode?: string;
    displayName?: string;
  }> => {
    void aggregateFieldListReadinessKey.value;

    const n = store.selectedNode;
    if (!n || n.type !== 'aggregate') return [];
    const sortedIn = incomingEdgesToNodeSorted(n.id);
    if (!sortedIn.length) return [];

    const byDedupeKey = new Map<
      string,
      {
        fieldCode: string;
        fieldName: string;
        fieldType: string;
        sourceNodeId?: string;
        originFieldCode?: string;
        displayName?: string;
      }
    >();
    const usedCodes = new Set<string>();

    for (const edge of sortedIn) {
      const parent = store.nodes.find((x) => x.id === edge.from);
      const raw = buildUpstreamPreviewShape(edge.from, new Set());
      for (const col of raw.columns) {
        if (byDedupeKey.has(col)) continue;

        const slug = slugifyAggregateCode(col);
        let fieldCode = slug || `f_${byDedupeKey.size}`;
        let i = 2;
        while (usedCodes.has(fieldCode)) {
          fieldCode = `${slug || 'f'}_${i++}`;
        }
        usedCodes.add(fieldCode);

        byDedupeKey.set(col, {
          fieldCode,
          fieldName: col,
          fieldType: inferAggregateColumnType(col, raw.rows),
          sourceNodeId: parent?.id,
          originFieldCode: col,
          displayName: displayColumnLabel(col, raw.labels),
        });
      }
    }
    return Array.from(byDedupeKey.values());
  },
);

const aggregatePreviewData = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'aggregate') return emptyPreviewShape();
  const full = buildUpstreamPreviewShape(n.id, new Set());
  return {
    columns: full.columns,
    rows: full.rows.slice(0, 50),
    labels: full.labels,
  };
});

const aggregateConfigView = computed({
  get() {
    const n = store.selectedNode;
    if (!n || n.type !== 'aggregate')
      return { groupFields: [] as AggregateGroupField[], metrics: [] as AggregateMetricField[] };
    const c = n.config as Record<string, unknown>;
    return {
      groupFields: Array.isArray(c.groupFields) ? (c.groupFields as AggregateGroupField[]) : [],
      metrics: Array.isArray(c.metrics) ? (c.metrics as AggregateMetricField[]) : [],
    };
  },
  set(v: { groupFields: AggregateGroupField[]; metrics: AggregateMetricField[] }) {
    const n = store.selectedNode;
    if (!n || n.type !== 'aggregate') return;
    n.config = { ...n.config, groupFields: v.groupFields, metrics: v.metrics };
  },
});

function emptyCleanNodeConfig(): CleanNodeConfig {
  return { selected_fields: [], formula_fields: [], filters: { logic: 'AND', children: [] } };
}

const cleanConfigView = computed({
  get(): CleanNodeConfig {
    const n = store.selectedNode;
    if (!n || !isColumnSettingNodeType(n.type)) return emptyCleanNodeConfig();
    return normalizeCleanConfig((n.config ?? {}) as Record<string, unknown>);
  },
  set(v: CleanNodeConfig) {
    const n = store.selectedNode;
    if (!n || !isColumnSettingNodeType(n.type)) return;
    n.config = {
      ...n.config,
      selected_fields: v.selected_fields,
      formula_fields: v.formula_fields,
      filters: v.filters,
    };
  },
});

const cleanUpstreamParentsFingerprint = computed(() => {
  const n = store.selectedNode;
  if (!n || !isColumnSettingNodeType(n.type)) return '';
  const inc = incomingEdgesToNodeSorted(n.id);
  const e = inc[0];
  if (!e) return 'none';
  const p = store.nodes.find((x) => x.id === e.from);
  if (!p) return 'missing';
  const c = (p.config ?? {}) as Record<string, unknown>;
  if (p.type === 'input') {
    return `in:${e.from}:${String(c.datasetCode ?? c.dataset_code ?? '')}:${inputSelectFieldCodesFingerprint(c)}`;
  }
  if (isColumnSettingNodeType(p.type)) {
    const shape = buildUpstreamPreviewShape(p.id, new Set());
    const norm = normalizeCleanConfig(c);
    const formulaSig = norm.formula_fields.map((f) => f.name).join(',');
    const selSig = norm.selected_fields
      .filter((f) => f.enabled)
      .map((f) => f.name)
      .join(',');
    return `${p.type}:${e.from}:cols=${shape.columns.join('|')}:sel=${selSig}:ff=${formulaSig}`;
  }
  const shape = buildUpstreamPreviewShape(p.id, new Set());
  return `${p.type}:${e.from}:${shape.columns.join('|')}`;
});

const columnSettingIncomingCount = computed(() => {
  const n = store.selectedNode;
  if (!n || !isColumnSettingNodeType(n.type)) return 0;
  return incomingEdgesToNodeSorted(n.id).length;
});

const cleanPreviewFull = computed(() => {
  const n = store.selectedNode;
  if (!n || !isColumnSettingNodeType(n.type)) return emptyPreviewShape();
  return buildUpstreamPreviewShape(n.id, new Set());
});

const cleanPreviewTotalPages = computed(() =>
  Math.max(1, Math.ceil(cleanPreviewFull.value.rows.length / cleanPreviewPageSize.value)),
);

const cleanPreviewPageRows = computed(() => {
  const start = (cleanPreviewPage.value - 1) * cleanPreviewPageSize.value;
  return cleanPreviewFull.value.rows.slice(start, start + cleanPreviewPageSize.value);
});

const cleanUpstreamColumns = computed(() => {
  const n = store.selectedNode;
  if (!n || !isColumnSettingNodeType(n.type)) return [] as string[];
  return getCleanDirectUpstreamShape(n.id).columns;
});

const cleanUpstreamLabels = computed(() => {
  const n = store.selectedNode;
  if (!n || !isColumnSettingNodeType(n.type)) return {};
  return getCleanDirectUpstreamShape(n.id).labels ?? {};
});

/** 筛选节点：直接父节点输出形状（不含本节点筛选），用于条件字段下拉与 remap */
const rowFilterUpstreamShape = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'row_filter') return emptyPreviewShape();
  const inc = incomingEdgesToNodeSorted(n.id);
  if (!inc[0]) return emptyPreviewShape();
  return buildUpstreamPreviewShape(inc[0].from, new Set());
});

const rowFilterUpstreamColumns = computed(() => rowFilterUpstreamShape.value.columns);

const rowFilterUpstreamFieldOptions = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'row_filter') return [] as { code: string; name: string; type: string }[];
  return buildFieldSchemasFromPreview(rowFilterUpstreamShape.value).map((s) => {
    const catalog = directInputCatalogFieldType(n.id, s.name);
    return {
      code: s.name,
      name: s.label || s.name,
      type: catalog || s.type,
    };
  });
});

const rowFilterConfigView = computed({
  get(): RowFilterConfig {
    const n = store.selectedNode;
    if (!n || n.type !== 'row_filter') return { logic: 'AND', conditions: [] };
    return readRowFilterConfig(n.config as Record<string, unknown>);
  },
  set(v: RowFilterConfig) {
    const n = store.selectedNode;
    if (!n || n.type !== 'row_filter') return;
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
    };
  },
});

const rowFilterPreviewFull = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'row_filter') return emptyPreviewShape();
  return buildUpstreamPreviewShape(n.id, new Set());
});

const rowFilterValidationErrors = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'row_filter') return [] as string[];
  return collectRowFilterValidationErrors(
    readRowFilterConfig(n.config as Record<string, unknown>),
    rowFilterUpstreamColumns.value,
    rowFilterUpstreamShape.value.labels,
    (code, name) =>
      directInputCatalogFieldType(n.id, code) || directInputCatalogFieldType(n.id, name),
  );
});

const rowFilterUpstreamParentsFingerprint = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'row_filter') return '';
  const inc = incomingEdgesToNodeSorted(n.id);
  const e = inc[0];
  if (!e) return 'none';
  const p = store.nodes.find((x) => x.id === e.from);
  if (!p) return 'missing';
  const c = (p.config ?? {}) as Record<string, unknown>;
  if (p.type === 'input') {
    return `in:${e.from}:${String(c.datasetCode ?? c.dataset_code ?? '')}:${inputSelectFieldCodesFingerprint(c)}`;
  }
  return `${p.type}:${e.from}`;
});

/** 筛选节点入线数量：用于未连线时展示占位引导（与参考稿「请将 1 个节点连接至本节点」一致） */
const selectedRowFilterIncomingCount = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'row_filter') return 0;
  return incomingEdgesToNodeSorted(n.id).length;
});

const dedupeUpstreamColumns = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'dedupe') return [] as string[];
  const inc = incomingEdgesToNodeSorted(n.id);
  if (!inc[0]) return [];
  return buildUpstreamPreviewShape(inc[0].from, new Set()).columns;
});

const dedupeUpstreamFieldOptions = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'dedupe') return [] as { code: string; name: string; type: string }[];
  const inc = incomingEdgesToNodeSorted(n.id);
  if (!inc[0]) return [];
  const shape = buildUpstreamPreviewShape(inc[0].from, new Set());
  return buildFieldSchemasFromPreview(shape).map((s) => ({
    code: s.name,
    name: s.label || s.name,
    type: s.type,
  }));
});

const dedupeConfigView = computed({
  get(): DedupeConfig {
    const n = store.selectedNode;
    if (!n || n.type !== 'dedupe') return { fields: [] };
    return readDedupeConfig(n.config as Record<string, unknown>);
  },
  set(v: DedupeConfig) {
    const n = store.selectedNode;
    if (!n || n.type !== 'dedupe') return;
    n.config = {
      ...n.config,
      dedupe_fields: v.fields.map((f) => ({
        fieldCode: f.fieldCode,
        fieldName: f.fieldName,
        fieldType: f.fieldType,
      })),
    };
  },
});

const dedupePreviewFull = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'dedupe') return emptyPreviewShape();
  return buildUpstreamPreviewShape(n.id, new Set());
});

const dedupeValidationErrors = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'dedupe') return [] as string[];
  return collectDedupeValidationErrors(
    readDedupeConfig(n.config as Record<string, unknown>),
    dedupeUpstreamColumns.value,
  );
});

const dedupeUpstreamParentsFingerprint = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'dedupe') return '';
  const inc = incomingEdgesToNodeSorted(n.id);
  const e = inc[0];
  if (!e) return 'none';
  const p = store.nodes.find((x) => x.id === e.from);
  if (!p) return 'missing';
  const c = (p.config ?? {}) as Record<string, unknown>;
  if (p.type === 'input') {
    return `in:${e.from}:${String(c.datasetCode ?? c.dataset_code ?? '')}:${inputSelectFieldCodesFingerprint(c)}`;
  }
  return `${p.type}:${e.from}`;
});

const selectedDedupeIncomingCount = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'dedupe') return 0;
  return incomingEdgesToNodeSorted(n.id).length;
});

watch(
  () =>
    [
      store.selectedNodeId,
      store.selectedNode?.type,
      cleanUpstreamParentsFingerprint.value,
      cleanUpstreamColumns.value.join('|'),
    ] as const,
  () => {
    const n = store.selectedNode;
    if (!n || !isColumnSettingNodeType(n.type)) return;
    const inc = incomingEdgesToNodeSorted(n.id);
    if (!inc[0]) return;
    const upShape = getCleanDirectUpstreamShape(n.id);
    if (upShape.columns.length === 0) return;
    const parent = store.nodes.find((x) => x.id === inc[0].from);
    const upstreamConfig = (parent?.config ?? null) as Record<string, unknown> | null;
    const seeds = buildSelectedFieldsFromUpstreamOutput(upShape, upstreamConfig);
    const cfg = normalizeCleanConfig((n.config ?? {}) as Record<string, unknown>);
    const current = cfg.selected_fields;
    if (current.length === 0) {
      const seed = defaultCleanConfigFromUpstreamShape(upShape, upstreamConfig);
      n.config = { ...n.config, ...seed };
      return;
    }
    const merged = mergeSelectedFieldsFromUpstream(
      current,
      seeds,
      new Set(upShape.columns),
      cfg.formula_fields,
    );
    if (JSON.stringify(merged) !== JSON.stringify(current)) {
      n.config = { ...n.config, selected_fields: merged };
    }
  },
  { immediate: true },
);

watch(
  () =>
    [
      store.selectedNodeId,
      store.selectedNode?.type,
      rowFilterUpstreamParentsFingerprint.value,
      rowFilterUpstreamColumns.value.join('|'),
    ] as const,
  () => {
    const n = store.selectedNode;
    if (!n || n.type !== 'row_filter') return;
    const cols = rowFilterUpstreamColumns.value;
    if (cols.length === 0) return;
    const labels = rowFilterUpstreamShape.value.labels;
    const cfg = readRowFilterConfig(n.config as Record<string, unknown>);
    if (cfg.conditions.length === 0) {
      const col = cols[0];
      n.config = {
        ...n.config,
        row_filter_logic: 'AND',
        row_filter_conditions: [
          {
            fieldCode: col,
            fieldName: displayColumnLabel(col, labels) || col,
            fieldType: 'string',
            operator: '=',
            value: '',
          },
        ],
      };
      return;
    }
    const remapped = remapRowFilterConditions(cfg.conditions, cols, labels);
    if (JSON.stringify(remapped) === JSON.stringify(cfg.conditions)) return;
    n.config = {
      ...n.config,
      row_filter_logic: cfg.logic,
      row_filter_conditions: remapped.map((c) => ({
        fieldCode: c.fieldCode,
        fieldName: c.fieldName,
        fieldType: c.fieldType,
        operator: c.operator,
        value: c.value,
      })),
    };
  },
  { immediate: true },
);

watch(
  () =>
    [
      store.selectedNodeId,
      store.selectedNode?.type,
      dedupeUpstreamParentsFingerprint.value,
      dedupeUpstreamColumns.value.join('|'),
    ] as const,
  () => {
    const n = store.selectedNode;
    if (!n || n.type !== 'dedupe') return;
    if (dedupeUpstreamColumns.value.length === 0) return;
    const cfg = readDedupeConfig(n.config as Record<string, unknown>);
    if (cfg.fields.length > 0) return;
    const col = dedupeUpstreamColumns.value[0];
    n.config = {
      ...n.config,
      dedupe_fields: [{ fieldCode: col, fieldName: col, fieldType: 'string' }],
    };
  },
  { immediate: true },
);

watch([() => cleanPreviewFull.value.rows.length, () => store.selectedNodeId], () => {
  cleanPreviewPage.value = 1;
});

const outputPreviewVisibleColumns = computed(() => {
  if (!outputPreviewData.value.columns.length) return [];
  const picked = new Set(outputVisibleFieldCodes.value);
  return outputPreviewData.value.columns.filter((c) => picked.has(c));
});

watch(
  () => store.selectedNodeId,
  () => {
    joinErrorsFabOpen.value = false;
    unionErrorsFabOpen.value = false;
    inspectorTabUnionOutgoingOpen.value = false;
    nodeValidationFabOpen.value = false;
    const n = store.selectedNode;
    /** 输入节点无独立「节点配置」面板，配置在「数据预览」中完成 */
    if (n?.type === 'input') {
      bottomTab.value = 'fields';
    }
    if (n?.type === 'join') {
      const jt = n.config?.join_type;
      joinType.value = jt === 'left' || jt === 'right' ? jt : 'inner';
      const visible = n.config?.join_visible_fields;
      joinVisibleFieldCodes.value = Array.isArray(visible) ? [...visible] : [];
      const conds = n.config?.join_conditions;
      joinConditionRows.value =
        Array.isArray(conds) && conds.length > 0
          ? (
              conds as Array<{
                id?: string;
                leftField?: string;
                rightField?: string;
                left_field?: string;
                right_field?: string;
              }>
            ).map((x, idx) => ({
              id: x.id || `jc_${Date.now()}_${idx}`,
              leftField: String(x.leftField ?? x.left_field ?? ''),
              rightField: String(x.rightField ?? x.right_field ?? ''),
            }))
          : [];
    } else {
      joinConditionRows.value = [];
      joinVisibleFieldCodes.value = [];
    }
    if (n?.type === 'output') {
      const c = n.config as Record<string, unknown>;
      const visible = c.output_visible_fields ?? c.outputVisibleFields;
      outputVisibleFieldCodes.value = Array.isArray(visible) ? visible.map((x) => String(x)) : [];
    } else {
      outputVisibleFieldCodes.value = [];
    }
    hydrateMultiJoinFromNode();
    if (n?.type === 'union') {
      unionResultEditingId.value = null;
      unionBranchPicker.value = null;
      unionLastSyncedSchemaSig.value = '';
      hydrateUnionEditorFromNodeConfig();
      nextTick(() => applyUnionSchemaSyncFromUpstream(true));
    } else {
      unionResultEditingId.value = null;
      unionBranchPicker.value = null;
      unionResultFields.value = [];
      unionBranchFieldMaps.value = [];
      unionEmptyFill.value = 'null';
      unionDedupeEnabled.value = false;
      unionDedupeFieldKeys.value = [];
    }
  },
  { immediate: true },
);

watch(
  () => [store.selectedNodeId, outputPreviewData.value.columns.join('|')] as const,
  () => {
    const n = store.selectedNode;
    if (!n || n.type !== 'output') return;
    if (!outputPreviewData.value.columns.length) return;
    if (!isOutputPreviewColumnListTrustworthy()) return;
    const c = n.config as Record<string, unknown>;
    outputVisibleFieldCodes.value = hydrateVisiblePreviewColumns(
      c.output_visible_fields ?? c.outputVisibleFields,
      outputPreviewData.value.columns,
      outputPreviewData.value.labels,
    );
    // 不在此 watch 写回 node.config：避免预览列异步变全时把已保存的 output_visible_fields 截断并污染画布数据
  },
);

watch(
  () =>
    [
      store.selectedNodeId,
      joinAvailableColumns.value.join('|'),
      columnLabelList(joinAvailableColumns.value, joinPreviewLabels.value).join('|'),
    ] as const,
  () => {
    const n = store.selectedNode;
    if (!n || n.type !== 'join') return;
    if (!joinAvailableColumns.value.length) return;
    joinVisibleFieldCodes.value = hydrateVisiblePreviewColumns(
      n.config?.join_visible_fields,
      joinAvailableColumns.value,
      joinPreviewLabels.value,
      [...joinLeftFieldOptions.value, ...joinRightFieldOptions.value],
    );
    // 不在此 watch 写回 node.config：预览列 key 异步到达时禁止把对不上的旧 token 滤空后改成全选
  },
);

watch(
  () =>
    [
      store.selectedNodeId,
      joinIncomingSourceCodes.value.left,
      joinIncomingSourceCodes.value.right,
    ] as const,
  async () => {
    const selected = store.selectedNode;
    if (!selected || selected.type !== 'join') return;
    const appId = resolveAppId();
    const targets = [
      joinIncomingSourceCodes.value.left,
      joinIncomingSourceCodes.value.right,
    ].filter(Boolean);
    for (const sourceCode of targets) {
      if (joinSourceFieldsMap.value[sourceCode]) continue;
      try {
        const resp = await http.get(
          `/api/v1/data-sources/${encodeURIComponent(sourceCode)}/fields`,
          {
            params: { app_id: appId },
          },
        );
        const fields = Array.isArray(resp?.data?.data?.fields) ? resp.data.data.fields : [];
        joinSourceFieldsMap.value[sourceCode] = fields
          .map((row: unknown) => normalizeApiFieldRow(row))
          .filter((x: InputSourceFieldItem | null): x is InputSourceFieldItem => x !== null)
          .map((f) => ({
            code: f.field_code,
            name: f.field_name,
            fieldCode: f.field_code,
            type: f.field_type,
          }));
      } catch {
        joinSourceFieldsMap.value[sourceCode] = [];
      }
    }
  },
);

watch(
  () => store.selectedNodeId,
  async () => {
    const selected = store.selectedNode;
    if (
      !selected ||
      (selected.type !== 'output' &&
        selected.type !== 'aggregate' &&
        !isColumnSettingNodeType(selected.type) &&
        selected.type !== 'row_filter' &&
        selected.type !== 'dedupe')
    ) {
      return;
    }
    await prefetchJoinSourcePreviewsForFlowTargets(selected);
  },
);

watch(
  () =>
    [
      store.selectedNodeId,
      joinIncomingSourceCodes.value.left,
      joinIncomingSourceCodes.value.right,
    ] as const,
  async () => {
    const selected = store.selectedNode;
    if (!selected || selected.type !== 'join') return;
    const appId = resolveAppId();
    const targets = [
      joinIncomingSourceCodes.value.left,
      joinIncomingSourceCodes.value.right,
    ].filter(Boolean);
    for (const sourceCode of targets) {
      await ensureSourcePreviewEntry(sourceCode, appId);
    }
  },
);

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
    const selected = store.selectedNode;
    if (!selected) return;

    if (
      selected.type === 'aggregate' ||
      isColumnSettingNodeType(selected.type) ||
      selected.type === 'row_filter' ||
      selected.type === 'dedupe'
    ) {
      await prefetchJoinSourcePreviewsForFlowTargets(selected);
      return;
    }

    if (selected.type === 'join') {
      const appId = resolveAppId();
      const targets = [...new Set(collectLeafDatasetCodes(selected.id))].filter(Boolean);
      for (const sourceCode of targets) {
        await ensureSourcePreviewEntry(sourceCode, appId);
      }
      return;
    }

    if (selected.type !== 'union' && selected.type !== 'multi_join') return;
    const appId = resolveAppId();
    const targets = [...new Set(collectLeafDatasetCodes(selected.id))].filter(Boolean);
    for (const sourceCode of targets) {
      await ensureSourcePreviewEntry(sourceCode, appId);
    }
  },
);

watch(
  () => [store.selectedNodeId, unionIncomingFromKey.value] as const,
  () => {
    const n = store.selectedNode;
    if (!n || n.type !== 'union') return;
    const bc = incomingEdgesToNodeSorted(n.id).length;
    if (bc < 1) return;
    const next = [...unionBranchFieldMaps.value];
    while (next.length < bc) next.push({});
    const trimmed = next.slice(0, bc).map((m) => {
      const o = { ...m };
      for (const rf of unionResultFields.value) {
        const k = String(rf.key ?? '').trim();
        if (k && !(k in o)) o[k] = '';
      }
      return o;
    });
    unionBranchFieldMaps.value = trimmed;
  },
);

const unionUpstreamSchemaFingerprint = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return '';
  const branches = buildUnionBranchUpstreamMeta(n.id);
  return `${unionIncomingFromKey.value}|${unionPreviewReadinessKey.value}|${unionSchemaSignature(branches)}`;
});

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
    applyUnionSchemaSyncFromUpstream(false);
  },
);

const joinValidationErrors = computed(() => {
  const selected = store.selectedNode;
  if (!selected || selected.type !== 'join') return [];
  const errs: string[] = [];
  const hasValidCondition = joinConditionRows.value.some((x) => x.leftField && x.rightField);
  if (selectedJoinIncomingCount.value < 2) errs.push('最少需要2条入线');
  if (selectedJoinOutgoingCount.value < 1) errs.push('最少需要1条出线');
  if (selectedJoinIncomingCount.value >= 2 && !hasValidCondition)
    errs.push('至少配置1个有效连接字段');
  return errs;
});

/** 清洗节点：与画布校验一致的三类提示（入线 / 出线 / 有效输出字段） */
const cleanValidationErrors = computed(() => {
  const selected = store.selectedNode;
  if (!selected || !isColumnSettingNodeType(selected.type)) return [];
  const errs: string[] = [];
  const inc = store.edges.filter((e) => e.to === selected.id).length;
  const out = selectedFilterOutgoingCount.value;
  if (inc < 1) errs.push('最少需要1条入线');
  else if (inc > 1) errs.push('须仅有1条入线');
  if (out < 1) errs.push('最少需要1条出线');
  const norm = normalizeCleanConfig((selected.config ?? {}) as Record<string, unknown>);
  const hasValidFormula = norm.formula_fields.some((ff) => {
    if (ff.name.trim() === '') return false;
    const k = ff.calc_kind ?? 'formula';
    if (k === 'rank' || k === 'cumulative')
      return Boolean((ff.source_field ?? ff.expression).trim());
    return ff.expression.trim() !== '';
  });
  const hasEnabledField = norm.selected_fields.some((f) => f.enabled && f.name.trim() !== '');
  if (!hasValidFormula && !hasEnabledField) errs.push('至少选择1个有效字段');
  return errs;
});

const unionValidationErrors = computed(() => {
  const selected = store.selectedNode;
  if (!selected || selected.type !== 'union') return [];
  const errs: string[] = [];
  if (selectedUnionIncomingCount.value < 2) errs.push('最少需要2条入线');
  if (selectedUnionOutgoingCount.value < 1) errs.push('最少需要1条出线');
  const bc = selectedUnionIncomingCount.value;
  if (bc >= 2) {
    const named = unionResultFields.value.filter((r) => String(r.key ?? '').trim() !== '');
    const anyBranchFilled = unionBranchFieldMaps.value.some((m, bi) => {
      if (bi >= bc) return false;
      return Object.values(m).some((v) => String(v ?? '').trim() !== '');
    });
    if (named.length === 0) {
      if (!anyBranchFilled) errs.push('至少选择1个有效字段');
      else errs.push('请填写合并结果中的输出列名');
    } else {
      const anyNamedMapped = named.some((rf) => {
        const k = String(rf.key).trim();
        return unionBranchFieldMaps.value
          .slice(0, bc)
          .some((m) => String(m[k] ?? '').trim() !== '');
      });
      if (!anyNamedMapped) errs.push('至少选择1个有效字段');
    }
    const keyCounts = new Map<string, number>();
    for (const rf of named) {
      const k = String(rf.key).trim();
      keyCounts.set(k, (keyCounts.get(k) ?? 0) + 1);
    }
    for (const [k, count] of keyCounts) {
      if (count > 1) errs.push(`输出列名「${k}」重复，请删除或重命名`);
    }
    for (const rf of named) {
      const k = String(rf.key).trim();
      const bf = unionBranchFieldMaps.value.slice(0, bc).map((m) => String(m[k] ?? '').trim());
      if (bf.length < bc) {
        errs.push('字段映射与入线数不一致');
        break;
      }
      if (!bf.some((x) => x !== '')) {
        errs.push(`输出列「${k}」至少在一个分支上选择源字段`);
        break;
      }
    }
  }
  return errs;
});

/** 将右侧检查器中的字段勾选写入输入节点 config，供保存接口映射到 select_fields_json */
function syncInputFieldCodesToNode(): void {
  const n = store.selectedNode;
  if (!n || n.type !== 'input') return;
  n.config = {
    ...n.config,
    select_field_codes: [...selectedFieldCodes.value],
  };
  pruneDownstreamAfterInputFieldChange(n.id);
}

/** 上游输入节点可见列变化后，裁剪下游节点配置中已不可用的字段引用 */
function pruneDownstreamAfterInputFieldChange(inputNodeId: string): void {
  const queue: string[] = [];
  for (const e of store.edges) {
    if (e.from === inputNodeId) queue.push(e.to);
  }
  const seen = new Set<string>();
  while (queue.length) {
    const nodeId = queue.shift()!;
    if (seen.has(nodeId)) continue;
    seen.add(nodeId);
    pruneNodeConfigToDirectUpstream(nodeId);
    for (const e of store.edges) {
      if (e.from === nodeId) queue.push(e.to);
    }
  }
}

function pruneNodeConfigToDirectUpstream(nodeId: string): void {
  const node = store.nodes.find((x) => x.id === nodeId);
  if (!node) return;
  const inc = incomingEdgesToNodeSorted(nodeId);
  if (!inc[0]) return;
  const upShape = buildUpstreamPreviewShape(inc[0].from, new Set());
  const upCols = new Set(upShape.columns);

  if (isColumnSettingNodeType(node.type)) {
    const cfg = (node.config ?? {}) as Record<string, unknown>;
    const sf = cfg.selected_fields ?? cfg.selectedFields;
    if (Array.isArray(sf)) {
      const next = sf.filter((row) => {
        if (!row || typeof row !== 'object') return false;
        const o = row as Record<string, unknown>;
        const name = String(o.name ?? '').trim();
        const src = String(o.source_column ?? o.sourceColumn ?? name).trim();
        return (name !== '' && upCols.has(name)) || (src !== '' && upCols.has(src));
      });
      if (next.length !== sf.length) {
        node.config = { ...node.config, selected_fields: next };
      }
    }
  }

  if (node.type === 'row_filter') {
    if (upCols.size === 0) {
      return;
    }
    const cfg = readRowFilterConfig(node.config as Record<string, unknown>);
    const remapped = remapRowFilterConditions(cfg.conditions, upShape.columns, upShape.labels);
    const nextConds = remapped.filter((c) => upCols.has(c.fieldCode) || upCols.has(c.fieldName));
    if (JSON.stringify(nextConds) !== JSON.stringify(cfg.conditions)) {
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
      };
    }
  }

  if (node.type === 'dedupe') {
    const cfg = readDedupeConfig(node.config as Record<string, unknown>);
    const nextFields = cfg.fields.filter((f) => upCols.has(f.fieldCode) || upCols.has(f.fieldName));
    if (nextFields.length !== cfg.fields.length) {
      node.config = {
        ...node.config,
        dedupe_fields: nextFields.map((f) => ({
          fieldCode: f.fieldCode,
          fieldName: f.fieldName,
          fieldType: f.fieldType,
        })),
      };
    }
  }
}

/** 从节点 config 回显字段勾选；未配置时默认全选（与后端 select_fields_json=null 一致） */
function hydrateInputSelectedFieldCodes(allFieldCodes: string[]): void {
  const n = store.selectedNode;
  if (!n || n.type !== 'input') {
    selectedFieldCodes.value = [];
    return;
  }
  const codeSet = new Set(allFieldCodes);
  const nameToCode = new Map(
    inputFields.value
      .filter((f) => f.field_name && f.field_code)
      .map((f) => [f.field_name, f.field_code] as const),
  );
  const raw = n.config?.select_field_codes ?? n.config?.selectFieldCodes;
  if (!Array.isArray(raw)) {
    selectedFieldCodes.value = [...allFieldCodes];
    return;
  }
  if (raw.length === 0) {
    selectedFieldCodes.value = [];
    return;
  }
  const picked = raw
    .map((x) => {
      const s = String(x);
      if (codeSet.has(s)) return s;
      const byName = nameToCode.get(s);
      return byName && codeSet.has(byName) ? byName : '';
    })
    .filter(Boolean);
  selectedFieldCodes.value = picked.length > 0 ? picked : [...allFieldCodes];
}

const selectedMultiJoinIncomingCount = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'multi_join') return 0;
  return incomingEdgesToNodeSorted(n.id).length;
});

const multiJoinLabels: MultiJoinUiLabels = {
  wait2: '连接至少 2 条入线后，才可配置多表联查。',
  unknownType: '未知类型',
  dimMap: '维度字段映射',
  dimHint: '每列一张输入表，每行一组字段对应关系；下拉列出该表全部字段。',
  filterEmpty: '过滤空值',
  sourceMeta: '{name}\n表：{table}\n字段数：{count}\n来源类型：{type}',
  none: '不选择',
  del: '删除',
  addDim: '添加',
  measures: '指标',
  measureHint: '点名添加聚合或跨指标公式；输出列名供下游列设置引用。',
  addMeasure: '添加指标',
  edit: '编辑',
  unnamed: '未命名指标',
  drag: '拖拽排序',
};

const multiJoinMeasureDialogLabels: MultiJoinMeasureDialogLabels = {
  createTitle: '添加指标',
  editTitle: '编辑指标',
  name: '指标名称',
  namePh: '例如：领料数量',
  formula: '公式 =',
  copy: '复制',
  close: '关闭',
  cancel: '取消',
  save: '保存',
  needNameExpr: '请填写指标名称与公式',
  aggVars: '聚合变量',
  measures: '指标',
  search: '搜索字段…',
  emptyFields: '该表暂无字段',
  emptyMeasures: '暂无已添加指标',
  aggSum: 'SUM',
  aggCount: 'COUNT',
  aggMax: 'MAX',
  aggMin: 'MIN',
};

/** 将 utils/multiJoinNodeConfig 的「错误码|参数」渲染为中文（与后端 multiJoinMessage 对齐） */
function formatMultiJoinMessage(raw: string): string {
  const [code, a1, a2] = String(raw).split('|');
  switch (code) {
    case 'MJ_MIN_IN':
      return `至少需要 ${a1} 条入线`;
    case 'MJ_MAX_IN':
      return `最多允许 ${a1} 条入线`;
    case 'MJ_DIM_NO_NAME':
      return '存在未填写输出编码的维度行';
    case 'MJ_DIM_DUP':
      return `维度输出编码重复：${a1}`;
    case 'MJ_DIM_NO_FIELD':
      return `维度「${a1}」至少选择 1 个来源字段`;
    case 'MJ_DIM_UNKNOWN_FIELD':
      return `维度「${a1}」在输入${a2}选择了上游不存在的字段`;
    case 'MJ_NEED_DIM':
      return '请至少配置 1 个统一维度';
    case 'MJ_MEASURE_NO_FIELD':
      return '指标须选择来源字段';
    case 'MJ_MEASURE_NO_OUT':
      return '指标须填写输出字段名';
    case 'MJ_MEASURE_NO_EXPR':
      return '指标须填写公式';
    case 'MJ_OUT_DUP':
      return `输出字段重名：${a1}`;
    case 'MJ_MEASURE_BAD_BRANCH':
      return `指标「${a1}」的来源表无效`;
    case 'MJ_MEASURE_FIELD_MISSING':
      return `指标「${a1}」的字段不在来源表中`;
    case 'MJ_MEASURE_NO_DIM':
      return `指标「${a1}」所在输入表未映射任何维度，无法聚合`;
    case 'MJ_MEASURE_BAD_EXPR':
      return `指标「${a1}」的公式无法解析`;
    case 'MJ_MEASURE_BAD_TABLE':
      return `指标公式引用了未知来源表「${a1}」`;
    case 'MJ_WARN_DIM_EMPTY':
      return `维度「${a1}」在输入${a2}未选字段，该表不参与此维度对齐`;
    default:
      return raw;
  }
}

/** 各分支上游概览（表名/字段数/来源类型/可选列），供维度与指标下拉使用 */
const multiJoinSources = computed<MultiJoinSourceRow[]>(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'multi_join') return [];
  return incomingEdgesToNodeSorted(n.id).map((e, idx) => {
    const from = store.nodes.find((x) => x.id === e.from);
    const shape = buildUpstreamPreviewShape(e.from, new Set());
    const code = primaryDatasetCodeFromNodeId(e.from);
    const columnTypes: Record<string, string> = {};
    if (code) {
      for (const col of shape.columns) {
        const t = unionLookupFieldType(code, col);
        if (t) columnTypes[col] = t;
      }
    }
    return {
      name: from ? displayNodeTitle(from) : `输入${idx + 1}`,
      tableName: code,
      fieldCount: shape.columns.length,
      sourceType: code ? String(sourceTypeByCode.value[code] ?? '') : '',
      columns: shape.columns,
      columnTypes,
      columnLabels: shape.labels ?? {},
    };
  });
});

const multiJoinEditorNorm = computed(() => ({
  join_strategy: multiJoinStrategy.value,
  filter_empty_dims: multiJoinFilterEmpty.value,
  dimensions: multiJoinDimensions.value,
  measures: multiJoinMeasures.value,
}));

const multiJoinValidationErrors = computed(() =>
  collectMultiJoinConfigErrors(
    multiJoinEditorNorm.value,
    selectedMultiJoinIncomingCount.value,
    multiJoinSources.value.map((s) => s.columns),
    multiJoinSources.value.map((s) => s.name),
  ).map(formatMultiJoinMessage),
);

const multiJoinWarningList = computed(() =>
  multiJoinWarnings(multiJoinEditorNorm.value, selectedMultiJoinIncomingCount.value).map(
    formatMultiJoinMessage,
  ),
);

const multiJoinPreviewData = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'multi_join') return { columns: [], rows: [] };
  return buildUpstreamPreviewShape(n.id, new Set());
});

function multiJoinDimsHaveMappedFields(dims: MultiJoinDimension[]): boolean {
  return dims.some((d) => d.fields.some((f) => String(f ?? '').trim() !== ''));
}

function hydrateMultiJoinFromNode(): void {
  const n = store.selectedNode;
  if (!n || n.type !== 'multi_join') {
    multiJoinSyncPaused = true;
    try {
      multiJoinStrategy.value = 'full_dimension';
      multiJoinDimensions.value = [];
      multiJoinMeasures.value = [];
      multiJoinFilterEmpty.value = false;
    } finally {
      multiJoinSyncPaused = false;
    }
    return;
  }
  multiJoinSyncPaused = true;
  try {
    const incoming = incomingEdgesToNodeSorted(n.id).length;
    const norm = parseMultiJoinConfig(n.config as Record<string, unknown>, incoming);
    multiJoinStrategy.value = norm.join_strategy;
    multiJoinDimensions.value = norm.dimensions;
    multiJoinMeasures.value = norm.measures;
    multiJoinFilterEmpty.value = Boolean(norm.filter_empty_dims);
    ensureDefaultMultiJoinDimension();
  } finally {
    multiJoinSyncPaused = false;
  }
  syncMultiJoinConfigToNode();
}

function syncMultiJoinConfigToNode(): void {
  if (multiJoinSyncPaused) return;
  const n = store.selectedNode;
  if (!n || n.type !== 'multi_join') return;
  const names = multiJoinSources.value.map((s) => s.name);
  const prev = (n.config as Record<string, unknown> | undefined)?.source_labels;
  const labels =
    names.length > 0 ? names : Array.isArray(prev) ? prev.map((x) => String(x ?? '')) : [];
  n.config = { ...n.config, ...serializeMultiJoinConfig(multiJoinEditorNorm.value, labels) };
}

function onAddMultiJoinDimension(): void {
  multiJoinDimensions.value = addMultiJoinDimension(
    multiJoinEditorNorm.value,
    selectedMultiJoinIncomingCount.value,
  ).dimensions;
  syncMultiJoinConfigToNode();
}

/** 入线已齐且还没有对应行时自动铺一行，避免只看到表头 */
function ensureDefaultMultiJoinDimension(): void {
  const n = store.selectedNode;
  if (!n || n.type !== 'multi_join') return;
  if (selectedMultiJoinIncomingCount.value < 2 && incomingEdgesToNodeSorted(n.id).length < 2)
    return;
  if (multiJoinDimensions.value.length > 0) return;
  const saved = parseMultiJoinConfig(
    n.config as Record<string, unknown>,
    Math.max(incomingEdgesToNodeSorted(n.id).length, selectedMultiJoinIncomingCount.value),
  );
  if (saved.dimensions.length > 0) {
    multiJoinDimensions.value = saved.dimensions;
    multiJoinMeasures.value = saved.measures;
    return;
  }
  onAddMultiJoinDimension();
}

function onRemoveMultiJoinDimension(id: string): void {
  multiJoinDimensions.value = multiJoinDimensions.value.filter((d) => d.id !== id);
  syncMultiJoinConfigToNode();
}

function onAddMultiJoinMeasure(): void {
  multiJoinMeasureDialogMode.value = 'create';
  multiJoinMeasureEditing.value = null;
  multiJoinMeasureDialogOpen.value = true;
}

function onEditMultiJoinMeasure(id: string): void {
  const m = multiJoinMeasures.value.find((x) => x.id === id);
  if (!m) return;
  multiJoinMeasureDialogMode.value = 'edit';
  multiJoinMeasureEditing.value = m;
  multiJoinMeasureDialogOpen.value = true;
}

function onRemoveMultiJoinMeasure(id: string): void {
  multiJoinMeasures.value = multiJoinMeasures.value.filter((x) => x.id !== id);
  syncMultiJoinConfigToNode();
}

function onSaveMultiJoinMeasure(m: MultiJoinMeasure): void {
  const idx = multiJoinMeasures.value.findIndex((x) => x.id === m.id);
  if (idx >= 0) {
    const next = [...multiJoinMeasures.value];
    next[idx] = m;
    multiJoinMeasures.value = next;
  } else {
    multiJoinMeasures.value = [...multiJoinMeasures.value, m];
  }
  syncMultiJoinConfigToNode();
}

const multiJoinMeasurePriorList = computed(() => {
  const named = (list: MultiJoinMeasure[]) =>
    list.filter((m) => String(m.output_field ?? '').trim() !== '');
  if (multiJoinMeasureDialogMode.value === 'create' || !multiJoinMeasureEditing.value) {
    return named(multiJoinMeasures.value);
  }
  const idx = multiJoinMeasures.value.findIndex((m) => m.id === multiJoinMeasureEditing.value?.id);
  return named(multiJoinMeasures.value.slice(0, Math.max(idx, 0)));
});

const multiJoinMeasureInitialExpression = computed(() => {
  const m = multiJoinMeasureEditing.value;
  if (!m) return '';
  return measureExpressionForEditor(
    m,
    multiJoinSources.value.map((s) => s.name),
  );
});

watch(
  [multiJoinStrategy, multiJoinDimensions, multiJoinMeasures, multiJoinFilterEmpty],
  () => {
    syncMultiJoinConfigToNode();
  },
  { deep: true },
);

/** 入线增减后对齐各维度的分支列数；入线为 0 时不裁切，避免回显前把已保存映射冲空 */
watch(selectedMultiJoinIncomingCount, (count) => {
  if (multiJoinSyncPaused) return;
  const n = store.selectedNode;
  if (!n || n.type !== 'multi_join') return;
  if (count < 1) return;
  const fromNode = parseMultiJoinConfig(n.config as Record<string, unknown>, count);
  const editorEmpty = !multiJoinDimsHaveMappedFields(multiJoinDimensions.value);
  const savedHasFields = multiJoinDimsHaveMappedFields(fromNode.dimensions);
  if (editorEmpty && savedHasFields) {
    multiJoinDimensions.value = fromNode.dimensions;
    multiJoinMeasures.value = fromNode.measures;
  } else {
    multiJoinDimensions.value = multiJoinDimensions.value.map((d) => ({
      ...d,
      fields: padMultiJoinBranchFields(d.fields, count),
    }));
    multiJoinMeasures.value = multiJoinMeasures.value.filter(
      (m) => m.kind === 'formula' || (m.branch_index >= 0 && m.branch_index < Math.max(count, 1)),
    );
  }
  ensureDefaultMultiJoinDimension();
});

function flushInspectorToNodeConfigs(): string | null {
  syncJoinConditionsToNode();
  syncJoinVisibleFieldsToNode();
  syncUnionConfigToNode();
  syncMultiJoinConfigToNode();
  syncInputFieldCodesToNode();
  const outputError = normalizeAllOutputVisibleFields();
  if (outputError) return outputError;
  syncOutputVisibleFieldsToNode();
  return null;
}

/**
 * 每个输出节点按上游列裁剪非空选择，不要求当前正打开该节点。
 * 上游列还没加载时跳过，避免把已保存选择清掉。
 */
function normalizeAllOutputVisibleFields(): string | null {
  for (const n of store.nodes) {
    if (n.type !== 'output') continue;
    const edge = store.edges.find((e) => e.to === n.id);
    if (!edge) continue;
    const shape = buildUpstreamPreviewShape(edge.from, new Set());
    if (!shape.columns.length) continue;
    const cfg = (n.config ?? {}) as Record<string, unknown>;
    const stored = Object.hasOwn(cfg, 'output_visible_fields')
      ? cfg.output_visible_fields
      : cfg.outputVisibleFields;
    const selected = store.selectedNodeId === n.id;
    let source: unknown = stored;
    if (
      selected &&
      outputVisibleFieldCodes.value.length === 0 &&
      Array.isArray(stored) &&
      stored.length > 0
    ) {
      const judged = normalizeOutputVisibleFieldsForSave(stored, shape.columns, shape.labels);
      if (judged.status === 'none_matched') return OUTPUT_VISIBLE_NONE_MATCHED_MESSAGE;
      source = [];
    } else if (selected) {
      source = [...outputVisibleFieldCodes.value];
    }
    const result = normalizeOutputVisibleFieldsForSave(source, shape.columns, shape.labels);
    if (result.status === 'none_matched') return OUTPUT_VISIBLE_NONE_MATCHED_MESSAGE;
    if (result.status !== 'kept') continue;
    n.config = { ...n.config, output_visible_fields: [...result.columns] };
    if (selected) outputVisibleFieldCodes.value = [...result.columns];
  }
  return null;
}

function syncJoinConditionsToNode(): void {
  const n = store.selectedNode;
  if (!n || n.type !== 'join') return;
  n.config = {
    ...n.config,
    join_type: joinType.value,
    join_conditions: joinConditionRows.value.map((x) => ({ ...x })),
  };
}

function syncJoinVisibleFieldsToNode(): void {
  const n = store.selectedNode;
  if (!n || n.type !== 'join') return;
  n.config = {
    ...n.config,
    join_visible_fields: [...joinVisibleFieldCodes.value],
  };
}

function isJoinVisible(code: string): boolean {
  return joinVisibleFieldCodes.value.includes(code);
}

function toggleJoinVisible(code: string): void {
  if (isJoinVisible(code)) {
    joinVisibleFieldCodes.value = joinVisibleFieldCodes.value.filter((x) => x !== code);
  } else {
    joinVisibleFieldCodes.value = [...joinVisibleFieldCodes.value, code];
  }
  syncJoinVisibleFieldsToNode();
}

function syncOutputVisibleFieldsToNode(): void {
  const n = store.selectedNode;
  if (!n || n.type !== 'output') return;
  n.config = {
    ...n.config,
    output_visible_fields: [...outputVisibleFieldCodes.value],
  };
}

function syncUnionConfigToNode(): void {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return;
  normalizeUnionEditorState();
  const inc = incomingEdgesToNodeSorted(n.id);
  const prev = { ...(n.config as Record<string, unknown>) };
  delete prev.union_column_mappings;
  delete prev.unionColumnMappings;
  const fields = unionResultFields.value
    .map((r) => {
      const key = String(r.key ?? '').trim();
      if (!key) return null;
      const row: Record<string, unknown> = { id: r.id, key };
      const sc = String(r.source_column ?? '').trim();
      const ft = String(r.field_type ?? '').trim();
      if (sc) row.source_column = sc;
      if (ft) row.field_type = ft;
      return row;
    })
    .filter((r): r is Record<string, unknown> => r !== null);
  const validKeys = new Set(fields.map((r) => r.key));
  unionDedupeFieldKeys.value = unionDedupeFieldKeys.value.filter((k) => validKeys.has(k));
  const maps = inc.map((_, bi) => ({
    branch_index: bi,
    field_map: { ...(unionBranchFieldMaps.value[bi] ?? {}) },
  }));
  n.config = {
    ...prev,
    union_mode: 'union_all',
    result_fields: fields,
    source_mappings: maps,
    union_empty_fill: unionEmptyFill.value,
    union_dedupe_enabled: unionDedupeEnabled.value,
    union_dedupe_fields: unionDedupeFieldKeys.value.map((k) => String(k).trim()).filter(Boolean),
  };
}

function onUnionPostProcessChange(): void {
  syncUnionConfigToNode();
}

function moveUnionResultColumn(id: string, delta: number): void {
  const idx = unionResultFields.value.findIndex((x) => x.id === id);
  if (idx < 0) return;
  const next = idx + delta;
  if (next < 0 || next >= unionResultFields.value.length) return;
  const arr = [...unionResultFields.value];
  const [item] = arr.splice(idx, 1);
  arr.splice(next, 0, item);
  unionResultFields.value = arr;
  syncUnionConfigToNode();
}

function onUnionColumnDragStart(id: string, ev: DragEvent): void {
  unionColumnDragId.value = id;
  if (ev.dataTransfer) {
    ev.dataTransfer.setData('text/plain', id);
    ev.dataTransfer.effectAllowed = 'move';
  }
}

function onUnionColumnDragOver(ev: DragEvent): void {
  ev.preventDefault();
  if (ev.dataTransfer) ev.dataTransfer.dropEffect = 'move';
}

function onUnionColumnDrop(targetId: string, ev: DragEvent): void {
  ev.preventDefault();
  const fromId = unionColumnDragId.value ?? ev.dataTransfer?.getData('text/plain') ?? '';
  unionColumnDragId.value = null;
  if (!fromId || fromId === targetId) return;
  const fromIdx = unionResultFields.value.findIndex((x) => x.id === fromId);
  const toIdx = unionResultFields.value.findIndex((x) => x.id === targetId);
  if (fromIdx < 0 || toIdx < 0 || fromIdx === toIdx) return;
  const arr = [...unionResultFields.value];
  const [item] = arr.splice(fromIdx, 1);
  arr.splice(toIdx, 0, item);
  unionResultFields.value = arr;
  syncUnionConfigToNode();
}

function onUnionColumnDragEnd(): void {
  unionColumnDragId.value = null;
}

function toggleUnionDedupeField(key: string, checked: boolean): void {
  const k = String(key ?? '').trim();
  if (!k) return;
  const set = new Set(unionDedupeFieldKeys.value);
  if (checked) set.add(k);
  else set.delete(k);
  unionDedupeFieldKeys.value = [...set];
  syncUnionConfigToNode();
}

function onUnionResultColumnFocus(rf: UnionResultField): void {
  unionResultKeySnapshotById.value = {
    ...unionResultKeySnapshotById.value,
    [rf.id]: String(rf.key ?? '').trim(),
  };
}

function onUnionResultColumnBlur(rf: UnionResultField): void {
  const snap = { ...unionResultKeySnapshotById.value };
  const oldK = snap[rf.id] ?? '';
  delete snap[rf.id];
  unionResultKeySnapshotById.value = snap;

  const newK = String(rf.key ?? '').trim();
  if (oldK === newK) {
    syncUnionConfigToNode();
    return;
  }
  if (newK !== '') {
    const dup = unionResultFields.value.some(
      (x) => x.id !== rf.id && String(x.key ?? '').trim() === newK,
    );
    if (dup) {
      rf.key = oldK;
      syncUnionConfigToNode();
      return;
    }
  }
  if (oldK && newK && oldK !== newK) {
    unionBranchFieldMaps.value = unionBranchFieldMaps.value.map((m) => {
      const o = { ...m };
      if (!Object.hasOwn(o, oldK)) {
        return o;
      }
      const v = o[oldK] ?? '';
      delete o[oldK];
      o[newK] = v;
      return o;
    });
  } else if (oldK && newK === '') {
    unionBranchFieldMaps.value = unionBranchFieldMaps.value.map((m) => {
      const o = { ...m };
      delete o[oldK];
      return o;
    });
  }
  syncUnionConfigToNode();
}

function addUnionColumnMappingRow(): void {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return;
  const bc = Math.max(1, incomingEdgesToNodeSorted(n.id).length);
  const id = newUnionFieldId();
  const placeholder = `列_${unionResultFields.value.length + 1}`;
  unionResultFields.value = [...unionResultFields.value, { id, key: placeholder }];
  const maps = [...unionBranchFieldMaps.value];
  while (maps.length < bc) maps.push({});
  for (let bi = 0; bi < bc; bi++) {
    maps[bi] = { ...maps[bi], [placeholder]: '' };
  }
  unionBranchFieldMaps.value = maps.slice(0, bc);
  syncUnionConfigToNode();
}

function removeUnionColumnMappingRow(id: string): void {
  const hit = unionResultFields.value.find((x) => x.id === id);
  if (!hit) return;
  const k = String(hit.key ?? '').trim();
  unionResultFields.value = unionResultFields.value.filter((x) => x.id !== id);
  if (k) {
    unionBranchFieldMaps.value = unionBranchFieldMaps.value.map((m) => {
      const o = { ...m };
      delete o[k];
      return o;
    });
  }
  normalizeUnionEditorState();
  syncUnionConfigToNode();
}

function onUnionBranchFieldChange(
  resultKey: string,
  branchIndex: number,
  value: string | Event,
): void {
  const k = String(resultKey ?? '').trim();
  if (!k) return;
  const v =
    typeof value === 'string' ? value : String((value.target as HTMLSelectElement).value ?? '');
  const maps = [...unionBranchFieldMaps.value];
  const m = { ...(maps[branchIndex] ?? {}) };
  m[k] = v;
  maps[branchIndex] = m;
  unionBranchFieldMaps.value = maps;
  syncUnionConfigToNode();
}

function unionBranchColumnOptions(branchIndex: number): string[] {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return [];
  const inc = incomingEdgesToNodeSorted(n.id);
  const e = inc[branchIndex];
  if (!e) return [];
  return buildUpstreamPreviewShape(e.from, new Set()).columns;
}

function unionBranchColumnLabel(branchIndex: number, col: string): string {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return col;
  const inc = incomingEdgesToNodeSorted(n.id);
  const e = inc[branchIndex];
  if (!e) return col;
  const shape = buildUpstreamPreviewShape(e.from, new Set());
  return displayColumnLabel(col, shape.labels);
}

const unionBranchHeaders = computed(() => {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return [] as string[];
  return incomingEdgesToNodeSorted(n.id).map((e, idx) => {
    const from = store.nodes.find((x) => x.id === e.from);
    const name = from?.name ?? `分支${idx + 1}`;
    if (idx === 0) {
      return `主表 · ${name}`;
    }
    return `输入表 ${idx + 1} · ${name}`;
  });
});

/** 合并分支根节点对应的主数据源编码（用于字段类型展示；嵌套 join 时取左表） */
function unionBranchPrimaryDatasetCode(branchIndex: number): string {
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return '';
  const inc = incomingEdgesToNodeSorted(n.id);
  const edge = inc[branchIndex];
  if (!edge) return '';
  return primaryDatasetCodeFromNodeId(edge.from);
}

function primaryDatasetCodeFromNodeId(nodeId: string): string {
  const node = store.nodes.find((x) => x.id === nodeId);
  if (!node) return '';
  if (node.type === 'input') return String(node.config?.datasetCode ?? '').trim();
  if (node.type === 'join') {
    const { left } = getJoinIncomingSourceCodesByNodeId(node.id);
    return left || '';
  }
  if (node.type === 'union' || node.type === 'multi_join') {
    const inc = incomingEdgesToNodeSorted(node.id);
    const first = inc[0];
    return first ? primaryDatasetCodeFromNodeId(first.from) : '';
  }
  return '';
}

function directInputCatalogFieldType(filterNodeId: string, fieldKey: string): string {
  const incoming = incomingEdgesToNodeSorted(filterNodeId);
  if (incoming.length !== 1) return '';
  const parent = store.nodes.find((node) => node.id === incoming[0]?.from);
  if (!parent || parent.type !== 'input') return '';
  const config = (parent.config ?? {}) as Record<string, unknown>;
  const datasetCode = String(config.datasetCode ?? config.dataset_code ?? '').trim();
  return unionLookupFieldType(datasetCode, fieldKey);
}

function unionLookupFieldType(datasetCode: string, fieldKey: string): string {
  const k = String(fieldKey ?? '').trim();
  if (!k || !datasetCode) return '';
  const opts = joinSourceFieldsMap.value[datasetCode];
  if (!opts?.length) return '';
  const hit = opts.find((o) => o.code === k || o.name === k || o.fieldCode === k);
  return hit?.type ? String(hit.type) : '';
}

/** 从各分支已选字段推断输出列类型（取首个非空分支） */
function unionMappingColumnInferredType(rf: UnionResultField): string {
  const saved = String(rf.field_type ?? '').trim();
  if (saved) return saved;
  const n = store.selectedNode;
  if (!n || n.type !== 'union') return '';
  const k = String(rf.key ?? '').trim();
  if (!k) return '';
  const bc = incomingEdgesToNodeSorted(n.id).length;
  for (let bi = 0; bi < bc; bi++) {
    const fk = String(unionBranchFieldMaps.value[bi]?.[k] ?? '').trim();
    if (!fk) continue;
    const ds = unionBranchPrimaryDatasetCode(bi);
    const t = unionLookupFieldType(ds, fk);
    if (t) return t;
  }
  return '';
}

function unionFieldTypeBadgeShort(rawType: string): string {
  if (!rawType) return 'abc';
  const t = rawType.toLowerCase();
  if (t.includes('array') || t.includes('json') || t.includes('[]') || t === 'arr') return 'ARR';
  if (t.includes('date') || t.includes('time')) return 'calendar';
  if (
    t.includes('int') ||
    t.includes('num') ||
    t.includes('decimal') ||
    t.includes('float') ||
    t.includes('double') ||
    t === 'number'
  ) {
    return '123';
  }
  if (t.includes('string') || t.includes('text') || t.includes('char')) return 'abc';
  return 'abc';
}

function unionFieldTypeDataKind(rawType: string): string {
  const s = unionFieldTypeBadgeShort(rawType);
  if (s === 'ARR') return 'arr';
  if (s === 'calendar') return 'calendar';
  if (s === '123') return '123';
  return 'abc';
}

function closeUnionBranchPicker(): void {
  unionBranchPicker.value = null;
}

function openUnionBranchPicker(
  rf: UnionResultField,
  branchIndex: number,
  ev: MouseEvent | KeyboardEvent,
): void {
  if (
    (ev.target as HTMLElement).closest(
      '.union-field-cell__delete, .union-field-cell__order-btn, .union-field-cell__drag',
    )
  )
    return;
  const resultKey = String(rf.key ?? '').trim();
  if (!resultKey) return;
  if (
    unionBranchPicker.value?.rfId === rf.id &&
    unionBranchPicker.value.branchIndex === branchIndex
  ) {
    closeUnionBranchPicker();
    return;
  }
  const el = ev.currentTarget as HTMLElement | null;
  if (!el) return;
  el.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  const rect = el.getBoundingClientRect();
  const vw = window.innerWidth;
  const vh = window.innerHeight;
  const panelW = Math.min(280, Math.max(200, rect.width));
  let left = rect.left;
  if (left + panelW > vw - 8) left = Math.max(8, vw - panelW - 8);

  const spaceBelow = vh - rect.bottom - UNION_PICKER_GAP - 12;
  const spaceAbove = rect.top - UNION_PICKER_GAP - 12;
  let placement: 'below' | 'above' = 'below';
  let maxHeight = Math.min(UNION_PICKER_MAX_H, Math.max(UNION_PICKER_MIN_H, spaceBelow));
  let top = rect.bottom + UNION_PICKER_GAP;

  if (spaceBelow < UNION_PICKER_MIN_H && spaceAbove > spaceBelow) {
    placement = 'above';
    maxHeight = Math.min(UNION_PICKER_MAX_H, Math.max(UNION_PICKER_MIN_H, spaceAbove));
    top = Math.max(8, rect.top - UNION_PICKER_GAP - maxHeight);
  }

  unionBranchPicker.value = {
    rfId: rf.id,
    branchIndex,
    left,
    top,
    width: panelW,
    maxHeight,
    placement,
  };
}

function pickUnionBranchOption(value: string): void {
  const p = unionBranchPicker.value;
  closeUnionBranchPicker();
  if (!p) return;
  const rf = unionResultFields.value.find((x) => x.id === p.rfId);
  if (!rf) return;
  const k = String(rf.key ?? '').trim();
  if (!k) return;
  onUnionBranchFieldChange(k, p.branchIndex, value);
}

function clearUnionBranchMappingForCell(rf: UnionResultField, branchIndex: number): void {
  const k = String(rf.key ?? '').trim();
  if (!k) return;
  onUnionBranchFieldChange(k, branchIndex, '');
}

function startUnionResultNameEdit(rf: UnionResultField, ev?: MouseEvent | KeyboardEvent): void {
  if (
    ev &&
    (ev.target as HTMLElement).closest(
      '.union-field-cell__delete, .union-field-cell__order-btn, .union-field-cell__drag',
    )
  )
    return;
  closeUnionBranchPicker();
  onUnionResultColumnFocus(rf);
  unionResultEditingId.value = rf.id;
}

function finishUnionResultNameEdit(rf: UnionResultField): void {
  if (unionResultEditingId.value !== rf.id) return;
  onUnionResultColumnBlur(rf);
  unionResultEditingId.value = null;
}

function unionBranchCellFieldType(branchIndex: number, rf: UnionResultField): string {
  const saved = String(rf.field_type ?? '').trim();
  if (saved) return saved;
  const k = String(rf.key ?? '').trim();
  if (!k) return '';
  const fk = String(unionBranchFieldMaps.value[branchIndex]?.[k] ?? '').trim();
  if (!fk) return '';
  return unionLookupFieldType(unionBranchPrimaryDatasetCode(branchIndex), fk);
}

function unionBranchCellTooltip(branchIndex: number, rf: UnionResultField): string {
  const fk = String(
    unionBranchFieldMaps.value[branchIndex]?.[String(rf.key ?? '').trim()] ?? '',
  ).trim();
  const type = unionBranchCellFieldType(branchIndex, rf);
  const lines: string[] = [];
  if (fk) lines.push(`分支映射：${fk}`);
  const base = unionResultFieldTooltip(rf, type);
  if (base) lines.push(base);
  return lines.join('\n');
}

/** 配置区顶部：画布节点标题（与输出数据集等业务字段独立） */
const selectedNodeNameEdit = computed({
  get(): string {
    return store.selectedNode?.name ?? '';
  },
  set(v: string) {
    const n = store.selectedNode;
    if (!n) return;
    const slice = v.length > 128 ? v.slice(0, 128) : v;
    n.name = slice.trim() === '' ? getDefaultNodeName(n.type) : slice;
  },
});

/** 输出数据集 ↔ config（不修改节点主标题 name；副标题见 {@link nodeCanvasSubtitle}） */
const outputDatasetModel = computed({
  get(): string {
    const n = store.selectedNode;
    if (!n || n.type !== 'output') return '';
    const c = n.config as Record<string, unknown>;
    if (Object.hasOwn(c, 'output_dataset_name') && typeof c.output_dataset_name === 'string') {
      return c.output_dataset_name;
    }
    const camel = c.outputDatasetName;
    if (typeof camel === 'string') return camel;
    return '';
  },
  set(v: string) {
    const n = store.selectedNode;
    if (!n || n.type !== 'output') return;
    const t = v.trim();
    n.config = { ...n.config, output_dataset_name: t };
  },
});

function focusOutputDatasetInput(): void {
  nextTick(() => {
    outputDatasetInputRef.value?.focus();
    outputDatasetInputRef.value?.select();
  });
}

function isOutputVisible(code: string): boolean {
  return outputVisibleFieldCodes.value.includes(code);
}

function outputColumnLabel(col: string): string {
  return displayColumnLabel(col, outputPreviewData.value.labels);
}

function toggleOutputVisible(code: string): void {
  if (isOutputVisible(code)) {
    outputVisibleFieldCodes.value = outputVisibleFieldCodes.value.filter((x) => x !== code);
  } else {
    outputVisibleFieldCodes.value = [...outputVisibleFieldCodes.value, code];
  }
  syncOutputVisibleFieldsToNode();
}

function addJoinCondition(): void {
  const leftDefault = joinLeftFieldOptions.value[0]?.code ?? '';
  const rightDefault = joinRightFieldOptions.value[0]?.code ?? '';
  joinConditionRows.value.push({
    id: `jc_${Date.now()}_${Math.floor(Math.random() * 1000)}`,
    leftField: leftDefault,
    rightField: rightDefault,
  });
  syncJoinConditionsToNode();
}

function removeJoinCondition(id: string): void {
  if (joinConditionRows.value.length <= 1) return;
  joinConditionRows.value = joinConditionRows.value.filter((x) => x.id !== id);
  syncJoinConditionsToNode();
}

/** 子组件 {@link JoinFieldMapper} 行内变更：写回 joinConditionRows 并同步节点 config（不改变保存管线） */
function onJoinRowPatch(p: { id: string; leftField?: string; rightField?: string }): void {
  const row = joinConditionRows.value.find((r) => r.id === p.id);
  if (!row) return;
  if (p.leftField !== undefined) row.leftField = p.leftField;
  if (p.rightField !== undefined) row.rightField = p.rightField;
  syncJoinConditionsToNode();
}

const selectedFilterOutgoingCount = computed(() => {
  const selected = store.selectedNode;
  if (!selected || !isColumnSettingNodeType(selected.type)) return 0;
  return store.edges.filter((e) => e.from === selected.id).length;
});

const selectedInputSourceCode = computed(() => {
  const node = store.selectedNode;
  if (!node || node.type !== 'input') return '';
  const raw = node.config?.datasetCode;
  return typeof raw === 'string' ? raw.trim() : '';
});

const selectedInputSourceName = computed(() => {
  const node = store.selectedNode;
  if (!node || node.type !== 'input') return '';
  return node.name;
});

const inspectorMainFieldItems = computed(() =>
  inputFields.value.filter((f) => f.table_type !== 'sub'),
);
const inspectorSubFieldItems = computed(() =>
  inputFields.value.filter((f) => f.table_type === 'sub'),
);
const showInspectorFieldGroups = computed(() => inspectorSubFieldItems.value.length > 0);

const inputPreviewDisplay = computed(() => {
  const code = selectedInputSourceCode.value;
  if (!code) return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> };
  const entry = previewCache.value[code];
  if (!entry?.columns?.length)
    return { columns: [] as string[], rows: [] as Array<Record<string, unknown>> };
  return buildInputSourcePreviewDisplay(entry, selectedFieldCodes.value, inputFields.value);
});

const inputPreviewColumnLabels = computed(() => {
  const byCode = new Map(inputFields.value.map((f) => [f.field_code, f.field_name]));
  return inputPreviewDisplay.value.columns.map((c) => byCode.get(c) ?? c);
});

const totalFieldCount = computed(() => inputFields.value.length);
const selectedFieldCount = computed(() => selectedFieldCodes.value.length);

/** 预览缓存是否与元数据列名对齐（旧接口曾返回键与 field_name 不一致的对象行） */
function joinPreviewRowsLookMisaligned(
  columns: string[],
  rows: Array<Record<string, unknown>>,
): boolean {
  if (rows.length === 0 || columns.length === 0) return false;
  const first = rows[0];
  if (!first || typeof first !== 'object') return false;
  const probe = columns.slice(0, Math.min(5, columns.length));
  let hits = 0;
  for (const c of probe) {
    if (Object.hasOwn(first, c)) hits++;
  }
  return hits === 0;
}

function shouldRefetchJoinSourcePreview(
  cached: { columns: string[]; rows: Array<Record<string, unknown>> } | undefined,
): boolean {
  if (!cached) return true;
  if (cached.columns.length > 0 && cached.rows.length === 0) return true;
  if (joinPreviewRowsLookMisaligned(cached.columns, cached.rows)) return true;
  return false;
}

const {
  savedFlowId,
  saveLoading,
  publishLoading,
  flowPublishStatus,
  flowPublishVersion,
  flowPublishedAtIso,
  flowDetailLoading,
  flowDetailError,
  createQuotaChecking,
  createQuotaBlocked,
  createQuotaMessage,
  goBackToList,
  onSaveFlow,
  onPublishFlow,
  showDesignerMessage,
} = useDesignerPersist({
  resolveAppId,
  zoom,
  pan,
  MIN_ZOOM,
  MAX_ZOOM,
  RESTORED_VIEW_ZOOM_MAX,
  fitView,
  selectedEdgeId,
  hoveredEdgeId,
  flushInspectorToNodeConfigs,
  validateFlowForPublish,
  clearFlowEditorCaches,
});
const { titleEditing, titleDraft, titleRemoteHint, startEditTitle, onTitleBlur, onTitleKeydown } =
  useDesignerTitle({ savedFlowId, resolveAppId });

// jdy2-audit: Z-110 flow dirty
// 数据工厂原来没有任何未保存检测：编排到一半点「返回」或关掉页签，整张画布直接丢失。
// 用「节点 + 连线」的序列化快照和基线比较（不含标题：标题由 useDesignerTitle 单独保存）。
// 基线时机：新建页挂载后、详情加载完成后、/flows/save 成功返回时（取发请求那一刻的快照，
// 因为保存 / 发布前 flushInspectorToNodeConfigs 会把检查器里的编辑写回节点）。
function jdy2FlowSnapshot(): string {
  return JSON.stringify({
    nodes: store.nodes.map((n) => ({ id: n.id, type: n.type, name: n.name, x: n.x, y: n.y, config: n.config })),
    edges: store.edges.map((e) => ({ from: e.from, to: e.to })),
  });
}
const jdy2FlowBaseline = ref<string | null>(null);
function jdy2FlowDirty(): boolean {
  if (flowDetailLoading.value || jdy2FlowBaseline.value === null) return false;
  return jdy2FlowSnapshot() !== jdy2FlowBaseline.value;
}
watch(flowDetailLoading, (loadingNow) => {
  if (!loadingNow) jdy2FlowBaseline.value = jdy2FlowSnapshot();
});
let jdy2SaveInterceptors: { req: number; res: number } | null = null;
/** 发请求那一刻的快照挂在 axios config 上，响应里原样带回 */
type Jdy2SnapCarrier = { jdy2FlowSnapshot?: string };
onMounted(() => {
  nextTick(() => {
    if (jdy2FlowBaseline.value === null && !flowDetailLoading.value) {
      jdy2FlowBaseline.value = jdy2FlowSnapshot();
    }
  });
  const isSaveUrl = (url: unknown) => typeof url === 'string' && /\/flows\/save$/.test(url);
  jdy2SaveInterceptors = {
    req: http.interceptors.request.use((config) => {
      if (isSaveUrl(config.url)) (config as unknown as Jdy2SnapCarrier).jdy2FlowSnapshot = jdy2FlowSnapshot();
      return config;
    }),
    res: http.interceptors.response.use((response) => {
      const snap = (response.config as unknown as Jdy2SnapCarrier).jdy2FlowSnapshot;
      const body = response.data as { ok?: boolean } | undefined;
      if (snap !== undefined && body?.ok !== false) jdy2FlowBaseline.value = snap;
      return response;
    }),
  };
});
onUnmounted(() => {
  if (!jdy2SaveInterceptors) return;
  http.interceptors.request.eject(jdy2SaveInterceptors.req);
  http.interceptors.response.eject(jdy2SaveInterceptors.res);
  jdy2SaveInterceptors = null;
});
useJdy2UnsavedGuard(jdy2FlowDirty, { message: '数据流还有未保存的修改，离开后将丢失，是否继续？' });

function normalizePreviewRows(
  rows: unknown,
  columnsFromApi: string[],
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  if (!Array.isArray(rows) || rows.length === 0) {
    return { columns: columnsFromApi, rows: [] };
  }
  const first = rows[0];
  if (first && typeof first === 'object' && !Array.isArray(first)) {
    const objectRows = rows as Array<Record<string, unknown>>;
    const columns = columnsFromApi.length > 0 ? columnsFromApi : Object.keys(objectRows[0] ?? {});
    return { columns, rows: objectRows };
  }
  if (Array.isArray(first)) {
    const matrixRows = rows as Array<unknown[]>;
    const columns =
      columnsFromApi.length > 0
        ? columnsFromApi
        : matrixRows[0].map((_, idx) => `column_${idx + 1}`);
    const converted = matrixRows.map((row) => {
      const item: Record<string, unknown> = {};
      columns.forEach((col, idx) => {
        item[col] = row[idx] ?? '';
      });
      return item;
    });
    return { columns, rows: converted };
  }
  return { columns: columnsFromApi, rows: [] };
}

async function fetchInputFields(sourceCode: string, force = false): Promise<void> {
  if (!sourceCode) return;
  if (!force && rawFieldsCache.value[sourceCode]) return;
  fieldsLoading.value = true;
  inspectorError.value = '';
  try {
    const appId = resolveAppId();
    const resp = await http.get(`/api/v1/data-sources/${encodeURIComponent(sourceCode)}/fields`, {
      params: { app_id: appId },
    });
    cacheSourceTypeFromFieldsPayload(sourceCode, resp?.data?.data);
    const fields = (Array.isArray(resp?.data?.data?.fields) ? resp.data.data.fields : [])
      .map((row: unknown) => normalizeApiFieldRow(row))
      .filter((x: InputSourceFieldItem | null): x is InputSourceFieldItem => x !== null);
    rawFieldsCache.value[sourceCode] = fields;
  } catch (e: unknown) {
    inspectorError.value = e instanceof Error ? e.message : '字段加载失败';
    rawFieldsCache.value[sourceCode] = [];
    if (selectedInputSourceCode.value === sourceCode) {
      inputFields.value = [];
      selectedFieldCodes.value = [];
    }
  } finally {
    fieldsLoading.value = false;
  }
}

async function fetchInputPreview(sourceCode: string, force = false): Promise<void> {
  if (!sourceCode) return;
  if (!force && previewCache.value[sourceCode]) {
    if (selectedInputSourceCode.value === sourceCode) {
      const entry = previewCache.value[sourceCode];
      previewColumns.value = entry.columns;
      previewRows.value = entry.rows;
    }
    return;
  }
  previewLoading.value = true;
  inspectorError.value = '';
  try {
    const appId = resolveAppId();
    const entry = await fetchDataSourcePreviewEntry(sourceCode, appId);
    previewCache.value[sourceCode] = entry;
    joinSourcePreviewMap.value[sourceCode] = entry;
    if (selectedInputSourceCode.value === sourceCode) {
      previewColumns.value = entry.columns;
      previewRows.value = entry.rows;
    }
  } catch (e: unknown) {
    inspectorError.value = e instanceof Error ? e.message : '预览加载失败';
    if (selectedInputSourceCode.value === sourceCode) {
      previewColumns.value = [];
      previewRows.value = [];
    }
  } finally {
    previewLoading.value = false;
  }
}

async function reloadBoundInputSource(prevCode: string, nextCode: string): Promise<void> {
  const prev = prevCode.trim();
  const next = nextCode.trim();
  if (prev && prev !== next) {
    forgetSourceCaches(prev);
  }
  if (!next) return;
  forgetSourceCaches(next);
  await fetchInputFields(next, true);
  await fetchInputPreview(next, true);
  refreshInputInspectorFields(next);
}

watch(
  () => [store.selectedNodeId, selectedInputSourceCode.value] as const,
  async ([, sourceCode], [, prevSourceCode]) => {
    inspectorError.value = '';
    if (!sourceCode) {
      inputFields.value = [];
      previewColumns.value = [];
      previewRows.value = [];
      selectedFieldCodes.value = [];
      return;
    }
    if (sourceCode !== prevSourceCode) {
      inputFields.value = [];
      previewColumns.value = [];
      previewRows.value = [];
    }
    await fetchInputFields(sourceCode);
    await fetchInputPreview(sourceCode);
    refreshInputInspectorFields(sourceCode);
  },
);

function isFieldSelected(code: string): boolean {
  return selectedFieldCodes.value.includes(code);
}

function toggleField(code: string): void {
  if (isFieldSelected(code)) {
    selectedFieldCodes.value = selectedFieldCodes.value.filter((x) => x !== code);
    syncInputFieldCodesToNode();
    return;
  }
  selectedFieldCodes.value = [...selectedFieldCodes.value, code];
  syncInputFieldCodesToNode();
}

function selectAllFields(): void {
  selectedFieldCodes.value = inputFields.value.map((x) => x.field_code);
  syncInputFieldCodesToNode();
}

function clearAllFields(): void {
  selectedFieldCodes.value = [];
  syncInputFieldCodesToNode();
}

function validateFlow(): void {
  const result = validateFlowForPublish();
  const errorCount = result.errors.length;
  const warningCount = store.nodes.filter((n) => n.status === 'warning').length;
  showDesignerMessage(
    `校验完成：${errorCount} 个错误，${warningCount} 个警告`,
    errorCount > 0 ? 'error' : warningCount > 0 ? 'warning' : 'success',
  );
}

/** 有向图环检测（用于发布前校验） */
function hasDirectedCycleClient(adj: Map<string, string[]>, nodeIds: string[]): boolean {
  const state = new Map<string, 0 | 1 | 2>();
  for (const id of nodeIds) state.set(id, 0);
  const dfs = (u: string): boolean => {
    state.set(u, 1);
    for (const v of adj.get(u) ?? []) {
      const s = state.get(v) ?? 0;
      if (s === 1) return true;
      if (s === 0 && dfs(v)) return true;
    }
    state.set(u, 2);
    return false;
  };
  for (const id of nodeIds) {
    if ((state.get(id) ?? 0) === 0 && dfs(id)) return true;
  }
  return false;
}

/**
 * 发布前前端校验（与后端 {@see FlowGraphPublishValidator} 语义对齐，便于即时高亮节点）。
 */
function validateFlowForPublish(): { ok: boolean; errors: string[]; highlightIds: Set<string> } {
  const errors: string[] = [];
  const highlightIds = new Set<string>();
  const errorsByNodeId = new Map<string, string[]>();
  const mark = (id: string) => {
    highlightIds.add(id);
    const last = errors[errors.length - 1];
    if (!last) return;
    const list = errorsByNodeId.get(id) ?? [];
    if (!list.includes(last)) list.push(last);
    errorsByNodeId.set(id, list);
  };

  if (!store.flowName.trim()) {
    errors.push('数据流名称不能为空');
  }

  const nodes = store.nodes;
  const edges = store.edges;
  const inputs = nodes.filter((n) => n.type === 'input');
  const outputs = nodes.filter((n) => n.type === 'output');
  if (inputs.length < 1) {
    errors.push('至少需要 1 个输入节点');
  }
  if (outputs.length !== 1) {
    errors.push('必须且只能有 1 个输出节点');
    outputs.forEach((n) => mark(n.id));
  }

  const inMap = new Map<string, number>();
  const outMap = new Map<string, number>();
  for (const n of nodes) {
    inMap.set(n.id, 0);
    outMap.set(n.id, 0);
  }
  const adj = new Map<string, string[]>();
  const rev = new Map<string, string[]>();
  for (const n of nodes) {
    adj.set(n.id, []);
    rev.set(n.id, []);
  }
  const pair = new Set<string>();
  for (const e of edges) {
    if (e.from === e.to) {
      errors.push('存在节点自环连线');
      mark(e.from);
      continue;
    }
    const k = `${e.from}>${e.to}`;
    if (pair.has(k)) {
      errors.push('存在重复连线');
      mark(e.from);
      mark(e.to);
      continue;
    }
    pair.add(k);
    inMap.set(e.to, (inMap.get(e.to) ?? 0) + 1);
    outMap.set(e.from, (outMap.get(e.from) ?? 0) + 1);
    adj.get(e.from)!.push(e.to);
    rev.get(e.to)!.push(e.from);
  }

  const onEdge = new Set<string>();
  for (const e of edges) {
    onEdge.add(e.from);
    onEdge.add(e.to);
  }

  for (const node of nodes) {
    node.status = 'normal';
    if (!isSupportedFlowNodeType(node.type)) {
      errors.push(unsupportedFlowNodeMessage(node.name, node.type));
      mark(node.id);
      continue;
    }
    const inc = inMap.get(node.id) ?? 0;
    const outc = outMap.get(node.id) ?? 0;
    if (!onEdge.has(node.id)) {
      errors.push(`孤立节点：${node.name}`);
      mark(node.id);
    }
    if (node.type === 'input') {
      if (inc > 0) {
        errors.push(`输入节点「${node.name}」不能有入线`);
        mark(node.id);
      }
      const ds = String(node.config?.datasetCode ?? node.config?.dataset_code ?? '').trim();
      if (!ds) {
        errors.push(`输入节点「${node.name}」须选择数据源`);
        mark(node.id);
      }
    }
    if (node.type === 'output') {
      if (outc > 0) {
        errors.push('输出节点不能再连接下游');
        mark(node.id);
      }
      if (inc !== 1) {
        errors.push('输出节点必须有且仅有 1 条入线');
        mark(node.id);
      }
    }
    if (node.type === 'join') {
      if (inc !== 2 || outc < 1) {
        errors.push(`关联节点「${node.name}」须 2 条入线且至少 1 条出线`);
        mark(node.id);
      }
      const conds = Array.isArray(node.config?.join_conditions)
        ? (node.config.join_conditions as Array<{ leftField?: string; rightField?: string }>)
        : [];
      const ok = conds.some((x) => x?.leftField && x?.rightField);
      if (!ok) {
        errors.push(`关联节点「${node.name}」须配置连接字段`);
        mark(node.id);
      }
    }
    if (node.type === 'multi_join') {
      if (inc < 2 || inc > 10 || outc < 1) {
        errors.push(`多表联查节点「${node.name}」须 2 至 10 条入线且至少 1 条出线`);
        mark(node.id);
      }
      if (inc >= 2) {
        const names = incomingEdgesToNodeSorted(node.id).map((e, i) => {
          const from = store.nodes.find((x) => x.id === e.from);
          return from ? displayNodeTitle(from) : `输入${i + 1}`;
        });
        const norm = parseMultiJoinConfig(node.config as Record<string, unknown>, inc);
        for (const raw of collectMultiJoinConfigErrors(norm, inc, [], names)) {
          errors.push(`多表联查节点「${node.name}」${formatMultiJoinMessage(raw)}`);
          mark(node.id);
        }
        const branchColumns = incomingEdgesToNodeSorted(node.id).map((edge) => {
          return buildUpstreamPreviewShape(edge.from, new Set()).columns;
        });
        for (const refError of collectMultiJoinFormulaReferenceErrors(
          node.config as Record<string, unknown>,
          branchColumns,
          names,
          node.name,
          node.id,
        )) {
          errors.push(refError.message);
          mark(node.id);
        }
      }
    }
    if (node.type === 'union') {
      if (inc < 2 || outc < 1) {
        errors.push(`合并节点「${node.name}」须至少 2 条入线且至少 1 条出线`);
        mark(node.id);
      }
      const cfg = node.config as Record<string, unknown>;
      if (!isUnionClientConfigValid(cfg, inc)) {
        errors.push(
          `合并节点「${node.name}」须配置有效的 result_fields + source_mappings（或兼容旧 union_column_mappings）`,
        );
        mark(node.id);
      }
    }
    if (node.type === 'aggregate') {
      if (outc < 1) {
        errors.push(`分组节点「${node.name}」至少需要 1 条出线`);
        mark(node.id);
      }
      const gf = Array.isArray(node.config?.groupFields)
        ? (node.config.groupFields as unknown[])
        : [];
      const mf = Array.isArray(node.config?.metrics) ? (node.config.metrics as unknown[]) : [];
      if (gf.length === 0 && mf.length === 0) {
        errors.push(`分组节点「${node.name}」须配置至少一个分组字段或聚合指标`);
        mark(node.id);
      }
      const aliasCodes = new Set<string>();
      for (const raw of mf) {
        if (!raw || typeof raw !== 'object') continue;
        const row = raw as Record<string, unknown>;
        const ac = String(row.aliasCode ?? row.alias_code ?? '').trim();
        const an = String(row.aliasName ?? row.alias_name ?? '').trim();
        const fn = String(row.aggregateFunc ?? row.aggregate_func ?? '')
          .trim()
          .toLowerCase();
        if (ac === '' || an === '') {
          errors.push(`分组节点「${node.name}」聚合指标须填写输出别名与名称`);
          mark(node.id);
          break;
        }
        if (aliasCodes.has(ac)) {
          errors.push(`分组节点「${node.name}」输出别名 code 重复：${ac}`);
          mark(node.id);
          break;
        }
        aliasCodes.add(ac);
        if (!(AGGREGATE_FUNCS as readonly string[]).includes(fn)) {
          errors.push(`分组节点「${node.name}」存在无效聚合函数`);
          mark(node.id);
          break;
        }
        const ft = String(row.fieldType ?? row.field_type ?? 'string').toLowerCase();
        const numeric = [
          'int',
          'integer',
          'bigint',
          'decimal',
          'float',
          'double',
          'number',
          'numeric',
        ].includes(ft);
        const needsNumeric = ['sum', 'avg', 'var_samp', 'stddev_samp', 'median'].includes(fn);
        if (needsNumeric && !numeric) {
          errors.push(
            `分组节点「${node.name}」指标「${an}」不能使用求和/平均值/方差/标准差/中位数（非数值类型）`,
          );
          mark(node.id);
        }
      }
      const gNames = new Set<string>();
      for (const raw of gf) {
        if (!raw || typeof raw !== 'object') continue;
        const row = raw as Record<string, unknown>;
        const nm = String(
          row.fieldName ?? row.field_name ?? row.fieldCode ?? row.field_code ?? '',
        ).trim();
        if (nm === '') continue;
        if (gNames.has(nm)) {
          errors.push(`分组节点「${node.name}」分组字段重复：${nm}`);
          mark(node.id);
          break;
        }
        gNames.add(nm);
      }
    }
    if (isColumnSettingNodeType(node.type)) {
      if (inc !== 1) {
        errors.push(inc < 1 ? `「${node.name}」最少需要1条入线` : `「${node.name}」须仅有1条入线`);
        mark(node.id);
      }
      if (outc < 1) {
        errors.push(`「${node.name}」最少需要1条出线`);
        mark(node.id);
      }
      const norm = normalizeCleanConfig((node.config ?? {}) as Record<string, unknown>);
      const hasValidFormula = norm.formula_fields.some((ff) => {
        if (ff.name.trim() === '') return false;
        const k = ff.calc_kind ?? 'formula';
        if (k === 'rank' || k === 'cumulative')
          return Boolean((ff.source_field ?? ff.expression).trim());
        return ff.expression.trim() !== '';
      });
      const hasEnabledField = norm.selected_fields.some((f) => f.enabled && f.name.trim() !== '');
      if (!hasValidFormula && !hasEnabledField) {
        errors.push(`「${node.name}」至少选择1个有效字段`);
        mark(node.id);
      }
      const outLabels = new Set<string>();
      for (const f of norm.selected_fields) {
        if (!f.enabled) continue;
        const nm = f.name.trim();
        if (nm === '') {
          errors.push(`「${node.name}」已启用字段须填写输出名称`);
          mark(node.id);
          break;
        }
        if (outLabels.has(nm)) {
          errors.push(`「${node.name}」输出列名重复：${nm}`);
          mark(node.id);
          break;
        }
        outLabels.add(nm);
      }
      for (const ff of norm.formula_fields) {
        const nm = ff.name.trim();
        const k = ff.calc_kind ?? 'formula';
        const src = (ff.source_field ?? ff.expression).trim();
        if (nm === '') {
          errors.push(`「${node.name}」公式列须填写名称`);
          mark(node.id);
          break;
        }
        if ((k === 'rank' || k === 'cumulative') && src === '') {
          errors.push(`「${node.name}」排名/累加列须选择引用字段`);
          mark(node.id);
          break;
        }
        if (k === 'formula' && ff.expression.trim() === '') {
          errors.push(`「${node.name}」公式列须填写名称与表达式`);
          mark(node.id);
          break;
        }
        if (outLabels.has(nm)) {
          errors.push(`「${node.name}」输出列名重复：${nm}`);
          mark(node.id);
          break;
        }
        outLabels.add(nm);
      }
      const formulaParents = incomingEdgesToNodeSorted(node.id);
      const formulaUpstream = formulaParents[0]
        ? buildUpstreamPreviewShape(formulaParents[0].from, new Set())
        : emptyPreviewShape();
      for (const refError of collectCleanFormulaReferenceErrors(
        norm,
        formulaUpstream.columns,
        formulaUpstream.labels ?? {},
        node.name,
        node.id,
      )) {
        errors.push(refError.message);
        mark(node.id);
      }
      if (node.type === 'filter') {
        const opErr = collectInvalidFilterOperators(norm.filters, FILTER_PUBLISH_ALLOWED_OPS);
        const filterMsgs = [
          ...collectFilterTreeValidationErrors(norm.filters),
          ...(opErr ? [opErr] : []),
        ];
        if (filterMsgs.length > 0) {
          errors.push(`「${node.name}」${filterMsgs[0]}`);
          mark(node.id);
        }
      }
    }
    if (node.type === 'row_filter') {
      if (inc !== 1) {
        errors.push(inc < 1 ? `「${node.name}」最少需要1条入线` : `「${node.name}」须仅有1条入线`);
        mark(node.id);
      }
      if (outc < 1) {
        errors.push(`「${node.name}」最少需要1条出线`);
        mark(node.id);
      }
      const p = incomingEdgesToNodeSorted(node.id);
      const upShape = p[0] ? buildUpstreamPreviewShape(p[0].from, new Set()) : emptyPreviewShape();
      const rfMsgs = collectRowFilterValidationErrors(
        readRowFilterConfig(node.config as Record<string, unknown>),
        upShape.columns,
        upShape.labels,
        (code, name) =>
          directInputCatalogFieldType(node.id, code) || directInputCatalogFieldType(node.id, name),
      );
      for (const m of rfMsgs) {
        errors.push(`「${node.name}」${m}`);
        mark(node.id);
      }
    }
    if (node.type === 'dedupe') {
      if (inc !== 1) {
        errors.push(inc < 1 ? `「${node.name}」最少需要1条入线` : `「${node.name}」须仅有1条入线`);
        mark(node.id);
      }
      if (outc < 1) {
        errors.push(`「${node.name}」最少需要1条出线`);
        mark(node.id);
      }
      const p = incomingEdgesToNodeSorted(node.id);
      const upCols = p[0] ? buildUpstreamPreviewShape(p[0].from, new Set()).columns : [];
      const dMsgs = collectDedupeValidationErrors(
        readDedupeConfig(node.config as Record<string, unknown>),
        upCols,
      );
      for (const m of dMsgs) {
        errors.push(`「${node.name}」${m}`);
        mark(node.id);
      }
    }
    if (node.type === 'aggregate' && inc !== 1) {
      errors.push(`分组节点「${node.name}」须仅有 1 条入线`);
      mark(node.id);
    }
  }

  if (
    hasDirectedCycleClient(
      adj,
      nodes.map((n) => n.id),
    )
  ) {
    errors.push('画布存在环形依赖');
  }

  if (outputs.length === 1) {
    const oid = outputs[0].id;
    const seen = new Set<string>([oid]);
    const q = [oid];
    while (q.length) {
      const u = q.shift()!;
      for (const p of rev.get(u) ?? []) {
        if (!seen.has(p)) {
          seen.add(p);
          q.push(p);
        }
      }
    }
    for (const n of nodes) {
      if (!seen.has(n.id)) {
        errors.push('存在无法从输出沿连线回溯的节点（图不连通）');
        mark(n.id);
        break;
      }
    }
  }

  for (const id of highlightIds) {
    const n = nodes.find((x) => x.id === id);
    if (n) n.status = 'error';
  }

  const byNode: Record<string, string[]> = {};
  for (const [id, list] of errorsByNodeId) {
    byNode[id] = list;
  }
  flowValidationErrorsByNodeId.value = byNode;
  nodeValidationFabOpen.value = false;

  const uniq = [...new Set(errors)];
  return { ok: uniq.length === 0, errors: uniq, highlightIds };
}

onMounted(() => {
  store.registerNodeOutputSchemaResolver((nodeId) => {
    const node = store.nodes.find((x) => x.id === nodeId);
    if (!node) return [];
    if (isColumnSettingNodeType(node.type)) {
      const inc = incomingEdgesToNodeSorted(nodeId);
      const parent = inc[0] ? store.nodes.find((x) => x.id === inc[0].from) : undefined;
      const shape = getCleanDirectUpstreamShape(nodeId);
      const formulaNames = upstreamFormulaFieldNames(parent?.config ?? null);
      return buildFieldSchemasFromPreview(shape).map((s) => ({
        ...s,
        is_formula: formulaNames.has(s.name) ? true : s.is_formula,
      }));
    }
    return buildFieldSchemasFromPreview(buildUpstreamPreviewShape(nodeId, new Set()));
  });
});
onUnmounted(() => {
  store.registerNodeOutputSchemaResolver(() => []);
});
</script>

<template>
  <!-- 数据工厂编排页：整页 flex + overflow 控制，避免预览宽表撑出横向滚动条 -->
  <div class="designer datafactory-designer-page">
    <!-- jdy2-audit: Z-174 data factory template -->
    <Jdy2DesktopOnly name="数据工厂设计器" />
    <div
      v-if="flowDetailError"
      class="designer__flow-status designer__flow-status--error"
      role="alert"
    >
      {{ flowDetailError }}
    </div>
    <DesignerTopbar
      v-model:title-draft="titleDraft"
      :flow-name="flowDetailLoading ? '加载中…' : store.flowName"
      :title-editing="titleEditing"
      :title-remote-hint="titleRemoteHint"
      :flow-publish-status="flowPublishStatus"
      :flow-publish-version="flowPublishVersion"
      :flow-published-at-iso="flowPublishedAtIso"
      :save-loading="saveLoading"
      :publish-loading="publishLoading"
      :flow-detail-loading="flowDetailLoading"
      :persist-disabled="createQuotaBlocked || createQuotaChecking"
      @back="goBackToList"
      @auto-layout="autoLayout"
      @validate="validateFlow"
      @save="onSaveFlow"
      @publish="onPublishFlow"
      @start-edit-title="startEditTitle"
      @title-blur="onTitleBlur"
      @title-keydown="onTitleKeydown"
    />

    <div class="designer__body">
      <!-- 左侧节点栏：固定宽度，仅纵向滚动，不参与主区横向滚动 -->
      <DesignerPalette
        :placement-node-type="placementNodeType"
        :show-clean-node="PALETTE_SHOW_CLEAN_NODE"
        :output-disabled="hasOutputNode()"
        @drag-start="onDragStart"
        @node-click="onPaletteNodeClick"
      />

      <!-- 右侧主区：画布 + 底部配置纵向排列，min-width:0 防止子元素撑破 flex -->
      <div class="designer-main">
        <DesignerCanvas
          ref="canvasShell"
          v-model:hovered-edge-id="hoveredEdgeId"
          :is-panning="isPanning"
          :placement-node-type="placementNodeType"
          :viewport-transform="viewportTransform"
          :edge-layer-box="edgeLayerBox"
          :persisted-edge-lines="persistedEdgeLines"
          :transient-edge-line="transientEdgeLine"
          :selected-edge-id="selectedEdgeId"
          :drag-link-from-id="dragLinkFromId"
          :drag-link-to-id="dragLinkToId"
          :zoom="zoom"
          :display-node-title="displayNodeTitle"
          :node-canvas-subtitle="nodeCanvasSubtitle"
          :can-node-have-target="canNodeHaveTarget"
          :can-node-have-source="canNodeHaveSource"
          :can-start-link="canStartLink"
          @pan-start="startPan"
          @wheel="onCanvasWheel"
          @drop="onCanvasDrop"
          @drag-over="onCanvasDragOver"
          @edge-click="onEdgeLineClick"
          @node-mousedown="startDragNode"
          @node-click="onNodeClick"
          @node-mouseenter="onNodeMouseEnter"
          @node-mouseleave="onNodeMouseLeave"
          @delete-node="onDeleteNode"
          @start-link-drag="startLinkDrag"
          @zoom-in="zoomIn"
          @zoom-out="zoomOut"
          @fit-view="() => fitView()"
          @center-view="centerView"
        />

        <DesignerInspectorShell
          v-model:bottom-tab="bottomTab"
          v-model:node-name="selectedNodeNameEdit"
          v-model:union-outgoing-warn-open="inspectorTabUnionOutgoingOpen"
          v-model:node-validation-fab-open="nodeValidationFabOpen"
          :height="inspectorHeight"
          :selected-node-type="store.selectedNode?.type"
          :has-selected-node="Boolean(store.selectedNode)"
          :union-incoming-count="selectedUnionIncomingCount"
          :union-outgoing-count="selectedUnionOutgoingCount"
          :node-validation-errors="selectedNodeValidationErrors"
          @resize-start="startResizeInspector"
        >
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
                    <svg
                      class="inspector-output-ds__edit-icon"
                      viewBox="0 0 24 24"
                      aria-hidden="true"
                      focusable="false"
                    >
                      <path
                        fill="currentColor"
                        d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1.003 1.003 0 0 0 0-1.41l-2.34-2.34a1.003 1.003 0 0 0-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"
                      />
                    </svg>
                  </button>
                </div>
              </template>
              <template v-else-if="!isSupportedFlowNodeType(store.selectedNode.type)">
                <p class="inspector__placeholder">
                  未知节点类型：{{
                    store.selectedNode.type.trim() === '' ? '(空)' : store.selectedNode.type
                  }}。请删除该节点或替换为合法节点后再保存。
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
                      <span class="inspector-err-fab__badge">
                        {{ joinValidationErrors.length }}
                      </span>
                    </button>
                    <div
                      v-show="joinErrorsFabOpen"
                      class="inspector-err-fab__panel"
                      role="region"
                      aria-label="错误详情"
                    >
                      <ul class="inspector-err-fab__list">
                        <li
                          v-for="(msg, idx) in joinValidationErrors"
                          :key="idx"
                          class="inspector-err-fab__item"
                        >
                          <span class="inspector-err-fab__ico" aria-hidden="true">!</span>
                          <span>{{ msg }}</span>
                        </li>
                      </ul>
                    </div>
                  </div>
                </div>
                <MultiJoinConfigPanel
                  v-if="store.selectedNode.type === 'multi_join'"
                  v-model:strategy="multiJoinStrategy"
                  v-model:dimensions="multiJoinDimensions"
                  v-model:measures="multiJoinMeasures"
                  v-model:filter-empty="multiJoinFilterEmpty"
                  :incoming-count="selectedMultiJoinIncomingCount"
                  :sources="multiJoinSources"
                  :errors="multiJoinValidationErrors"
                  :warnings="multiJoinWarningList"
                  :labels="multiJoinLabels"
                  :type-badge="unionFieldTypeDataKind"
                  @add-dimension="onAddMultiJoinDimension"
                  @remove-dimension="onRemoveMultiJoinDimension"
                  @add-measure="onAddMultiJoinMeasure"
                  @edit-measure="onEditMultiJoinMeasure"
                  @remove-measure="onRemoveMultiJoinMeasure"
                />
                <UnionMergePanel
                  v-if="store.selectedNode.type === 'union'"
                  v-model:union-errors-fab-open="unionErrorsFabOpen"
                  v-model:union-empty-fill="unionEmptyFill"
                  v-model:union-dedupe-enabled="unionDedupeEnabled"
                  :selected-union-incoming-count="selectedUnionIncomingCount"
                  :union-validation-errors="unionValidationErrors"
                  :union-dedupe-field-options="unionDedupeFieldOptions"
                  :union-dedupe-field-keys="unionDedupeFieldKeys"
                  :union-result-fields="unionResultFields"
                  :union-branch-field-maps="unionBranchFieldMaps"
                  :union-branch-headers="unionBranchHeaders"
                  :union-column-drag-id="unionColumnDragId"
                  :union-result-editing-id="unionResultEditingId"
                  :union-branch-picker="unionBranchPicker"
                  :toggle-union-dedupe-field="toggleUnionDedupeField"
                  :union-post-process-change="onUnionPostProcessChange"
                  :union-column-drag-over="onUnionColumnDragOver"
                  :union-column-drop="onUnionColumnDrop"
                  :union-column-drag-start="onUnionColumnDragStart"
                  :union-column-drag-end="onUnionColumnDragEnd"
                  :union-mapping-column-inferred-type="unionMappingColumnInferredType"
                  :union-field-type-data-kind="unionFieldTypeDataKind"
                  :union-result-field-tooltip="unionResultFieldTooltip"
                  :union-field-type-badge-short="unionFieldTypeBadgeShort"
                  :finish-union-result-name-edit="finishUnionResultNameEdit"
                  :start-union-result-name-edit="startUnionResultNameEdit"
                  :move-union-result-column="moveUnionResultColumn"
                  :remove-union-column-mapping-row="removeUnionColumnMappingRow"
                  :add-union-column-mapping-row="addUnionColumnMappingRow"
                  :union-branch-cell-tooltip="unionBranchCellTooltip"
                  :open-union-branch-picker="openUnionBranchPicker"
                  :union-branch-cell-field-type="unionBranchCellFieldType"
                  :clear-union-branch-mapping-for-cell="clearUnionBranchMappingForCell"
                  :close-union-branch-picker="closeUnionBranchPicker"
                  :pick-union-branch-option="pickUnionBranchOption"
                  :union-branch-column-options="unionBranchColumnOptions"
                  :union-branch-column-label="unionBranchColumnLabel"
                />
                <div
                  v-if="store.selectedNode.type === 'aggregate'"
                  class="inspector-aggregate-wrap"
                >
                  <AggregateConfigForm
                    v-model="aggregateConfigView"
                    :upstream-fields="aggregateUpstreamFieldOptions"
                  />
                </div>
                <div
                  v-if="isColumnSettingNodeType(store.selectedNode.type)"
                  class="inspector-clean-wrap"
                >
                  <div v-if="columnSettingIncomingCount < 1" class="row-filter-upstream-empty">
                    <p class="row-filter-upstream-empty__hint">请连接上游节点</p>
                  </div>
                  <CleanNodeConfigForm
                    v-else
                    v-model="cleanConfigView"
                    :variant="store.selectedNode.type === 'field' ? 'field' : 'clean'"
                    :upstream-columns="cleanUpstreamColumns"
                    :upstream-labels="cleanUpstreamLabels"
                    :canvas-node-id="store.selectedNode?.id ?? ''"
                    :validation-messages="cleanValidationErrors"
                  />
                </div>
                <div
                  v-if="store.selectedNode.type === 'row_filter'"
                  class="inspector-row-filter-wrap"
                >
                  <div v-if="selectedRowFilterIncomingCount < 1" class="row-filter-upstream-empty">
                    <div class="row-filter-upstream-empty__illu" aria-hidden="true">
                      <svg
                        class="row-filter-upstream-empty__svg"
                        viewBox="0 0 288 76"
                        xmlns="http://www.w3.org/2000/svg"
                      >
                        <rect
                          x="10"
                          y="18"
                          width="76"
                          height="44"
                          rx="8"
                          fill="#f8fafc"
                          stroke="#cbd5e1"
                          stroke-width="1.5"
                        />
                        <rect
                          x="202"
                          y="18"
                          width="76"
                          height="44"
                          rx="8"
                          fill="#f8fafc"
                          stroke="#cbd5e1"
                          stroke-width="1.5"
                        />
                        <path
                          d="M94 40 C130 40 130 40 144 40 C158 40 158 40 194 40"
                          fill="none"
                          stroke="#ef4444"
                          stroke-width="2"
                          stroke-dasharray="7 5"
                          stroke-linecap="round"
                        />
                        <circle
                          cx="94"
                          cy="40"
                          r="6"
                          fill="#fff"
                          stroke="#ef4444"
                          stroke-width="2"
                        />
                        <circle
                          cx="194"
                          cy="40"
                          r="6"
                          fill="#fff"
                          stroke="#ef4444"
                          stroke-width="2"
                        />
                      </svg>
                    </div>
                    <p class="row-filter-upstream-empty__hint">请将 1 个节点连接至本节点</p>
                  </div>
                  <template v-else>
                    <FilterConfigPanel
                      v-model="rowFilterConfigView"
                      :upstream-fields="rowFilterUpstreamFieldOptions"
                    />
                    <div
                      v-if="rowFilterValidationErrors.length > 0"
                      class="inspector-row-filter-wrap__errs"
                    >
                      <p
                        v-for="(msg, ei) in rowFilterValidationErrors"
                        :key="ei"
                        class="inspector-row-filter-wrap__err"
                      >
                        {{ msg }}
                      </p>
                    </div>
                  </template>
                </div>
                <div v-else-if="store.selectedNode.type === 'dedupe'" class="inspector-dedupe-wrap">
                  <div v-if="selectedDedupeIncomingCount < 1" class="row-filter-upstream-empty">
                    <div class="row-filter-upstream-empty__illu" aria-hidden="true">
                      <svg
                        class="row-filter-upstream-empty__svg"
                        viewBox="0 0 288 76"
                        xmlns="http://www.w3.org/2000/svg"
                      >
                        <rect
                          x="10"
                          y="18"
                          width="76"
                          height="44"
                          rx="8"
                          fill="#f8fafc"
                          stroke="#cbd5e1"
                          stroke-width="1.5"
                        />
                        <rect
                          x="202"
                          y="18"
                          width="76"
                          height="44"
                          rx="8"
                          fill="#f8fafc"
                          stroke="#cbd5e1"
                          stroke-width="1.5"
                        />
                        <path
                          d="M94 40 C130 40 130 40 144 40 C158 40 158 40 194 40"
                          fill="none"
                          stroke="#ef4444"
                          stroke-width="2"
                          stroke-dasharray="7 5"
                          stroke-linecap="round"
                        />
                        <circle
                          cx="94"
                          cy="40"
                          r="6"
                          fill="#fff"
                          stroke="#ef4444"
                          stroke-width="2"
                        />
                        <circle
                          cx="194"
                          cy="40"
                          r="6"
                          fill="#fff"
                          stroke="#ef4444"
                          stroke-width="2"
                        />
                      </svg>
                    </div>
                    <p class="row-filter-upstream-empty__hint">请将 1 个节点连接至本节点</p>
                  </div>
                  <template v-else>
                    <DedupeConfigPanel
                      v-model="dedupeConfigView"
                      :upstream-fields="dedupeUpstreamFieldOptions"
                    />
                    <div
                      v-if="dedupeValidationErrors.length > 0"
                      class="inspector-row-filter-wrap__errs"
                    >
                      <p
                        v-for="(msg, ei) in dedupeValidationErrors"
                        :key="ei"
                        class="inspector-row-filter-wrap__err"
                      >
                        {{ msg }}
                      </p>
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
                    store.selectedNode.type !== 'dedupe' &&
                    store.selectedNode.type !== 'multi_join'
                  "
                  class="inspector__json"
                  >{{ JSON.stringify(store.selectedNode.config, null, 2) }}</pre
                >
              </template>
            </template>
            <template v-else-if="bottomTab === 'fields'">
              <template v-if="store.selectedNode.type === 'input'">
                <p v-if="inspectorError" class="inspector__error">{{ inspectorError }}</p>
                <p v-else-if="fieldsLoading || previewLoading" class="inspector__placeholder">
                  数据加载中...
                </p>
                <div v-else-if="inputFields.length > 0" class="inspector-merge preview-layout">
                  <aside class="inspector-merge__left preview-fields-panel">
                    <div class="inspector-merge__source-row">
                      <p class="inspector-merge__source">{{ selectedInputSourceName }}</p>
                      <button type="button" class="inspector-link-btn" @click="onChangeInputSource">
                        更换输入源
                      </button>
                    </div>
                    <p class="inspector-merge__count">
                      共{{ totalFieldCount }}个字段，已选{{ selectedFieldCount }}个字段
                    </p>
                    <div class="inspector-merge__toolbar">
                      <button
                        type="button"
                        class="btn btn--ghost inspector-mini-btn"
                        @click="selectAllFields"
                      >
                        全选
                      </button>
                      <button
                        type="button"
                        class="btn btn--ghost inspector-mini-btn"
                        @click="clearAllFields"
                      >
                        清空
                      </button>
                    </div>
                    <ul v-if="showInspectorFieldGroups" class="inspector-field-list">
                      <li class="inspector-field-group-title">主表字段</li>
                      <li
                        v-for="field in inspectorMainFieldItems"
                        :key="field.field_code"
                        class="inspector-field-item"
                      >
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
                      <li
                        v-for="field in inspectorSubFieldItems"
                        :key="field.field_code"
                        class="inspector-field-item"
                      >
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
                      <li
                        v-for="field in inputFields"
                        :key="field.field_code"
                        class="inspector-field-item"
                      >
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
                    <p class="inspector-merge__count">
                      共{{ joinAvailableColumns.length }}个字段，已选{{
                        joinPreviewVisibleColumns.length
                      }}个字段
                    </p>
                    <ul class="inspector-field-list">
                      <li
                        v-for="col in joinAvailableColumns"
                        :key="col"
                        class="inspector-field-item"
                      >
                        <label class="inspector-field-check">
                          <input
                            type="checkbox"
                            :checked="isJoinVisible(col)"
                            @change="toggleJoinVisible(col)"
                          />
                          <span>{{ joinColumnLabel(col) }}</span>
                        </label>
                      </li>
                    </ul>
                  </aside>
                  <section class="inspector-merge__right">
                    <p
                      v-if="
                        joinPreviewVisibleColumns.length > 0 && joinPreviewData.rows.length === 0
                      "
                      class="inspector-join-preview-hint"
                    >
                      当前关联类型下无合并结果行。请确认两侧数据源预览中有样例行、且连接字段取值可匹配；左关联在右表无样例行时仍可能展示左表行。
                    </p>
                    <div class="inspector-table-wrap">
                      <table class="inspector-table">
                        <thead>
                          <tr>
                            <th v-for="col in joinPreviewVisibleColumns" :key="col">
                              {{ joinColumnLabel(col) }}
                            </th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr v-for="(row, idx) in joinPreviewData.rows" :key="idx">
                            <td v-for="col in joinPreviewVisibleColumns" :key="col">
                              {{ row[col] }}
                            </td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </section>
                </div>
                <p v-else class="inspector__placeholder">
                  请先完成两条入线和连接条件，才能展示关联字段。
                </p>
              </template>
              <template v-else-if="store.selectedNode.type === 'union'">
                <UnionPreviewPanel
                  :columns="unionPreviewData.columns"
                  :column-labels="
                    columnLabelList(unionPreviewData.columns, unionPreviewData.labels)
                  "
                  :rows="unionPreviewData.rows"
                />
              </template>
              <template v-else-if="store.selectedNode.type === 'multi_join'">
                <UnionPreviewPanel
                  :columns="multiJoinPreviewData.columns"
                  :column-labels="
                    columnLabelList(multiJoinPreviewData.columns, multiJoinPreviewData.labels)
                  "
                  :rows="multiJoinPreviewData.rows"
                  caption=""
                  empty-hint="请至少配置 1 个维度字段映射，或等待上游预览加载完成。"
                />
              </template>
              <template v-else-if="store.selectedNode.type === 'output'">
                <div
                  v-if="outputPreviewData.columns.length > 0"
                  class="inspector-merge preview-layout"
                >
                  <aside class="inspector-merge__left preview-fields-panel">
                    <p class="inspector-merge__source">输出字段可见性</p>
                    <p class="inspector-merge__count">
                      共{{ outputPreviewData.columns.length }}个字段，已选{{
                        outputPreviewVisibleColumns.length
                      }}个字段
                    </p>
                    <ul class="inspector-field-list">
                      <li
                        v-for="col in outputPreviewData.columns"
                        :key="col"
                        class="inspector-field-item"
                      >
                        <label class="inspector-field-check">
                          <input
                            type="checkbox"
                            :checked="isOutputVisible(col)"
                            @change="toggleOutputVisible(col)"
                          />
                          <span>{{ outputColumnLabel(col) }}</span>
                        </label>
                      </li>
                    </ul>
                  </aside>
                  <section class="inspector-merge__right">
                    <div class="inspector-table-wrap">
                      <table class="inspector-table">
                        <thead>
                          <tr>
                            <th v-for="col in outputPreviewVisibleColumns" :key="col">
                              {{ outputColumnLabel(col) }}
                            </th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr v-for="(row, idx) in outputPreviewData.rows" :key="idx">
                            <td v-for="col in outputPreviewVisibleColumns" :key="col">
                              {{ row[col] }}
                            </td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </section>
                </div>
                <p v-else class="inspector__placeholder">
                  请先连接上游节点并完成字段配置，才能查看输出预览。
                </p>
              </template>
              <template v-else-if="store.selectedNode.type === 'aggregate'">
                <div
                  v-if="aggregatePreviewData.columns.length > 0"
                  class="inspector-merge inspector-merge--union-preview"
                >
                  <section class="inspector-merge__right inspector-merge__right--stack">
                    <div class="inspector-table-wrap">
                      <table class="inspector-table">
                        <thead>
                          <tr>
                            <th v-for="col in aggregatePreviewData.columns" :key="col">
                              {{ displayColumnLabel(col, aggregatePreviewData.labels) }}
                            </th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr v-for="(row, idx) in aggregatePreviewData.rows" :key="idx">
                            <td v-for="col in aggregatePreviewData.columns" :key="col">
                              {{ row[col] }}
                            </td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </section>
                </div>
                <p v-else class="inspector__placeholder">请连接 1 条上游并配置分组/聚合字段。</p>
              </template>
              <template v-else-if="isColumnSettingNodeType(store.selectedNode.type)">
                <div
                  v-if="columnSettingIncomingCount < 1"
                  class="row-filter-upstream-empty row-filter-upstream-empty--in-preview-tab"
                >
                  <p class="row-filter-upstream-empty__hint">请连接上游节点</p>
                </div>
                <div
                  v-else-if="cleanPreviewFull.columns.length > 0"
                  class="inspector-merge inspector-merge--union-preview"
                >
                  <section class="inspector-merge__right inspector-merge__right--stack">
                    <p class="inspector-merge__source">
                      {{ store.selectedNode.type === 'field' ? '列设置' : '清洗' }}结果预览（每页
                      {{ cleanPreviewPageSize }} 条）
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
                        第 {{ cleanPreviewPage }} / {{ cleanPreviewTotalPages }} 页 · 共
                        {{ cleanPreviewFull.rows.length }} 行
                      </span>
                      <button
                        type="button"
                        class="btn btn--ghost inspector-mini-btn"
                        :disabled="cleanPreviewPage >= cleanPreviewTotalPages"
                        @click="
                          cleanPreviewPage = Math.min(cleanPreviewTotalPages, cleanPreviewPage + 1)
                        "
                      >
                        下一页
                      </button>
                    </div>
                    <div class="inspector-table-wrap">
                      <table class="inspector-table">
                        <thead>
                          <tr>
                            <th v-for="col in cleanPreviewFull.columns" :key="col">
                              {{ displayColumnLabel(col, cleanPreviewFull.labels) }}
                            </th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr v-for="(row, idx) in cleanPreviewPageRows" :key="idx">
                            <td v-for="col in cleanPreviewFull.columns" :key="col">
                              {{ row[col] }}
                            </td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </section>
                </div>
                <p v-else class="inspector__placeholder">
                  请连接上游并等待预览数据加载，或先在「节点配置」中完成字段设置。
                </p>
              </template>
              <template v-else-if="store.selectedNode.type === 'row_filter'">
                <div
                  v-if="selectedRowFilterIncomingCount < 1"
                  class="row-filter-upstream-empty row-filter-upstream-empty--in-preview-tab"
                >
                  <div class="row-filter-upstream-empty__illu" aria-hidden="true">
                    <svg
                      class="row-filter-upstream-empty__svg"
                      viewBox="0 0 288 76"
                      xmlns="http://www.w3.org/2000/svg"
                    >
                      <rect
                        x="10"
                        y="18"
                        width="76"
                        height="44"
                        rx="8"
                        fill="#f8fafc"
                        stroke="#cbd5e1"
                        stroke-width="1.5"
                      />
                      <rect
                        x="202"
                        y="18"
                        width="76"
                        height="44"
                        rx="8"
                        fill="#f8fafc"
                        stroke="#cbd5e1"
                        stroke-width="1.5"
                      />
                      <path
                        d="M94 40 C130 40 130 40 144 40 C158 40 158 40 194 40"
                        fill="none"
                        stroke="#ef4444"
                        stroke-width="2"
                        stroke-dasharray="7 5"
                        stroke-linecap="round"
                      />
                      <circle cx="94" cy="40" r="6" fill="#fff" stroke="#ef4444" stroke-width="2" />
                      <circle
                        cx="194"
                        cy="40"
                        r="6"
                        fill="#fff"
                        stroke="#ef4444"
                        stroke-width="2"
                      />
                    </svg>
                  </div>
                  <p class="row-filter-upstream-empty__hint">请将 1 个节点连接至本节点</p>
                </div>
                <template v-else>
                  <div
                    v-if="rowFilterPreviewFull.columns.length > 0"
                    class="inspector-merge inspector-merge--union-preview"
                  >
                    <section class="inspector-merge__right inspector-merge__right--stack">
                      <div class="inspector-table-wrap">
                        <table class="inspector-table">
                          <thead>
                            <tr>
                              <th v-for="col in rowFilterPreviewFull.columns" :key="col">
                                {{ displayColumnLabel(col, rowFilterPreviewFull.labels) }}
                              </th>
                            </tr>
                          </thead>
                          <tbody>
                            <tr v-for="(row, idx) in rowFilterPreviewFull.rows" :key="idx">
                              <td v-for="col in rowFilterPreviewFull.columns" :key="col">
                                {{ row[col] }}
                              </td>
                            </tr>
                          </tbody>
                        </table>
                      </div>
                    </section>
                  </div>
                  <p v-else class="inspector__placeholder">
                    请等待上游预览数据加载，或先在「节点配置」中添加筛选条件。
                  </p>
                </template>
              </template>
              <template v-else-if="store.selectedNode.type === 'dedupe'">
                <div
                  v-if="selectedDedupeIncomingCount < 1"
                  class="row-filter-upstream-empty row-filter-upstream-empty--in-preview-tab"
                >
                  <div class="row-filter-upstream-empty__illu" aria-hidden="true">
                    <svg
                      class="row-filter-upstream-empty__svg"
                      viewBox="0 0 288 76"
                      xmlns="http://www.w3.org/2000/svg"
                    >
                      <rect
                        x="10"
                        y="18"
                        width="76"
                        height="44"
                        rx="8"
                        fill="#f8fafc"
                        stroke="#cbd5e1"
                        stroke-width="1.5"
                      />
                      <rect
                        x="202"
                        y="18"
                        width="76"
                        height="44"
                        rx="8"
                        fill="#f8fafc"
                        stroke="#cbd5e1"
                        stroke-width="1.5"
                      />
                      <path
                        d="M94 40 C130 40 130 40 144 40 C158 40 158 40 194 40"
                        fill="none"
                        stroke="#ef4444"
                        stroke-width="2"
                        stroke-dasharray="7 5"
                        stroke-linecap="round"
                      />
                      <circle cx="94" cy="40" r="6" fill="#fff" stroke="#ef4444" stroke-width="2" />
                      <circle
                        cx="194"
                        cy="40"
                        r="6"
                        fill="#fff"
                        stroke="#ef4444"
                        stroke-width="2"
                      />
                    </svg>
                  </div>
                  <p class="row-filter-upstream-empty__hint">请将 1 个节点连接至本节点</p>
                </div>
                <template v-else>
                  <div
                    v-if="dedupePreviewFull.columns.length > 0"
                    class="inspector-merge inspector-merge--union-preview"
                  >
                    <section class="inspector-merge__right inspector-merge__right--stack">
                      <div class="inspector-table-wrap">
                        <table class="inspector-table">
                          <thead>
                            <tr>
                              <th v-for="col in dedupePreviewFull.columns" :key="col">
                                {{ displayColumnLabel(col, dedupePreviewFull.labels) }}
                              </th>
                            </tr>
                          </thead>
                          <tbody>
                            <tr v-for="(row, idx) in dedupePreviewFull.rows" :key="idx">
                              <td v-for="col in dedupePreviewFull.columns" :key="col">
                                {{ row[col] }}
                              </td>
                            </tr>
                          </tbody>
                        </table>
                      </div>
                    </section>
                  </div>
                  <p v-else class="inspector__placeholder">
                    请等待上游预览数据加载，或先在「节点配置」中添加去重字段。
                  </p>
                </template>
              </template>
              <p v-else class="inspector__placeholder">当前节点暂不支持数据预览</p>
            </template>
          </template>
          <p v-else class="inspector__empty">请选择一个节点以查看配置</p>
        </DesignerInspectorShell>
      </div>
      <div
        v-if="flowDetailLoading"
        class="designer__quota-block designer__quota-block--loading"
        role="status"
        aria-live="polite"
      >
        <p class="designer__quota-block-text designer__quota-block-text--muted">正在加载工作流…</p>
      </div>
      <div
        v-else-if="createQuotaChecking && !savedFlowId"
        class="designer__quota-block"
        role="status"
        aria-live="polite"
      >
        正在校验套餐额度…
      </div>
      <div v-else-if="createQuotaBlocked" class="designer__quota-block" role="alert">
        <p class="designer__quota-block-text">{{ createQuotaMessage }}</p>
        <button type="button" class="btn btn--primary btn--sm" @click="goBackToList">
          返回列表
        </button>
      </div>
    </div>

    <SourceSelectModal
      :visible="sourceModalVisible"
      :app-id="resolveAppId()"
      @close="closeSourceModal"
      @confirm="onConfirmSource"
    />
    <MultiJoinMeasureDialog
      v-model:open="multiJoinMeasureDialogOpen"
      :mode="multiJoinMeasureDialogMode"
      :initial="multiJoinMeasureEditing"
      :sources="multiJoinSources"
      :prior-measures="multiJoinMeasurePriorList"
      :source-names="multiJoinSources.map((s) => s.name)"
      :initial-expression="multiJoinMeasureInitialExpression"
      :labels="multiJoinMeasureDialogLabels"
      @save="onSaveMultiJoinMeasure"
    />
  </div>
</template>

<style scoped src="../styles/flow-designer.css"></style>

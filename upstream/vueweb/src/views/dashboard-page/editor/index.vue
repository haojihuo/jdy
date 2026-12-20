<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, toRaw, watch } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import { ArrowLeft, CopyDocument, Delete } from '@element-plus/icons-vue';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import { commitDashboardFilterChange } from '../utils/cascade-selection';
import type { DashboardFilterChange, DashboardFilterState } from '../utils/filter';
import DashboardWidgetPlaceholder from '../components/widget-placeholder.vue';
import { DASHBOARD_PALETTE_ITEMS } from '../constants/widget-registry';
import { getDraftSchema, saveDraftSchema } from '../services/dashboard-api';
import { defaultWidgetStyle, isLinkableDashboardWidget } from '../services/dashboard-query-engine';
import { applyCounterStartsBeforeSave } from '../utils/counter';
import {
  DASHBOARD_GRID_COLUMNS,
  DASHBOARD_GRID_GAP,
  DASHBOARD_GRID_ROW_HEIGHT,
  type DashboardSchema,
  type DashboardWidget,
  type DashboardWidgetPosition,
  applyBuiltInThemeToWidget,
  createEmptyDashboardSchema,
  resolveDashboardThemeSurface,
} from '../types/schema';
import { isValidDashboardScope, readDashboardRouteContext } from '../utils/route-context';
// jdy2-audit: Z-174 Z-177 import
import Jdy2DesktopOnly from '@/components/jdy2-ui/jdy2-desktop-only.vue';
import Jdy2MissingContext from '@/components/jdy2-ui/jdy2-missing-context.vue';
import {
  DASHBOARD_ROW_UNIT,
  type DashboardLayoutSnapshotItem,
  applyLayoutPositions,
  applyLayoutSnapshot,
  calcCanvasRows,
  clampPosition,
  findAvailablePosition,
  layoutSnapshotFromWidgets,
  layoutSnapshotMap,
  layoutsAreSame,
  previewMoveLayout,
  previewResizeLayout,
  rowsToPx,
} from '../utils/grid-layout';
import {
  pieCategoryCountForWidget,
  prunePieCategoryCounts,
  rememberPieCategoryCount,
} from '../utils/pie-category-count';
import DashboardPaletteItemIcon from './components/palette-item-icon.vue';
import DashboardPropertyPanel from './components/property-panel.vue';
import Jdy2DataScopeSelect from '../components/jdy2-data-scope-select.vue'; // jdy2-xj

defineOptions({ name: 'DashboardPageEditor' });

const route = useRoute();
const router = useRouter();

const ctx = computed(() => readDashboardRouteContext(route.query));
const schema = ref<DashboardSchema>(createEmptyDashboardSchema({ columnId: 0 }));
const canvasBackground = computed(
  () => resolveDashboardThemeSurface(schema.value.globalSettings).canvasBackground,
);
const autoRefreshDataValue = computed({
  get: () => {
    const settings = schema.value.globalSettings;
    if (!settings.autoRefresh) return 'off';
    const interval = Math.trunc(Number(settings.refreshInterval));
    return [60, 300, 600].includes(interval) ? String(interval) : '60';
  },
  set: (value: string) => {
    const settings = schema.value.globalSettings;
    if (value === 'off') {
      settings.autoRefresh = false;
      settings.refreshInterval = 0;
      return;
    }
    const interval = Number(value);
    settings.autoRefresh = true;
    settings.refreshInterval = [60, 300, 600].includes(interval) ? interval : 60;
  },
});
const savedSnapshot = ref('');
const loading = ref(false);
const filterRuntime = ref<DashboardFilterState>({});
const saving = ref(false);
const selectedWidgetId = ref('');
/** 饼图合并前提示用的临时分类数，按组件 ID 保存，不进入仪表盘配置。 */
const pieCategoryCounts = ref<Record<string, number | null>>({});
const activePieCategoryCount = computed(() =>
  pieCategoryCountForWidget(pieCategoryCounts.value, selectedWidgetId.value),
);

function onPieCategoryCount(payload: { widgetId: string; count: number | null }): void {
  pieCategoryCounts.value = rememberPieCategoryCount(pieCategoryCounts.value, payload);
}

watch(
  () => schema.value.widgets.map((widget) => widget.widgetId),
  (widgetIds) => {
    const next = prunePieCategoryCounts(pieCategoryCounts.value, widgetIds);
    if (Object.keys(next).length !== Object.keys(pieCategoryCounts.value).length) {
      pieCategoryCounts.value = next;
    }
  },
);
const canvasStyleOpen = ref(false);
const canvasRef = ref<HTMLElement | null>(null);
const canvasWidth = ref(0);
let canvasResizeObserver: ResizeObserver | null = null;

interface DragState {
  mode: 'move' | 'resize';
  widgetId: string;
  origin: DashboardWidgetPosition;
  startClientX: number;
  startClientY: number;
  minW: number;
  minH: number;
  pointerId: number;
  captureEl: HTMLElement | null;
  layoutSnapshot: DashboardLayoutSnapshotItem[];
  snapshotMap: Map<string, DashboardWidgetPosition>;
  lastPreview: Map<string, DashboardWidgetPosition> | null;
  lastOffsetX: number;
  lastOffsetY: number;
  lastClientX: number;
  lastClientY: number;
  startCanvasLeft: number;
  startCanvasTop: number;
  changed: boolean;
}

/** 拖拽会话用普通变量，避免 ref/Proxy 干扰 pointer 过程 */
let activeDrag: DragState | null = null;
const draggingWidgetId = ref('');
/** widgetId -> CSS transform，拖动过程中像素跟手 */
const dragTransforms = ref<Record<string, string>>({});

const hasUnsavedChanges = computed(
  () => savedSnapshot.value !== '' && JSON.stringify(schema.value) !== savedSnapshot.value,
);
const canSave = computed(() => isValidDashboardScope(ctx.value) && !loading.value);
const activeWidget = computed(
  () => schema.value.widgets.find((w) => w.widgetId === selectedWidgetId.value) || null,
);
const canvasRows = computed(() => calcCanvasRows(schema.value.widgets));
const canvasMinHeight = computed(() => `max(${rowsToPx(canvasRows.value)}px, 100%)`);

const groupedPalette = computed(() => {
  const groups = {
    base: DASHBOARD_PALETTE_ITEMS.filter((item) => item.group === 'base'),
    chart: DASHBOARD_PALETTE_ITEMS.filter((item) => item.group === 'chart'),
    analysis: DASHBOARD_PALETTE_ITEMS.filter((item) => item.group === 'analysis'),
  };

  return [
    { key: 'base', title: '基础组件', items: groups.base },
    { key: 'chart', title: '图表组件', items: groups.chart },
    { key: 'analysis', title: '分析组件', items: groups.analysis },
  ].filter((group) => group.items.length);
});

function captureSnapshot(next: DashboardSchema): void {
  savedSnapshot.value = JSON.stringify(next);
}

function createWidgetId(): string {
  return `dw_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 8)}`;
}

function widgetTitleByType(type: string): string {
  const found = DASHBOARD_PALETTE_ITEMS.find((item) => item.widgetType === type);
  return found?.title || '组件';
}

function updateCanvasWidth(): void {
  canvasWidth.value = canvasRef.value?.clientWidth || 0;
}

function ensureSelectionValid(): void {
  if (!selectedWidgetId.value) return;
  const exists = schema.value.widgets.some((widget) => widget.widgetId === selectedWidgetId.value);
  if (!exists) selectedWidgetId.value = '';
}

function ensureTextContent(widget: DashboardWidget): void {
  if (widget.widgetType !== 'text') return;
  if (widget.content === undefined || widget.content === null) {
    widget.content = widget.title || '请输入文本';
  }
}

function applyDefaultBinding(widget: DashboardWidget): void {
  ensureTextContent(widget);
  const defaults = defaultWidgetStyle(widget.widgetType);
  if (defaults) widget.style = { ...defaults, ...(widget.style ?? {}) };
}

function addWidgetByPalette(
  widgetType: string,
  preferred?: Partial<Pick<DashboardWidgetPosition, 'x' | 'y'>>,
): void {
  const paletteItem = DASHBOARD_PALETTE_ITEMS.find((item) => item.widgetType === widgetType);
  if (!paletteItem) return;

  const target = preferred
    ? clampPosition({
        x: preferred.x ?? 0,
        y: preferred.y ?? 0,
        w: paletteItem.defaultSize.w,
        h: paletteItem.defaultSize.h,
      })
    : null;

  const position = findAvailablePosition({
    widgets: schema.value.widgets,
    preferred:
      target ??
      clampPosition({
        x: 0,
        y: 0,
        w: paletteItem.defaultSize.w,
        h: paletteItem.defaultSize.h,
      }),
  });

  const widget: DashboardWidget = {
    widgetId: createWidgetId(),
    widgetType: paletteItem.widgetType,
    rendererKey: paletteItem.rendererKey,
    title: `${paletteItem.title}${schema.value.widgets.length + 1}`,
    position,
  };
  if (paletteItem.widgetType === 'text') {
    widget.content = '请输入文本';
  }
  applyDefaultBinding(widget);
  // 当前是内置主题时，新建组件立刻带上主题样式，避免只靠渲染兜底、也避免筛选初始化写 style 后外观脱节
  applyBuiltInThemeToWidget(widget, schema.value.globalSettings.themePreset);
  if (widget.widgetType === 'filter') {
    const targets = schema.value.widgets.filter((item) =>
      isLinkableDashboardWidget(item, widget.widgetId),
    );
    widget.style = {
      ...(widget.style ?? {}),
      targetWidgetIds: targets.slice(0, 1).map((item) => item.widgetId),
    };
  }

  schema.value.widgets.push(widget);
  selectWidget(widget.widgetId);
}

function findPaletteByWidgetType(widgetType: string) {
  return DASHBOARD_PALETTE_ITEMS.find((item) => item.widgetType === widgetType);
}

function copyWidget(widget: DashboardWidget): void {
  const position = findAvailablePosition({
    widgets: schema.value.widgets,
    preferred: {
      x: widget.position.x + widget.position.w,
      y: widget.position.y,
      w: widget.position.w,
      h: widget.position.h,
    },
  });

  const clone: DashboardWidget = {
    ...structuredClone(toRaw(widget)),
    widgetId: createWidgetId(),
    title: `${widget.title || widgetTitleByType(widget.widgetType)}-副本`,
    position,
  };

  schema.value.widgets.push(clone);
  selectWidget(clone.widgetId);
  ElMessage.success('组件已复制');
}

function deleteWidget(widgetId: string): void {
  const idx = schema.value.widgets.findIndex((widget) => widget.widgetId === widgetId);
  if (idx < 0) return;
  schema.value.widgets.splice(idx, 1);
  if (selectedWidgetId.value === widgetId) selectedWidgetId.value = '';
}

async function confirmDeleteWidget(target: DashboardWidget | string): Promise<void> {
  const widget =
    typeof target === 'string'
      ? schema.value.widgets.find((item) => item.widgetId === target)
      : target;
  if (!widget) return;

  const accepted = await confirmDelete({
    title: '删除组件',
    message: `确定删除“${widget.title || widgetTitleByType(widget.widgetType)}”吗？`,
  });
  if (!accepted) return;
  try {
    deleteWidget(widget.widgetId);
    ElMessage.success('组件已删除');
  } catch {
    ElMessage.error('删除组件失败');
  }
}

function readCanvasCellSize() {
  const width = canvasRef.value?.getBoundingClientRect().width || canvasWidth.value || 0;
  const colWidth =
    width > 0
      ? (width - (DASHBOARD_GRID_COLUMNS - 1) * DASHBOARD_GRID_GAP) / DASHBOARD_GRID_COLUMNS
      : 0;
  return {
    colStep: colWidth > 0 ? colWidth + DASHBOARD_GRID_GAP : 0,
    rowStep: DASHBOARD_ROW_UNIT,
  };
}

function isActionPointerTarget(target: EventTarget | null): boolean {
  if (!(target instanceof Element)) return false;
  return Boolean(
    target.closest('[data-widget-action="1"]') || target.closest('.dashboard-widget-card__resize'),
  );
}

function clearDragVisuals(): void {
  draggingWidgetId.value = '';
  dragTransforms.value = {};
}

function capturePointer(el: HTMLElement | null, pointerId: number): void {
  if (!el || typeof el.setPointerCapture !== 'function') return;
  try {
    el.setPointerCapture(pointerId);
  } catch {
    // ignore
  }
}

function releasePointer(el: HTMLElement | null, pointerId: number): void {
  if (!el || typeof el.releasePointerCapture !== 'function') return;
  try {
    if (el.hasPointerCapture?.(pointerId)) el.releasePointerCapture(pointerId);
  } catch {
    // ignore
  }
}

function bindPointerSession(): void {
  window.addEventListener('pointermove', onPointerMove, { passive: false });
  window.addEventListener('pointerup', stopPointerSession);
  window.addEventListener('pointercancel', stopPointerSession);
  window.addEventListener('wheel', onDragWheel, { passive: true });
}

function unbindPointerSession(): void {
  window.removeEventListener('pointermove', onPointerMove);
  window.removeEventListener('pointerup', stopPointerSession);
  window.removeEventListener('pointercancel', stopPointerSession);
  window.removeEventListener('wheel', onDragWheel);
}

function buildMoveTarget(state: DragState, offsetX: number, offsetY: number) {
  const { colStep, rowStep } = readCanvasCellSize();
  if (colStep <= 0 || rowStep <= 0) {
    return {
      x: state.origin.x,
      y: state.origin.y,
      w: state.origin.w,
      h: state.origin.h,
    };
  }
  return clampPosition({
    x: state.origin.x + Math.round(offsetX / colStep),
    y: state.origin.y + Math.round(offsetY / rowStep),
    w: state.origin.w,
    h: state.origin.h,
  });
}

function applyMovePreviewVisual(state: DragState, offsetX: number, offsetY: number): void {
  const { colStep, rowStep } = readCanvasCellSize();
  const transforms: Record<string, string> = {
    [state.widgetId]: `translate(${offsetX}px, ${offsetY}px)`,
  };

  const preview = state.lastPreview;
  if (preview && colStep > 0 && rowStep > 0) {
    preview.forEach((previewPos, widgetId) => {
      if (widgetId === state.widgetId) return;
      const original = state.snapshotMap.get(widgetId);
      if (!original) return;
      const dx = (previewPos.x - original.x) * colStep;
      const dy = (previewPos.y - original.y) * rowStep;
      if (dx || dy) transforms[widgetId] = `translate(${dx}px, ${dy}px)`;
    });
  }

  dragTransforms.value = transforms;
}

function updateMoveDrag(state: DragState, clientX: number, clientY: number): void {
  const canvasRect = canvasRef.value?.getBoundingClientRect();
  const scrollOffsetX = canvasRect ? state.startCanvasLeft - canvasRect.left : 0;
  const scrollOffsetY = canvasRect ? state.startCanvasTop - canvasRect.top : 0;
  const offsetX = clientX - state.startClientX + scrollOffsetX;
  const offsetY = clientY - state.startClientY + scrollOffsetY;
  state.lastClientX = clientX;
  state.lastClientY = clientY;
  state.lastOffsetX = offsetX;
  state.lastOffsetY = offsetY;
  const target = buildMoveTarget(state, offsetX, offsetY);
  state.lastPreview = previewMoveLayout({
    dragWidgetId: state.widgetId,
    targetPosition: target,
    layoutSnapshot: state.layoutSnapshot,
    snapshotMap: state.snapshotMap,
    originPosition: state.origin,
  });
  state.changed = !layoutsAreSame(state.lastPreview, state.snapshotMap);
  applyMovePreviewVisual(state, offsetX, offsetY);
}

function onDragWheel(): void {
  const state = activeDrag;
  if (!state || state.mode !== 'move') return;
  requestAnimationFrame(() => {
    if (activeDrag === state) updateMoveDrag(state, state.lastClientX, state.lastClientY);
  });
}

function onPointerMove(event: PointerEvent): void {
  const state = activeDrag;
  if (!state) return;
  if (event.pointerId !== state.pointerId) return;
  event.preventDefault();

  const offsetX = event.clientX - state.startClientX;
  const offsetY = event.clientY - state.startClientY;
  state.lastOffsetX = offsetX;
  state.lastOffsetY = offsetY;

  if (state.mode === 'move') {
    updateMoveDrag(state, event.clientX, event.clientY);
    return;
  }

  const { colStep, rowStep } = readCanvasCellSize();
  if (colStep <= 0 || rowStep <= 0) return;

  const candidate = clampPosition({
    x: state.origin.x,
    y: state.origin.y,
    w: Math.min(
      DASHBOARD_GRID_COLUMNS - state.origin.x,
      Math.max(state.minW, state.origin.w + Math.round(offsetX / colStep)),
    ),
    h: Math.max(state.minH, state.origin.h + Math.round(offsetY / rowStep)),
  });
  const preview = previewResizeLayout({
    resizeWidgetId: state.widgetId,
    targetPosition: candidate,
    layoutSnapshot: state.layoutSnapshot,
  });
  state.lastPreview = preview;
  state.changed = !layoutsAreSame(preview, state.snapshotMap);
  applyLayoutPositions(schema.value.widgets, preview);
}

function stopPointerSession(event?: PointerEvent): void {
  const state = activeDrag;
  if (!state) {
    unbindPointerSession();
    document.body.style.removeProperty('user-select');
    document.body.style.removeProperty('cursor');
    clearDragVisuals();
    return;
  }
  if (event && event.pointerId !== state.pointerId) return;

  if (state.mode === 'move') {
    const target = buildMoveTarget(state, state.lastOffsetX, state.lastOffsetY);
    const preview =
      state.lastPreview ||
      previewMoveLayout({
        dragWidgetId: state.widgetId,
        targetPosition: target,
        layoutSnapshot: state.layoutSnapshot,
        snapshotMap: state.snapshotMap,
        originPosition: state.origin,
      });
    if (state.changed && !layoutsAreSame(preview, state.snapshotMap)) {
      applyLayoutPositions(schema.value.widgets, preview);
    } else {
      applyLayoutSnapshot(schema.value.widgets, state.snapshotMap);
    }
  } else if (state.mode === 'resize') {
    if (
      state.changed &&
      state.lastPreview &&
      !layoutsAreSame(state.lastPreview, state.snapshotMap)
    ) {
      applyLayoutPositions(schema.value.widgets, state.lastPreview);
    } else {
      applyLayoutSnapshot(schema.value.widgets, state.snapshotMap);
    }
  }

  releasePointer(state.captureEl, state.pointerId);
  activeDrag = null;
  clearDragVisuals();
  document.body.style.removeProperty('user-select');
  document.body.style.removeProperty('cursor');
  unbindPointerSession();
}

function startMove(event: PointerEvent, widget: DashboardWidget): void {
  if (activeDrag) return;
  if (event.pointerType === 'mouse' && event.button !== 0) return;
  if (isActionPointerTarget(event.target)) return;

  event.preventDefault();
  event.stopPropagation();
  selectWidget(widget.widgetId);

  const captureEl =
    (event.currentTarget as HTMLElement | null) ||
    (event.target instanceof HTMLElement ? event.target : null) ||
    canvasRef.value;
  const snapshot = layoutSnapshotFromWidgets(schema.value.widgets);
  activeDrag = {
    mode: 'move',
    widgetId: widget.widgetId,
    origin: { ...widget.position },
    startClientX: event.clientX,
    startClientY: event.clientY,
    minW: 1,
    minH: 1,
    pointerId: event.pointerId,
    captureEl,
    layoutSnapshot: snapshot,
    snapshotMap: layoutSnapshotMap(snapshot),
    lastPreview: null,
    lastOffsetX: 0,
    lastOffsetY: 0,
    lastClientX: event.clientX,
    lastClientY: event.clientY,
    startCanvasLeft: canvasRef.value?.getBoundingClientRect().left ?? 0,
    startCanvasTop: canvasRef.value?.getBoundingClientRect().top ?? 0,
    changed: false,
  };
  draggingWidgetId.value = widget.widgetId;
  dragTransforms.value = { [widget.widgetId]: 'translate(0px, 0px)' };
  document.body.style.userSelect = 'none';
  document.body.style.cursor = 'move';
  capturePointer(captureEl, event.pointerId);
  bindPointerSession();
}

function startResize(event: PointerEvent, widget: DashboardWidget): void {
  if (activeDrag) return;
  if (event.pointerType === 'mouse' && event.button !== 0) return;
  event.preventDefault();
  event.stopPropagation();
  selectWidget(widget.widgetId);

  const palette = findPaletteByWidgetType(widget.widgetType);
  const captureEl =
    (event.currentTarget as HTMLElement | null) ||
    (event.target instanceof HTMLElement ? event.target : null) ||
    canvasRef.value;
  const snapshot = layoutSnapshotFromWidgets(schema.value.widgets);
  activeDrag = {
    mode: 'resize',
    widgetId: widget.widgetId,
    origin: { ...widget.position },
    startClientX: event.clientX,
    startClientY: event.clientY,
    minW: palette?.minSize.w ?? 1,
    minH: palette?.minSize.h ?? 1,
    pointerId: event.pointerId,
    captureEl,
    layoutSnapshot: snapshot,
    snapshotMap: layoutSnapshotMap(snapshot),
    lastPreview: null,
    lastOffsetX: 0,
    lastOffsetY: 0,
    lastClientX: event.clientX,
    lastClientY: event.clientY,
    startCanvasLeft: canvasRef.value?.getBoundingClientRect().left ?? 0,
    startCanvasTop: canvasRef.value?.getBoundingClientRect().top ?? 0,
    changed: false,
  };
  draggingWidgetId.value = widget.widgetId;
  document.body.style.userSelect = 'none';
  document.body.style.cursor = 'nwse-resize';
  capturePointer(captureEl, event.pointerId);
  bindPointerSession();
}

function onCanvasDrop(event: DragEvent): void {
  event.preventDefault();
  const payload = event.dataTransfer?.getData('application/x-dashboard-widget');
  if (!payload) return;
  const rect = canvasRef.value?.getBoundingClientRect();
  if (!rect) return;

  const { colStep, rowStep } = readCanvasCellSize();
  if (colStep <= 0 || rowStep <= 0) return;

  const x = Math.max(0, Math.round((event.clientX - rect.left) / colStep));
  const y = Math.max(0, Math.round((event.clientY - rect.top) / rowStep));
  addWidgetByPalette(payload, { x, y });
}

function onPaletteDragStart(event: DragEvent, widgetType: string): void {
  if (!event.dataTransfer) return;
  event.dataTransfer.effectAllowed = 'copy';
  event.dataTransfer.setData('application/x-dashboard-widget', widgetType);
}

async function loadDraft(): Promise<void> {
  if (!isValidDashboardScope(ctx.value)) {
    schema.value = createEmptyDashboardSchema({
      columnId: ctx.value.columnId,
      pageName: ctx.value.nodeName,
    });
    captureSnapshot(schema.value);
    return;
  }

  loading.value = true;
  try {
    const loaded = await getDraftSchema(
      { systemAppId: ctx.value.systemAppId, columnId: ctx.value.columnId },
      ctx.value.nodeName,
    );
    schema.value = loaded;
    for (const widget of schema.value.widgets) applyDefaultBinding(widget);
    captureSnapshot(schema.value);
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '加载草稿失败');
    schema.value = createEmptyDashboardSchema({
      columnId: ctx.value.columnId,
      pageName: ctx.value.nodeName,
    });
    captureSnapshot(schema.value);
  } finally {
    loading.value = false;
  }
}

watch(
  () => [ctx.value.systemAppId, ctx.value.columnId, ctx.value.nodeName] as const,
  () => {
    loadDraft().catch(() => {});
  },
  { immediate: true },
);

watch(
  () => schema.value.widgets,
  () => {
    ensureSelectionValid();
  },
  { deep: true },
);

onMounted(() => {
  window.addEventListener('beforeunload', onBeforeUnload);
  updateCanvasWidth();
  if (typeof ResizeObserver !== 'undefined') {
    canvasResizeObserver = new ResizeObserver(() => updateCanvasWidth());
    if (canvasRef.value) canvasResizeObserver.observe(canvasRef.value);
  } else {
    window.addEventListener('resize', updateCanvasWidth);
  }
});

onUnmounted(() => {
  window.removeEventListener('beforeunload', onBeforeUnload);
  canvasResizeObserver?.disconnect();
  canvasResizeObserver = null;
  window.removeEventListener('resize', updateCanvasWidth);
  stopPointerSession();
});

function onBeforeUnload(event: BeforeUnloadEvent): void {
  if (!hasUnsavedChanges.value) return;
  event.preventDefault();
  event.returnValue = '';
}

async function confirmLeaveIfDirty(): Promise<boolean> {
  if (!hasUnsavedChanges.value) return true;
  try {
    await ElMessageBox.confirm('当前有未保存的修改，离开后将丢失，是否继续？', '提示', {
      type: 'warning',
      confirmButtonText: '继续离开',
      cancelButtonText: '取消',
    });
    return true;
  } catch {
    return false;
  }
}

onBeforeRouteLeave(() => confirmLeaveIfDirty());
onBeforeRouteUpdate((to, from) => {
  const next = readDashboardRouteContext(to.query);
  const current = readDashboardRouteContext(from.query);
  // 同一路由切换栏目也会重新加载草稿，需先保护当前修改。
  if (
    next.systemAppId !== current.systemAppId ||
    next.columnId !== current.columnId ||
    next.nodeName !== current.nodeName
  ) {
    return confirmLeaveIfDirty();
  }
  return true;
});

/**
 * 编辑器是独立路由/页签，栏目配置是 CUBE 页内子视图。
 * 回带 systemAppId 与 nodeId，还原到来时的系统栏目配置，而不是 history.back。
 */
function onBack(): void {
  const { systemAppId, nodeId } = ctx.value;

  if (systemAppId <= 0) {
    router.push({ name: 'basic-settings_cube-system' });
    return;
  }

  const query: Record<string, string> = { systemAppId: String(systemAppId) };
  if (nodeId) query.nodeId = nodeId;

  router.push({ name: 'basic-settings_cube-system', query });
}

async function onSave(): Promise<void> {
  if (!isValidDashboardScope(ctx.value)) {
    ElMessage.warning('缺少系统或栏目主键，无法保存');
    return;
  }
  saving.value = true;
  const restoreCounterStarts = applyCounterStartsBeforeSave(schema.value.widgets);
  try {
    const saved = await saveDraftSchema(
      { systemAppId: ctx.value.systemAppId, columnId: ctx.value.columnId },
      schema.value,
    );
    schema.value = saved;
    captureSnapshot(saved);
    ElMessage.success('草稿已保存');
  } catch (error) {
    restoreCounterStarts();
    ElMessage.error(error instanceof Error ? error.message : '保存草稿失败');
  } finally {
    saving.value = false;
  }
}

function onFilterChange(payload: DashboardFilterChange): void {
  commitDashboardFilterChange(schema.value?.widgets ?? [], filterRuntime.value, payload);
}

function onPaletteItemClick(widgetType: string): void {
  addWidgetByPalette(widgetType);
}

function onCanvasEmptyClick(): void {
  selectedWidgetId.value = '';
  canvasStyleOpen.value = false;
}

function selectWidget(widgetId: string): void {
  selectedWidgetId.value = widgetId;
  canvasStyleOpen.value = false;
}

function toggleCanvasStyle(): void {
  canvasStyleOpen.value = !canvasStyleOpen.value;
  if (canvasStyleOpen.value) selectedWidgetId.value = '';
}

function showComponentLibrary(): void {
  selectedWidgetId.value = '';
  canvasStyleOpen.value = false;
}

/**
 * 明细表滚轮：
 * - 未选中：拦住表格原生滚动，改滚画布（表格始终 overflow:auto 以稳住滚动条占位）
 * - 选中且指针在卡片内：只滚表格（到顶/到底也不传给画布）
 * - Shift+滚轮：多数设备只给 deltaY，转成横向滚动
 */
function onWidgetCardWheel(event: WheelEvent, widget: DashboardWidget): void {
  if (widget.widgetType !== 'table') return;

  const card = event.currentTarget;
  if (!(card instanceof HTMLElement)) return;
  const scrollViewport = card.querySelector('.dashboard-widget-placeholder__table-scroll');
  if (!(scrollViewport instanceof HTMLElement)) return;

  let dx = event.deltaX;
  let dy = event.deltaY;
  if (event.shiftKey && Math.abs(dx) <= Math.abs(dy)) {
    dx = dy;
    dy = 0;
  }

  event.preventDefault();
  event.stopPropagation();

  if (selectedWidgetId.value !== widget.widgetId) {
    const canvas = card.closest('.dashboard-page-editor__canvas');
    if (canvas instanceof HTMLElement) {
      canvas.scrollTop += dy;
    }
    return;
  }

  const maxTop = Math.max(0, scrollViewport.scrollHeight - scrollViewport.clientHeight);
  const maxLeft = Math.max(0, scrollViewport.scrollWidth - scrollViewport.clientWidth);
  if (maxTop > 0 && dy) {
    scrollViewport.scrollTop = Math.min(maxTop, Math.max(0, scrollViewport.scrollTop + dy));
  }
  if (maxLeft > 0 && dx) {
    scrollViewport.scrollLeft = Math.min(maxLeft, Math.max(0, scrollViewport.scrollLeft + dx));
  }
}

function widgetStyle(widget: DashboardWidget) {
  const transform = dragTransforms.value[widget.widgetId];
  const themeSurface = resolveDashboardThemeSurface(schema.value.globalSettings);
  const customRadius = Number(widget.style?.borderRadius);
  let radius = schema.value.globalSettings.widgetRadius ?? 8;
  if (themeSurface.preset) {
    radius = themeSurface.widgetRadius;
  } else if (Number.isFinite(customRadius)) {
    radius = customRadius;
  }
  return {
    gridColumn: `${widget.position.x + 1} / span ${widget.position.w}`,
    gridRow: `${widget.position.y + 1} / span ${widget.position.h}`,
    transform: transform || undefined,
    zIndex: draggingWidgetId.value === widget.widgetId ? 5 : undefined,
    borderRadius: `${radius}px`,
  };
}
</script>

<template>
  <div class="dashboard-page-editor h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden">
    <!-- jdy2-audit: Z-174 Z-177 dashboard template：缺系统 / 栏目参数时盖住编辑器给引导；窄屏提示 -->
    <Jdy2MissingContext
      v-if="$route.name === 'dashboard-page_editor' && !isValidDashboardScope(ctx)"
      title="无法打开仪表盘编辑器"
      description="链接里缺少系统或栏目信息。请从「基础设置 → CUBE 系统 → 栏目配置」进入仪表盘编辑。"
      back-text="返回 CUBE 系统设置"
      :back-to="{ name: 'basic-settings_cube-system' }"
    />
    <Jdy2DesktopOnly v-else name="仪表盘编辑器" />
    <header
      class="flex shrink-0 flex-wrap items-center gap-x-12px gap-y-8px border-b border-[var(--el-border-color-lighter)] border-solid bg-[var(--el-bg-color)] px-16px py-12px"
    >
      <ElButton class="cube-subview-back-btn shrink-0" @click="onBack">
        <ElIcon class="mr-4px">
          <ArrowLeft />
        </ElIcon>
        返回栏目配置
      </ElButton>

      <div
        class="min-w-0 flex flex-1 items-center gap-6px text-14px text-[var(--el-text-color-primary)]"
      >
        <span class="min-w-0 truncate rounded-4px px-6px py-2px font-600">
          {{ schema.pageName || ctx.nodeName || '未命名仪表盘' }}
        </span>
        <span v-if="hasUnsavedChanges" class="dashboard-page-editor__dirty">未保存</span>
      </div>

      <Jdy2DataScopeSelect
        :schema="schema"
        @change="schema.globalSettings.dataScope = $event"
      />
      <ElSelect
        v-model="autoRefreshDataValue"
        class="dashboard-page-editor__auto-refresh-preview"
        aria-label="自动刷新数据"
      >
        <ElOption label="自动刷新数据：关闭" value="off" />
        <ElOption label="自动刷新数据：1 分钟" value="60" />
        <ElOption label="自动刷新数据：5 分钟" value="300" />
        <ElOption label="自动刷新数据：10 分钟" value="600" />
      </ElSelect>

      <ElButton
        class="dashboard-page-editor__canvas-style-button"
        :class="{ 'is-active': canvasStyleOpen }"
        @click="toggleCanvasStyle"
      >
        画布样式
      </ElButton>
      <ElButton type="primary" :loading="saving" :disabled="!canSave" @click="onSave">
        保存
      </ElButton>
    </header>

    <div
      v-loading="loading"
      class="dashboard-page-editor__body min-h-0 flex flex-1 overflow-hidden"
    >
      <aside
        class="dashboard-page-editor__pane dashboard-page-editor__pane--left"
        :class="{ 'is-library': !activeWidget && !canvasStyleOpen }"
      >
        <template v-if="!activeWidget && !canvasStyleOpen">
          <p class="dashboard-page-editor__pane-title">组件库</p>
          <p class="dashboard-page-editor__pane-hint">点击或拖拽组件到画布</p>
          <div class="dashboard-page-editor__palette-wrap">
            <section
              v-for="group in groupedPalette"
              :key="group.key"
              class="dashboard-page-editor__palette-group"
            >
              <h4 class="dashboard-page-editor__palette-title">{{ group.title }}</h4>
              <ul class="dashboard-page-editor__palette-grid">
                <li
                  v-for="item in group.items"
                  :key="item.widgetType"
                  class="dashboard-page-editor__palette-item"
                  :title="`${item.title}：${item.description}`"
                  :aria-label="`${item.title}：${item.description}`"
                  draggable="true"
                  @click="onPaletteItemClick(item.widgetType)"
                  @dragstart="onPaletteDragStart($event, item.widgetType)"
                >
                  <DashboardPaletteItemIcon :widget-type="item.widgetType" />
                  <span class="dashboard-page-editor__palette-name">{{ item.title }}</span>
                </li>
              </ul>
            </section>
          </div>
        </template>
        <template v-else>
          <div
            class="dashboard-page-editor__pane-header"
            :class="{ 'is-component': Boolean(activeWidget) && !canvasStyleOpen }"
          >
            <div class="dashboard-page-editor__pane-title-row">
              <p class="dashboard-page-editor__pane-title">
                {{ canvasStyleOpen ? '画布样式' : '组件配置' }}
              </p>
              <button
                type="button"
                class="dashboard-page-editor__return-button"
                @click="showComponentLibrary"
              >
                ‹ 返回组件库
              </button>
            </div>
            <div
              v-if="activeWidget && !canvasStyleOpen"
              class="dashboard-page-editor__pane-identity"
            >
              <span class="dashboard-page-editor__pane-identity-icon" aria-hidden="true">
                <DashboardPaletteItemIcon :widget-type="activeWidget.widgetType" />
              </span>
              <b>{{ activeWidget.title || widgetTitleByType(activeWidget.widgetType) }}</b>
              <span class="dashboard-page-editor__pane-identity-badge">
                {{ widgetTitleByType(activeWidget.widgetType) }}
              </span>
            </div>
          </div>
          <DashboardPropertyPanel
            :key="canvasStyleOpen ? 'canvas' : activeWidget?.widgetId || 'empty'"
            class="dashboard-page-editor__property-panel"
            :widget="activeWidget"
            :schema="schema"
            :system-app-id="ctx.systemAppId"
            :canvas-style="canvasStyleOpen"
            :pie-category-count="activePieCategoryCount"
            @copy="copyWidget"
            @delete="confirmDeleteWidget"
          />
        </template>
      </aside>

      <section
        class="dashboard-page-editor__canvas"
        aria-label="仪表盘画布"
        @dragover.prevent
        @drop="onCanvasDrop"
      >
        <div
          ref="canvasRef"
          class="dashboard-page-editor__grid"
          :style="{
            '--dashboard-grid-cols': DASHBOARD_GRID_COLUMNS,
            minHeight: canvasMinHeight,
            background: canvasBackground,
          }"
          @click.self="onCanvasEmptyClick"
        >
          <div v-if="!schema.widgets.length" class="dashboard-page-editor__canvas-empty">
            <p class="dashboard-page-editor__canvas-title">60 列画布</p>
            <p class="dashboard-page-editor__canvas-hint">
              行高 {{ DASHBOARD_GRID_ROW_HEIGHT }}px，间距
              {{ DASHBOARD_GRID_GAP }}。从左侧点击或拖拽组件开始搭建。
            </p>
          </div>
          <div
            v-for="widget in schema.widgets"
            :key="widget.widgetId"
            class="dashboard-widget-card"
            :class="{
              'is-selected': selectedWidgetId === widget.widgetId,
              'is-dragging': draggingWidgetId === widget.widgetId,
            }"
            :style="widgetStyle(widget)"
            @click.stop="selectWidget(widget.widgetId)"
            @wheel.capture="onWidgetCardWheel($event, widget)"
          >
            <div class="dashboard-widget-card__drag" @pointerdown="startMove($event, widget)" />
            <div class="dashboard-widget-card__actions" data-widget-action="1" @pointerdown.stop>
              <button
                class="dashboard-widget-card__action"
                type="button"
                title="复制组件"
                aria-label="复制组件"
                @click.stop.prevent="copyWidget(widget)"
              >
                <ElIcon><CopyDocument /></ElIcon>
              </button>
              <button
                class="dashboard-widget-card__action is-danger"
                type="button"
                title="删除组件"
                aria-label="删除组件"
                @click.stop.prevent="confirmDeleteWidget(widget)"
              >
                <ElIcon><Delete /></ElIcon>
              </button>
            </div>
            <DashboardWidgetPlaceholder
              :widget="widget"
              :page-widgets="schema.widgets"
              :filter-runtime="filterRuntime"
              :selected="selectedWidgetId === widget.widgetId"
              :system-app-id="ctx.systemAppId"
              :dashboard-column-id="ctx.columnId"
              data-query-mode="design"
              :query-refresh-sec="
                schema.globalSettings.autoRefresh ? schema.globalSettings.refreshInterval : 0
              "
              :global-settings="schema.globalSettings"
              show-config-hints
              @filter-change="onFilterChange"
              @pie-category-count="onPieCategoryCount"
            />
            <button
              class="dashboard-widget-card__resize"
              type="button"
              title="调整大小"
              aria-label="调整组件大小"
              data-widget-action="1"
              @pointerdown.stop.prevent="startResize($event, widget)"
            />
          </div>
        </div>
      </section>
    </div>
  </div>
</template>

<style scoped lang="scss">
.dashboard-page-editor__dirty {
  font-size: 12px;
  color: var(--el-color-warning);
}

.dashboard-page-editor__canvas-style-button.is-active {
  border-color: var(--el-color-primary);
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
}

.dashboard-page-editor__auto-refresh-preview {
  width: 178px;
  flex: 0 0 178px;
}

.dashboard-page-editor__body {
  gap: 8px;
  padding: 8px;
  background: var(--cube-form-preview-chrome-bg, #f1f5f9);
}

.dashboard-page-editor__pane {
  display: flex;
  flex-direction: column;
  flex-shrink: 0;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  padding: 12px;
  background: var(--el-bg-color);
  overflow: hidden;
}

.dashboard-page-editor__pane--left {
  width: 300px;
}

.dashboard-page-editor__pane--left.is-library {
  background: #f6f8fb;
}

.dashboard-page-editor__pane:has(.dashboard-property-panel.is-canvas-config) {
  background: #f8fafc;
}

.dashboard-page-editor__property-panel {
  flex: 1;
  min-height: 0;
}

// 组件配置顶部与内容区保持同一底色，不影响组件库和画布样式面板。
.dashboard-page-editor__pane:has(.dashboard-property-panel.is-component-config) {
  background: #f8fafc;
  padding: 0;
  overflow: hidden;

  .dashboard-page-editor__pane-header {
    flex-direction: column;
    align-items: stretch;
    gap: 0;
    min-height: 0;
    margin: 0;
    padding: 16px 14px 10px;
    background: #f8fafc;
  }

  .dashboard-page-editor__pane-title {
    font-size: 15px;
    font-weight: 650;
    color: #27364b;
  }

  .dashboard-page-editor__return-button {
    border: 1px solid #d8e1ee;
    border-radius: 6px;
    padding: 5px 8px;
    background: #f8fafc;
    color: #7c8798;
    font-size: 12px;
    font-weight: 400;

    &:hover {
      background: transparent;
      color: #5b6b82;
    }
  }

  .dashboard-page-editor__pane-identity {
    display: flex;
    align-items: center;
    gap: 9px;
    min-width: 0;
    margin-top: 12px;
    color: #27364b;

    b {
      min-width: 0;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
      font-size: 13px;
      font-weight: 500;
    }
  }

  .dashboard-page-editor__pane-identity-icon {
    display: grid;
    flex: none;
    place-items: center;
    width: 31px;
    height: 31px;
    border-radius: 9px;
    color: #5d7de9;
    background: #eef3ff;

    :deep(.dashboard-palette-item-icon) {
      width: 18px;
      height: 18px;
      color: inherit;
    }

    :deep(.dashboard-palette-item-icon__metric) {
      font-size: 9px;
    }

    :deep(svg) {
      width: 16px;
      height: 16px;
    }
  }

  .dashboard-page-editor__pane-identity-badge {
    margin-left: auto;
    flex: none;
    color: #8b97aa;
    font-size: 11px;
    line-height: 1.5;
  }

  .dashboard-page-editor__property-panel {
    padding: 0;
  }
}

.dashboard-page-editor__pane-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  min-height: 24px;
  margin-bottom: 8px;
}

.dashboard-page-editor__pane-title-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  min-width: 0;
  flex: 1;
}

.dashboard-page-editor__return-button {
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
  padding: 4px 8px;
  background: var(--el-bg-color);
  color: var(--el-text-color-regular);
  font-size: 12px;
  line-height: 1.2;
  cursor: pointer;

  &:hover {
    border-color: var(--el-color-primary-light-5);
    background: var(--el-color-primary-light-9);
  }
}

.dashboard-page-editor__pane-identity {
  display: none;
}

.dashboard-page-editor__pane-title {
  margin: 0;
  font-size: 14px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.dashboard-page-editor__pane-hint {
  margin: 8px 0 16px;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}

.dashboard-page-editor__palette-wrap {
  min-height: 0;
  flex: 1;
  overflow: auto;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.dashboard-page-editor__palette-group {
  margin: 0;
  border: 1px solid #e8eef6;
  border-radius: 14px;
  background: #fff;
  padding: 12px;
}

.dashboard-page-editor__palette-title {
  margin: 0 0 10px;
  font-size: 13px;
  font-weight: 600;
  color: #36455a;
}

.dashboard-page-editor__palette-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
  margin: 0;
  padding: 0;
  list-style: none;
}

.dashboard-page-editor__palette-item {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 8px;
  min-height: 76px;
  padding: 10px 6px 12px;
  border: 1px solid #e8eef6;
  border-radius: 10px;
  color: #36455a;
  cursor: grab;
  user-select: none;
  background: #fff;
  transition:
    border-color 0.16s ease,
    background-color 0.16s ease,
    color 0.16s ease;
}

.dashboard-page-editor__palette-item:hover {
  border-color: #c9d6e8;
  background: #fbfcfe;
  color: #2b3a4e;
}

.dashboard-page-editor__palette-item:active {
  cursor: grabbing;
  border-color: #b7c7dc;
  background: #f4f7fb;
}

.dashboard-page-editor__palette-name {
  font-size: 12px;
  font-weight: 500;
  line-height: 1.2;
  color: inherit;
  white-space: nowrap;
}

.dashboard-page-editor__canvas {
  flex: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  min-width: 0;
  min-height: 0;
  padding: 16px 0;
  overflow-x: hidden;
  overflow-y: auto;
}

.dashboard-page-editor__grid {
  display: grid;
  position: relative;
  grid-template-columns: repeat(60, minmax(0, 1fr));
  grid-auto-rows: 10px;
  gap: 1px;
  padding: 16px;
  width: min(100%, 1200px);
  min-width: 0;
  height: 100%;
  min-height: 420px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-bg-color);
}

.dashboard-page-editor__canvas-empty {
  grid-column: 1 / -1;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  min-height: 360px;
  padding: 24px;
  text-align: center;
}

.dashboard-page-editor__canvas-title {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.dashboard-page-editor__canvas-hint {
  margin: 10px 0 0;
  max-width: 360px;
  font-size: 13px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.dashboard-widget-card {
  position: relative;
  min-height: 0;
  min-width: 0;
  overflow: visible;
  cursor: move;
  user-select: none;
  touch-action: none;
}

.dashboard-widget-card.is-dragging {
  opacity: 0.96;
  will-change: transform;
}

.dashboard-widget-card:hover {
  z-index: 9;
}

.dashboard-widget-card.is-selected {
  z-index: 10;
}

.dashboard-widget-card__drag {
  position: absolute;
  inset: 0;
  /* 高于饼图图例等内容层(z-index:3)，低于操作按钮与缩放柄 */
  z-index: 5;
  cursor: move;
  touch-action: none;
  background: transparent;
}

.dashboard-widget-card__actions {
  position: absolute;
  top: -34px;
  right: 6px;
  z-index: 8;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px;
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
  background: rgb(255 255 255 / 96%);
  box-shadow: 0 6px 14px rgb(26 37 62 / 8%);
  opacity: 0;
  pointer-events: none;
  transform: translateY(4px);
  transition:
    opacity 0.16s ease,
    transform 0.16s ease;
}

.dashboard-widget-card:hover .dashboard-widget-card__actions,
.dashboard-widget-card.is-selected .dashboard-widget-card__actions {
  opacity: 1;
  pointer-events: auto;
  transform: translateY(0);
}

.dashboard-widget-card__action {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
  padding: 0;
  color: var(--el-text-color-secondary);
  background: rgb(255 255 255 / 96%);
  cursor: pointer;
}

.dashboard-widget-card__action:hover {
  border-color: var(--el-color-primary-light-5);
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
}

.dashboard-widget-card__action.is-danger:hover {
  border-color: var(--el-color-danger-light-5);
  color: var(--el-color-danger);
  background: var(--el-color-danger-light-9);
}

.dashboard-widget-card__resize {
  position: absolute;
  right: 2px;
  bottom: 2px;
  z-index: 6;
  width: 14px;
  height: 14px;
  border: 0;
  padding: 0;
  background: transparent;
  cursor: nwse-resize;
  touch-action: none;
  opacity: 0;
  pointer-events: none;
}

.dashboard-widget-card.is-selected .dashboard-widget-card__resize {
  opacity: 1;
  pointer-events: auto;
}

.dashboard-widget-card__resize::before {
  content: '';
  position: absolute;
  right: 1px;
  bottom: 1px;
  width: 9px;
  height: 9px;
  border-right: 2px solid var(--el-color-primary);
  border-bottom: 2px solid var(--el-color-primary);
  opacity: 0.85;
}
</style>

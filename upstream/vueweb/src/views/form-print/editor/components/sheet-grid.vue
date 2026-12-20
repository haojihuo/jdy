<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { useAuthStore } from '@/store/modules/auth';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import {
  formatQrCanvasLabel,
  isEntryQrBinding,
  isFieldCodeQrBinding,
  issueEntryQrPreviewOverlay,
} from '@/views/form-print/service/qr-studio-print';
import { fieldQrEditorTipPageUrl } from '@/views/form-print/service/user-facing-messages';
import { encodeQrDataUrl } from '@/views/form-print/utils/qr-encode';
import {
  type Cell,
  type ReferenceBackground,
  SHEET_DEFAULTS,
  type SelectionRange,
  type SubformRegionV2,
  colName,
  isMergeChild,
} from '../types';
import type { useSheetState } from '../composables/use-sheet-state';
import type { useSheetSelection } from '../composables/use-sheet-selection';
import type { useSheetHistory } from '../composables/use-sheet-history';
import { getPrintableContentSizePx } from '../utils/paper-size';
import { buildPlainFieldBinding, fieldPlaceholderText } from '../utils/place-field-on-grid';
import {
  colWidthAt as layoutColWidthAt,
  findSubformRegionAt as layoutFindSubformRegionAt,
  findSubformRegionByRow as layoutFindSubformRegionByRow,
  isSideLabelGutterCell as layoutIsSideLabelGutterCellFromSheet,
  pointToGridCell as layoutPointToGridCell,
  regionBandWidth as layoutRegionBandWidth,
  regionOwnColWidths as layoutRegionOwnColWidths,
  rowUsesLocalColWidths as layoutRowUsesLocalColWidths,
  sumColWidthAt as layoutSumColWidthAt,
  xOfCell as layoutXOfCell,
  mainColumnSelectionRowBands,
  markSubformRegionGridLinesSkipped,
} from '../utils/sheet-cell-layout';
import {
  cellContentText as displayCellContentText,
  isQrCodeCell as displayIsQrCodeCell,
  isStaticImageCell as displayIsStaticImageCell,
  resolvePlaceholderColor as displayResolvePlaceholderColor,
  staticImageSrc as displayStaticImageSrc,
  isImageFieldCell,
  isPlaceholderCell,
  resolveSubformLabelFromRegions,
} from '../utils/sheet-cell-display';
import { type CtxMenuItem, buildSheetContextMenuItems } from '../utils/sheet-context-menu';
import {
  ensureSingleRowFillBand,
  setMergedRowsVisualWidth,
  setSheetColWidthValue,
  setSingleRowColWidth,
} from '../utils/sheet-fill-width';
import {
  rangeOuterHorizontalBounds,
  rowContentExceedsPrintWidth,
  selectionPaintHorizontalBounds,
} from '../utils/sheet-merge-geometry';
import { resolveObjectPosition } from '../utils/image-fill-slot';

defineOptions({ name: 'PrintTemplateSheetGrid' });

const props = defineProps<{
  sheet: ReturnType<typeof useSheetState>;
  selection: ReturnType<typeof useSheetSelection>;
  history: ReturnType<typeof useSheetHistory>;
  onDataChange?: () => void;
  activeSubformRegionId?: string | null;
  /** 表单缺字段时高亮的格子 `r:c` */
  unmatchedCellKeys?: string[];
}>();

const emit = defineEmits<{
  merge: [];
  insertRowAbove: [];
  insertRowBelow: [];
  deleteRow: [];
  insertColLeft: [];
  insertColRight: [];
  insertCellShiftRight: [];
  insertCellShiftDown: [];
  insertCellShiftLeft: [];
  insertCellShiftUp: [];
  deleteCellShiftLeft: [];
  deleteCellShiftUp: [];
  deleteCellShiftRight: [];
  deleteCellShiftDown: [];
  deleteCol: [];
  removeSubformRegion: [regionId: string];
  /** sheet 坐标：按右键/选中列删除子表字段列 */
  removeSubformFieldCol: [sheetCol: number];
  moveSubformRegion: [regionId: string, newAnchorRow: number, newAnchorCol: number];
  selectSubformRegion: [regionId: string];
  clearSubformSelection: [];
  subformRegionUpdated: [regionId: string];
  autoFitSubformRegion: [regionId: string];
  clearContent: [];
  clearFormat: [];
  placeSubformField: [
    payload: {
      r: number;
      c: number;
      fieldCode: string;
      fieldLabel: string;
      schemaFieldType?: string;
      subformFieldId: string;
      subformLabel: string;
    },
  ];
  placeSubformTable: [
    payload: {
      r: number;
      c: number;
      subformFieldId: string;
      subformLabel: string;
    },
  ];
  aiOptimizeSelection: [];
  applyStylePreset: [presetId: string];
  fitSelectionToPaper: [];
  refBgUpdate: [patch: Partial<ReferenceBackground>];
  refBgRemove: [];
}>();

const viewportRef = ref<HTMLElement | null>(null);
const canvasRef = ref<HTMLElement | null>(null);
const columnHeaderRef = ref<HTMLElement | null>(null);
const rowHeaderRef = ref<HTMLElement | null>(null);

const ROWS = SHEET_DEFAULTS.rows;
const COLS = SHEET_DEFAULTS.cols;

/**
 * 双击编辑会给格子挂 contentEditable 并改 textContent，Vue 文本节点容易和 DOM 脱节：
 * 拖入字段后数据已写入，但格子只变选中色、要再点一下才出 {{字段}}。
 * 抬 epoch 强制该格 remount，让展示重新跟模型走。
 */
const cellMountEpoch = reactive<Record<string, number>>({});

function cellMountKey(r: number, c: number): string {
  return `${r}-${c}-${cellMountEpoch[`${r}:${c}`] ?? 0}`;
}

function remountCell(r: number, c: number): void {
  const k = `${r}:${c}`;
  cellMountEpoch[k] = (cellMountEpoch[k] ?? 0) + 1;
}

const {
  state,
  cellAt,
  normalizeCell,
  normalizedSelection,
  xOf,
  yOf,
  sumRange,
  totalWidth,
  totalHeight,
} = props.sheet;

let dragSelecting = false;
/** 按下后未超过移动阈值前，不当成拖选 */
let dragSelectPending: { x: number; y: number } | null = null;
let headerDragging: { type: 'row' | 'col'; anchor: number } | null = null;
/** 已选整列/整行后按住 Alt 再拖表头：换位（字段/绑定一起走） */
let headerReordering: {
  type: 'row' | 'col';
  from: number;
  count: number;
  insertBefore: number;
  moved: boolean;
  startClient: number;
} | null = null;
const headerReorderInsertBefore = ref<number | null>(null);
const headerReorderAxis = ref<'row' | 'col' | null>(null);
const headerReorderMoved = ref(false);
/** 拖拽调宽时简化网格线绘制 */
const resizingFlag = ref(false);
let resizing: {
  type: 'row' | 'col' | 'col-row-local' | 'col-row-free';
  targets: number[];
  start: number;
  originals: number[];
  regionId?: string | null;
  /** 左边手柄：鼠标右移应变窄 */
  invertDelta?: boolean;
  /** 本行内拖边：主表只改当前行；子表改独立 region。 */
  row?: number;
  neighborCol?: number;
  /** 跨行合并格以同一目标宽度重排各行，保持 rowspan 预览列宽一致。 */
  mergedRows?: number[];
  mergedVisualWidth?: number;
} | null = null;

let sfDragging: {
  regionId: string;
  startX: number;
  startY: number;
  origLeft: number;
  origTop: number;
  spanRows: number;
  spanCols: number;
  moved: boolean;
} | null = null;
const sfDragOffset = ref({ x: 0, y: 0 });
const DRAG_THRESHOLD = 3; // 移动超过 3px 才视为拖拽

// ---------- Context Menu ----------
const ctxMenuVisible = ref(false);
const ctxMenuPos = ref({ x: 0, y: 0 });
const ctxMenuHasMerge = ref(false);
const ctxMenuOverlayMode = ref(false);
/** 右键落点列（避免选区跨列时 active 仍停在首列导致删错） */
const ctxMenuSheetCol = ref(0);
const ctxMenuSheetRow = ref(0);

const isRepeatRow = computed(() => state.repeatRows?.includes(state.active.r) ?? false);

const watermarkBg = computed(() => {
  const opts = state.printOptions;
  if (!opts?.watermarkEnabled || !opts.watermarkText) return '';
  const text = String(opts.watermarkText)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&apos;');
  const angle = opts.watermarkAngle ?? -30;
  const opacity = (100 - (opts.watermarkOpacity ?? 20)) / 100;
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="200" height="200"><text x="100" y="100" text-anchor="middle" dominant-baseline="middle" fill="#999" opacity="${opacity}" font-size="18" font-family="Microsoft YaHei, sans-serif" transform="rotate(${angle}, 100, 100)">${text}</text></svg>`;
  return `url("data:image/svg+xml,${encodeURIComponent(svg)}")`;
});

function subformRegionForRow(r: number) {
  return (
    state.subformRegions?.find((sr) => r >= sr.anchorRow && r < sr.anchorRow + sr.spanRows) ?? null
  );
}

function findSubformRegionAt(r: number, c: number): SubformRegionV2 | null {
  return layoutFindSubformRegionAt(sheetLayoutCtx(), r, c);
}

function findSubformRegionByRow(r: number): SubformRegionV2 | null {
  return layoutFindSubformRegionByRow(sheetLayoutCtx(), r);
}

function sheetLayoutCtx() {
  return {
    cells: state.cells,
    merges: state.merges,
    subformRegions: state.subformRegions,
    looseSideLabels: state.looseSideLabels,
    colWidths: state.colWidths,
    fillWidthBands: state.fillWidthBands,
    xOfSharedCol: xOf,
    fastSumSharedCols: fastSumCols,
  };
}

function isSideLabelGutterCell(r: number, c: number): boolean {
  return layoutIsSideLabelGutterCellFromSheet(sheetLayoutCtx(), r, c, cellAt(r, c));
}

function colWidthAt(r: number, c: number): number {
  return layoutColWidthAt(sheetLayoutCtx(), r, c);
}

function xOfCell(r: number, c: number): number {
  return layoutXOfCell(sheetLayoutCtx(), r, c);
}

function sumColWidthAt(r: number, c1: number, c2: number): number {
  return layoutSumColWidthAt(sheetLayoutCtx(), r, c1, c2);
}

function regionOwnColWidths(region: SubformRegionV2 | null): number[] | null {
  return layoutRegionOwnColWidths(region);
}

function regionBandWidth(sr: SubformRegionV2): number {
  return layoutRegionBandWidth(sheetLayoutCtx(), sr);
}

function rowUsesLocalColWidths(r: number): boolean {
  return layoutRowUsesLocalColWidths(sheetLayoutCtx(), r);
}

/** 改列宽：子表写 region；主表写共用列 */
function setColWidthValue(c: number, w: number, region: SubformRegionV2 | null = null): void {
  setSheetColWidthValue(state, c, w, region);
}

/** 当前行独立调宽，不改变其它行的共用列宽，也不挤压后续格。 */
function setRowLocalColWidth(r: number, c: number, w: number): void {
  setSingleRowColWidth(state, r, c, w, findSubformRegionAt(r, c));
}

/** 本行内邻格补偿：子表改 region；主表只写本行 fillWidthBand，不改共用列、不动上下行 */
function setRowLocalColPair(
  r: number,
  focusCol: number,
  neighborCol: number,
  focusWidth: number,
  pairSum: number,
): void {
  const minW = 30;
  const maxFocus = Math.max(minW, pairSum - minW);
  const nextFocus = Math.max(minW, Math.min(maxFocus, Math.round(focusWidth)));
  const nextNeighbor = pairSum - nextFocus;
  const region = findSubformRegionAt(r, focusCol) || findSubformRegionAt(r, neighborCol);
  if (region) {
    if (!Array.isArray(region.colWidths) || region.colWidths.length !== region.spanCols) {
      region.colWidths = Array.from(
        { length: region.spanCols },
        (_, i) => state.colWidths[region.anchorCol + i] ?? SHEET_DEFAULTS.defaultColWidth,
      );
    }
    const i = focusCol - region.anchorCol;
    const j = neighborCol - region.anchorCol;
    if (i >= 0 && i < region.colWidths.length && j >= 0 && j < region.colWidths.length) {
      region.colWidths[i] = nextFocus;
      region.colWidths[j] = nextNeighbor;
      region.fillPaperWidth = false;
    }
    return;
  }
  const band = ensureSingleRowFillBand(state, r, focusCol, neighborCol);
  const i = focusCol - band.c1;
  const j = neighborCol - band.c1;
  if (i < 0 || j < 0 || i >= band.colWidths.length || j >= band.colWidths.length) return;
  band.colWidths[i] = nextFocus;
  band.colWidths[j] = nextNeighbor;
  band.fillPaperWidth = false;
}

function setRowHeightValue(r: number, h: number): void {
  const height = Math.max(20, h);
  state.rowHeights[r] = height;
  const region = subformRegionForRow(r);
  if (region) {
    if (!Array.isArray(region.rowHeights)) region.rowHeights = [];
    while (region.rowHeights.length < region.spanRows) {
      region.rowHeights.push(
        state.rowHeights[region.anchorRow + region.rowHeights.length] ??
          SHEET_DEFAULTS.defaultRowHeight,
      );
    }
    region.rowHeights[r - region.anchorRow] = height;
  }
}

function syncRegionSizeMirrors(): void {
  for (const region of state.subformRegions) {
    // 松手只同步行高；列宽若已铺满则保留 region.colWidths
    if (!Array.isArray(region.rowHeights)) region.rowHeights = [];
    region.rowHeights.length = region.spanRows;
    for (let i = 0; i < region.spanRows; i += 1) {
      region.rowHeights[i] =
        state.rowHeights[region.anchorRow + i] ?? SHEET_DEFAULTS.defaultRowHeight;
    }
  }
}

/** 前缀和：避免每个格子 O(n) 扫列/行累加（拖列宽卡顿主因） */
const colXPrefix = computed(() => {
  const xs = new Array<number>(COLS + 1);
  xs[0] = 0;
  for (let i = 0; i < COLS; i += 1) {
    xs[i + 1] = xs[i]! + (state.colWidths[i] ?? SHEET_DEFAULTS.defaultColWidth);
  }
  return xs;
});

const rowYPrefix = computed(() => {
  const ys = new Array<number>(ROWS + 1);
  ys[0] = 0;
  for (let i = 0; i < ROWS; i += 1) {
    ys[i + 1] = ys[i]! + (state.rowHeights[i] ?? SHEET_DEFAULTS.defaultRowHeight);
  }
  return ys;
});

function fastXOf(c: number): number {
  return colXPrefix.value[c] ?? 0;
}

function fastYOf(r: number): number {
  return rowYPrefix.value[r] ?? 0;
}

function fastSumCols(c1: number, c2: number): number {
  const xs = colXPrefix.value;
  return (xs[c2 + 1] ?? 0) - (xs[c1] ?? 0);
}

function fastSumRows(r1: number, r2: number): number {
  const ys = rowYPrefix.value;
  return (ys[r2 + 1] ?? 0) - (ys[r1] ?? 0);
}

/** 合并区内不画分隔线；合并前已把跨行错位宽度对齐成矩形，四周网格线保留。 */
const mergeLineSkip = computed(() => {
  const vSkip = Array.from({ length: COLS + 1 }, () => new Uint8Array(ROWS));
  const hSkip = Array.from({ length: ROWS + 1 }, () => new Uint8Array(COLS));
  const mark = (r1: number, c1: number, r2: number, c2: number) => {
    const rr1 = Math.max(0, r1);
    const cc1 = Math.max(0, c1);
    const rr2 = Math.min(ROWS - 1, r2);
    const cc2 = Math.min(COLS - 1, c2);
    if (rr1 > rr2 || cc1 > cc2) return;
    for (let r = rr1; r <= rr2; r += 1) {
      for (let c = cc1 + 1; c <= cc2; c += 1) {
        if (c < COLS) vSkip[c]![r] = 1;
      }
    }
    for (let c = cc1; c <= cc2; c += 1) {
      for (let r = rr1 + 1; r <= rr2; r += 1) {
        if (r < ROWS) hSkip[r]![c] = 1;
      }
    }
  };
  for (const m of state.merges) mark(m.r1, m.c1, m.r2, m.c2);
  for (const sr of state.subformRegions ?? []) {
    for (const m of sr.merges ?? []) {
      mark(sr.anchorRow + m.r1, sr.anchorCol + m.c1, sr.anchorRow + m.r2, sr.anchorCol + m.c2);
    }
    markSubformRegionGridLinesSkipped(vSkip, hSkip, sr);
  }
  return { vSkip, hSkip };
});

const activeSubformRegion = computed<SubformRegionV2 | null>(() => {
  return findSubformRegionAt(state.active.r, state.active.c);
});

function subformOverlayLabel(sr: SubformRegionV2): string {
  return sr.tables.find((t) => t.isPrimary)?.subformLabel ?? sr.tables[0]?.subformLabel ?? '子表单';
}

const subformOverlays = computed(() => {
  if (!state.subformRegions?.length) return [];
  return state.subformRegions.map((sr) => ({
    id: sr.id,
    label: subformOverlayLabel(sr),
    independentWidths: layoutRegionOwnColWidths(sr) !== null,
    anchorRow: sr.anchorRow,
    spanRows: sr.spanRows,
    left: xOfCell(sr.anchorRow, sr.anchorCol),
    top: fastYOf(sr.anchorRow),
    width: regionBandWidth(sr),
    height: fastSumRows(sr.anchorRow, sr.anchorRow + sr.spanRows - 1),
  }));
});

/** 子表内部列边界拖柄：仅调整子表自身列宽，不写主表共用列宽。 */
const subformColResizeHandles = computed(() => {
  if (!state.subformRegions?.length || resizingFlag.value || !props.activeSubformRegionId)
    return [];
  const handles: Array<{
    regionId: string;
    col: number;
    row: number;
    left: number;
    top: number;
    height: number;
  }> = [];

  for (const sr of state.subformRegions) {
    if (sr.id !== props.activeSubformRegionId || sr.spanCols < 2) continue;
    const row = sr.anchorRow;
    const top = fastYOf(row);
    const height = fastSumRows(row, row + sr.spanRows - 1);
    for (let local = 0; local < sr.spanCols - 1; local += 1) {
      const col = sr.anchorCol + local;
      const boundaryX = xOfCell(row, col + 1);
      handles.push({
        regionId: sr.id,
        col,
        row,
        left: boundaryX - 3,
        top,
        height,
      });
    }
  }
  return handles;
});

function onSubformColResizeMousedown(
  e: MouseEvent,
  handle: { regionId: string; col: number; row: number },
): void {
  if (e.button !== 0) return;
  e.preventDefault();
  e.stopPropagation();
  finishEdit(true);
  hideContextMenu();

  const region = state.subformRegions.find((item) => item.id === handle.regionId);
  if (!region || region.spanCols < 2) return;

  const targetCol = handle.col;
  const focusW = colWidthAt(handle.row, targetCol);

  // 子表列宽属于整个子表；默认向右推后续列，Alt 才从右邻列腾挪。
  if (!e.altKey) {
    props.history.pushHistory();
    beginResize(
      {
        type: 'col-row-free',
        targets: [targetCol],
        start: e.clientX,
        originals: [focusW],
        regionId: region.id,
        row: handle.row,
        invertDelta: false,
      },
      e.clientX,
      e.clientY,
    );
    return;
  }

  const neighborCol = handle.col + 1;
  if (neighborCol >= region.anchorCol + region.spanCols) {
    ElMessage.warning('没有可腾挪的邻格，可松开 Alt 直接加宽本列');
    return;
  }

  const neighborW = colWidthAt(handle.row, neighborCol);
  props.history.pushHistory();
  beginResize(
    {
      type: 'col-row-local',
      targets: [targetCol],
      start: e.clientX,
      originals: [focusW, neighborW],
      regionId: region.id,
      invertDelta: false,
      row: handle.row,
      neighborCol,
    },
    e.clientX,
    e.clientY,
  );
}

const ctxMenuItems = computed<CtxMenuItem[]>(() => {
  const asr =
    activeSubformRegion.value ?? findSubformRegionAt(state.active.r, ctxMenuSheetCol.value);
  const sel = props.sheet.normalizedSelection();
  return buildSheetContextMenuItems({
    overlayMode: ctxMenuOverlayMode.value,
    activeSubformRegion: asr,
    hasMerge: ctxMenuHasMerge.value,
    isRepeatRow: isRepeatRow.value,
    isMultiCell: sel.r1 !== sel.r2 || sel.c1 !== sel.c2,
  });
});

function showContextMenu(
  x: number,
  y: number,
  overlayMode = false,
  sheetCol?: number,
  sheetRow?: number,
): void {
  ctxMenuOverlayMode.value = overlayMode;
  ctxMenuSheetCol.value = sheetCol ?? state.active.c;
  ctxMenuSheetRow.value = sheetRow ?? state.active.r;
  ctxMenuHasMerge.value = Boolean(props.sheet.getMergeAt(state.active.r, state.active.c));
  ctxMenuPos.value = {
    x: Math.min(x, window.innerWidth - 180),
    y,
  };
  ctxMenuVisible.value = true;
  nextTick(() => {
    const el = document.querySelector('.sheet-context-menu') as HTMLElement | null;
    if (!el) return;
    const menuH = el.offsetHeight;
    const menuW = el.offsetWidth;
    let finalY = y;
    let finalX = x;
    if (y + menuH > window.innerHeight) {
      finalY = y - menuH;
      if (finalY < 0) finalY = 0;
    }
    if (x + menuW > window.innerWidth) {
      finalX = x - menuW;
      if (finalX < 0) finalX = 0;
    }
    ctxMenuPos.value = { x: finalX, y: finalY };
  });
}

function hideContextMenu(): void {
  ctxMenuVisible.value = false;
}

async function onCtxMenuAction(key: string): Promise<void> {
  hideContextMenu();
  if (key === 'insertRowAbove') emit('insertRowAbove');
  else if (key === 'insertRowBelow') emit('insertRowBelow');
  else if (key === 'deleteRow') emit('deleteRow');
  else if (key === 'insertColLeft') emit('insertColLeft');
  else if (key === 'insertColRight') emit('insertColRight');
  else if (key === 'insertCellShiftRight') emit('insertCellShiftRight');
  else if (key === 'insertCellShiftDown') emit('insertCellShiftDown');
  else if (key === 'insertCellShiftLeft') emit('insertCellShiftLeft');
  else if (key === 'insertCellShiftUp') emit('insertCellShiftUp');
  else if (key === 'deleteCellShiftLeft') emit('deleteCellShiftLeft');
  else if (key === 'deleteCellShiftUp') emit('deleteCellShiftUp');
  else if (key === 'deleteCellShiftRight') emit('deleteCellShiftRight');
  else if (key === 'deleteCellShiftDown') emit('deleteCellShiftDown');
  else if (key === 'deleteCol') emit('deleteCol');
  else if (key === 'merge') emit('merge');
  else if (key === 'toggleRepeatRow') toggleRepeatRow();
  else if (key === 'removeSubformFieldCol') emit('removeSubformFieldCol', ctxMenuSheetCol.value);
  else if (key === 'removeSubform') {
    const asr =
      activeSubformRegion.value ?? findSubformRegionAt(state.active.r, ctxMenuSheetCol.value);
    if (asr) emit('removeSubformRegion', asr.id);
  } else if (key === 'aiOptimize') emit('aiOptimizeSelection');
  else if (key === 'fitSelectionToPaper') emit('fitSelectionToPaper');
  else if (key === 'styleTable') emit('applyStylePreset', 'table');
  else if (key === 'styleMinimal') emit('applyStylePreset', 'minimal');
  else if (key === 'styleFormal') emit('applyStylePreset', 'formal');
  else if (key === 'clearContent') emit('clearContent');
  else if (key === 'clearFormat') emit('clearFormat');
  else if (key === 'rowHeight') await promptRowHeight();
  else if (key === 'colWidth') await promptColWidth();
}

function toggleRepeatRow(): void {
  const r = state.active.r;
  if (!state.repeatRows) state.repeatRows = [];
  const idx = state.repeatRows.indexOf(r);
  if (idx >= 0) {
    state.repeatRows.splice(idx, 1);
  } else {
    state.repeatRows.push(r);
    state.repeatRows.sort((a, b) => a - b);
  }
  props.onDataChange?.();
}

/** 把总宽/高均分到 from..to（合并格按「一个格子」设置时用） */
function distributeSpanSize(
  from: number,
  to: number,
  total: number,
  minEach: number,
  values: number[],
): void {
  const n = to - from + 1;
  if (n <= 0) return;
  const safeTotal = Math.max(minEach * n, Math.round(total));
  const base = Math.floor(safeTotal / n);
  let rem = safeTotal - base * n;
  for (let i = 0; i < n; i += 1) {
    const extra = rem > 0 ? 1 : 0;
    if (rem > 0) rem -= 1;
    values[from + i] = Math.max(minEach, base + extra);
  }
}

async function promptRowHeight(): Promise<void> {
  try {
    const s = normalizedSelection();
    const merge = props.sheet.getMergeAt(state.active.r, state.active.c);
    const asOneCell = Boolean(
      merge &&
        merge.r2 > merge.r1 &&
        merge.r1 === s.r1 &&
        merge.r2 === s.r2 &&
        merge.c1 === s.c1 &&
        merge.c2 === s.c2,
    );

    const visualH = asOneCell
      ? Math.round(sumRange(state.rowHeights, merge!.r1, merge!.r2))
      : Math.round(state.rowHeights[state.active.r] ?? 24);

    const { value } = await ElMessageBox.prompt('请输入单元格高度（像素）', '设置行高', {
      inputValue: String(visualH),
      inputPattern: /^\d+$/,
      inputErrorMessage: '请输入正整数',
    });
    const h = Math.max(20, Number(value));
    props.history.pushHistory();
    if (asOneCell) {
      distributeSpanSize(merge!.r1, merge!.r2, h, 20, state.rowHeights);
      for (let r = merge!.r1; r <= merge!.r2; r += 1) setRowHeightValue(r, state.rowHeights[r]);
    } else {
      for (let r = s.r1; r <= s.r2; r += 1) setRowHeightValue(r, h);
    }
    props.onDataChange?.();
  } catch {
    /* cancelled */
  }
}

async function promptColWidth(): Promise<void> {
  try {
    const row = ctxMenuSheetRow.value;
    const col = ctxMenuSheetCol.value;
    const merge = props.sheet.getMergeAt(row, col);
    const asOneCell = Boolean(merge && merge.c2 > merge.c1);

    const visualW = asOneCell
      ? Math.round(rangeOuterHorizontalBounds(sheetLayoutCtx(), merge!).width)
      : Math.round(colWidthAt(row, col));
    const targetCol = asOneCell && merge ? merge.c2 : col;
    const region = findSubformRegionAt(row, targetCol);
    const scopeHint = region
      ? '此列会同步调整整块子表；'
      : asOneCell && merge && merge.r2 > merge.r1
        ? '调整合并范围内的所有行；'
        : '只调整当前行；';

    const { value } = await ElMessageBox.prompt(
      `请输入本格宽度（像素）。${scopeHint}合并格从右边缘调宽。按住 Alt 拖格边可从邻格腾挪。`,
      '设置格宽',
      {
        inputValue: String(visualW),
        inputPattern: /^\d+$/,
        inputErrorMessage: '请输入正整数',
      },
    );
    const w = Math.max(30, Number(value));
    props.history.pushHistory();

    const focusCol = targetCol;

    if (asOneCell && merge && merge.c2 > merge.c1) {
      // 跨行合并格各行统一列宽，避免 rowspan 预览错位。
      const minTotal = 30 * (merge.c2 - merge.c1 + 1);
      setMergedRowsVisualWidth(state, mergeRowIndexes(merge), merge.c1, merge.c2, w);
      const applied = Math.round(rangeOuterHorizontalBounds(sheetLayoutCtx(), merge).width);
      if (w < minTotal || applied > w + 1) {
        ElMessage.info(`合并格实际宽度为 ${applied}px，请检查最小列宽或行间错位`);
      }
    } else {
      setRowLocalColWidth(row, focusCol, w);
    }
    warnIfOutsidePrintArea(
      asOneCell && merge
        ? Array.from({ length: merge.r2 - merge.r1 + 1 }, (_, i) => merge.r1 + i)
        : [row],
      focusCol,
      region?.id ?? null,
    );
    props.onDataChange?.();
  } catch {
    /* cancelled */
  }
}

// ---------- Computed ----------
const selectionRect = computed(() => {
  const s = normalizedSelection();
  // 整列选中跟列头共用几何，避免子表独立列宽把蓝框并集拉宽
  const horizontal = selectionPaintHorizontalBounds(sheetLayoutCtx(), s, { rowCount: ROWS });
  return {
    left: horizontal.left,
    top: fastYOf(s.r1),
    width: horizontal.width,
    height: fastSumRows(s.r1, s.r2),
  };
});

/** 表头选中的主表整列不覆盖整表子表，子表仍用自身的独立选框和调宽柄。 */
const mainColumnSelectionActive = computed(() => {
  const s = normalizedSelection();
  return s.r1 === 0 && s.r2 === ROWS - 1 && (s.c1 !== 0 || s.c2 !== COLS - 1);
});

const selectionRects = computed(() => {
  const rect = selectionRect.value;
  if (!mainColumnSelectionActive.value) return [rect];
  const s = normalizedSelection();
  return mainColumnSelectionRowBands(
    s.r1,
    s.r2,
    rect.left,
    rect.width,
    subformOverlays.value
      .filter((overlay) => overlay.independentWidths)
      .map((overlay) => ({
        anchorRow: overlay.anchorRow,
        spanRows: overlay.spanRows,
        left: overlay.left,
        width: overlay.width,
      })),
  ).map((band) => ({
    left: rect.left,
    top: fastYOf(band.r1),
    width: rect.width,
    height: fastSumRows(band.r1, band.r2),
  }));
});

const activeRect = computed(() => {
  const a = normalizeCell(state.active.r, state.active.c);
  const m = a.merge;
  if (m) {
    const horizontal = rangeOuterHorizontalBounds(sheetLayoutCtx(), m);
    return {
      left: horizontal.left,
      top: fastYOf(m.r1),
      width: horizontal.width,
      height: fastSumRows(m.r1, m.r2),
    };
  }
  return {
    left: xOfCell(a.r, a.c),
    top: fastYOf(a.r),
    width: colWidthAt(a.r, a.c),
    height: state.rowHeights[a.r] ?? 24,
  };
});

/** 选区比活动格大时，不再叠一层活动框，避免框内多出一条蓝线 */
const showActiveBox = computed(() => {
  const a = activeRect.value;
  const s = selectionRect.value;
  return (
    Math.abs(a.left - s.left) < 1 &&
    Math.abs(a.top - s.top) < 1 &&
    Math.abs(a.width - s.width) < 1 &&
    Math.abs(a.height - s.height) < 1
  );
});

/** 当前活动格（含合并）覆盖的列范围，并与选区取并集，便于拖边调宽 */
function activeColSpan(): { c1: number; c2: number } {
  const a = normalizeCell(state.active.r, state.active.c);
  let c1 = a.merge ? a.merge.c1 : a.c;
  let c2 = a.merge ? a.merge.c2 : a.c;
  const s = normalizedSelection();
  c1 = Math.min(c1, s.c1);
  c2 = Math.max(c2, s.c2);
  return { c1, c2 };
}

function mergeRowIndexes(merge: { r1: number; r2: number }): number[] {
  return Array.from({ length: merge.r2 - merge.r1 + 1 }, (_, i) => merge.r1 + i);
}

function onCellEdgeResizeMousedown(e: MouseEvent, edge: 'w' | 'e'): void {
  if (e.button !== 0) return;
  e.preventDefault();
  e.stopPropagation();
  finishEdit(true);
  hideContextMenu();
  const { c1, c2 } = activeColSpan();
  const targetCol = edge === 'e' ? c2 : c1;
  const active = normalizeCell(state.active.r, state.active.c);
  const region = findSubformRegionAt(active.r, targetCol);
  const focusW = colWidthAt(active.r, targetCol);

  // 右边缘默认只推后续格；左边缘必须有左邻格补偿，否则拖动方向与边缘位置不符。
  // 横向合并格：整组列一起调可见总宽，避免只缩末列卡在 30px。
  if (edge === 'e' && !e.altKey) {
    const merge = active.merge;
    // 选区比合并格更宽时，右边手柄属于选区外缘，沿用原有“末列调宽”语义。
    const useMergeSpan = Boolean(
      merge && merge.c2 > merge.c1 && c1 === merge.c1 && c2 === merge.c2,
    );
    const targets = useMergeSpan
      ? Array.from({ length: merge!.c2 - merge!.c1 + 1 }, (_, i) => merge!.c1 + i)
      : [targetCol];
    const originals = targets.map((c) => colWidthAt(active.r, c));
    props.history.pushHistory();
    beginResize(
      {
        type: 'col-row-free',
        targets,
        start: e.clientX,
        originals,
        regionId: region ? region.id : null,
        row: active.r,
        mergedRows: useMergeSpan ? mergeRowIndexes(merge!) : undefined,
        mergedVisualWidth: useMergeSpan
          ? rangeOuterHorizontalBounds(sheetLayoutCtx(), merge!).width
          : undefined,
      },
      e.clientX,
      e.clientY,
    );
    return;
  }

  // Alt+右边缘或左边缘：从邻格腾挪，整行宽度不变。
  const noNeighborTip =
    edge === 'w'
      ? '没有可腾挪的邻格，请拖右边缘调整本格宽度'
      : '没有可腾挪的邻格，请松开 Alt 直接拖右边缘';
  let neighborCol = edge === 'e' ? targetCol + 1 : targetCol - 1;
  if (region) {
    const rc1 = region.anchorCol;
    const rc2 = region.anchorCol + region.spanCols - 1;
    if (neighborCol < rc1 || neighborCol > rc2) {
      neighborCol = edge === 'e' ? targetCol - 1 : targetCol + 1;
    }
    if (neighborCol < rc1 || neighborCol > rc2 || neighborCol === targetCol) {
      ElMessage.warning(noNeighborTip);
      return;
    }
  } else {
    if (neighborCol < 0 || neighborCol >= COLS) {
      neighborCol = edge === 'e' ? targetCol - 1 : targetCol + 1;
    }
    if (neighborCol < 0 || neighborCol >= COLS || neighborCol === targetCol) {
      ElMessage.warning(noNeighborTip);
      return;
    }
  }

  const neighborW = colWidthAt(active.r, neighborCol);
  props.history.pushHistory();
  beginResize(
    {
      type: 'col-row-local',
      targets: [targetCol],
      start: e.clientX,
      originals: [focusW, neighborW],
      regionId: region ? region.id : null,
      invertDelta: edge === 'w',
      row: active.r,
      neighborCol,
    },
    e.clientX,
    e.clientY,
  );
}

const paperGuides = computed(() => getPrintableContentSizePx(state.paper));

function warnIfOutsidePrintArea(
  rows: number[],
  focusCol: number,
  regionId: string | null = null,
): void {
  const ctx = sheetLayoutCtx();
  if (
    rows.some((row) =>
      rowContentExceedsPrintWidth(ctx, row, paperGuides.value.width, focusCol, regionId),
    )
  ) {
    ElMessage.warning('内容已超出打印红线，预览会裁切；可继续缩小列宽或改用横向纸张');
  }
}

const gridLineVSegments = computed(() => {
  /** 竖线画在列边界 c（c=1..COLS），合并区内的竖线不画；红线外编辑器照常画，仅预览裁剪 */
  const segments: { key: string; left: number; top: number; height: number }[] = [];
  const { vSkip } = mergeLineSkip.value;
  const ys = rowYPrefix.value;
  const simple = resizingFlag.value;
  const xAtBoundary = (r: number, c: number): number => {
    if (c <= 0) return 0;
    if (!rowUsesLocalColWidths(r)) return fastXOf(c);
    return xOfCell(r, c - 1) + colWidthAt(r, c - 1);
  };
  for (let c = 1; c <= COLS; c += 1) {
    if (simple) {
      segments.push({
        key: `gv-${c}-0`,
        left: fastXOf(c),
        top: 0,
        height: ys[ROWS] ?? 0,
      });
      continue;
    }
    let segStart = 0;
    let segH = 0;
    let segIdx = 0;
    let segX = xAtBoundary(0, c);
    const flush = () => {
      if (segH > 0) {
        segments.push({ key: `gv-${c}-${segIdx++}`, left: segX, top: segStart, height: segH });
      }
      segH = 0;
    };
    for (let r = 0; r < ROWS; r += 1) {
      const h = state.rowHeights[r] ?? 0;
      const y = ys[r] ?? 0;
      const x = xAtBoundary(r, c);
      if (vSkip[c]![r]) {
        flush();
        segStart = y + h;
        segX = x;
      } else if (segH > 0 && Math.abs(x - segX) > 0.5) {
        flush();
        segStart = y;
        segX = x;
        segH = h;
      } else {
        if (segH === 0) {
          segStart = y;
          segX = x;
        }
        segH += h;
      }
    }
    flush();
  }
  return segments;
});

const gridLineHSegments = computed(() => {
  /** 横线画在行边界 r（r=1..ROWS），合并区内的横线不画；整表宽度含红线外 */
  const segments: { key: string; left: number; top: number; width: number }[] = [];
  const { hSkip } = mergeLineSkip.value;
  const xs = colXPrefix.value;
  const simple = resizingFlag.value;
  const fullW = xs[COLS] ?? 0;
  for (let r = 1; r <= ROWS; r += 1) {
    const y = fastYOf(r);
    const rowForW = Math.max(0, r - 1);
    // 拖列宽时先画整行，避免每帧切段；松手后按合并跳过
    if (simple) {
      if (fullW > 0) segments.push({ key: `gh-${r}-0`, left: 0, top: y, width: fullW });
      continue;
    }
    const local = rowUsesLocalColWidths(rowForW);
    let segStart = 0;
    let segW = 0;
    let segIdx = 0;
    let x = 0;
    const flush = () => {
      if (segW > 0) {
        segments.push({ key: `gh-${r}-${segIdx++}`, left: segStart, top: y, width: segW });
      }
      segW = 0;
    };
    for (let c = 0; c < COLS; c += 1) {
      const w = local ? colWidthAt(rowForW, c) : (xs[c + 1] ?? 0) - (xs[c] ?? 0);
      if (hSkip[r]![c]) {
        flush();
        x += w;
        segStart = x;
      } else {
        if (segW === 0) segStart = x;
        segW += w;
        x += w;
      }
    }
    flush();
  }
  return segments;
});

function cellStyle(cell: Cell, r: number, c: number): Record<string, string> {
  const s = cell.style;
  const m = cell.merge;
  const hit = props.sheet.getMergeAt(r, c);
  if (m && isMergeChild(m)) return { display: 'none' };
  if (isSideLabelGutterCell(r, c)) return { display: 'none' };

  const merge = hit && r === hit.r1 && c === hit.c1 ? hit : null;
  const w = merge ? sumColWidthAt(r, merge.c1, merge.c2) : colWidthAt(r, c);
  const h = merge ? fastSumRows(merge.r1, merge.r2) : state.rowHeights[r];

  const result: Record<string, string> = {
    position: 'absolute',
    left: `${xOfCell(r, c)}px`,
    top: `${fastYOf(r)}px`,
    width: `${w}px`,
    height: `${h}px`,
    'box-sizing': 'border-box',
  };

  if (s.fontFamily) result['font-family'] = s.fontFamily;
  if (s.fontSize) result['font-size'] = `${s.fontSize}pt`;
  if (s.bold) result['font-weight'] = '700';
  if (s.italic) result['font-style'] = 'italic';
  if (s.underline) result['text-decoration'] = 'underline';
  // 字段占位 {{…}} 默认蓝；仅用户明确选了非默认深色时才覆盖（防切页后变黑）
  if (isPlaceholder(cell)) {
    result.color = resolvePlaceholderColor(s.color);
  } else if (s.color) {
    result.color = s.color;
  }
  if (s.fill) result['background-color'] = s.fill;
  if (s.align) result['text-align'] = s.align;
  if (s.writingMode === 'vertical-rl') {
    result['writing-mode'] = 'vertical-rl';
    result['text-orientation'] = 'upright';
    result['white-space'] = 'nowrap';
  }
  if (s.vAlign) {
    result['align-content'] =
      s.vAlign === 'top' ? 'start' : s.vAlign === 'bottom' ? 'end' : 'center';
  }

  if (s.wrap) {
    result['white-space'] = 'normal';
    result['word-break'] = 'break-all';
    result.overflow = 'visible';
    // 勿高于选区/活动框，否则折行溢出盖住蓝框，看起来像「点了没选中」
    result['z-index'] = '1';
    result['min-height'] = `${h}px`;
    delete result.height;
  }

  const border = s.border ?? {};
  const bw = Math.max(1, s.borderWidth ?? 1);
  if (border.top) result['border-top'] = `${bw}px solid #646C7A`;
  if (border.right) result['border-right'] = `${bw}px solid #646C7A`;
  if (border.bottom) result['border-bottom'] = `${bw}px solid #646C7A`;
  if (border.left) result['border-left'] = `${bw}px solid #646C7A`;

  return result;
}

function isPlaceholder(cell: Cell): boolean {
  return isPlaceholderCell(cell);
}

function resolvePlaceholderColor(color: string | undefined): string {
  return displayResolvePlaceholderColor(color);
}

function isImageField(cell: Cell): boolean {
  return isImageFieldCell(cell);
}

function isStaticImageCell(cell: Cell): boolean {
  return displayIsStaticImageCell(cell);
}

function staticImageSrc(cell: Cell): string {
  return displayStaticImageSrc(cell);
}

function imageObjectFit(cell: Cell): string {
  if (cell.binding?.type === 'static_image') {
    return cell.binding.imageConfig?.objectFit ?? 'cover';
  }
  return 'cover';
}

function imageObjectPosition(cell: Cell): string {
  if (cell.binding?.type === 'static_image') {
    return resolveObjectPosition(cell.binding.imageConfig);
  }
  return '50% 50%';
}

/** 编辑器只给「插入图片」铺满预览；图片字段保持 {{占位}}，避免多图加载卡死 */
function showsFillImage(cell: Cell): boolean {
  return isStaticImageCell(cell);
}

type ImagePanState = {
  r: number;
  c: number;
  startX: number;
  startY: number;
  startPosX: number;
  startPosY: number;
  moved: boolean;
  pointerId: number;
  raf: number;
  pendingPos: string | null;
  target: HTMLElement | null;
};

let imagePan: ImagePanState | null = null;

function parseObjectPosition(raw: string): { x: number; y: number } {
  const parts = raw.trim().split(/\s+/);
  const toPct = (v: string | undefined, fallback: number) => {
    if (!v) return fallback;
    if (v.endsWith('%')) {
      const n = Number.parseFloat(v);
      return Number.isFinite(n) ? n : fallback;
    }
    return fallback;
  };
  return { x: toPct(parts[0], 50), y: toPct(parts[1], 50) };
}

function endImagePan(opts?: { commit?: boolean }): void {
  window.removeEventListener('pointermove', onFillImagePointerMove);
  window.removeEventListener('pointerup', onFillImagePointerUp);
  window.removeEventListener('pointercancel', onFillImagePointerUp);
  if (imagePan?.raf) {
    cancelAnimationFrame(imagePan.raf);
    imagePan.raf = 0;
  }
  if (opts?.commit && imagePan) {
    if (imagePan.pendingPos) {
      const cell = cellAt(imagePan.r, imagePan.c);
      if (cell?.binding?.type === 'static_image') {
        if (!cell.binding.imageConfig) {
          cell.binding.imageConfig = {
            maxWidthPercent: 100,
            maxHeightPx: 9999,
            objectFit: 'cover',
            objectPosition: '50% 50%',
          };
        }
        cell.binding.imageConfig.objectPosition = imagePan.pendingPos;
      }
    }
    if (imagePan.moved) props.onDataChange?.();
  }
  if (imagePan?.target?.hasPointerCapture?.(imagePan.pointerId)) {
    try {
      imagePan.target.releasePointerCapture(imagePan.pointerId);
    } catch {
      /* ignore */
    }
  }
  imagePan = null;
}

function onFillImagePointerDown(e: PointerEvent, r: number, c: number): void {
  if (e.button !== 0) return;
  const cell = cellAt(r, c);
  // 仅插入图可拖移取景；字段图在编辑器不渲染真图
  if (!cell || !isStaticImageCell(cell)) return;
  e.preventDefault();
  e.stopPropagation();
  props.selection.selectCell(r, c);
  const pos = parseObjectPosition(imageObjectPosition(cell));
  endImagePan();
  const target = e.currentTarget as HTMLElement | null;
  imagePan = {
    r,
    c,
    startX: e.clientX,
    startY: e.clientY,
    startPosX: pos.x,
    startPosY: pos.y,
    moved: false,
    pointerId: e.pointerId,
    raf: 0,
    pendingPos: null,
    target,
  };
  target?.setPointerCapture?.(e.pointerId);
  window.addEventListener('pointermove', onFillImagePointerMove);
  window.addEventListener('pointerup', onFillImagePointerUp);
  window.addEventListener('pointercancel', onFillImagePointerUp);
}

function onFillImagePointerMove(e: PointerEvent): void {
  if (!imagePan) return;
  const dx = e.clientX - imagePan.startX;
  const dy = e.clientY - imagePan.startY;
  if (Math.abs(dx) + Math.abs(dy) > 2) imagePan.moved = true;
  const nextX = Math.max(0, Math.min(100, imagePan.startPosX - dx * 0.35));
  const nextY = Math.max(0, Math.min(100, imagePan.startPosY - dy * 0.35));
  imagePan.pendingPos = `${nextX.toFixed(1)}% ${nextY.toFixed(1)}%`;
  // 拖动中只改 DOM，避免每帧写 reactive 导致整表重绘卡死侧栏
  if (imagePan.target) {
    imagePan.target.style.objectPosition = imagePan.pendingPos;
  }
}

function onFillImagePointerUp(): void {
  endImagePan({ commit: true });
}

function isQrCodeCell(cell: Cell): boolean {
  return displayIsQrCodeCell(cell);
}

function isFieldCodeQrCell(cell: Cell): boolean {
  return cell.binding?.type === 'qrcode' && isFieldCodeQrBinding(cell.binding);
}

function isEntryQrCell(cell: Cell): boolean {
  return cell.binding?.type === 'qrcode' && isEntryQrBinding(cell.binding);
}

/**
 * 编辑器二维码：格子文案只显示 `{字段名.二维码}` / `{入口名.二维码}`，不写 Cube 提示词。
 * - 字段码：码图编码提示页 URL → 手机扫开「请到 Cube…」页
 * - 入口码：取 QRStudio 真短链（不需单据），扫码进业务
 */
const authStore = useAuthStore();
const fieldQrGuideSrc = ref('');
const fieldQrGuidePending = ref(false);
/** configId → 可扫真码图；无 id 时用 fallback */
const entryQrSrcByConfigId = ref<Map<string, string>>(new Map());
const entryQrFallbackSrc = ref('');
let entryQrLoadSeq = 0;

function entryQrSrcForCell(cell: Cell): string {
  const id = String(
    cell.binding && 'qrConfigId' in cell.binding ? cell.binding.qrConfigId : '',
  ).trim();
  if (id) {
    const hit = entryQrSrcByConfigId.value.get(id);
    if (hit) return hit;
  }
  return entryQrFallbackSrc.value;
}

watch(
  () => {
    let hasField = false;
    const entryIds: string[] = [];
    let hasEntryWithoutId = false;
    for (const row of state.cells) {
      for (const cell of row) {
        if (!cell || cell.binding?.type !== 'qrcode') continue;
        if (isFieldCodeQrBinding(cell.binding)) {
          hasField = true;
          continue;
        }
        if (!isEntryQrBinding(cell.binding)) continue;
        const id = String(cell.binding.qrConfigId || '').trim();
        if (id) entryIds.push(id);
        else hasEntryWithoutId = true;
      }
    }
    return {
      hasField,
      entryIds: [...new Set(entryIds)].sort().join(','),
      hasEntryWithoutId,
    };
  },
  ({ hasField, entryIds, hasEntryWithoutId }) => {
    if (hasField && !fieldQrGuideSrc.value && !fieldQrGuidePending.value) {
      fieldQrGuidePending.value = true;
      void encodeQrDataUrl(fieldQrEditorTipPageUrl(), 96)
        .then((url) => {
          fieldQrGuideSrc.value = url;
        })
        .catch(() => {
          fieldQrGuideSrc.value = '';
        })
        .finally(() => {
          fieldQrGuidePending.value = false;
        });
    }
    if (!hasField) fieldQrGuideSrc.value = '';

    const ids = entryIds ? entryIds.split(',').filter(Boolean) : [];
    if (!ids.length && !hasEntryWithoutId) {
      entryQrSrcByConfigId.value = new Map();
      entryQrFallbackSrc.value = '';
      return;
    }

    entryQrLoadSeq += 1;
    const seq = entryQrLoadSeq;
    void (async () => {
      const next = new Map<string, string>();
      if (ids.length) {
        const overlay = await issueEntryQrPreviewOverlay({
          qrConfigIds: ids,
          companyId: authStore.userInfo.companyId ?? undefined,
        });
        if (seq !== entryQrLoadSeq) return;
        for (const id of ids) {
          const img = String(overlay[`imageUrl:${id}`] ?? '').trim();
          const qrUrl = String(overlay[`qrUrl:${id}`] ?? '').trim();
          if (img) {
            next.set(id, img);
          } else if (qrUrl) {
            try {
              next.set(id, await encodeQrDataUrl(qrUrl, 96));
            } catch {
              /* skip */
            }
          }
        }
      }
      let fallback = '';
      if (hasEntryWithoutId || (ids.length && next.size === 0)) {
        try {
          fallback = await encodeQrDataUrl('入口码', 96);
        } catch {
          fallback = '';
        }
      }
      if (seq !== entryQrLoadSeq) return;
      entryQrSrcByConfigId.value = next;
      entryQrFallbackSrc.value = fallback;
    })();
  },
  { immediate: true, deep: true },
);

function isUnmatchedCell(r: number, c: number): boolean {
  const keys = props.unmatchedCellKeys;
  if (!keys?.length) return false;
  return keys.includes(`${r}:${c}`);
}

function resolveSubformLabel(subformFieldId: string): string | null {
  return resolveSubformLabelFromRegions(state.subformRegions, subformFieldId);
}

function cellContentText(cell: Cell | null): string {
  return displayCellContentText(cell, resolveSubformLabel);
}

// ---------- Cell interactions ----------
function onCellMousedown(e: MouseEvent, r: number, c: number): void {
  if (e.button === 2) return;
  if (e.button !== 0) return;
  // 参考底图「摆放」会关掉格子点击；点格子时自动退出，避免十字架光标却选不中
  if (refBgPlaceMode.value) {
    refBgPlaceMode.value = false;
  }
  clearTransientPointerState();
  hideContextMenu();
  finishEdit(true);
  const target = cellFromPointer(e, { r, c });
  props.selection.selectCell(target.r, target.c, e.shiftKey);
  const region = findSubformRegionAt(target.r, target.c);
  if (region) emit('selectSubformRegion', region.id);
  else emit('clearSubformSelection');
  // 先记起点，移动超过阈值才扩选区，避免轻点把邻格框进来、活动框画在中间
  dragSelectPending = { x: e.clientX, y: e.clientY };
  dragSelecting = false;
  e.preventDefault();
  nextTick(() => viewportRef.value?.focus({ preventScroll: true }));
}

function onCellMouseover(e: MouseEvent, r: number, c: number): void {
  if (dragSelectPending && !dragSelecting) {
    const dx = Math.abs(e.clientX - dragSelectPending.x);
    const dy = Math.abs(e.clientY - dragSelectPending.y);
    if (dx < 5 && dy < 5) return;
    dragSelecting = true;
  }
  if (!dragSelecting) return;
  const target = cellFromPointer(e, { r, c });
  state.selection.r2 = target.r;
  state.selection.c2 = target.c;
}

function onCellDblclick(e: MouseEvent, r: number, c: number): void {
  const target = cellFromPointer(e, { r, c });
  props.selection.selectCell(target.r, target.c);
  beginEdit();
}

function onCellContextmenu(e: MouseEvent, r: number, c: number): void {
  e.preventDefault();
  const target = cellFromPointer(e, { r, c });
  const s = normalizedSelection();
  if (target.r < s.r1 || target.r > s.r2 || target.c < s.c1 || target.c > s.c2) {
    props.selection.selectCell(target.r, target.c);
  } else {
    // 选区未变时仍把 active 落到右键格，避免跨列选区时删到首列
    state.active = { r: target.r, c: target.c };
  }
  const region = findSubformRegionAt(target.r, target.c);
  if (region) emit('selectSubformRegion', region.id);
  showContextMenu(e.clientX, e.clientY, false, target.c, target.r);
}

// ---------- Reference background drag / place ----------
const refBgDragging = ref(false);
/** 摆放模式：穿透单元格，才能拖动底层参考图 */
const refBgPlaceMode = ref(false);
let refBgDragStart: { x: number; y: number; offX: number; offY: number } | null = null;

function onRefBgMouseDown(e: MouseEvent): void {
  if (!state.referenceBackground || !refBgPlaceMode.value) return;
  e.preventDefault();
  e.stopPropagation();
  refBgDragging.value = true;
  refBgDragStart = {
    x: e.clientX,
    y: e.clientY,
    offX: state.referenceBackground.offsetX ?? 0,
    offY: state.referenceBackground.offsetY ?? 0,
  };
  window.addEventListener('mousemove', onRefBgMouseMove);
  window.addEventListener('mouseup', onRefBgMouseUp);
}

function onRefBgMouseMove(e: MouseEvent): void {
  if (!refBgDragStart) return;
  const dx = e.clientX - refBgDragStart.x;
  const dy = e.clientY - refBgDragStart.y;
  emit('refBgUpdate', {
    offsetX: Math.round(refBgDragStart.offX + dx),
    offsetY: Math.round(refBgDragStart.offY + dy),
  });
}

function onRefBgMouseUp(): void {
  refBgDragging.value = false;
  refBgDragStart = null;
  window.removeEventListener('mousemove', onRefBgMouseMove);
  window.removeEventListener('mouseup', onRefBgMouseUp);
}

function onRefBgWheel(e: WheelEvent): void {
  if (!state.referenceBackground) return;
  if (!refBgPlaceMode.value && !e.altKey) return;
  e.preventDefault();
  e.stopPropagation();
  const cur = state.referenceBackground.scale ?? 1;
  const step = e.altKey || refBgPlaceMode.value ? 0.05 : 0.1;
  const delta = e.deltaY > 0 ? -step : step;
  const next = Math.max(0.1, Math.min(5, Math.round((cur + delta) * 100) / 100));
  emit('refBgUpdate', { scale: next });
}

function toggleRefBgVisible(): void {
  if (!state.referenceBackground) return;
  const next = !state.referenceBackground.visible;
  emit('refBgUpdate', { visible: next });
  if (!next) refBgPlaceMode.value = false;
}

function toggleRefBgPlaceMode(): void {
  if (!state.referenceBackground?.visible) {
    emit('refBgUpdate', { visible: true });
  }
  refBgPlaceMode.value = !refBgPlaceMode.value;
}

function nudgeRefBgScale(delta: number): void {
  if (!state.referenceBackground) return;
  const cur = state.referenceBackground.scale ?? 1;
  const next = Math.max(0.1, Math.min(5, Math.round((cur + delta) * 100) / 100));
  emit('refBgUpdate', { scale: next });
}

function resetRefBgTransform(): void {
  // 重置到红线右侧默认位，与上传初始位置一致
  const offsetX = Math.round(paperGuides.value.width) + 16;
  emit('refBgUpdate', { offsetX, offsetY: 0, scale: 1 });
}

function updateRefBg(patch: Record<string, unknown>): void {
  emit('refBgUpdate', patch as any);
}

async function removeRefBg(): Promise<void> {
  const accepted = await confirmDelete({
    title: '移除底图',
    message: '确定移除对照排版底图？',
    confirmButtonText: '移除',
  });
  if (!accepted) return;
  refBgPlaceMode.value = false;
  emit('refBgRemove');
}

// ---------- Drag & Drop fields ----------
function onCanvasDragover(e: DragEvent): void {
  e.preventDefault();
  if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy';
}

function readCanvasDragData(dataTransfer: DataTransfer): Record<string, string> {
  const get = (key: string) => dataTransfer.getData(key);
  const result: Record<string, string> = {};
  for (const key of [
    'application/print-field-code',
    'application/print-field-label',
    'application/print-field-type',
    'application/print-field-schema-type',
    'application/print-subform-field-id',
    'application/print-subform-label',
    'application/print-qr-mode',
    'application/print-qr-config-id',
    'application/print-qr-config-name',
    'application/print-qr-scan-action',
    'application/print-qr-canvas-label',
    'application/print-qr-view-mode',
  ]) {
    const value = get(key);
    if (value) result[key] = value;
  }
  if (result['application/print-field-type'] || result['application/print-field-code']) {
    return result;
  }
  try {
    const raw = JSON.parse(get('text/plain')) as { printField?: unknown };
    if (raw?.printField && typeof raw.printField === 'object') {
      for (const [key, value] of Object.entries(raw.printField)) {
        if (typeof value === 'string' && value) result[key] = value;
      }
    }
  } catch {
    // 非本编辑器拖拽内容，按空 payload 处理。
  }
  return result;
}

function onCanvasDrop(e: DragEvent): void {
  e.preventDefault();
  e.stopPropagation();
  if (!e.dataTransfer) return;
  const dragData = readCanvasDragData(e.dataTransfer);
  // 先收掉进行中的编辑，避免 contentEditable 残留挡住拖入后的文案刷新
  finishEdit(true);

  const fieldCode = dragData['application/print-field-code'] ?? '';
  const fieldLabel = dragData['application/print-field-label'] ?? '';
  const fieldType = dragData['application/print-field-type'] ?? '';
  const schemaFieldType = dragData['application/print-field-schema-type'] ?? '';
  const subformFieldId = dragData['application/print-subform-field-id'] ?? '';
  const subformLabel = dragData['application/print-subform-label'] ?? '';
  const qrMode = dragData['application/print-qr-mode'] ?? '';
  const qrConfigId = dragData['application/print-qr-config-id'] ?? '';
  const qrConfigName = dragData['application/print-qr-config-name'] ?? '';
  const qrScanAction = dragData['application/print-qr-scan-action'] ?? '';
  const qrCanvasLabel = dragData['application/print-qr-canvas-label'] ?? '';
  const qrViewMode = dragData['application/print-qr-view-mode'] ?? '';

  const rect = canvasRef.value?.getBoundingClientRect();
  if (!rect) return;

  const cell = pointToCell(e.clientX - rect.left, e.clientY - rect.top);
  if (!cell) return;

  const a = normalizeCell(cell.r, cell.c);
  const targetRegion = findSubformRegionAt(a.r, a.c);
  const isSubformField = Boolean(subformFieldId);

  // 整张明细表
  if (fieldType === 'subform-table' && subformFieldId) {
    emit('placeSubformTable', {
      r: a.r,
      c: a.c,
      subformFieldId,
      subformLabel: subformLabel || fieldLabel || '子表单',
    });
    remountCell(a.r, a.c);
    return;
  }

  // 子表散字段：交给 index（表内填列 / 空白自由放 / 与整表冲突提示）
  if (isSubformField && fieldType !== 'qrcode') {
    if (!fieldCode || !fieldLabel) return;
    emit('placeSubformField', {
      r: a.r,
      c: a.c,
      fieldCode,
      fieldLabel,
      schemaFieldType: schemaFieldType || undefined,
      subformFieldId,
      subformLabel: subformLabel || fieldLabel,
    });
    remountCell(a.r, a.c);
    return;
  }

  // 明细整表（及表带）内禁止放二维码
  if (targetRegion && fieldType === 'qrcode') {
    ElMessage.warning('明细整表内不能放置二维码，请拖到表外空白单元格');
    return;
  }

  // 主表 / 系统字段：不能落入子表带
  if (targetRegion) {
    return;
  }

  // 普通字段缺 code/label 时直接放弃，避免先拆合并/推历史
  if (fieldType !== 'qrcode' && fieldType !== 'system' && (!fieldCode || !fieldLabel)) {
    return;
  }

  props.history.pushHistory();

  // 拖入字段：大跨度合并先拆开再写点中格；小合并仍写锚点（与 studio 一致）
  let dropR = cell.r;
  let dropC = cell.c;
  const mergeHit = props.sheet.getMergeAt(dropR, dropC);
  if (mergeHit) {
    const spanCols = mergeHit.c2 - mergeHit.c1 + 1;
    const spanCells = spanCols * (mergeHit.r2 - mergeHit.r1 + 1);
    if (spanCells >= 4 || spanCols >= 4) {
      props.sheet.unmergeAt(dropR, dropC, false);
    } else {
      const a = normalizeCell(dropR, dropC);
      dropR = a.r;
      dropC = a.c;
    }
  }

  let binding: any;
  let displayValue = '';

  if (fieldType === 'qrcode') {
    const mode =
      qrMode === 'entry' || qrMode === 'config' || qrMode === 'field' || qrMode === 'studio'
        ? qrMode === 'studio'
          ? 'config'
          : qrMode
        : 'field';
    const cleanFieldLabel = (fieldLabel || '').trim();
    let qrLabel = (qrCanvasLabel || '').trim();
    if (!qrLabel) {
      if (mode === 'entry' || qrScanAction === 'entrance') {
        qrLabel = formatQrCanvasLabel(['系统入口']);
      } else if (qrScanAction === 'form_edit') {
        qrLabel = formatQrCanvasLabel(['表单编辑']);
      } else if (qrScanAction === 'redirect') {
        qrLabel = formatQrCanvasLabel(['跳转']);
      } else if (qrScanAction === 'view_data' && !cleanFieldLabel) {
        if (qrViewMode === 'list') qrLabel = formatQrCanvasLabel(['数据列表']);
        else if (qrViewMode === 'record') qrLabel = formatQrCanvasLabel(['单条数据']);
        else qrLabel = formatQrCanvasLabel(['查看数据']);
      } else if (subformLabel && cleanFieldLabel) {
        qrLabel = formatQrCanvasLabel([subformLabel, cleanFieldLabel]);
      } else if (cleanFieldLabel) {
        qrLabel = formatQrCanvasLabel([cleanFieldLabel]);
      } else {
        qrLabel = formatQrCanvasLabel([qrConfigName || '二维码']);
      }
    }
    binding = {
      type: 'qrcode' as const,
      qrMode: mode as 'entry' | 'field' | 'config',
      fieldCode: fieldCode || undefined,
      fieldLabel: cleanFieldLabel || undefined,
      qrConfigId: qrConfigId || undefined,
      qrConfigName: qrConfigName || undefined,
      scanAction: (qrScanAction || undefined) as
        | 'entrance'
        | 'form_edit'
        | 'view_data'
        | 'redirect'
        | undefined,
      ...(qrViewMode === 'list' || qrViewMode === 'record' ? { viewMode: qrViewMode } : {}),
      ...(subformFieldId && mode !== 'entry' ? { subformFieldId } : {}),
      size: 60,
      label: qrLabel,
    };
    displayValue = qrLabel;
  } else if (fieldType === 'system') {
    binding = { type: 'system' as const, systemKey: fieldCode, label: fieldLabel };
    displayValue = `{{${fieldLabel}}}`;
  } else {
    binding = buildPlainFieldBinding({
      fieldCode,
      fieldLabel,
      schemaFieldType: schemaFieldType || undefined,
    });
    displayValue = fieldPlaceholderText(fieldLabel);
  }

  props.sheet.setCellValue(dropR, dropC, displayValue, binding);
  props.selection.selectCell(dropR, dropC);
  remountCell(dropR, dropC);
  props.onDataChange?.();
}

/** 先定行再定列，列宽走 colWidthAt（含子表/铺满带独立列宽） */
function pointToCell(x: number, y: number): { r: number; c: number } | null {
  return layoutPointToGridCell(sheetLayoutCtx(), state.rowHeights, x, y, ROWS, COLS);
}

function cellFromPointer(
  e: MouseEvent,
  fallback: { r: number; c: number },
): { r: number; c: number } {
  const canvasRect = canvasRef.value?.getBoundingClientRect();
  if (!canvasRect) return fallback;
  return pointToCell(e.clientX - canvasRect.left, e.clientY - canvasRect.top) ?? fallback;
}

// ---------- Editing ----------
function beginEdit(initial: string | null = null): void {
  finishEdit(true);
  const a = normalizeCell(state.active.r, state.active.c);
  const cell = cellAt(a.r, a.c);
  if (!cell) return;
  state.editing = { r: a.r, c: a.c, original: cell.value };

  nextTick(() => {
    const el = canvasRef.value?.querySelector(
      `[data-r="${a.r}"][data-c="${a.c}"]`,
    ) as HTMLElement | null;
    if (!el) return;
    const viewport = viewportRef.value;
    const scrollLeft = viewport?.scrollLeft ?? 0;
    const scrollTop = viewport?.scrollTop ?? 0;
    const restoreScroll = () => {
      if (!viewport) return;
      viewport.scrollLeft = scrollLeft;
      viewport.scrollTop = scrollTop;
    };
    el.contentEditable = 'true';
    el.textContent = initial ?? state.editing!.original;
    el.classList.add('editing');
    // 禁止浏览器为 contenteditable 光标自动滚视口，避免双击后整表向下跳
    el.focus({ preventScroll: true });
    const range = document.createRange();
    range.selectNodeContents(el);
    range.collapse(false);
    const sel = window.getSelection();
    sel?.removeAllRanges();
    sel?.addRange(range);
    restoreScroll();
    // 编辑态 CSS 换行/溢出可能晚一帧改布局，再锁一次滚动（首行+表头场景尤甚）
    requestAnimationFrame(() => {
      restoreScroll();
      requestAnimationFrame(restoreScroll);
    });
  });
}

/** contenteditable 用 div/br 分行时，直接 textContent 会拼成一段。按块级节点补换行。 */
function readEditableText(el: HTMLElement): string {
  const parts: string[] = [];
  const appendBlockBreak = () => {
    if (parts.length > 0 && !parts[parts.length - 1]?.endsWith('\n')) parts.push('\n');
  };
  const walk = (node: Node): void => {
    if (node.nodeType === Node.TEXT_NODE) {
      parts.push((node.textContent ?? '').replace(/\u00A0/g, ' '));
      return;
    }
    if (node.nodeType !== Node.ELEMENT_NODE) return;
    const tag = (node as HTMLElement).tagName;
    if (tag === 'BR') {
      parts.push('\n');
      return;
    }
    if (tag === 'DIV' || tag === 'P' || tag === 'LI') appendBlockBreak();
    for (const child of node.childNodes) walk(child);
  };
  walk(el);
  return parts.join('').replace(/\n$/, '');
}

function cellHasLineBreak(r: number, c: number): boolean {
  const cell = cellAt(r, c);
  if (!cell || cell.binding) return false;
  return (cell.value || '').includes('\n');
}

function finishEdit(commit: boolean): void {
  if (!state.editing) return;
  const { r, c, original } = state.editing;
  const el = canvasRef.value?.querySelector(`[data-r="${r}"][data-c="${c}"]`) as HTMLElement | null;

  let next = original;
  if (el) {
    next = readEditableText(el);
    el.contentEditable = 'false';
    el.classList.remove('editing');
  }
  state.editing = null;

  if (commit && next !== original) {
    props.history.pushHistory();
    // 保留原 binding，避免双击回车把字段绑定清掉，切页后只剩黑字
    const prevBinding = cellAt(r, c)?.binding ?? null;
    props.sheet.setCellValue(r, c, next, prevBinding);
    props.onDataChange?.();
  }
  // remount：丢掉 contentEditable 改过的 DOM，避免后续拖入只变色不出字
  remountCell(r, c);
}

function onEditKeydown(e: KeyboardEvent): void {
  if (!state.editing) return;
  if (e.key === 'Enter') {
    e.preventDefault();
    finishEdit(true);
    props.selection.selectCell(state.active.r + 1, state.active.c);
  } else if (e.key === 'Tab') {
    e.preventDefault();
    finishEdit(true);
    props.selection.selectCell(state.active.r, state.active.c + (e.shiftKey ? -1 : 1));
  } else if (e.key === 'Escape') {
    e.preventDefault();
    finishEdit(false);
  }
}

function onGridKeydown(e: KeyboardEvent): void {
  if (state.editing) {
    onEditKeydown(e);
    return;
  }
  if (e.key === 'Escape') {
    if (refBgPlaceMode.value) {
      e.preventDefault();
      refBgPlaceMode.value = false;
      clearTransientPointerState();
      return;
    }
    clearTransientPointerState();
  }
  if (e.key === 'Enter' || e.key === 'F2') {
    e.preventDefault();
    beginEdit();
    return;
  }
  if (e.key.length === 1 && !e.altKey && !e.ctrlKey && !e.metaKey) {
    e.preventDefault();
    beginEdit(e.key);
    return;
  }
  props.selection.handleKeydown(e);
}

// ---------- Column/Row header interactions ----------
function selectedRowIndices(): number[] {
  const s = normalizedSelection();
  if (s.c1 === 0 && s.c2 === COLS - 1) {
    const rows: number[] = [];
    for (let r = s.r1; r <= s.r2; r += 1) rows.push(r);
    return rows;
  }
  return [];
}

function selectedColIndices(): number[] {
  const s = normalizedSelection();
  if (s.r1 === 0 && s.r2 === ROWS - 1) {
    const cols: number[] = [];
    for (let c = s.c1; c <= s.c2; c += 1) cols.push(c);
    return cols;
  }
  return [];
}

function onColHeaderMousedown(e: MouseEvent, c: number): void {
  if (e.button !== 0) return;
  const target = e.target as HTMLElement;
  if (target.classList.contains('resize-handle-col')) {
    const selCols = selectedColIndices();
    const targets = selCols.includes(c) ? selCols : [c];
    beginResize(
      {
        type: 'col',
        targets,
        start: e.clientX,
        originals: targets.map((i) => state.colWidths[i] ?? SHEET_DEFAULTS.defaultColWidth),
        regionId: null,
      },
      e.clientX,
      e.clientY,
    );
    e.preventDefault();
    return;
  }
  hideContextMenu();
  finishEdit(true);
  // 默认拖表头 = 多选列；已选整列时按住 Alt 再拖才换列（避免想框选右侧多列却变成拖走单列）
  if (!e.shiftKey && e.altKey && isFullColumnSelected(c)) {
    const s = normalizedSelection();
    headerReordering = {
      type: 'col',
      from: s.c1,
      count: s.c2 - s.c1 + 1,
      insertBefore: s.c1,
      moved: false,
      startClient: e.clientX,
    };
    headerReorderAxis.value = 'col';
    headerReorderInsertBefore.value = s.c1;
    headerReorderMoved.value = false;
    headerDragging = null;
  } else {
    props.selection.selectColumns(c, c, e.shiftKey);
    headerDragging = { type: 'col', anchor: e.shiftKey ? state.selection.c1 : c };
    headerReordering = null;
    headerReorderAxis.value = null;
    headerReorderInsertBefore.value = null;
    headerReorderMoved.value = false;
  }
  e.preventDefault();
  nextTick(() => viewportRef.value?.focus({ preventScroll: true }));
}

function onColHeaderMouseover(e: MouseEvent, c: number): void {
  if (headerReordering?.type === 'col') {
    updateColReorderDest(e.clientX);
    return;
  }
  if (!headerDragging || headerDragging.type !== 'col') return;
  props.selection.selectColumns(headerDragging.anchor, c);
}

function onColHeaderContextmenu(e: MouseEvent, c: number): void {
  e.preventDefault();
  const s = normalizedSelection();
  const isCurSelCol = s.r1 === 0 && s.r2 === ROWS - 1 && c >= s.c1 && c <= s.c2;
  if (!isCurSelCol) props.selection.selectColumns(c);
  else state.active = { r: state.active.r, c };
  showContextMenu(e.clientX, e.clientY, false, c, state.active.r);
}

function isFullColumnSelected(c: number): boolean {
  const s = normalizedSelection();
  return s.r1 === 0 && s.r2 === ROWS - 1 && c >= s.c1 && c <= s.c2;
}

function isFullRowSelected(r: number): boolean {
  const s = normalizedSelection();
  return s.c1 === 0 && s.c2 === COLS - 1 && r >= s.r1 && r <= s.r2;
}

function headerColWidth(c: number): number {
  return state.colWidths[c] ?? SHEET_DEFAULTS.defaultColWidth;
}

function headerXOf(c: number): number {
  let x = 0;
  for (let i = 0; i < c; i += 1) x += headerColWidth(i);
  return x;
}

function headerTrackWidth(): number {
  let w = 0;
  for (let c = 0; c < COLS; c += 1) w += headerColWidth(c);
  return w;
}

function onColHeaderDblclick(c: number): void {
  props.history.pushHistory();
  const selCols = selectedColIndices();
  const targets = selCols.includes(c) ? selCols : [c];
  props.sheet.autoFitColWidth(targets);
  props.onDataChange?.();
}

function onRowHeaderMousedown(e: MouseEvent, r: number): void {
  if (e.button !== 0) return;
  const target = e.target as HTMLElement;
  if (target.classList.contains('resize-handle-row')) {
    const selRows = selectedRowIndices();
    const targets = selRows.includes(r) ? selRows : [r];
    beginResize(
      {
        type: 'row',
        targets,
        start: e.clientY,
        originals: targets.map((i) => state.rowHeights[i]),
      },
      e.clientX,
      e.clientY,
    );
    e.preventDefault();
    return;
  }
  hideContextMenu();
  finishEdit(true);
  // 默认拖行头 = 多选行；Alt+拖 才换行
  if (!e.shiftKey && e.altKey && isFullRowSelected(r)) {
    const s = normalizedSelection();
    headerReordering = {
      type: 'row',
      from: s.r1,
      count: s.r2 - s.r1 + 1,
      insertBefore: s.r1,
      moved: false,
      startClient: e.clientY,
    };
    headerReorderAxis.value = 'row';
    headerReorderInsertBefore.value = s.r1;
    headerReorderMoved.value = false;
    headerDragging = null;
  } else {
    props.selection.selectRows(r, r, e.shiftKey);
    headerDragging = { type: 'row', anchor: e.shiftKey ? state.selection.r1 : r };
    headerReordering = null;
    headerReorderAxis.value = null;
    headerReorderInsertBefore.value = null;
    headerReorderMoved.value = false;
  }
  e.preventDefault();
  nextTick(() => viewportRef.value?.focus({ preventScroll: true }));
}

function onRowHeaderMouseover(e: MouseEvent, r: number): void {
  if (headerReordering?.type === 'row') {
    updateRowReorderDest(e.clientY);
    return;
  }
  if (!headerDragging || headerDragging.type !== 'row') return;
  props.selection.selectRows(headerDragging.anchor, r);
}

function updateColReorderDest(clientX: number): void {
  if (!headerReordering || headerReordering.type !== 'col') return;
  if (
    !headerReordering.moved &&
    Math.abs(clientX - headerReordering.startClient) > DRAG_THRESHOLD
  ) {
    headerReordering.moved = true;
    headerReorderMoved.value = true;
  }
  const track = columnHeaderRef.value?.querySelector(
    '.sheet-col-headers__track',
  ) as HTMLElement | null;
  const canvas = canvasRef.value;
  const el = track || canvas;
  if (!el) return;
  const rect = el.getBoundingClientRect();
  const scrollLeft = columnHeaderRef.value?.scrollLeft ?? viewportRef.value?.scrollLeft ?? 0;
  const x = clientX - rect.left + scrollLeft;
  let acc = 0;
  let insertBefore = COLS;
  for (let c = 0; c < COLS; c += 1) {
    const w = headerColWidth(c);
    if (x < acc + w / 2) {
      insertBefore = c;
      break;
    }
    acc += w;
  }
  headerReordering.insertBefore = insertBefore;
  headerReorderInsertBefore.value = insertBefore;
}

function updateRowReorderDest(clientY: number): void {
  if (!headerReordering || headerReordering.type !== 'row') return;
  if (
    !headerReordering.moved &&
    Math.abs(clientY - headerReordering.startClient) > DRAG_THRESHOLD
  ) {
    headerReordering.moved = true;
    headerReorderMoved.value = true;
  }
  const track = rowHeaderRef.value?.querySelector(
    '.sheet-row-headers__track',
  ) as HTMLElement | null;
  const canvas = canvasRef.value;
  const el = track || canvas;
  if (!el) return;
  const rect = el.getBoundingClientRect();
  const scrollTop = rowHeaderRef.value?.scrollTop ?? viewportRef.value?.scrollTop ?? 0;
  const y = clientY - rect.top + scrollTop;
  let acc = 0;
  let insertBefore = ROWS;
  for (let r = 0; r < ROWS; r += 1) {
    const h = state.rowHeights[r] ?? SHEET_DEFAULTS.defaultRowHeight;
    if (y < acc + h / 2) {
      insertBefore = r;
      break;
    }
    acc += h;
  }
  headerReordering.insertBefore = insertBefore;
  headerReorderInsertBefore.value = insertBefore;
}

const headerReorderGuideStyle = computed(() => {
  const at = headerReorderInsertBefore.value;
  const axis = headerReorderAxis.value;
  if (at == null || !axis || !headerReorderMoved.value) return null;
  if (axis === 'col') {
    const left = at >= COLS ? headerTrackWidth() : headerXOf(at);
    return { left: `${left}px`, top: '0', height: `${totalHeight()}px`, width: '2px' };
  }
  const top = at >= ROWS ? totalHeight() : fastYOf(at);
  return { top: `${top}px`, left: '0', width: `${totalWidth()}px`, height: '2px' };
});

function onRowHeaderContextmenu(e: MouseEvent, r: number): void {
  e.preventDefault();
  const s = normalizedSelection();
  const isCurSelRow = s.c1 === 0 && s.c2 === COLS - 1 && r >= s.r1 && r <= s.r2;
  if (!isCurSelRow) props.selection.selectRows(r);
  showContextMenu(e.clientX, e.clientY);
}

// ---------- Subform overlay drag ----------
function onSfOverlayClick(e: MouseEvent, overlay: (typeof subformOverlays.value)[0]): void {
  e.preventDefault();
  e.stopPropagation();
  emit('selectSubformRegion', overlay.id);
}

function onSfOverlayContextmenu(e: MouseEvent, overlay: (typeof subformOverlays.value)[0]): void {
  e.preventDefault();
  e.stopPropagation();
  const region = state.subformRegions.find((r) => r.id === overlay.id);
  if (!region) return;
  emit('selectSubformRegion', region.id);
  // 按鼠标落到对应子表列（复用 pointToCell，含子表独立列宽）
  const canvasRect = canvasRef.value?.getBoundingClientRect();
  let sheetCol = state.active.c;
  if (canvasRect) {
    const hit = pointToCell(e.clientX - canvasRect.left, e.clientY - canvasRect.top);
    if (hit) sheetCol = hit.c;
  }
  sheetCol = Math.max(region.anchorCol, Math.min(region.anchorCol + region.spanCols - 1, sheetCol));
  const dataRow = region.anchorRow + (region.showHeaders ? 1 : 0);
  props.selection.selectCell(dataRow, sheetCol);
  showContextMenu(e.clientX, e.clientY, true, sheetCol, dataRow);
}

function onSfOverlayMousedown(e: MouseEvent, overlay: (typeof subformOverlays.value)[0]): void {
  if (e.button !== 0) return;
  e.preventDefault();
  e.stopPropagation();
  const region = state.subformRegions.find((r) => r.id === overlay.id);
  if (!region) return;
  sfDragging = {
    regionId: overlay.id,
    startX: e.clientX,
    startY: e.clientY,
    origLeft: overlay.left,
    origTop: overlay.top,
    spanRows: region.spanRows,
    spanCols: region.spanCols,
    moved: false,
  };
  sfDragOffset.value = { x: 0, y: 0 };
}

let resizeRaf = 0;
let lastResizeClientX = 0;
let lastResizeClientY = 0;

function applyResizeFrame(clientX: number, clientY: number): void {
  const job = resizing;
  if (!job) return;
  const rawDelta = job.type === 'row' ? clientY - job.start : clientX - job.start;
  const delta = job.invertDelta ? -rawDelta : rawDelta;
  const min = job.type === 'row' ? 20 : 30;

  if (job.type === 'col-row-local' && job.row != null && job.neighborCol != null) {
    const focus0 = job.originals[0] ?? min;
    const neighbor0 = job.originals[1] ?? min;
    const pairSum = focus0 + neighbor0;
    const nextFocus = focus0 + delta;
    setRowLocalColPair(job.row, job.targets[0]!, job.neighborCol, nextFocus, pairSum);
    return;
  }

  if (job.type === 'col-row-free' && job.row != null) {
    if (job.mergedRows?.length) {
      setMergedRowsVisualWidth(
        state,
        job.mergedRows,
        job.targets[0]!,
        job.targets[job.targets.length - 1]!,
        (job.mergedVisualWidth ?? 0) + delta,
      );
      return;
    }
    if (job.targets.length <= 1) {
      const col = job.targets[0]!;
      setRowLocalColWidth(job.row, col, (job.originals[0] ?? min) + delta);
      return;
    }
    return;
  }

  job.targets.forEach((idx, i) => {
    const newVal = Math.max(min, job.originals[i]! + delta);
    if (job.type === 'col') {
      const region = job.regionId
        ? (state.subformRegions.find((r) => r.id === job.regionId) ?? null)
        : null;
      setColWidthValue(idx, newVal, region);
    } else {
      setRowHeightValue(idx, newVal);
    }
  });
}

function beginResize(next: NonNullable<typeof resizing>, clientX: number, clientY: number): void {
  resizingFlag.value = true;
  lastResizeClientX = clientX;
  lastResizeClientY = clientY;
  resizing = next;
}

// ---------- Global mouse events ----------
function onDocMousemove(e: MouseEvent): void {
  if (headerReordering) {
    if (headerReordering.type === 'col') updateColReorderDest(e.clientX);
    else updateRowReorderDest(e.clientY);
    return;
  }
  if (sfDragging) {
    const dx = e.clientX - sfDragging.startX;
    const dy = e.clientY - sfDragging.startY;
    if (!sfDragging.moved && (Math.abs(dx) > DRAG_THRESHOLD || Math.abs(dy) > DRAG_THRESHOLD)) {
      sfDragging.moved = true;
    }
    if (sfDragging.moved) {
      sfDragOffset.value = { x: dx, y: dy };
    }
    return;
  }
  if (!resizing) return;
  // 每帧最多改一次尺寸；始终用最新指针坐标
  lastResizeClientX = e.clientX;
  lastResizeClientY = e.clientY;
  if (resizeRaf) return;
  resizeRaf = requestAnimationFrame(() => {
    resizeRaf = 0;
    applyResizeFrame(lastResizeClientX, lastResizeClientY);
  });
}

function onDocMouseup(_e: MouseEvent): void {
  if (headerReordering) {
    const job = headerReordering;
    headerReordering = null;
    headerReorderAxis.value = null;
    headerReorderInsertBefore.value = null;
    headerReorderMoved.value = false;
    if (job.moved) {
      props.history.pushHistory();
      const ok =
        job.type === 'col'
          ? props.sheet.moveCols(job.from, job.count, job.insertBefore)
          : props.sheet.moveRows(job.from, job.count, job.insertBefore);
      if (ok) {
        const insertAt =
          job.insertBefore > job.from ? job.insertBefore - job.count : job.insertBefore;
        if (job.type === 'col') {
          props.selection.selectColumns(insertAt, insertAt + job.count - 1);
        } else {
          props.selection.selectRows(insertAt, insertAt + job.count - 1);
        }
        props.onDataChange?.();
      } else {
        ElMessage.warning(
          job.type === 'col'
            ? '无法移动：选中列与合并单元格或子表区域交叉，请先取消合并或整段选中后再拖'
            : '无法移动：选中行与合并单元格或子表区域交叉，请先取消合并或整段选中后再拖',
        );
      }
    }
    headerDragging = null;
    dragSelecting = false;
    dragSelectPending = null;
    return;
  }
  if (sfDragging) {
    if (sfDragging.moved) {
      const rect = canvasRef.value?.getBoundingClientRect();
      if (rect) {
        const dropX = sfDragging.origLeft + sfDragOffset.value.x;
        const dropY = sfDragging.origTop + sfDragOffset.value.y;
        const target = pointToCell(Math.max(0, dropX), Math.max(0, dropY));
        if (target) {
          const maxRow = ROWS - sfDragging.spanRows;
          const maxCol = COLS - sfDragging.spanCols;
          const newRow = Math.max(0, Math.min(target.r, maxRow));
          const newCol = Math.max(0, Math.min(target.c, maxCol));
          emit('moveSubformRegion', sfDragging.regionId, newRow, newCol);
        }
      }
    } else {
      // 单击选中子表区域（未发生拖拽）
      emit('selectSubformRegion', sfDragging.regionId);
    }
    sfDragging = null;
    sfDragOffset.value = { x: 0, y: 0 };
    dragSelecting = false;
    dragSelectPending = null;
    return;
  }
  if (resizing) {
    if (resizeRaf) {
      cancelAnimationFrame(resizeRaf);
      resizeRaf = 0;
    }
    applyResizeFrame(lastResizeClientX, lastResizeClientY);
    const finished = resizing;
    syncRegionSizeMirrors();
    props.onDataChange?.();
    resizing = null;
    resizingFlag.value = false;
    // 用被拖动行的局部几何判断；不能拿全局 colWidths 或其它行的最后一列误报。
    // 缩窄后仍超红线也要提示（不只在变宽时）。
    if (finished.type === 'col-row-free' && finished.row != null) {
      const target = finished.targets[finished.targets.length - 1]!;
      warnIfOutsidePrintArea(
        finished.mergedRows ?? [finished.row],
        target,
        finished.regionId ?? null,
      );
    }
  }
  dragSelecting = false;
  dragSelectPending = null;
  headerDragging = null;
}

/** 清掉可能卡住的拖拽/框选/换列行/图片取景状态（丢 mouseup、Esc、失焦时） */
function clearTransientPointerState(): void {
  dragSelecting = false;
  dragSelectPending = null;
  headerDragging = null;
  endImagePan();
  if (headerReordering) {
    headerReordering = null;
    headerReorderAxis.value = null;
    headerReorderInsertBefore.value = null;
    headerReorderMoved.value = false;
  }
  if (sfDragging) {
    sfDragging = null;
    sfDragOffset.value = { x: 0, y: 0 };
  }
  if (resizing) {
    if (resizeRaf) {
      cancelAnimationFrame(resizeRaf);
      resizeRaf = 0;
    }
    resizing = null;
    resizingFlag.value = false;
  }
}

function onWindowBlur(): void {
  clearTransientPointerState();
  if (refBgDragging.value) onRefBgMouseUp();
}

function onDocMousedown(e: MouseEvent): void {
  if (ctxMenuVisible.value) {
    const ctxEl = document.querySelector('.sheet-context-menu');
    if (ctxEl && !ctxEl.contains(e.target as Node)) {
      hideContextMenu();
    }
  }
  // 点到画布外（如左侧字段）：立刻清掉卡住的取景/框选，避免侧栏一点就假死
  const wrap = (e.target as HTMLElement | null)?.closest?.('.sheet-grid-wrapper');
  if (!wrap && imagePan) {
    endImagePan();
  }
}

function syncScroll(): void {
  if (!viewportRef.value) return;
  if (columnHeaderRef.value) columnHeaderRef.value.scrollLeft = viewportRef.value.scrollLeft;
  if (rowHeaderRef.value) rowHeaderRef.value.scrollTop = viewportRef.value.scrollTop;
}

// ---------- Lifecycle ----------
onMounted(() => {
  document.addEventListener('mousemove', onDocMousemove);
  document.addEventListener('mouseup', onDocMouseup);
  document.addEventListener('mousedown', onDocMousedown, true);
  window.addEventListener('blur', onWindowBlur);
});

onUnmounted(() => {
  document.removeEventListener('mousemove', onDocMousemove);
  document.removeEventListener('mouseup', onDocMouseup);
  document.removeEventListener('mousedown', onDocMousedown, true);
  window.removeEventListener('blur', onWindowBlur);
  window.removeEventListener('mousemove', onRefBgMouseMove);
  window.removeEventListener('mouseup', onRefBgMouseUp);
  clearTransientPointerState();
});
</script>

<template>
  <div
    class="sheet-grid-wrapper"
    :class="{ 'sheet-grid-wrapper--ref-bg': !!state.referenceBackground?.dataUrl }"
  >
    <!-- 对照排版底图控制条：单独占一行，不挡格子 -->
    <div v-if="state.referenceBackground?.dataUrl" class="ref-bg-toolbar-row">
      <div
        class="ref-bg-toolbar"
        :class="{
          'ref-bg-toolbar--hidden': !state.referenceBackground.visible,
          'ref-bg-toolbar--place': refBgPlaceMode,
        }"
        :title="refBgPlaceMode ? '拖动调整位置，滚轮缩放' : '开启后可拖动底图位置'"
      >
        <span class="ref-bg-toolbar__label">对照底图</span>
        <button
          class="ref-bg-toolbar__btn"
          :class="{ 'ref-bg-toolbar__btn--active': state.referenceBackground.visible }"
          title="显示/隐藏底图"
          @click="toggleRefBgVisible"
        >
          <svg v-if="state.referenceBackground.visible" viewBox="0 0 24 24" width="14" height="14">
            <path
              d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"
              fill="currentColor"
            />
          </svg>
          <svg v-else viewBox="0 0 24 24" width="14" height="14">
            <path
              d="M12 7c2.76 0 5 2.24 5 5 0 .65-.13 1.26-.36 1.83l2.92 2.92c1.51-1.26 2.7-2.89 3.43-4.75-1.73-4.39-6-7.5-11-7.5-1.4 0-2.74.25-3.98.7l2.16 2.16C10.74 7.13 11.35 7 12 7zM2 4.27l2.28 2.28.46.46C3.08 8.3 1.78 10.02 1 12c1.73 4.39 6 7.5 11 7.5 1.55 0 3.03-.3 4.38-.84l.42.42L19.73 22 21 20.73 3.27 3 2 4.27zM7.53 9.8l1.55 1.55c-.05.21-.08.43-.08.65 0 1.66 1.34 3 3 3 .22 0 .44-.03.65-.08l1.55 1.55c-.67.33-1.41.53-2.2.53-2.76 0-5-2.24-5-5 0-.79.2-1.53.53-2.2z"
              fill="currentColor"
            />
          </svg>
        </button>
        <button
          class="ref-bg-toolbar__btn"
          :class="{ 'ref-bg-toolbar__btn--active': refBgPlaceMode }"
          :disabled="!state.referenceBackground.visible"
          :title="refBgPlaceMode ? '结束摆放' : '摆放：开启后拖动底图位置'"
          @click="toggleRefBgPlaceMode"
        >
          <svg viewBox="0 0 24 24" width="14" height="14">
            <path
              d="M10 9h4V6h3l-5-5-5 5h3v3zm-1 1H6V7l-5 5 5 5v-3h3v-4zm14 2l-5-5v3h-3v4h3v3l5-5zm-9 3h-4v3H7l5 5 5-5h-3v-3z"
              fill="currentColor"
            />
          </svg>
          <span class="ref-bg-toolbar__btn-text">{{ refBgPlaceMode ? '完成' : '摆放' }}</span>
        </button>
        <div class="ref-bg-toolbar__divider" />
        <div class="ref-bg-toolbar__slider">
          <span>透明</span>
          <input
            type="range"
            min="5"
            max="100"
            step="5"
            :value="state.referenceBackground.opacity"
            @input="updateRefBg({ opacity: Number(($event.target as HTMLInputElement).value) })"
          />
          <small>{{ state.referenceBackground.opacity }}%</small>
        </div>
        <div class="ref-bg-toolbar__divider" />
        <div class="ref-bg-toolbar__scale">
          <button class="ref-bg-toolbar__btn" title="缩小" @click="nudgeRefBgScale(-0.1)">−</button>
          <div class="ref-bg-toolbar__slider">
            <span>缩放</span>
            <input
              type="range"
              min="0.1"
              max="5"
              step="0.05"
              :value="state.referenceBackground.scale ?? 1"
              @input="updateRefBg({ scale: Number(($event.target as HTMLInputElement).value) })"
            />
            <small>{{ Math.round((state.referenceBackground.scale ?? 1) * 100) }}%</small>
          </div>
          <button class="ref-bg-toolbar__btn" title="放大" @click="nudgeRefBgScale(0.1)">+</button>
        </div>
        <div class="ref-bg-toolbar__divider" />
        <select
          class="ref-bg-toolbar__select"
          :value="state.referenceBackground.fit"
          @change="
            updateRefBg({
              fit: ($event.target as HTMLSelectElement).value as 'contain' | 'cover' | 'fill',
            })
          "
        >
          <option value="contain">完整显示</option>
          <option value="cover">铺满裁切</option>
          <option value="fill">拉伸填满</option>
        </select>
        <button class="ref-bg-toolbar__btn" title="重置位置与缩放" @click="resetRefBgTransform">
          <svg viewBox="0 0 24 24" width="14" height="14">
            <path
              d="M12 5V1L7 6l5 5V7c3.31 0 6 2.69 6 6s-2.69 6-6 6-6-2.69-6-6H4c0 4.42 3.58 8 8 8s8-3.58 8-8-3.58-8-8-8z"
              fill="currentColor"
            />
          </svg>
        </button>
        <div class="ref-bg-toolbar__divider" />
        <button
          class="ref-bg-toolbar__btn ref-bg-toolbar__btn--danger"
          title="删除底图"
          @click="removeRefBg"
        >
          <svg viewBox="0 0 24 24" width="14" height="14">
            <path
              d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"
              fill="currentColor"
            />
          </svg>
        </button>
      </div>
    </div>

    <!-- Corner -->
    <div class="sheet-corner" @click="selection.selectAll()" />

    <!-- Column Headers -->
    <div ref="columnHeaderRef" class="sheet-col-headers">
      <div class="sheet-col-headers__track" :style="{ width: `${headerTrackWidth()}px` }">
        <div
          v-for="c in COLS"
          :key="c - 1"
          class="col-header"
          :class="{
            active: c - 1 >= normalizedSelection().c1 && c - 1 <= normalizedSelection().c2,
            'col-header--full': isFullColumnSelected(c - 1),
            'col-header--reorder': headerReorderAxis === 'col' && isFullColumnSelected(c - 1),
          }"
          :style="{ left: `${headerXOf(c - 1)}px`, width: `${headerColWidth(c - 1)}px` }"
          :title="
            isFullColumnSelected(c - 1)
              ? '主表列：拖动可继续多选，Alt+拖动可换列，边缘调宽；独立子表列宽不受影响'
              : '点击选中主表整列，拖动可多选；独立子表列宽不受影响'
          "
          @mousedown="onColHeaderMousedown($event, c - 1)"
          @mouseover="onColHeaderMouseover($event, c - 1)"
          @contextmenu="onColHeaderContextmenu($event, c - 1)"
          @dblclick="onColHeaderDblclick(c - 1)"
        >
          {{ colName(c - 1) }}
          <span class="resize-handle-col" />
        </div>
        <div class="col-header-paper-mark" :style="{ left: `${paperGuides.width}px` }" />
      </div>
    </div>

    <!-- Row Headers -->
    <div ref="rowHeaderRef" class="sheet-row-headers">
      <div class="sheet-row-headers__track" :style="{ height: `${totalHeight()}px` }">
        <div
          v-for="r in ROWS"
          :key="r - 1"
          class="row-header"
          :class="{
            active: r - 1 >= normalizedSelection().r1 && r - 1 <= normalizedSelection().r2,
            'row-header--full': isFullRowSelected(r - 1),
            'row-header--reorder': headerReorderAxis === 'row' && isFullRowSelected(r - 1),
            'repeat-row': state.repeatRows?.includes(r - 1),
            'subform-row': !!subformRegionForRow(r - 1),
          }"
          :style="{ top: `${yOf(r - 1)}px`, height: `${state.rowHeights[r - 1]}px` }"
          :title="
            isFullRowSelected(r - 1)
              ? '拖动可继续多选行；按住 Alt 再拖可移动整行；边缘拖动调高'
              : '点击选中整行，拖动可多选'
          "
          @mousedown="onRowHeaderMousedown($event, r - 1)"
          @mouseover="onRowHeaderMouseover($event, r - 1)"
          @contextmenu="onRowHeaderContextmenu($event, r - 1)"
        >
          <svg v-if="state.repeatRows?.includes(r - 1)" viewBox="0 0 12 12" class="repeat-icon">
            <path d="M2 3h8v1H2V3zm0 5h8v1H2V8zm0 2.5h8v1H2v-1z" fill="currentColor" />
            <path d="M6 0l3 2.5H3L6 0z" fill="currentColor" />
          </svg>
          {{ r }}
          <span class="resize-handle-row" />
        </div>
        <div class="row-header-paper-mark" :style="{ top: `${paperGuides.height}px` }" />
      </div>
    </div>

    <!-- Grid Viewport -->
    <div
      ref="viewportRef"
      class="sheet-viewport"
      :class="{ 'sheet-viewport--ref-place': refBgPlaceMode }"
      tabindex="0"
      @scroll="syncScroll"
      @keydown="onGridKeydown"
      @dragenter="onCanvasDragover"
      @dragover="onCanvasDragover"
      @drop="onCanvasDrop"
    >
      <div
        ref="canvasRef"
        class="sheet-canvas"
        :class="{ 'sheet-canvas--ref-place': refBgPlaceMode }"
        :style="{ width: `${totalWidth()}px`, height: `${totalHeight()}px` }"
      >
        <!-- 仅编辑器对照用的底图，不会进入打印预览或 PDF -->
        <img
          v-if="state.referenceBackground?.dataUrl && state.referenceBackground.visible"
          class="reference-background-layer"
          :class="{
            'reference-background-layer--dragging': refBgDragging,
            'reference-background-layer--place': refBgPlaceMode,
          }"
          :src="state.referenceBackground.dataUrl"
          alt=""
          draggable="false"
          :style="{
            width: `${paperGuides.width * (state.referenceBackground.scale ?? 1)}px`,
            height: `${paperGuides.height * (state.referenceBackground.scale ?? 1)}px`,
            opacity: (state.referenceBackground.opacity ?? 35) / 100,
            objectFit: state.referenceBackground.fit ?? 'contain',
            transform: `translate(${state.referenceBackground.offsetX ?? 0}px, ${state.referenceBackground.offsetY ?? 0}px)`,
          }"
          @mousedown="onRefBgMouseDown"
          @wheel="onRefBgWheel"
        />

        <!-- Background grid lines：合并单元格内部不画分隔线 -->
        <div
          v-for="seg in gridLineVSegments"
          :key="seg.key"
          class="grid-line grid-line--v"
          :style="{ left: `${seg.left}px`, top: `${seg.top}px`, height: `${seg.height}px` }"
        />
        <div
          v-for="seg in gridLineHSegments"
          :key="seg.key"
          class="grid-line grid-line--h"
          :style="{ top: `${seg.top}px`, left: `${seg.left}px`, width: `${seg.width}px` }"
        />

        <!--
          A child region is an opaque table surface above the worksheet grid.
          Keep this mask between grid lines and cells so child cell text/borders
          stay interactive while no underlying main-grid line can show through.
        -->
        <div
          v-for="(overlay, oi) in subformOverlays"
          :key="`sf-grid-mask-${oi}`"
          class="subform-grid-mask"
          :style="{
            left: `${overlay.left}px`,
            top: `${overlay.top}px`,
            width: `${overlay.width}px`,
            height: `${overlay.height}px`,
          }"
        />

        <div v-for="r in ROWS" :key="`row-${r - 1}`" class="sheet-row-batch">
          <div
            v-for="c in COLS"
            :key="cellMountKey(r - 1, c - 1)"
            class="cell"
            :class="{
              placeholder: cellAt(r - 1, c - 1) && isPlaceholder(cellAt(r - 1, c - 1)!),
              'image-field': cellAt(r - 1, c - 1) && isImageField(cellAt(r - 1, c - 1)!),
              'static-image': cellAt(r - 1, c - 1) && isStaticImageCell(cellAt(r - 1, c - 1)!),
              'field-missing': isUnmatchedCell(r - 1, c - 1),
              'cell--multiline': cellHasLineBreak(r - 1, c - 1),
            }"
            :style="cellAt(r - 1, c - 1) ? cellStyle(cellAt(r - 1, c - 1)!, r - 1, c - 1) : {}"
            :data-r="r - 1"
            :data-c="c - 1"
            @mousedown="onCellMousedown($event, r - 1, c - 1)"
            @mouseover="onCellMouseover($event, r - 1, c - 1)"
            @dblclick="onCellDblclick($event, r - 1, c - 1)"
            @contextmenu="onCellContextmenu($event, r - 1, c - 1)"
          >
            <template v-if="cellAt(r - 1, c - 1) && showsFillImage(cellAt(r - 1, c - 1)!)">
              <img
                class="static-image-cell"
                :src="staticImageSrc(cellAt(r - 1, c - 1)!)"
                :style="{
                  objectFit: imageObjectFit(cellAt(r - 1, c - 1)!),
                  objectPosition: imageObjectPosition(cellAt(r - 1, c - 1)!),
                }"
                alt=""
                draggable="false"
                @pointerdown="onFillImagePointerDown($event, r - 1, c - 1)"
              />
            </template>
            <template v-else-if="cellAt(r - 1, c - 1) && isImageField(cellAt(r - 1, c - 1)!)">
              {{ cellContentText(cellAt(r - 1, c - 1)) }}
            </template>
            <template v-else-if="cellAt(r - 1, c - 1) && isQrCodeCell(cellAt(r - 1, c - 1)!)">
              <div
                v-if="isFieldCodeQrCell(cellAt(r - 1, c - 1)!) && fieldQrGuideSrc"
                class="field-qr-guide"
                :title="cellContentText(cellAt(r - 1, c - 1))"
              >
                <img class="field-qr-guide__img" :src="fieldQrGuideSrc" alt="" draggable="false" />
                <span class="field-qr-guide__hint">
                  {{ cellContentText(cellAt(r - 1, c - 1)) }}
                </span>
              </div>
              <div
                v-else-if="
                  isEntryQrCell(cellAt(r - 1, c - 1)!) && entryQrSrcForCell(cellAt(r - 1, c - 1)!)
                "
                class="field-qr-guide"
                :title="cellContentText(cellAt(r - 1, c - 1))"
              >
                <img
                  class="field-qr-guide__img"
                  :src="entryQrSrcForCell(cellAt(r - 1, c - 1)!)"
                  alt=""
                  draggable="false"
                />
                <span class="field-qr-guide__hint">
                  {{ cellContentText(cellAt(r - 1, c - 1)) }}
                </span>
              </div>
              <template v-else>{{ cellContentText(cellAt(r - 1, c - 1)) }}</template>
            </template>
            <template v-else>{{ cellContentText(cellAt(r - 1, c - 1)) }}</template>
          </div>
        </div>

        <!-- Subform region overlays -->
        <div
          v-for="(overlay, oi) in subformOverlays"
          :key="`sf-${oi}`"
          class="subform-overlay"
          :class="{
            'subform-overlay--active': props.activeSubformRegionId === overlay.id,
            'subform-overlay--dragging': sfDragging?.regionId === overlay.id,
          }"
          :style="{
            left: `${overlay.left + (sfDragging?.regionId === overlay.id ? sfDragOffset.x : 0)}px`,
            top: `${overlay.top + (sfDragging?.regionId === overlay.id ? sfDragOffset.y : 0)}px`,
            width: `${overlay.width}px`,
            height: `${overlay.height}px`,
          }"
        >
          <span
            class="subform-overlay-label"
            :title="
              mainColumnSelectionActive && overlay.independentWidths
                ? '此处为独立列宽的子表；主表列头调宽不改变子表内部列宽'
                : '点击选中子表，拖动标签移动子表'
            "
            @mousedown="onSfOverlayMousedown($event, overlay)"
            @click="onSfOverlayClick($event, overlay)"
            @contextmenu="onSfOverlayContextmenu($event, overlay)"
          >
            {{ overlay.label }}
            <template v-if="mainColumnSelectionActive && overlay.independentWidths">
              · 独立列宽
            </template>
          </span>
        </div>

        <!-- 子表列边界拖柄（整表内各列左右滑动调宽） -->
        <div
          v-for="(handle, hi) in subformColResizeHandles"
          :key="`sf-col-${handle.regionId}-${hi}`"
          class="subform-col-resize-handle"
          :style="{
            left: `${handle.left}px`,
            top: `${handle.top}px`,
            height: `${handle.height}px`,
          }"
          title="拖动右移后续子表列；按住 Alt 从右邻列腾挪"
          @mousedown="onSubformColResizeMousedown($event, handle)"
        />

        <!-- Watermark preview -->
        <div
          v-if="state.printOptions.watermarkEnabled && state.printOptions.watermarkText"
          class="editor-watermark-layer"
          :style="{
            width: `${paperGuides.width}px`,
            height: `${paperGuides.height}px`,
            backgroundImage: watermarkBg,
          }"
        />

        <!-- Selection overlay -->
        <div
          v-for="(rect, index) in selectionRects"
          :key="`selection-${index}`"
          class="selection-box"
          :style="{
            left: `${rect.left}px`,
            top: `${rect.top}px`,
            width: `${rect.width}px`,
            height: `${rect.height}px`,
          }"
        />

        <!-- Active cell highlight + 左右拖边调列宽 -->
        <div
          v-if="showActiveBox"
          class="active-box"
          :style="{
            left: `${activeRect.left}px`,
            top: `${activeRect.top}px`,
            width: `${activeRect.width}px`,
            height: `${activeRect.height}px`,
          }"
        >
          <span
            class="cell-resize-handle cell-resize-handle--w"
            title="拖动左边缘从邻格腾挪宽度；整体右移请拖右边缘"
            @mousedown="onCellEdgeResizeMousedown($event, 'w')"
          />
          <span
            class="cell-resize-handle cell-resize-handle--e"
            title="拖动右边缘右移后续格（子表列同步调整）；按住 Alt 从邻格腾挪"
            @mousedown="onCellEdgeResizeMousedown($event, 'e')"
          />
        </div>

        <!-- Paper boundary guides（仅指引；红线外网格仍绘制，预览才裁） -->
        <div
          class="paper-guide paper-guide--v"
          :style="{ left: `${paperGuides.width}px`, height: `${totalHeight()}px` }"
        />
        <div
          class="paper-guide paper-guide--h"
          :style="{ top: `${paperGuides.height}px`, width: `${totalWidth()}px` }"
        />
        <div class="paper-guide-label" :style="{ left: `${paperGuides.width + 4}px`, top: '2px' }">
          {{ state.paper.type }} {{ state.paper.orientation === 'portrait' ? '纵向' : '横向' }}
        </div>

        <div
          v-if="headerReorderGuideStyle"
          class="header-reorder-guide"
          :class="
            headerReorderAxis === 'col' ? 'header-reorder-guide--col' : 'header-reorder-guide--row'
          "
          :style="headerReorderGuideStyle"
        />
      </div>
    </div>

    <!-- Context Menu -->
    <Teleport to="body">
      <div
        v-if="ctxMenuVisible"
        class="sheet-context-menu"
        :style="{ left: `${ctxMenuPos.x}px`, top: `${ctxMenuPos.y}px` }"
      >
        <template v-for="item in ctxMenuItems" :key="item.key">
          <div v-if="item.divided" class="ctx-menu-divider" />
          <div v-else-if="item.children?.length" class="ctx-menu-item ctx-menu-item--has-sub">
            <span>{{ item.label }}</span>
            <span class="ctx-menu-chevron">›</span>
            <div class="ctx-menu-sub">
              <template v-for="child in item.children" :key="child.key">
                <div v-if="child.divided" class="ctx-menu-divider" />
                <div v-else class="ctx-menu-item" @click="onCtxMenuAction(child.key)">
                  {{ child.label }}
                </div>
              </template>
            </div>
          </div>
          <div v-else class="ctx-menu-item" @click="onCtxMenuAction(item.key)">
            {{ item.label }}
          </div>
        </template>
      </div>
    </Teleport>
  </div>
</template>

<style scoped lang="scss">
.sheet-grid-wrapper {
  display: grid;
  grid-template-columns: 40px 1fr;
  grid-template-rows: 24px 1fr;
  flex: 1;
  min-height: 0;
  overflow: hidden;
  border: 1px solid #e5e7eb;
  border-radius: 6px;
  background: #fff;
}

.sheet-grid-wrapper--ref-bg {
  grid-template-rows: 36px 24px 1fr;
}

.ref-bg-toolbar-row {
  grid-row: 1;
  grid-column: 1 / -1;
  display: flex;
  align-items: center;
  padding: 0 8px;
  background: #1f2937;
  border-bottom: 1px solid #111827;
  min-width: 0;
  z-index: 6;
}

.sheet-corner {
  grid-row: 1;
  grid-column: 1;
  background: #f8fafc;
  border-right: 1px solid #e5e7eb;
  border-bottom: 1px solid #e5e7eb;
  cursor: pointer;
}

.sheet-grid-wrapper--ref-bg .sheet-corner {
  grid-row: 2;
}

.sheet-col-headers {
  grid-row: 1;
  grid-column: 2;
  overflow: hidden;
  background: #f8fafc;
  border-bottom: 1px solid #e5e7eb;
  position: relative;
}

.sheet-grid-wrapper--ref-bg .sheet-col-headers {
  grid-row: 2;
}

.sheet-col-headers__track {
  position: relative;
  height: 100%;
}

.col-header {
  position: absolute;
  top: 0;
  height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  color: #6b7280;
  border-right: 1px solid #e5e7eb;
  user-select: none;
  cursor: pointer;

  &:hover {
    background: #eef2ff;
  }

  &.active {
    background: #dbeafe;
    color: #2563eb;
    font-weight: 600;
  }

  &.col-header--full {
    background: #bfdbfe;
    color: #1d4ed8;
    font-weight: 700;
    box-shadow: inset 0 -2px 0 #2563eb;
  }

  &.col-header--reorder {
    cursor: grab;
  }
}

.resize-handle-col {
  position: absolute;
  right: -2px;
  top: 0;
  width: 5px;
  height: 100%;
  cursor: col-resize;
  z-index: 2;
}

.sheet-row-headers {
  grid-row: 2;
  grid-column: 1;
  overflow: hidden;
  background: #f8fafc;
  border-right: 1px solid #e5e7eb;
  position: relative;
}

.sheet-grid-wrapper--ref-bg .sheet-row-headers {
  grid-row: 3;
}

.sheet-row-headers__track {
  position: relative;
  width: 100%;
}

.row-header {
  position: absolute;
  left: 0;
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  color: #6b7280;
  border-bottom: 1px solid #e5e7eb;
  user-select: none;
  cursor: pointer;

  &:hover {
    background: #eef2ff;
  }

  &.active {
    background: #dbeafe;
    color: #2563eb;
    font-weight: 600;
  }

  &.row-header--full {
    background: #bfdbfe;
    color: #1d4ed8;
    font-weight: 700;
    box-shadow: inset -2px 0 0 #2563eb;
  }

  &.row-header--reorder {
    cursor: grab;
  }

  &.repeat-row {
    background: #fef3c7;
    border-left: 3px solid #f59e0b;
  }

  &.subform-row {
    background: #eff6ff;
    border-left: 3px solid #3b82f6;
  }
}

.repeat-icon {
  width: 10px;
  height: 10px;
  position: absolute;
  top: 1px;
  left: 1px;
  color: var(--el-color-warning);
}

.resize-handle-row {
  position: absolute;
  bottom: -2px;
  left: 0;
  width: 100%;
  height: 5px;
  cursor: row-resize;
  z-index: 2;
}

.sheet-viewport {
  grid-row: 2;
  grid-column: 2;
  overflow: auto;
  position: relative;
  outline: none;
  scrollbar-width: thin;
}

.sheet-grid-wrapper--ref-bg .sheet-viewport {
  grid-row: 3;
}

.sheet-canvas {
  position: relative;
}

.grid-line {
  position: absolute;
  pointer-events: none;
  z-index: 0;
}

.grid-line--v {
  top: 0;
  width: 0;
  border-left: 1px solid #e5e7eb;
}

.grid-line--h {
  left: 0;
  height: 0;
  border-top: 1px solid #e5e7eb;
}

.subform-grid-mask {
  position: absolute;
  z-index: 0;
  box-sizing: border-box;
  background: #fff;
  pointer-events: none;
}

.cell {
  position: absolute;
  box-sizing: border-box;
  padding: 2px 4px;
  font-size: 12px;
  font-family: 'Microsoft YaHei', sans-serif;
  line-height: 1.4;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
  cursor: cell;
  align-content: center;

  &.placeholder {
    color: #2563eb;
    font-weight: 500;
    /* 不再默认浅蓝底：无填充时保持透明，由用户自行设色 */
  }

  &.field-missing {
    color: #9a3412 !important;
    background: #ffedd5 !important;
    box-shadow: inset 0 0 0 1px #f97316;
    font-weight: 600;
  }

  &.cell--multiline {
    white-space: pre-line;
    text-overflow: clip;
  }

  &.editing {
    outline: 2px solid #3b82f6;
    z-index: 20;
    /* 勿用 visible：换行撑高会触发视口滚动，双击首行尤甚 */
    overflow: hidden;
    white-space: pre-wrap;
    word-break: break-all;
    background: #fff;
  }
}

.selection-box {
  position: absolute;
  pointer-events: none;
  border: 2px solid #3b82f6;
  background: rgba(59, 130, 246, 0.08);
  z-index: 15;
}

.active-box {
  position: absolute;
  pointer-events: none;
  border: 2px solid #3b82f6;
  z-index: 16;
}

.cell-resize-handle {
  position: absolute;
  top: 0;
  width: 6px;
  height: 100%;
  pointer-events: auto;
  cursor: col-resize;
  z-index: 17;

  &::after {
    content: '';
    position: absolute;
    top: 50%;
    left: 50%;
    transform: translate(-50%, -50%);
    width: 3px;
    height: 18px;
    border-radius: 2px;
    background: #3b82f6;
    opacity: 0;
    transition: opacity 0.12s;
  }

  &:hover::after,
  .active-box:hover &::after {
    opacity: 0.9;
  }
}

.cell-resize-handle--w {
  left: -3px;
}

.cell-resize-handle--e {
  right: -3px;
}

.col-header-paper-mark {
  position: absolute;
  top: 0;
  width: 0;
  height: 100%;
  border-left: 2px dashed #f56c6c;
  pointer-events: none;
  z-index: 2;
}

.row-header-paper-mark {
  position: absolute;
  left: 0;
  height: 0;
  width: 100%;
  border-top: 2px dashed #f56c6c;
  pointer-events: none;
  z-index: 2;
}

.paper-guide {
  position: absolute;
  pointer-events: none;
  z-index: 4;
}

.paper-guide--v {
  top: 0;
  width: 0;
  border-left: 2px dashed #f56c6c;
}

.paper-guide--h {
  left: 0;
  height: 0;
  border-top: 2px dashed #f56c6c;
}

.paper-guide-label {
  position: absolute;
  pointer-events: none;
  z-index: 4;
  color: #f56c6c;
  font-size: 11px;
  white-space: nowrap;
  font-weight: 500;
  background: rgba(255, 255, 255, 0.85);
  padding: 1px 4px;
  border-radius: 2px;
}

.header-reorder-guide {
  position: absolute;
  z-index: 12;
  background: #2563eb;
  pointer-events: none;
  box-shadow: 0 0 0 1px rgba(37, 99, 235, 0.35);
}

.header-reorder-guide--col {
  width: 2px !important;
}

.header-reorder-guide--row {
  height: 2px !important;
}

.image-field {
  color: var(--el-color-primary);
}

.static-image-cell {
  display: block;
  width: 100%;
  height: 100%;
  margin: 0;
  object-fit: cover;
  object-position: center;
  cursor: grab;
  user-select: none;
  touch-action: none;
}

.static-image-cell:active {
  cursor: grabbing;
}

.cell.static-image {
  padding: 0;
  line-height: 0;
}

.field-qr-guide {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  width: 100%;
  height: 100%;
  padding: 2px;
  box-sizing: border-box;
  overflow: hidden;
}

.field-qr-guide__img {
  display: block;
  width: min(100%, 72px);
  height: auto;
  max-height: calc(100% - 14px);
  object-fit: contain;
  pointer-events: none;
  user-select: none;
}

.field-qr-guide__hint {
  max-width: 100%;
  overflow: hidden;
  color: #d48806;
  font-size: 10px;
  line-height: 12px;
  text-align: center;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.subform-overlay {
  position: absolute;
  z-index: 4;
  pointer-events: none;
  /* 选中态指引线：细虚线，避免被当成打印粗框 */
  border: 1px dashed #3b82f6;
  background: rgba(59, 130, 246, 0.04);
  box-sizing: border-box;
  transition: box-shadow 0.15s;

  &:hover {
    border-color: #2563eb;
    box-shadow: 0 0 0 1px rgba(59, 130, 246, 0.15);
  }

  &--active {
    border: 1px solid #409eff !important;
    background: rgba(64, 158, 255, 0.04);
  }

  &--dragging {
    opacity: 0.75;
    z-index: 20;
    box-shadow: 0 4px 16px rgba(37, 99, 235, 0.2);
    border-style: solid;
  }
}

.subform-overlay-label {
  position: absolute;
  top: -18px;
  left: 0;
  font-size: 11px;
  color: #fff;
  background: #3b82f6;
  padding: 1px 8px;
  border-radius: 3px 3px 0 0;
  white-space: nowrap;
  line-height: 16px;
  cursor: move;
  user-select: none;
  pointer-events: auto;
}

.subform-col-resize-handle {
  position: absolute;
  z-index: 6;
  width: 6px;
  cursor: col-resize;
  pointer-events: auto;

  &::after {
    content: '';
    position: absolute;
    inset: 0 -2px;
  }

  &:hover {
    background: rgba(64, 158, 255, 0.25);
  }
}

.editor-watermark-layer {
  position: absolute;
  top: 0;
  left: 0;
  z-index: 3;
  pointer-events: none;
  overflow: hidden;
  background-repeat: repeat;
}

.sheet-row-batch {
  display: contents;
}

.reference-background-layer {
  position: absolute;
  top: 0;
  left: 0;
  z-index: 0;
  display: block;
  pointer-events: none;
  user-select: none;
  cursor: default;
  transition:
    opacity 0.15s,
    box-shadow 0.15s;
}

.reference-background-layer--place {
  z-index: 8;
  pointer-events: auto;
  cursor: move;
  box-shadow:
    0 0 0 2px var(--el-color-primary),
    0 0 0 6px rgba(47, 107, 255, 0.2);
}

.reference-background-layer--dragging {
  opacity: 0.55 !important;
  cursor: grabbing;
}

.sheet-canvas--ref-place {
  .cell,
  .grid-line,
  .selection-box,
  .active-box,
  .subform-overlay {
    pointer-events: none !important;
  }
}

/* 参考底图控制条：表格上方独立一行，不遮挡格子 */
.ref-bg-toolbar {
  display: flex;
  align-items: center;
  flex-wrap: nowrap;
  gap: 6px;
  width: 100%;
  min-width: 0;
  overflow-x: auto;
  color: #e0e0e0;
  font-size: 11px;
  user-select: none;
  scrollbar-width: thin;

  &--hidden {
    opacity: 0.55;
  }

  &--place {
    .ref-bg-toolbar__label {
      color: #93c5fd;
    }
  }
}

.ref-bg-toolbar__label {
  flex-shrink: 0;
  font-size: 11px;
  font-weight: 600;
  color: #d1d5db;
  margin-right: 2px;
}

.ref-bg-toolbar__btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 3px;
  min-width: 26px;
  height: 26px;
  border: none;
  background: transparent;
  color: #ccc;
  border-radius: 4px;
  cursor: pointer;
  transition: all 0.15s;
  padding: 0 6px;
  font-size: 14px;
  line-height: 1;
  flex-shrink: 0;

  &:hover:not(:disabled) {
    background: rgba(255, 255, 255, 0.15);
    color: #fff;
  }

  &:disabled {
    opacity: 0.35;
    cursor: not-allowed;
  }

  &--active {
    background: rgba(47, 107, 255, 0.35);
    color: #fff;
  }
}

.ref-bg-toolbar__btn-text {
  font-size: 11px;
  font-weight: 600;
}

.ref-bg-toolbar__btn--danger:hover:not(:disabled) {
  background: rgba(239, 68, 68, 0.25);
  color: #f87171;
}

.ref-bg-toolbar__divider {
  width: 1px;
  height: 18px;
  background: rgba(255, 255, 255, 0.15);
  flex-shrink: 0;
}

.ref-bg-toolbar__scale {
  display: flex;
  align-items: center;
  gap: 2px;
  flex-shrink: 0;
}

.ref-bg-toolbar__slider {
  display: flex;
  align-items: center;
  gap: 4px;
  flex-shrink: 0;

  span {
    color: #aaa;
    font-size: 10px;
  }

  input[type='range'] {
    width: 64px;
    height: 4px;
    -webkit-appearance: none;
    appearance: none;
    background: rgba(255, 255, 255, 0.2);
    border-radius: 2px;
    outline: none;
    cursor: pointer;

    &::-webkit-slider-thumb {
      -webkit-appearance: none;
      appearance: none;
      width: 12px;
      height: 12px;
      border-radius: 50%;
      background: #fff;
      cursor: pointer;
    }

    &::-moz-range-thumb {
      width: 12px;
      height: 12px;
      border: none;
      border-radius: 50%;
      background: #fff;
      cursor: pointer;
    }
  }

  small {
    min-width: 34px;
    text-align: right;
    color: #ccc;
    font-size: 10px;
  }
}

.ref-bg-toolbar__select {
  background: rgba(255, 255, 255, 0.1);
  color: #ddd;
  border: 1px solid rgba(255, 255, 255, 0.15);
  border-radius: 4px;
  padding: 3px 6px;
  font-size: 11px;
  cursor: pointer;
  outline: none;
  flex-shrink: 0;

  option {
    background: #333;
    color: #fff;
  }
}

/* Context Menu */
.sheet-context-menu {
  position: fixed;
  z-index: 9999;
  min-width: 160px;
  background: #fff;
  border: 1px solid #e5e7eb;
  border-radius: 6px;
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.08);
  padding: 4px 0;
  font-size: 13px;
}

.ctx-menu-item {
  padding: 6px 16px;
  cursor: pointer;
  color: #374151;
  transition: background 0.1s;
  position: relative;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;

  &:hover {
    background: #eff6ff;
    color: #2563eb;
  }

  &--has-sub:hover .ctx-menu-sub {
    display: block;
  }
}

.ctx-menu-chevron {
  color: #9ca3af;
  font-size: 14px;
  line-height: 1;
}

.ctx-menu-sub {
  display: none;
  position: absolute;
  left: 100%;
  top: -4px;
  min-width: 180px;
  background: #fff;
  border: 1px solid #e5e7eb;
  border-radius: 6px;
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.08);
  padding: 4px 0;
  z-index: 10000;
}

.ctx-menu-divider {
  height: 1px;
  background: #e5e7eb;
  margin: 4px 8px;
}
</style>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import { ArrowLeft, Brush, ChatDotSquare, FolderOpened, MagicStick } from '@element-plus/icons-vue';
import { useAuthStore } from '@/store/modules/auth';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import Jdy2DesktopOnly from '@/components/jdy2-ui/jdy2-desktop-only.vue'; // jdy2-audit: Z-174 import
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { getPrintTemplate } from '@/views/form-print/service/print-template';
import { isDashScopeConfigured } from '@/views/form-print/service/ai-dashscope';
import {
  isExplicitMockRequested,
  isRemotePrintPreferred,
  mockFallbackForced,
  shouldUseMock,
} from '@/views/form-print/service/config';
import { messageLocalTemplateStorage } from '@/views/form-print/service/user-facing-messages';
import { type QrConfigListItem, listQrConfigs } from '@/views/form-print/service/qr-studio-print';
import type { FormInstanceData } from '@/views/form-print/types/instance';
import {
  type PreviewDemoTier,
  buildFormDemoInstance,
} from '@/views/form-print/service/preview-demo-instance';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { hasInstancePayload } from './utils/print-instance-lookup';
import { isImageFieldCell, isStaticImageCell } from './utils/sheet-cell-display';
import {
  repairCellFieldBindings,
  syncTemplateLabelsFromSchema,
} from './utils/resolve-placeholder-binding';
import { useSheetState } from './composables/use-sheet-state';
import { useSheetHistory } from './composables/use-sheet-history';
import { useSheetSelection } from './composables/use-sheet-selection';
import { useSheetPersist } from './composables/use-sheet-persist';
import type {
  Cell,
  CellStyle,
  PageHeaderFooter,
  PaperSettings,
  PrintOptions,
  ReferenceBackground,
  SubformRegionV2,
  TemplateData,
} from './types';
import { SHEET_DEFAULTS, makeSubformRegionId } from './types';
import FieldSidebar from './components/field-sidebar.vue';
import SheetToolbar from './components/sheet-toolbar.vue';
import SheetGrid from './components/sheet-grid.vue';
import TemplateListDialog from './components/template-list-dialog.vue';
import PresetLibraryDialog from './components/preset-library-dialog.vue';
import AddMissingFieldsDialog from './components/add-missing-fields-dialog.vue';
import PrintPreviewDialog from './components/print-preview-dialog.vue';
import HeaderFooterDialog from './components/header-footer-dialog.vue';
import AiLayoutConfigDialog from './components/ai-layout-config-dialog.vue';
import AiLayoutStreamDialog from './components/ai-layout-stream-dialog.vue';
import AiRequirementChatDialog from './components/ai-requirement-chat-dialog.vue';
import { type BoundFieldRef, analyzeFieldMismatch } from './utils/field-mismatch';
import { STYLE_PRESET_LIST, type StylePresetId, buildPresetStyles } from './utils/style-presets';
import { useSubformRegion } from './composables/use-subform-region';
import { usePrintTemplateAi } from './composables/use-print-template-ai';
import {
  clearSubformFromMainGrid,
  findSubformRegionAt as findSubformRegionAtCore,
} from './utils/subform-region-core';

defineOptions({ name: 'PrintTemplateEditor' });

const props = defineProps<{
  systemId?: number;
  columnId?: number;
  fields: PersistedFieldSchema[];
  formTitle?: string;
  /**
   * 仅批量打印等入口传入单份真实实例。
   * 配置页优先用 previewInstances（近期几条）。
   */
  instanceData?: FormInstanceData | null;
  /** 配置页预览：近期真实单据（通常 1～3 条） */
  previewInstances?: FormInstanceData[] | null;
  /** 当前栏目是否已有可写的表单定义；无定义时禁用「补齐字段」 */
  hasFormDefinition?: boolean;
}>();

const emit = defineEmits<{
  back: [];
  /** 表单定义字段已变更，父页应重新拉取 */
  reloadFields: [];
}>();

const sheet = useSheetState(props.systemId, props.columnId);
const history = useSheetHistory(sheet);
const persist = useSheetPersist(sheet, props.systemId, props.columnId, () => props.fields);
const selection = useSheetSelection(
  sheet,
  history,
  () => persist.scheduleAutoSave(),
  () => props.fields,
);
const authStore = useAuthStore();

const templateListVisible = ref(false);
const presetLibraryVisible = ref(false);
const addMissingFieldsVisible = ref(false);
const addMissingTemplateName = ref('');
const addMissingTemplateData = ref<TemplateData | null>(null);
/** 当前画布相对表单字段缺失的绑定（预置模板载入后） */
const missingFieldRefs = ref<BoundFieldRef[]>([]);
const unmatchedCellKeys = ref<string[]>([]);
/** 仅隐藏横幅，保留橙色格，避免误以为已对齐 */
const mismatchBannerDismissed = ref(false);

function refreshFieldMismatch(data?: TemplateData, fieldsOverride?: PersistedFieldSchema[]): void {
  const snapshot = data ?? (sheet.cloneData() as TemplateData);
  const result = analyzeFieldMismatch(snapshot, fieldsOverride ?? props.fields);
  missingFieldRefs.value = result.missing;
  unmatchedCellKeys.value = [...result.missingCellKeys];
  if (result.missing.length) mismatchBannerDismissed.value = false;
}

function clearFieldMismatch(): void {
  missingFieldRefs.value = [];
  unmatchedCellKeys.value = [];
  mismatchBannerDismissed.value = false;
}

function dismissMismatchBanner(): void {
  mismatchBannerDismissed.value = true;
  ElMessage.info('提示已隐藏；橙色格仍表示字段未与表单对齐');
}

function openPresetLibrary(): void {
  templateListVisible.value = false;
  presetLibraryVisible.value = true;
}

async function openPresetLibrarySafe(): Promise<void> {
  const ok = await persist.confirmLeaveCurrent({ reason: '选用平台模板' });
  if (!ok) return;
  openPresetLibrary();
}

/** 选用平台模板后弹出补字段时为 true（关闭时需回到模板列表） */
const addMissingFromPreset = ref(false);
const addMissingDidApply = ref(false);
/** 补字段后等父页回读 fields，再用真实 schema 重算不匹配（禁止用本地拼装结果清橙色） */
const pendingMismatchRecheck = ref(false);
/** 最近一次补字段写入数量（用于回读后提示，避免把「复杂字段残留」说成写入失败） */
const lastAppendedCount = ref(0);

function clearAddMissingSnapshot(): void {
  addMissingTemplateData.value = null;
  addMissingTemplateName.value = '';
}

function openAddMissingFieldsDialog(opts?: {
  name?: string;
  data?: TemplateData;
  fromPreset?: boolean;
}): void {
  if (props.hasFormDefinition === false) {
    ElMessage.warning('当前栏目还没有表单定义，请先在设计器保存表单后再补字段；版式仍可继续编辑。');
    if (opts?.fromPreset) templateListVisible.value = true;
    return;
  }
  addMissingFromPreset.value = opts?.fromPreset === true;
  addMissingDidApply.value = false;
  addMissingTemplateName.value = opts?.name || props.formTitle || '当前模板';
  addMissingTemplateData.value = opts?.data ?? (sheet.cloneData() as TemplateData);
  refreshFieldMismatch(addMissingTemplateData.value);
  if (!missingFieldRefs.value.length) {
    ElMessage.success('当前模板字段已与表单对齐');
    clearAddMissingSnapshot();
    if (addMissingFromPreset.value) templateListVisible.value = true;
    addMissingFromPreset.value = false;
    return;
  }
  addMissingFieldsVisible.value = true;
}

function finishAddMissingFlow(opts?: { warnRemain?: boolean }): void {
  if (addMissingFromPreset.value) templateListVisible.value = true;
  if (opts?.warnRemain && missingFieldRefs.value.length) {
    ElMessage.warning(
      `仍有 ${missingFieldRefs.value.length} 个字段不匹配（橙色格），可从左侧拖入替换，或稍后点「补齐简单字段」`,
    );
  }
  addMissingFromPreset.value = false;
}

function onAddMissingApplied(payload: {
  fields: PersistedFieldSchema[];
  addedCount: number;
}): void {
  addMissingDidApply.value = true;
  lastAppendedCount.value = payload.addedCount;
  pendingMismatchRecheck.value = true;
  emit('reloadFields');
  finishAddMissingFlow();
}

/** Mock/localStorage 或远端失败临时本地：顶栏提示；预览「演示数据」始终可用 */
const showLocalTemplateHint = computed(() => {
  void mockFallbackForced.value;
  return shouldUseMock();
});

const canRetryRemotePrint = computed(() => {
  void mockFallbackForced.value;
  return mockFallbackForced.value && isRemotePrintPreferred();
});

const localTemplateHintKind = computed((): 'forced' | 'noauth' | 'explicit' => {
  void mockFallbackForced.value;
  if (isExplicitMockRequested()) return 'explicit';
  if (mockFallbackForced.value) return 'forced';
  return 'noauth';
});

const localTemplateHintText = computed(() =>
  messageLocalTemplateStorage(localTemplateHintKind.value, 'short'),
);

const localTemplateHintDetail = computed(() =>
  messageLocalTemplateStorage(localTemplateHintKind.value, 'full'),
);

const retryingRemote = ref(false);

async function onRetryRemotePrint(): Promise<void> {
  if (retryingRemote.value) return;
  retryingRemote.value = true;
  try {
    await persist.retryRemoteConnection();
  } finally {
    retryingRemote.value = false;
  }
}

function onAddMissingDialogClosed(): void {
  if (addMissingDidApply.value) {
    addMissingDidApply.value = false;
    // 等 fields 回读后再清快照，避免用本地拼装结果提前消橙
    return;
  }
  finishAddMissingFlow({ warnRemain: true });
  clearAddMissingSnapshot();
  refreshFieldMismatch();
}

async function onPresetPick(payload: { name: string; data: TemplateData }): Promise<void> {
  const name = `${payload.name}`;
  const id = await persist.saveAs(name, payload.data, {
    quiet: true,
    successMessage: `已保存到「我的打印模板」：${name}`,
  });
  if (!id) return;
  history.clearHistory();
  refreshFieldMismatch(payload.data);
  presetLibraryVisible.value = false;
  if (missingFieldRefs.value.length) {
    openAddMissingFieldsDialog({ name, data: payload.data, fromPreset: true });
  } else {
    templateListVisible.value = true;
    ElMessage.success(`已保存到「我的打印模板」：${name}`);
  }
}

watch(
  () =>
    // 打开/切换模板时 templateId 会变；仅靠 fields 不够——常见时序是字段先就绪、模板后 hydrate，
    // 若不同步监听 templateId，进编辑器画布会一直留着 {{旧标题}}，要点「模板预览」才修。
    [
      persist.templateId.value,
      props.fields.map((f) => `${f.id}\0${f.code ?? ''}\0${f.label}`).join('\n'),
    ] as const,
  () => {
    const pending = pendingMismatchRecheck.value;
    // 字段改名：侧栏已是新标题，画布 {{旧标题}} / binding.fieldLabel 需按 fieldCode 同步
    const labelSynced = syncTemplateLabelsFromSchema(
      sheet.state.cells,
      sheet.state.subformRegions,
      props.fields,
    );
    if (labelSynced > 0) persist.scheduleAutoSave();
    // 仅补字段回读时用弹窗快照；平时一律按当前画布，避免旧模板污染橙色格
    refreshFieldMismatch(pending ? (addMissingTemplateData.value ?? undefined) : undefined);
    if (!pending) return;
    pendingMismatchRecheck.value = false;
    const appended = lastAppendedCount.value;
    lastAppendedCount.value = 0;
    clearAddMissingSnapshot();
    const remain = missingFieldRefs.value.length;
    if (remain > 0) {
      if (appended > 0) {
        ElMessage.warning(
          `表单已刷新；仍有 ${remain} 项未对齐（橙色格）。多为需设计器处理的复杂字段；可从左侧拖入替换，或稍后点「补齐简单字段」。`,
        );
      } else {
        ElMessage.warning(
          `表单已刷新；仍有 ${remain} 项未对齐（橙色格）。若侧栏也没有变化，请到设计器确认或重试补齐。`,
        );
      }
    } else if (appended > 0) {
      ElMessage.success('补齐字段已生效，模板与表单已对齐');
    }
  },
  // post：等 applyLoadedTemplate 里 restoreData 跑完再同步（templateId 赋值在 restore 之前）
  { flush: 'post' },
);
const printPreviewVisible = ref(false);
/** 打开预览时快照，确保刚拖的列宽一定会进预览 */
const previewData = ref<TemplateData | null>(null);

function openPrintPreview(): void {
  // 打开预览前：还原丢失的 binding、补全类型，并把改名后的标题同步进 {{占位}}
  repairCellFieldBindings(state.cells, props.fields);
  for (const region of state.subformRegions) {
    repairCellFieldBindings(region.cells, props.fields);
  }
  syncTemplateLabelsFromSchema(state.cells, state.subformRegions, props.fields);
  // 保留表外散落的子表字段（可与明细表并存）；预览侧按单元格各自扩行
  previewData.value = sheet.cloneData() as TemplateData;
  printPreviewVisible.value = true;
}
const headerFooterVisible = ref(false);
/** 暂时隐藏「AI 助手」入口；恢复时改为 true */
const AI_ASSISTANT_VISIBLE = false;
const dashScopeReady = computed(() => isDashScopeConfigured());

const activeSubformRegionId = ref<string | null>(null);
/** 默认开启：内容变化后自动调整列宽/行高 */
/** 默认关闭：手动拖的列宽/行高以编辑器为准进预览；需要时再点工具栏开启 */
const autoFitCellsEnabled = ref(false);

const { state } = sheet;

const activeSubformRegion = computed(() => {
  const selected = sheet.normalizedSelection();
  const containsSelection = (region: SubformRegionV2) =>
    selected.r1 >= region.anchorRow &&
    selected.r2 < region.anchorRow + region.spanRows &&
    selected.c1 >= region.anchorCol &&
    selected.c2 < region.anchorCol + region.spanCols;
  if (activeSubformRegionId.value) {
    return (
      state.subformRegions.find(
        (region) => region.id === activeSubformRegionId.value && containsSelection(region),
      ) ?? null
    );
  }
  // 点进子表格子时也视为该表，避免调列/自动调整误伤其它表
  return (
    state.subformRegions.find(
      (sr) =>
        containsSelection(sr) &&
        state.active.r >= sr.anchorRow &&
        state.active.r < sr.anchorRow + sr.spanRows &&
        state.active.c >= sr.anchorCol &&
        state.active.c < sr.anchorCol + sr.spanCols,
    ) ?? null
  );
});

// Ctrl+A / 左上角全选会替换选区；旧子表焦点不能继续劫持工具栏操作。
watch(
  () => state.selection,
  (selected) => {
    const region = state.subformRegions.find((item) => item.id === activeSubformRegionId.value);
    if (
      region &&
      (selected.r1 < region.anchorRow ||
        selected.r2 >= region.anchorRow + region.spanRows ||
        selected.c1 < region.anchorCol ||
        selected.c2 >= region.anchorCol + region.spanCols)
    ) {
      activeSubformRegionId.value = null;
    }
  },
  { flush: 'sync' },
);

const qrConfigs = ref<QrConfigListItem[]>([]);
const qrConfigsLoading = ref(false);
const qrConfigsError = ref(false);
let qrConfigsInflight: Promise<void> | null = null;
let qrConfigsLoadTimer: ReturnType<typeof setTimeout> | null = null;

async function loadQrConfigs(): Promise<void> {
  if (qrConfigsInflight) return qrConfigsInflight;
  qrConfigsLoading.value = true;
  qrConfigsError.value = false;
  qrConfigsInflight = (async () => {
    try {
      qrConfigs.value = await listQrConfigs({
        systemId: props.systemId,
        columnId: props.columnId,
        companyId: authStore.userInfo.companyId ?? undefined,
      });
    } catch {
      qrConfigs.value = [];
      qrConfigsError.value = true;
    } finally {
      qrConfigsLoading.value = false;
      qrConfigsInflight = null;
    }
  })();
  return qrConfigsInflight;
}

function scheduleLoadQrConfigs(delayMs = 0): void {
  if (qrConfigsLoadTimer) clearTimeout(qrConfigsLoadTimer);
  qrConfigsLoadTimer = setTimeout(() => {
    qrConfigsLoadTimer = null;
    void loadQrConfigs();
  }, delayMs);
}

watch(
  () => [props.systemId, props.columnId] as const,
  () => {
    scheduleLoadQrConfigs(0);
  },
  { immediate: true },
);

// 字段晚到时只补一次（防抖），避免与 scope watch 叠打 listQrConfigs
watch(
  () => (props.fields ?? []).map((f) => f.id).join(','),
  () => {
    if (!props.systemId && !props.columnId) return;
    scheduleLoadQrConfigs(300);
  },
);

const activeStyle = computed<CellStyle>(() => {
  const a = sheet.normalizeCell(state.active.r, state.active.c);
  const cell = sheet.cellAt(a.r, a.c);
  return cell?.style ?? {};
});

/** 方案 A：裁剪框锁定为当前选区（含即将合并的多格）的宽高比 */
const staticImageCropAspectRatio = computed(() => {
  const sel = sheet.normalizedSelection();
  let w = 0;
  let h = 0;
  for (let c = sel.c1; c <= sel.c2; c += 1) w += state.colWidths[c] ?? 80;
  for (let r = sel.r1; r <= sel.r2; r += 1) h += state.rowHeights[r] ?? 28;
  if (w < 1 || h < 1) return undefined;
  return w / h;
});

const repeatRowActive = computed(() => {
  const rows = state.repeatRows;
  if (!rows?.length) return false;
  return rows.includes(state.active.r);
});

function isImageFieldType(type: string | undefined): boolean {
  const t = String(type || '').toLowerCase();
  return t === 'image_upload' || t === 'image' || t === 'photo' || t === 'picture';
}

const activeImageBinding = computed(() => {
  const a = sheet.normalizeCell(state.active.r, state.active.c);
  const cell = sheet.cellAt(a.r, a.c);
  const b = cell?.binding;
  if (!b || b.type !== 'field') return null;
  if (!isImageFieldType(b.fieldType)) {
    // schema 兜底：按 fieldCode 查字段类型
    const def = props.fields?.find(
      (f) => f.code === b.fieldCode || f.id === b.fieldCode || f.label === b.fieldLabel,
    );
    if (!isImageFieldType(def?.type)) return null;
  }
  return b;
});

const showImageLayoutTools = computed(() => Boolean(activeImageBinding.value));
const activeImageLayout = computed<'row' | 'column' | 'thumb'>(() => {
  return activeImageBinding.value?.imageConfig?.layout ?? 'row';
});

function onImageLayoutChange(layout: 'row' | 'column' | 'thumb'): void {
  selection.applyToSelection((cell) => {
    if (!cell?.binding || cell.binding.type !== 'field') return;
    const b = cell.binding;
    const fromSchema = props.fields?.find(
      (f) => f.code === b.fieldCode || f.id === b.fieldCode || f.label === b.fieldLabel,
    );
    if (!isImageFieldType(b.fieldType) && !isImageFieldType(fromSchema?.type)) return;
    if (!b.fieldType && fromSchema?.type) b.fieldType = fromSchema.type;
    b.imageConfig = {
      maxWidthPercent: b.imageConfig?.maxWidthPercent ?? 100,
      maxHeightPx: b.imageConfig?.maxHeightPx ?? 9999,
      objectFit: b.imageConfig?.objectFit ?? 'cover',
      objectPosition: b.imageConfig?.objectPosition ?? '50% 50%',
      layout,
    };
  });
  persist.scheduleAutoSave();
}

function onStyleChange(patch: Partial<CellStyle>): void {
  selection.applyToSelection((cell) => {
    if (!cell) return;
    const next: CellStyle = { ...cell.style, ...patch };
    // 「无填充色」必须删掉 fill；空字符串会被 CSS/同步逻辑当成「无设置」又补回默认蓝
    if (patch.fill === '') delete next.fill;
    cell.style = next;
  });
  maybeAutoFitCells();
}

function onToggleBold(): void {
  selection.applyToSelection((cell) => {
    if (cell) cell.style = { ...cell.style, bold: !cell.style.bold };
  });
}

function onToggleItalic(): void {
  selection.applyToSelection((cell) => {
    if (cell) cell.style = { ...cell.style, italic: !cell.style.italic };
  });
}

function onToggleUnderline(): void {
  selection.applyToSelection((cell) => {
    if (cell) cell.style = { ...cell.style, underline: !cell.style.underline };
  });
}

function autoFitSelectionOrRegion(): void {
  // 主表共用列、整表子表和散落局部宽度各自独立估宽，以当前选区为准。
  sheet.autoFitSelectionColWidths(previewInstanceData.value);
}

function onAutoFitSubformRegion(regionId: string): void {
  const region = state.subformRegions.find((r) => r.id === regionId);
  if (!region) return;
  history.pushHistory();
  sheet.autoFitRegionColWidths(region, previewInstanceData.value);
  persist.scheduleAutoSave();
}

function maybeAutoFitCells(): void {
  if (!autoFitCellsEnabled.value) return;
  autoFitSelectionOrRegion();
}

const subform = useSubformRegion({
  sheet,
  history,
  selection,
  persist,
  fields: () => props.fields,
  activeSubformRegionId,
  activeSubformRegion,
  maybeAutoFitCells,
  missingFieldRefs,
  refreshFieldMismatch,
});

const {
  placeSubformTableAt,
  placeSubformFieldAt,
  syncRegion: syncSubformToMainGrid,
  doRemoveSubformRegion,
  onSubformRegionUpdated,
  onRegionPropertyUpdate,
  onMoveSubformRegion,
} = subform;

function findSubformRegionAt(r: number, c: number): SubformRegionV2 | null {
  return findSubformRegionAtCore(state.subformRegions, r, c);
}

function onToggleAutoSave(): void {
  const next = !persist.autoSaveEnabled.value;
  persist.setAutoSaveEnabled(next);
  if (!next) {
    ElMessage.info('已关闭自动保存');
  } else if (persist.templateId.value) {
    ElMessage.info('已开启自动保存');
  } else {
    ElMessage.info('已开启本机草稿自动保存，点「保存模板」后同步到服务器');
  }
}

async function onBack(): Promise<void> {
  const ok = await persist.confirmLeaveCurrent({ reason: '离开打印模板' });
  if (!ok) return;
  emit('back');
}

function formatSyncedAt(ts: number): string {
  try {
    return new Date(ts).toLocaleString();
  } catch {
    return '';
  }
}

/** 顶栏短时：已同步 HH:mm */
function formatSyncedAtShort(ts: number): string {
  try {
    return new Date(ts).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  } catch {
    return '';
  }
}

const saveStatusText = computed(() => {
  if (persist.saving.value) return '保存中…';
  if (persist.dirty.value) {
    if (persist.autoSaveEnabled.value && !persist.templateId.value) return '未同步（本机草稿）';
    return '未保存';
  }
  if (persist.lastSyncedAt.value)
    return `已同步 ${formatSyncedAtShort(persist.lastSyncedAt.value)}`;
  return '';
});

const saveStatusTitle = computed(() => {
  if (persist.saving.value) return '正在写入服务器';
  if (persist.dirty.value) {
    if (persist.autoSaveEnabled.value && persist.templateId.value) {
      return '有未落盘修改；开启自动保存时约 0.8 秒后会静默同步，也可点「保存模板」立即同步';
    }
    if (persist.autoSaveEnabled.value) {
      return '当前还没有服务器模板 ID，改动只写本机草稿；点「保存模板」才会创建/同步到服务器';
    }
    return '有未保存修改，请点「保存模板」同步到服务器';
  }
  if (persist.lastSyncedAt.value) {
    return `最近成功同步：${formatSyncedAt(persist.lastSyncedAt.value)}`;
  }
  return '';
});

const saveButtonTitle = computed(() => {
  if (persist.saving.value) return '正在保存…';
  if (persist.autoSaveEnabled.value && persist.templateId.value) {
    return '改动会自动同步，也可点此立即保存';
  }
  if (persist.autoSaveEnabled.value) {
    return '当前为本地草稿，点此同步到服务器';
  }
  return '保存到服务器';
});

onBeforeRouteLeave(async (_to, _from, next) => {
  const ok = await persist.confirmLeaveCurrent({ reason: '离开打印模板' });
  if (!ok) {
    next(false);
    return;
  }
  next();
});

function selectionTouchesPrintImage(): boolean {
  const s = sheet.normalizedSelection();
  for (let r = s.r1; r <= s.r2; r += 1) {
    for (let c = s.c1; c <= s.c2; c += 1) {
      const cell = sheet.cellAt(r, c);
      if (!cell || (cell.merge && 'parent' in cell.merge)) continue;
      if (isStaticImageCell(cell) || isImageFieldCell(cell)) return true;
    }
  }
  return false;
}

/** 选区是否只有图片（无可估宽/铺满的文字字段） */
function selectionIsPrintImageOnly(): boolean {
  const s = sheet.normalizedSelection();
  let sawImage = false;
  for (let r = s.r1; r <= s.r2; r += 1) {
    for (let c = s.c1; c <= s.c2; c += 1) {
      const cell = sheet.cellAt(r, c);
      if (!cell || (cell.merge && 'parent' in cell.merge)) continue;
      if (isStaticImageCell(cell) || isImageFieldCell(cell)) {
        sawImage = true;
        continue;
      }
      if (cell.value || cell.binding || (cell.merge && 'cols' in cell.merge)) return false;
    }
  }
  return sawImage;
}

/** 选区铺满纸宽（行为对齐 2026-08-28 e5cddf1） */
async function onFitSelectionToPaper(): Promise<void> {
  try {
    await ElMessageBox.confirm(
      '这是一次性布局调整，不是开关。操作会把当前选区扩展到连续内容，并可能同时调整共用列宽、相邻子表宽度和末格合并，使表格贴到打印红线。确认后可在编辑器内用 Ctrl+Z 撤销；关闭或刷新编辑器后，撤销记录不会保留。',
      '铺满纸宽会调整版式',
      {
        type: 'warning',
        confirmButtonText: '继续铺满',
        cancelButtonText: '取消',
        closeOnClickModal: false,
      },
    );
  } catch {
    return;
  }

  // 产品：混合选区文字仍铺满；仅提示图片跳过。纯图片由 fitSelectionToPaperWidth 返回 image-only。
  const skippedImage = selectionTouchesPrintImage() && !selectionIsPrintImageOnly();
  history.pushHistory();
  const result = sheet.fitSelectionToPaperWidth(undefined, { expandToContent: true });
  if (!result.ok) {
    history.undo();
    const tip =
      result.reason === 'image-only' || result.reason === 'static-image-only'
        ? '图片不支持铺满纸宽'
        : result.reason || '无法铺满纸宽';
    ElMessage.warning(tip);
    return;
  }
  if (result.reason === 'already') {
    // 已对齐时仍可能补上末格拉伸合并；不可 undo，并保存
    persist.scheduleAutoSave();
    ElMessage.info(skippedImage ? '已对齐纸张宽度，图片未改' : '已对齐纸张宽度');
    return;
  }
  persist.scheduleAutoSave();
  ElMessage.success(skippedImage ? '已铺满到纸边，图片未改' : '已铺满到纸边');
}

function onMerge(): void {
  void runMerge();
}

function geometryConflictMessage(code: string): string {
  if (code === 'geometry-conflict-side-label') {
    return '选区与侧栏标签行重叠，无法按外沿合并，请先移开侧栏或缩小选区';
  }
  if (code === 'geometry-conflict-no-fill-band') {
    return '跨行选区列宽不一致且没有可对齐的铺满带，请先统一列宽或分别合并后再试';
  }
  if (code === 'geometry-conflict-cannot-scale') {
    return '无法把各行列宽缩放到同一外沿（列过窄），请先加宽相关列';
  }
  if (code === 'geometry-conflict-verify-failed') {
    return '对齐行宽后仍无法形成矩形，请检查该选区的列宽与侧栏';
  }
  return '当前区域包含无法统一的行内布局，请先调整侧栏或列宽后再合并';
}

function cellA1(r: number, c: number): string {
  let n = c;
  let label = '';
  do {
    label = String.fromCharCode(65 + (n % 26)) + label;
    n = Math.floor(n / 26) - 1;
  } while (n >= 0);
  return `${label}${r + 1}`;
}

/** 合并会清掉的非锚点有内容格（值/绑定/图片） */
function listMergeClearedCells(s: { r1: number; c1: number; r2: number; c2: number }): string[] {
  const out: string[] = [];
  for (let r = s.r1; r <= s.r2; r += 1) {
    for (let c = s.c1; c <= s.c2; c += 1) {
      if (r === s.r1 && c === s.c1) continue;
      const cell = sheet.cellAt(r, c);
      if (!cell) continue;
      if (cell.merge && 'parent' in cell.merge) continue;
      if (cell.value || cell.binding || isStaticImageCell(cell) || isImageFieldCell(cell)) {
        out.push(cellA1(r, c));
      }
    }
  }
  return out;
}

async function confirmDestructiveMerge(
  s: { r1: number; c1: number; r2: number; c2: number },
  title: string,
): Promise<boolean> {
  const cleared = listMergeClearedCells(s);
  if (!cleared.length) return true;
  const keep = cellA1(s.r1, s.c1);
  const shown = cleared.slice(0, 8).join('、');
  const more = cleared.length > 8 ? ` 等 ${cleared.length} 格` : '';
  try {
    await ElMessageBox.confirm(
      `将保留 ${keep} 的内容，并清除 ${shown}${more} 的文字/字段/图片。是否继续？`,
      title,
      { type: 'warning', confirmButtonText: '继续', cancelButtonText: '取消' },
    );
    return true;
  } catch {
    return false;
  }
}

async function runMerge(): Promise<void> {
  const s = sheet.normalizedSelection();
  let affectedSubform = false;
  for (const region of state.subformRegions) {
    const overlapR1 = Math.max(s.r1, region.anchorRow);
    const overlapR2 = Math.min(s.r2, region.anchorRow + region.spanRows - 1);
    const overlapC1 = Math.max(s.c1, region.anchorCol);
    const overlapC2 = Math.min(s.c2, region.anchorCol + region.spanCols - 1);
    if (overlapR1 <= overlapR2 && overlapC1 <= overlapC2) {
      affectedSubform = true;
      break;
    }
  }
  if (affectedSubform) {
    ElMessage.warning('子表区域不支持合并单元格');
    return;
  }

  const exactMerge = state.merges.some(
    (m) => m.r1 === s.r1 && m.c1 === s.c1 && m.r2 === s.r2 && m.c2 === s.c2,
  );
  if (!exactMerge) {
    const ok = await confirmDestructiveMerge(s, '合并单元格');
    if (!ok) return;
  }

  history.pushHistory();
  const result = sheet.toggleMerge();
  if (result === 'single') {
    ElMessage.warning('请先选择多个单元格');
  } else if (result.startsWith('geometry-conflict')) {
    history.undo();
    ElMessage.warning(geometryConflictMessage(result));
    return;
  }
  persist.scheduleAutoSave();
}

function onBorderChange(mode: string): void {
  const s = sheet.normalizedSelection();

  selection.applyToSelection((cell, r, c) => {
    if (!cell) return;
    // 空格也可加边框（与 Excel 一致）；合并从格仍跳过

    // 已合并的子格不写边框；锚点按「整块外轮廓」处理，避免合并区中间再出线
    const merge = sheet.getMergeAt(r, c);
    if (merge && (r !== merge.r1 || c !== merge.c1)) return;
    const r1 = merge?.r1 ?? r;
    const r2 = merge?.r2 ?? r;
    const c1 = merge?.c1 ?? c;
    const c2 = merge?.c2 ?? c;

    if (mode === 'none') {
      cell.style = { ...cell.style, border: {}, borderWidth: undefined };
      delete cell.style.borderWidth;
    } else if (mode === 'all') {
      const next = {
        ...cell.style,
        border: { top: true, right: true, bottom: true, left: true },
      };
      delete next.borderWidth;
      cell.style = next;
    } else if (mode === 'outer') {
      const next = {
        ...cell.style,
        border: {
          top: r1 === s.r1,
          bottom: r2 === s.r2,
          left: c1 === s.c1,
          right: c2 === s.c2,
        },
      };
      delete next.borderWidth;
      cell.style = next;
    } else if (mode === 'thick') {
      cell.style = {
        ...cell.style,
        borderWidth: 3,
        border: {
          top: r1 === s.r1,
          bottom: r2 === s.r2,
          left: c1 === s.c1,
          right: c2 === s.c2,
        },
      };
    } else if (mode === 'allThick') {
      cell.style = {
        ...cell.style,
        borderWidth: 3,
        border: { top: true, right: true, bottom: true, left: true },
      };
    } else if (mode === 'top') {
      cell.style = { ...cell.style, border: { ...(cell.style.border ?? {}), top: r1 === s.r1 } };
    } else if (mode === 'bottom') {
      cell.style = { ...cell.style, border: { ...(cell.style.border ?? {}), bottom: r2 === s.r2 } };
    } else if (mode === 'left') {
      cell.style = { ...cell.style, border: { ...(cell.style.border ?? {}), left: c1 === s.c1 } };
    } else if (mode === 'right') {
      cell.style = { ...cell.style, border: { ...(cell.style.border ?? {}), right: c2 === s.c2 } };
    }
  });
}

function onApplyStylePreset(presetId: string): void {
  if (!STYLE_PRESET_LIST.some((p) => p.id === presetId)) return;
  const id = presetId as StylePresetId;

  const s = sheet.normalizedSelection();
  const region = sheet.extractRegion(s.r1, s.c1, s.r2, s.c2);
  const snapshot = region.cells.map((row) =>
    row.map((c) => (c ? { value: c.value, style: c.style, binding: c.binding } : null)),
  );
  const styles = buildPresetStyles(id, snapshot);
  const applied = styles.flat().filter((st) => st !== null).length;
  if (!applied) {
    ElMessage.warning('选区内没有可套用的字段或内容');
    return;
  }

  history.pushHistory();
  sheet.applyRegionStyles(s.r1, s.c1, styles);
  persist.scheduleAutoSave();
  const name = STYLE_PRESET_LIST.find((p) => p.id === id)?.name ?? id;
  ElMessage.success(`已套用「${name}」`);
}

function onInsertRowAbove(): void {
  const s = sheet.normalizedSelection();
  history.pushHistory();
  sheet.insertRows(s.r1);
  persist.scheduleAutoSave();
}

function onInsertRowBelow(): void {
  const s = sheet.normalizedSelection();
  history.pushHistory();
  sheet.insertRows(s.r2 + 1);
  persist.scheduleAutoSave();
}

async function onDeleteRow(): Promise<void> {
  const s = sheet.normalizedSelection();
  const n = s.r2 - s.r1 + 1;
  const accepted = await confirmDelete({
    title: '删除行',
    message: n > 1 ? `确定删除选中的 ${n} 行？` : '确定删除当前行？',
  });
  if (!accepted) return;
  history.pushHistory();
  sheet.deleteRows(s.r1, n);
  persist.scheduleAutoSave();
}

function onInsertColLeft(): void {
  const s = sheet.normalizedSelection();
  history.pushHistory();
  sheet.insertCols(s.c1);
  persist.scheduleAutoSave();
}

function onInsertColRight(): void {
  const s = sheet.normalizedSelection();
  history.pushHistory();
  sheet.insertCols(s.c2 + 1);
  persist.scheduleAutoSave();
}

/** 插入单元格：选区同行右移 / 下方下移（不是整行整列） */
function onInsertCellShiftRight(): void {
  const s = sheet.normalizedSelection();
  history.pushHistory();
  const ok = sheet.insertCellsLeftInRowBand(s.r1, s.r2, s.c1);
  if (!ok) ElMessage.warning('已到表格最右缘，无法插入');
  else persist.scheduleAutoSave();
}

function onInsertCellShiftDown(): void {
  const s = sheet.normalizedSelection();
  history.pushHistory();
  const ok = sheet.insertCellsUpInColBand(s.c1, s.c2, s.r1);
  if (!ok) ElMessage.warning('已到表格最底，无法插入');
  else persist.scheduleAutoSave();
}

function onInsertCellShiftLeft(): void {
  const s = sheet.normalizedSelection();
  if (s.c1 <= 0) {
    ElMessage.warning('已到表格最左缘');
    return;
  }
  history.pushHistory();
  const ok = sheet.insertCellsShiftLeft(s.r1, s.r2, s.c1, s.c2);
  if (!ok) ElMessage.warning('无法插入');
  else persist.scheduleAutoSave();
}

function onInsertCellShiftUp(): void {
  const s = sheet.normalizedSelection();
  if (s.r1 <= 0) {
    ElMessage.warning('已到表格最顶');
    return;
  }
  history.pushHistory();
  const ok = sheet.insertCellsShiftUp(s.c1, s.c2, s.r1, s.r2);
  if (!ok) ElMessage.warning('无法插入');
  else persist.scheduleAutoSave();
}

/** 删除单元格：选区左移 / 上移（不是整行整列） */
function onDeleteCellShiftLeft(): void {
  const s = sheet.normalizedSelection();
  history.pushHistory();
  sheet.deleteCellsLeftInRowBand(s.r1, s.r2, s.c1);
  persist.scheduleAutoSave();
}

function onDeleteCellShiftUp(): void {
  const s = sheet.normalizedSelection();
  history.pushHistory();
  sheet.deleteCellsUpInColBand(s.c1, s.c2, s.r1);
  persist.scheduleAutoSave();
}

function onDeleteCellShiftRight(): void {
  const s = sheet.normalizedSelection();
  if (s.c1 <= 0) {
    ElMessage.warning('已到表格最左缘');
    return;
  }
  history.pushHistory();
  const ok = sheet.deleteCellsShiftRight(s.r1, s.r2, s.c1, s.c2);
  if (!ok) ElMessage.warning('无法删除');
  else persist.scheduleAutoSave();
}

function onDeleteCellShiftDown(): void {
  const s = sheet.normalizedSelection();
  if (s.r1 <= 0) {
    ElMessage.warning('已到表格最顶');
    return;
  }
  history.pushHistory();
  const ok = sheet.deleteCellsShiftDown(s.c1, s.c2, s.r1, s.r2);
  if (!ok) ElMessage.warning('无法删除');
  else persist.scheduleAutoSave();
}

function removeSubformColumn(region: SubformRegionV2, localCol: number, count = 1): void {
  if (localCol < 0 || localCol >= region.spanCols || count <= 0) return;
  const actualCount = Math.min(count, region.spanCols - localCol);

  clearSubformFromMainGrid(sheet.cellAt, region);

  for (const row of region.cells) {
    row.splice(localCol, actualCount);
  }
  region.colWidths.splice(localCol, actualCount);
  region.merges = region.merges
    .filter((m) => m.c2 < localCol || m.c1 >= localCol + actualCount)
    .map((m) =>
      m.c1 >= localCol + actualCount ? { ...m, c1: m.c1 - actualCount, c2: m.c2 - actualCount } : m,
    );
  region.spanCols -= actualCount;

  if (region.spanCols <= 0) {
    doRemoveSubformRegion(region.id);
    return;
  }

  syncSubformToMainGrid(region);
  const newLocalCol = Math.min(localCol, region.spanCols - 1);
  selection.selectCell(
    region.anchorRow + (region.showHeaders ? 1 : 0),
    region.anchorCol + newLocalCol,
  );
  maybeAutoFitCells();
  persist.scheduleAutoSave();
}

/** 选区整体落在某个子表矩形内时，才删该子表的字段列 */
function subformRegionContainingSelection(): SubformRegionV2 | null {
  const s = sheet.normalizedSelection();
  return (
    state.subformRegions.find(
      (sr) =>
        s.r1 >= sr.anchorRow &&
        s.r2 < sr.anchorRow + sr.spanRows &&
        s.c1 >= sr.anchorCol &&
        s.c2 < sr.anchorCol + sr.spanCols,
    ) ?? null
  );
}

/** 子表带内：删子表字段列；否则删主表列，不裁切仅列号重叠的子表字段 */
async function onDeleteCol(): Promise<void> {
  const s = sheet.normalizedSelection();
  const n = s.c2 - s.c1 + 1;
  const region = subformRegionContainingSelection();
  const accepted = await confirmDelete({
    title: '删除列',
    message: region
      ? n > 1
        ? `确定删除子表中的 ${n} 列字段？`
        : '确定删除该子表字段列？'
      : n > 1
        ? `确定删除选中的 ${n} 列？`
        : '确定删除当前列？',
  });
  if (!accepted) return;
  if (region) {
    const localC1 = Math.max(0, Math.min(region.spanCols - 1, s.c1 - region.anchorCol));
    const localC2 = Math.max(0, Math.min(region.spanCols - 1, s.c2 - region.anchorCol));
    if (localC1 <= localC2) {
      history.pushHistory();
      removeSubformColumn(region, localC1, localC2 - localC1 + 1);
      return;
    }
  }
  history.pushHistory();
  sheet.deleteCols(s.c1, s.c2 - s.c1 + 1, { preserveSubformFields: true });
  persist.scheduleAutoSave();
}

/** 右键「删除此字段列」：按右键落点列删除 */
async function onRemoveSubformFieldCol(sheetCol: number): Promise<void> {
  const region =
    findSubformRegionAt(state.active.r, sheetCol) ??
    state.subformRegions.find(
      (sr) => sheetCol >= sr.anchorCol && sheetCol < sr.anchorCol + sr.spanCols,
    ) ??
    null;
  if (!region) return;
  const localCol = sheetCol - region.anchorCol;
  if (localCol < 0 || localCol >= region.spanCols) return;
  const accepted = await confirmDelete({
    title: '删除字段列',
    message: '确定删除该子表字段列？',
  });
  if (!accepted) return;
  history.pushHistory();
  removeSubformColumn(region, localCol, 1);
}

function onPaperChange(patch: Partial<PaperSettings>): void {
  history.pushHistory();
  const sizeChanged =
    (patch.type !== null && patch.type !== undefined) ||
    (patch.orientation !== null && patch.orientation !== undefined) ||
    (patch.customWidth !== null && patch.customWidth !== undefined) ||
    (patch.customHeight !== null && patch.customHeight !== undefined);
  state.paper = { ...state.paper, ...patch };
  if (sizeChanged) {
    // 换纸张/方向：开启自动调整则铺满；否则只收拢超出部分，保留手动列宽
    sheet.fitColWidthsToPaper({ mode: autoFitCellsEnabled.value ? 'fill' : 'shrink' });
  } else if (patch.margins) {
    // 只改页边距：绝不强制铺满，否则边距变了列又被拉满，看起来「设置没用」
    sheet.fitColWidthsToPaper({ mode: 'shrink' });
  }
  persist.scheduleAutoSave();
}

function onPrintOptionsChange(patch: Partial<PrintOptions>): void {
  state.printOptions = { ...state.printOptions, ...patch };
  persist.scheduleAutoSave();
}

function onReferenceBackgroundChange(value: ReferenceBackground | null): void {
  if (value?.dataUrl !== state.referenceBackground?.dataUrl) {
    history.pushHistory();
  }
  state.referenceBackground = value;
  persist.scheduleAutoSave();
}

function onInsertStaticImage(payload: { dataUrl: string; fileName: string }): void {
  void runInsertStaticImage(payload);
}

async function runInsertStaticImage(payload: { dataUrl: string; fileName: string }): Promise<void> {
  const imageConfig = {
    maxWidthPercent: 100,
    // 裁剪铺满合并格（cover），与工具栏「插入打印图片」一致，避免四周白边
    maxHeightPx: 9999,
    objectFit: 'cover' as const,
  };

  const sel = sheet.normalizedSelection();
  const multi = sel.r1 !== sel.r2 || sel.c1 !== sel.c2;
  const exact = state.merges.find(
    (m) => m.r1 === sel.r1 && m.c1 === sel.c1 && m.r2 === sel.r2 && m.c2 === sel.c2,
  );

  // 多格且尚未合并：先确认会合并并清除非锚点内容
  if (multi && !exact) {
    const hitSubform = state.subformRegions.some((region) => {
      const overlapR1 = Math.max(sel.r1, region.anchorRow);
      const overlapR2 = Math.min(sel.r2, region.anchorRow + region.spanRows - 1);
      const overlapC1 = Math.max(sel.c1, region.anchorCol);
      const overlapC2 = Math.min(sel.c2, region.anchorCol + region.spanCols - 1);
      return overlapR1 <= overlapR2 && overlapC1 <= overlapC2;
    });
    if (hitSubform) {
      ElMessage.warning('子表区域请选单个单元格插入图片');
      return;
    }
    const ok = await confirmDestructiveMerge(sel, '插入图片');
    if (!ok) return;
  }

  history.pushHistory();

  if (multi && !exact) {
    const mergeResult = sheet.toggleMerge();
    if (mergeResult.startsWith('geometry-conflict')) {
      history.undo();
      ElMessage.warning(geometryConflictMessage(mergeResult));
      return;
    }
  }

  // 只写锚点一格，避免多格选区每格各贴一张图
  const anchor = sheet.normalizeCell(state.active.r, state.active.c);
  const region = findSubformRegionAt(anchor.r, anchor.c);
  const cell = sheet.cellAt(anchor.r, anchor.c);
  const subformCell = region?.cells[anchor.r - region.anchorRow]?.[anchor.c - region.anchorCol];
  const targetCells: Cell[] = [];
  if (cell) targetCells.push(cell);
  if (subformCell && subformCell !== cell) targetCells.push(subformCell);
  for (const target of targetCells) {
    target.value = '';
    target.binding = {
      type: 'static_image',
      dataUrl: payload.dataUrl,
      fileName: payload.fileName,
      imageConfig: { ...imageConfig },
    };
    // 不自动加边框：插入图不应改动单元格线框，需要框线时再用工具栏边框
    target.style = {
      ...target.style,
      align: target.style.align ?? 'center',
      vAlign: target.style.vAlign ?? 'middle',
    };
  }
  // 子表预览以 region.cells 为模板来源；主表只是编辑器镜像。
  if (region && subformCell) syncSubformToMainGrid(region);
  persist.scheduleAutoSave();
  ElMessage.success('已插入图片，可拖动取景，拖行高列宽改大小');
}

/** 画布浮动控制条：更新底图属性（透明度/缩放/位置/显示） */
function onRefBgUpdate(patch: Partial<ReferenceBackground>): void {
  if (!state.referenceBackground) return;
  state.referenceBackground = { ...state.referenceBackground, ...patch };
  persist.scheduleAutoSave();
}

/** 画布浮动控制条：移除底图 */
function onRefBgRemove(): void {
  if (!state.referenceBackground) return;
  history.pushHistory();
  state.referenceBackground = null;
  persist.scheduleAutoSave();
}

function onToggleRepeatRow(): void {
  history.pushHistory();
  const r = state.active.r;
  if (!state.repeatRows) state.repeatRows = [];
  const idx = state.repeatRows.indexOf(r);
  if (idx >= 0) {
    state.repeatRows.splice(idx, 1);
  } else {
    state.repeatRows.push(r);
    state.repeatRows.sort((a, b) => a - b);
  }
  persist.scheduleAutoSave();
}

async function onClearContent(): Promise<void> {
  const accepted = await confirmDelete({
    title: '清除',
    message: '确定清除选区内容与边框格式？选中的整张明细表也会删除。',
    confirmButtonText: '清除',
  });
  if (!accepted) return;
  selection.clearSelectionContents();
  maybeAutoFitCells();
  ElMessage.success('已清除');
}

function onClearFormat(): void {
  void ElMessageBox.confirm('确定清除选区格式？', '清除格式', {
    type: 'warning',
    confirmButtonText: '清除',
    cancelButtonText: '取消',
  })
    .then(() => {
      selection.clearSelectionFormats();
      ElMessage.success('已清除格式');
    })
    .catch(() => {
      /* cancel */
    });
}

async function onRemoveSubformRegion(regionId: string): Promise<void> {
  const region = state.subformRegions.find((r) => r.id === regionId);
  if (!region) return;
  const label = region.tables.map((t) => t.subformLabel).join('、');
  const accepted = await confirmDelete({
    title: '删除明细表',
    message: `确定删除明细表「${label}」？区域内的字段布局将一并清除。`,
  });
  if (!accepted) return;
  history.pushHistory();
  doRemoveSubformRegion(regionId);
}

function onToggleSubformRepeatHeader(value: boolean): void {
  const region = activeSubformRegion.value;
  if (!region) return;
  onRegionPropertyUpdate(region.id, { repeatHeaderOnNewPage: value });
}

const activeSubformToolbarLabel = computed(() => {
  const region = activeSubformRegion.value;
  if (region) return region.tables.map((t) => t.subformLabel).join('、') || '明细表';
  return null;
});

const activeSubformRepeatHeader = computed(() => {
  const region = activeSubformRegion.value;
  if (!region) return true;
  return region.repeatHeaderOnNewPage !== false;
});

function onSelectSubformRegion(regionId: string): void {
  activeSubformRegionId.value = regionId;
  const region = state.subformRegions.find((r) => r.id === regionId);
  if (region) {
    state.active = { r: region.anchorRow, c: region.anchorCol };
    state.selection = {
      r1: region.anchorRow,
      c1: region.anchorCol,
      r2: region.anchorRow + region.spanRows - 1,
      c2: region.anchorCol + region.spanCols - 1,
    };
  }
}

function onClearSubformSelection(): void {
  activeSubformRegionId.value = null;
}

function onHeaderFooterSave(
  header: PageHeaderFooter | null,
  footer: PageHeaderFooter | null,
): void {
  state.pageHeader = header;
  state.pageFooter = footer;
  persist.scheduleAutoSave();
}

function onUndo(): void {
  if (history.undo()) {
    persist.scheduleAutoSave();
    ElMessage({ message: '已撤销', type: 'info', duration: 800 });
  }
}

function onRedo(): void {
  if (history.redo()) {
    persist.scheduleAutoSave();
    ElMessage({ message: '已重做', type: 'info', duration: 800 });
  }
}

async function onSaveTemplate(): Promise<void> {
  // 立刻取消待发自动保存，避免与手动保存抢队列
  persist.cancelScheduledAutoSave();
  refreshFieldMismatch();
  if (missingFieldRefs.value.length) {
    try {
      await ElMessageBox.confirm(
        `当前模板有 ${missingFieldRefs.value.length} 处字段与表单不匹配，保存后打印可能为空。是否仍要保存？`,
        '字段不匹配',
        {
          type: 'warning',
          confirmButtonText: '仍要保存',
          cancelButtonText: '取消',
          closeOnClickModal: false,
        },
      );
    } catch {
      return;
    }
  }
  await persist.save();
}

async function onResetTemplate(): Promise<void> {
  const accepted = await confirmDelete({
    title: '重置模板',
    message: '确定清空当前模板？清空后不可恢复。',
    confirmButtonText: '清空',
  });
  if (!accepted) return;
  clearFieldMismatch();
  persist.reset();
  history.clearHistory();
  ElMessage.success('已重置');
}

const cloning = ref(false);
/** 正在打开的模板 id：列表「打开」按钮 loading，并挡住连点 */
const openingTemplateId = ref<number | null>(null);

async function onSelectTemplate(id: number): Promise<void> {
  if (persist.loading.value || openingTemplateId.value != null) return;
  openingTemplateId.value = id;
  templateListVisible.value = false;
  try {
    const ok = await persist.loadById(id);
    if (!ok) {
      templateListVisible.value = true;
      return;
    }
    history.clearHistory();
    refreshFieldMismatch();
  } finally {
    openingTemplateId.value = null;
  }
}

async function onCloneTemplate(id: number): Promise<void> {
  cloning.value = true;
  try {
    const detail = await getPrintTemplate(id, props.systemId);
    const source = detail.template;
    const cloneName = `${source.name}_副本`;
    const cloneData: TemplateData = JSON.parse(JSON.stringify(detail.data));

    // 更新子表区域的 id（避免重复）
    if (cloneData.subformRegions) {
      cloneData.subformRegions.forEach((sr) => {
        sr.id = makeSubformRegionId();
      });
    }

    const newId = await persist.saveAs(cloneName, cloneData);
    if (newId) {
      ElMessage.success(`已复制「${source.name}」`);
      templateListVisible.value = false;
      history.clearHistory();
    }
  } catch (e: any) {
    ElMessage.error(`复制失败：${e?.message || '未知错误'}`);
  } finally {
    cloning.value = false;
  }
}

/**
 * 配置页模板预览数据源：
 * - recent：近期真实单据（空字段仍显示 {{标签}}）
 * - demo：按字段生成演示假数据（方便对版）
 * 无真实单据时强制 demo；不提供「选具体单据」面板（与批量打印职责分离）。
 */
const demoTier = ref<PreviewDemoTier>('medium');
const previewDataSource = ref<'recent' | 'demo'>('recent');

const realPreviewBatch = computed<FormInstanceData[]>(() => {
  const fromProp = (props.previewInstances ?? []).filter((i) => hasInstancePayload(i));
  if (fromProp.length) return fromProp;
  if (hasInstancePayload(props.instanceData)) return [props.instanceData!];
  return [];
});

const hasRealPreviewData = computed(() => realPreviewBatch.value.length > 0);

watch(hasRealPreviewData, (has) => {
  if (!has) previewDataSource.value = 'demo';
});

const usingBuiltInDemo = computed(
  () => previewDataSource.value === 'demo' || !hasRealPreviewData.value,
);

const previewInstanceBatch = computed<FormInstanceData[] | null>(() => {
  if (usingBuiltInDemo.value) return null;
  return realPreviewBatch.value.length > 1 ? realPreviewBatch.value : null;
});

const previewInstanceData = computed<FormInstanceData>(() => {
  if (!usingBuiltInDemo.value && realPreviewBatch.value[0]) return realPreviewBatch.value[0]!;
  return buildFormDemoInstance(props.fields ?? [], demoTier.value);
});

const ai = usePrintTemplateAi({
  sheet,
  history,
  persist,
  fields: () => props.fields,
  formTitle: () => props.formTitle,
  systemId: () => props.systemId,
  columnId: () => props.columnId,
  printOptionsWatermark: () => state.printOptions.watermarkText || '',
  paperType: () => state.paper.type,
  paperOrientation: () => state.paper.orientation,
  refreshFieldMismatch: () => refreshFieldMismatch(),
  openAddMissingFieldsDialog,
  missingFieldRefs,
});

const {
  aiHubVisible,
  aiConfigVisible,
  aiStreamVisible,
  aiChatVisible,
  aiSnapshot,
  coze,
  cozeChat,
  optimizeCoze,
  optimizeStreamVisible,
  schemaDialogVisible,
  schemaDraft,
  hasMultiCellSelection,
  onAiConfigSubmit,
  onAiCancel,
  onAiRetry,
  onAiImport,
  onAiRollback,
  openAiChat,
  onChatSend,
  onChatReset,
  onRequirementGenerateDirect,
  onAiOptimizeSelection,
  onOptimizeCancel,
  onOptimizeRetry,
  onOptimizeImport,
  openSchemaDialog,
  resetSchemaDraft,
  copySchemaText,
  applySchemaChanges,
} = ai;

onMounted(() => {
  persist.loadDefault();
  window.addEventListener('keydown', onKeyDown);
  window.addEventListener('beforeunload', onBeforeUnload);
});
onUnmounted(() => {
  if (qrConfigsLoadTimer) {
    clearTimeout(qrConfigsLoadTimer);
    qrConfigsLoadTimer = null;
  }
  window.removeEventListener('keydown', onKeyDown);
  window.removeEventListener('beforeunload', onBeforeUnload);
  // 只落本机草稿并关掉 Toast；勿再 flush 远端保存（异步回来会在别的页面弹「已保存」）
  persist.persistLocalDraftSync();
  persist.disposePersistSession();
});

function onBeforeUnload(e: BeforeUnloadEvent): void {
  if (!persist.dirty.value) return;
  // 离开前同步落本机草稿；远端 PUT 不可靠，不能当唯一保护
  persist.persistLocalDraftSync();
  void persist.flushSave();
  e.preventDefault();
  e.returnValue = '';
}

// --- Dev mode toggle (Alt+Shift+D) ---
const devMode = ref(false);
function onKeyDown(e: KeyboardEvent) {
  if (e.altKey && e.shiftKey && e.key === 'D') {
    e.preventDefault();
    devMode.value = !devMode.value;
  }
}
</script>

<template>
  <div class="print-template-editor">
    <!-- jdy2-audit: Z-174 print editor -->
    <Jdy2DesktopOnly name="打印模板设计器" />
    <!-- Header -->
    <header class="pt-header">
      <button class="pt-header__back" title="返回栏目配置" @click="onBack">
        <ElIcon><ArrowLeft /></ElIcon>
      </button>
      <div class="pt-header__title">
        打印模板设置
        <span v-if="formTitle" class="pt-header__form-name">— {{ formTitle }}</span>
        <span
          v-if="saveStatusText"
          class="pt-header__sync-status"
          :class="{
            'pt-header__sync-status--saving': persist.saving.value,
            'pt-header__sync-status--dirty': !persist.saving.value && persist.dirty.value,
            'pt-header__sync-status--ok':
              !persist.saving.value && !persist.dirty.value && persist.lastSyncedAt.value,
          }"
          :title="saveStatusTitle"
        >
          <span
            v-if="!persist.saving.value && persist.dirty.value"
            class="pt-header__dirty-dot"
            aria-hidden="true"
          />
          · {{ saveStatusText }}
        </span>
      </div>
      <div class="pt-header__actions">
        <ElButton size="small" plain @click="templateListVisible = true">
          <ElIcon class="mr-4px"><FolderOpened /></ElIcon>
          我的模板
        </ElButton>
        <ElButton v-if="devMode" size="small" plain @click="openSchemaDialog">Schema</ElButton>
        <ElButton size="small" plain @click="onResetTemplate">重置</ElButton>
        <ElButton
          v-if="AI_ASSISTANT_VISIBLE"
          size="small"
          plain
          :type="aiHubVisible ? 'primary' : ''"
          @click="aiHubVisible = true"
        >
          <ElIcon class="mr-4px"><MagicStick /></ElIcon>
          AI 助手
        </ElButton>
        <ElButton
          type="primary"
          :loading="persist.saving.value"
          :disabled="persist.saving.value"
          :title="saveButtonTitle"
          @click="onSaveTemplate"
        >
          {{ persist.saving.value ? '保存中' : '保存模板' }}
          <span
            v-if="
              !persist.saving.value && persist.autoSaveEnabled.value && persist.templateId.value
            "
            class="pt-autosave-hint"
          >
            ·自动
          </span>
          <span
            v-else-if="!persist.saving.value && persist.autoSaveEnabled.value"
            class="pt-autosave-hint"
            title="仅写入本机草稿，点「保存模板」后才会同步到服务器"
          >
            ·本机草稿
          </span>
        </ElButton>
      </div>
    </header>

    <div v-if="showLocalTemplateHint" class="pt-local-banner">
      <span class="pt-local-banner__dot" aria-hidden="true" />
      <span class="pt-local-banner__text" :title="localTemplateHintDetail">
        {{ localTemplateHintText }}
      </span>
      <ElButton
        v-if="canRetryRemotePrint"
        size="small"
        type="primary"
        plain
        :loading="retryingRemote"
        class="pt-local-banner__retry"
        @click="onRetryRemotePrint"
      >
        重试连接
      </ElButton>
    </div>

    <!-- Body -->
    <div class="pt-body">
      <aside class="pt-sidebar">
        <FieldSidebar
          :fields="fields"
          :qr-configs="qrConfigs"
          :qr-configs-loading="qrConfigsLoading"
          :qr-configs-error="qrConfigsError"
          @retry-qr-configs="loadQrConfigs"
        />
      </aside>
      <div class="pt-main">
        <div v-if="persist.loading.value" class="pt-main-loading">正在打开模板…</div>
        <div v-if="missingFieldRefs.length && !mismatchBannerDismissed" class="pt-mismatch-banner">
          <span>
            当前表单缺少 {{ missingFieldRefs.length }} 个模板字段：
            {{
              missingFieldRefs
                .slice(0, 6)
                .map((m) => m.display)
                .join('、')
            }}
            <template v-if="missingFieldRefs.length > 6">…</template>
            。可补简单字段，或从左侧拖入替换橙色格。
          </span>
          <ElButton
            size="small"
            type="primary"
            :disabled="hasFormDefinition === false"
            @click="openAddMissingFieldsDialog()"
          >
            补齐简单字段
          </ElButton>
          <ElButton size="small" text type="primary" @click="refreshFieldMismatch()">
            重新检查
          </ElButton>
          <ElButton size="small" text @click="dismissMismatchBanner">暂时隐藏</ElButton>
        </div>
        <!-- Toolbar -->
        <div class="pt-toolbar-shell">
          <SheetToolbar
            :can-undo="history.canUndo.value"
            :can-redo="history.canRedo.value"
            :active-style="activeStyle"
            :paper="state.paper"
            :print-options="state.printOptions"
            :reference-background="state.referenceBackground"
            :auto-save-enabled="persist.autoSaveEnabled.value"
            :active-subform-label="activeSubformToolbarLabel"
            :repeat-header-on-new-page="activeSubformRepeatHeader"
            :show-image-layout-tools="showImageLayoutTools"
            :image-layout="activeImageLayout"
            :image-crop-aspect-ratio="staticImageCropAspectRatio"
            :repeat-row-active="repeatRowActive"
            @undo="onUndo"
            @redo="onRedo"
            @style-change="onStyleChange"
            @toggle-bold="onToggleBold"
            @toggle-italic="onToggleItalic"
            @toggle-underline="onToggleUnderline"
            @fit-selection-to-paper="onFitSelectionToPaper"
            @toggle-auto-save="onToggleAutoSave"
            @merge="onMerge"
            @border-change="onBorderChange"
            @insert-row-above="onInsertRowAbove"
            @insert-row-below="onInsertRowBelow"
            @delete-row="onDeleteRow"
            @insert-col-left="onInsertColLeft"
            @insert-col-right="onInsertColRight"
            @insert-cell-shift-right="onInsertCellShiftRight"
            @insert-cell-shift-down="onInsertCellShiftDown"
            @insert-cell-shift-left="onInsertCellShiftLeft"
            @insert-cell-shift-up="onInsertCellShiftUp"
            @delete-cell-shift-left="onDeleteCellShiftLeft"
            @delete-cell-shift-up="onDeleteCellShiftUp"
            @delete-cell-shift-right="onDeleteCellShiftRight"
            @delete-cell-shift-down="onDeleteCellShiftDown"
            @delete-col="onDeleteCol"
            @paper-change="onPaperChange"
            @print-options-change="onPrintOptionsChange"
            @reference-background-change="onReferenceBackgroundChange"
            @toggle-repeat-row="onToggleRepeatRow"
            @clear-content="onClearContent"
            @clear-format="onClearFormat"
            @apply-style-preset="onApplyStylePreset"
            @print-preview="openPrintPreview"
            @header-footer="headerFooterVisible = true"
            @toggle-subform-repeat-header="onToggleSubformRepeatHeader"
            @image-layout-change="onImageLayoutChange"
            @insert-static-image="onInsertStaticImage"
          />
        </div>
        <div class="pt-grid-area">
          <SheetGrid
            :sheet="sheet"
            :selection="selection"
            :history="history"
            :on-data-change="
              () => {
                persist.scheduleAutoSave();
                if (missingFieldRefs.length) refreshFieldMismatch();
              }
            "
            :active-subform-region-id="activeSubformRegionId"
            :unmatched-cell-keys="unmatchedCellKeys"
            @merge="onMerge"
            @insert-row-above="onInsertRowAbove"
            @insert-row-below="onInsertRowBelow"
            @delete-row="onDeleteRow"
            @insert-col-left="onInsertColLeft"
            @insert-col-right="onInsertColRight"
            @insert-cell-shift-right="onInsertCellShiftRight"
            @insert-cell-shift-down="onInsertCellShiftDown"
            @insert-cell-shift-left="onInsertCellShiftLeft"
            @insert-cell-shift-up="onInsertCellShiftUp"
            @delete-cell-shift-left="onDeleteCellShiftLeft"
            @delete-cell-shift-up="onDeleteCellShiftUp"
            @delete-cell-shift-right="onDeleteCellShiftRight"
            @delete-cell-shift-down="onDeleteCellShiftDown"
            @delete-col="onDeleteCol"
            @select-subform-region="onSelectSubformRegion"
            @clear-subform-selection="onClearSubformSelection"
            @subform-region-updated="onSubformRegionUpdated"
            @auto-fit-subform-region="onAutoFitSubformRegion"
            @place-subform-field="placeSubformFieldAt"
            @place-subform-table="placeSubformTableAt"
            @remove-subform-region="onRemoveSubformRegion"
            @remove-subform-field-col="onRemoveSubformFieldCol"
            @move-subform-region="onMoveSubformRegion"
            @clear-content="onClearContent"
            @clear-format="onClearFormat"
            @ai-optimize-selection="onAiOptimizeSelection"
            @apply-style-preset="onApplyStylePreset"
            @fit-selection-to-paper="onFitSelectionToPaper"
            @ref-bg-update="onRefBgUpdate"
            @ref-bg-remove="onRefBgRemove"
          />
        </div>
      </div>
    </div>

    <!-- AI 助手：弹窗入口，不占侧栏（入口暂隐，逻辑保留） -->
    <StandardDialog
      v-if="AI_ASSISTANT_VISIBLE"
      v-model="aiHubVisible"
      title="AI 助手"
      width="420px"
      :show-fullscreen="false"
    >
      <div class="ai-hub">
        <p class="ai-hub__desc">
          偶发生成/优化排版；应用到画布后请
          <strong>保存模板</strong>
          ，以后打印直接用模板，不再消耗 AI。
        </p>
        <p v-if="!dashScopeReady" class="ai-hub__hint ai-hub__hint--warn">
          AI 排版暂不可用：未配置服务密钥，请联系管理员。
        </p>
        <ElButton
          type="primary"
          class="ai-hub__btn"
          :disabled="!dashScopeReady"
          @click="
            aiHubVisible = false;
            openAiChat();
          "
        >
          <ElIcon class="mr-4px"><ChatDotSquare /></ElIcon>
          对话排版
        </ElButton>
        <ElButton
          class="ai-hub__btn"
          :disabled="!dashScopeReady"
          @click="
            aiHubVisible = false;
            aiConfigVisible = true;
          "
        >
          <ElIcon class="mr-4px"><MagicStick /></ElIcon>
          AI 自动排版
        </ElButton>
        <ElButton
          class="ai-hub__btn"
          :disabled="!dashScopeReady || !hasMultiCellSelection"
          @click="
            aiHubVisible = false;
            onAiOptimizeSelection();
          "
        >
          <ElIcon class="mr-4px"><Brush /></ElIcon>
          AI 优化选区样式
        </ElButton>
        <p v-if="dashScopeReady && !hasMultiCellSelection" class="ai-hub__hint">
          优化选区前请先框选多个单元格
        </p>
        <ElButton
          v-if="aiSnapshot"
          type="warning"
          plain
          class="ai-hub__btn"
          @click="
            aiHubVisible = false;
            onAiRollback();
          "
        >
          回退上次 AI 排版
        </ElButton>
      </div>
    </StandardDialog>

    <!-- Template list dialog -->
    <TemplateListDialog
      v-model="templateListVisible"
      :system-id="props.systemId"
      :column-id="props.columnId"
      :persist="persist"
      :dev-mode="devMode"
      :cloning="cloning"
      :opening-id="openingTemplateId"
      @select="onSelectTemplate"
      @clone="onCloneTemplate"
      @open-preset-library="openPresetLibrarySafe"
    />

    <PresetLibraryDialog v-model="presetLibraryVisible" @pick="onPresetPick" />

    <AddMissingFieldsDialog
      v-model="addMissingFieldsVisible"
      :system-id="props.systemId"
      :column-id="props.columnId"
      :fields="fields"
      :missing="missingFieldRefs"
      :template-data="addMissingTemplateData"
      :template-name="addMissingTemplateName"
      @applied="onAddMissingApplied"
      @closed="onAddMissingDialogClosed"
    />

    <!-- Header/Footer dialog -->
    <HeaderFooterDialog
      v-model="headerFooterVisible"
      :fields="fields"
      :col-count="SHEET_DEFAULTS.cols"
      :page-header="state.pageHeader"
      :page-footer="state.pageFooter"
      @save="onHeaderFooterSave"
    />

    <!-- Print preview dialog -->
    <PrintPreviewDialog
      v-if="previewData"
      v-model="printPreviewVisible"
      dialog-title="模板预览"
      :template-data="previewData"
      :template-name="persist.templateName.value"
      :template-id="persist.templateId.value"
      :system-id="props.systemId"
      :fields="fields"
      :instance-data="previewInstanceData"
      :instance-batch="previewInstanceBatch"
      :using-built-in-demo="usingBuiltInDemo"
      :has-real-preview-data="hasRealPreviewData"
      :preview-data-source="previewDataSource"
      :empty-as-placeholder="true"
      :demo-tier="demoTier"
      @update:demo-tier="demoTier = $event"
      @update:preview-data-source="previewDataSource = $event"
    />

    <!-- Full Schema dialog -->
    <StandardDialog
      v-model="schemaDialogVisible"
      title="打印模板完整 Schema"
      width="800px"
      :show-fullscreen="false"
    >
      <ElInput v-model="schemaDraft" type="textarea" :rows="24" class="schema-textarea" />
      <template #footer>
        <div class="schema-dialog-footer">
          <ElButton @click="schemaDialogVisible = false">关闭</ElButton>
          <ElButton @click="resetSchemaDraft">重置</ElButton>
          <ElButton @click="copySchemaText">复制</ElButton>
          <ElButton type="primary" @click="applySchemaChanges">保存并应用</ElButton>
        </div>
      </template>
    </StandardDialog>

    <!-- AI Layout config dialog -->
    <AiLayoutConfigDialog
      v-model="aiConfigVisible"
      :fields="fields"
      :system-id="props.systemId"
      :column-id="props.columnId"
      :form-title="formTitle"
      @submit="onAiConfigSubmit"
    />

    <!-- AI Requirement Chat dialog -->
    <AiRequirementChatDialog
      v-model="aiChatVisible"
      :fields="fields"
      :system-id="props.systemId"
      :column-id="props.columnId"
      :form-title="formTitle"
      :messages="cozeChat.messages.value"
      :status="cozeChat.status.value"
      :error-message="cozeChat.errorMessage.value"
      @send="onChatSend"
      @reset="onChatReset"
      @generate-direct="onRequirementGenerateDirect"
      @use-requirement="onRequirementGenerateDirect"
    />

    <!-- AI Layout stream dialog -->
    <AiLayoutStreamDialog
      v-model="aiStreamVisible"
      :status="coze.status.value"
      :events="coze.events.value"
      :error-message="coze.errorMessage.value"
      :final-output="coze.finalOutput.value"
      @cancel="onAiCancel"
      @retry="onAiRetry"
      @import="onAiImport"
    />

    <!-- AI Selection Optimize stream dialog -->
    <AiLayoutStreamDialog
      v-model="optimizeStreamVisible"
      :status="optimizeCoze.status.value"
      :events="optimizeCoze.events.value"
      :error-message="optimizeCoze.errorMessage.value"
      :final-output="optimizeCoze.finalOutput.value"
      @cancel="onOptimizeCancel"
      @retry="onOptimizeRetry"
      @import="onOptimizeImport"
    />
  </div>
</template>

<style scoped lang="scss">
.print-template-editor {
  display: flex;
  flex-direction: column;
  height: 100%;
  width: 100%;
  overflow: hidden;
  background: #f1f3f4;
}

/* ---- Header ---- */
.pt-header {
  display: flex;
  align-items: center;
  height: 48px;
  padding: 0 20px;
  background: #fff;
  border-bottom: 1px solid #e8eaed;
  flex-shrink: 0;
}

.pt-local-banner {
  flex-shrink: 0;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 4px 20px;
  background: var(--el-fill-color-light);
  border-bottom: 1px solid var(--el-border-color-lighter);
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.4;
}

.pt-local-banner__dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: var(--el-color-warning);
  flex-shrink: 0;
}

.pt-local-banner__text {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.pt-local-banner__retry {
  flex-shrink: 0;
}

.pt-header__back {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  border: none;
  background: transparent;
  color: #5f6368;
  font-size: 13px;
  cursor: pointer;
  padding: 4px 8px;
  border-radius: 6px;
  transition: background 0.15s;

  &:hover {
    background: #f1f3f4;
  }

  .el-icon {
    font-size: 16px;
  }
}

.pt-header__title {
  flex: 1;
  font-size: 14px;
  font-weight: 600;
  color: #202124;
  padding-left: 4px;
}

.pt-header__form-name {
  font-weight: 400;
  color: #5f6368;
  font-size: 13px;
}

.pt-header__synced {
  margin-left: 6px;
  font-weight: 400;
  font-size: 12px;
  color: #80868b;
}

.pt-header__sync-status {
  margin-left: 6px;
  font-weight: 400;
  font-size: 12px;
  color: #80868b;
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.pt-header__sync-status--saving {
  color: var(--el-color-primary);
}

.pt-header__sync-status--dirty {
  color: #b06000;
}

.pt-header__sync-status--ok {
  color: #80868b;
}

.pt-header__dirty-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #f59e0b;
  flex-shrink: 0;
}

.pt-header__actions {
  display: flex;
  gap: 8px;
  flex-shrink: 0;
  align-items: center;
}

.pt-autosave-hint {
  margin-left: 4px;
  font-size: 11px;
  opacity: 0.7;
  font-weight: 400;
}

/* ---- Body ---- */
.pt-body {
  display: flex;
  flex: 1;
  min-height: 0;
  overflow: hidden;
}

.pt-sidebar {
  width: 260px;
  flex-shrink: 0;
  border-right: 1px solid #e8eaed;
  background: #f8f9fa;
  overflow: hidden;
  display: flex;
  flex-direction: column;
}

.pt-main {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  overflow: hidden;
  background: #fff;
  position: relative;
}

.pt-main-loading {
  position: absolute;
  inset: 0;
  z-index: 30;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(255, 255, 255, 0.72);
  color: var(--el-text-color-secondary);
  font-size: 13px;
}

.pt-mismatch-banner {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  padding: 8px 16px;
  background: #fff7ed;
  border-bottom: 1px solid #fed7aa;
  color: #9a3412;
  font-size: 12px;
  line-height: 1.4;

  > span {
    flex: 1;
    min-width: 200px;
  }
}

.pt-toolbar-shell {
  flex-shrink: 0;
  width: 100%;
  min-width: 0;
  max-width: 100%;
  overflow: visible;
  border-bottom: 1px solid #e8eaed;
  background: #fff;
  box-sizing: border-box;
}

.pt-grid-area {
  flex: 1;
  min-height: 0;
  overflow: auto;
  padding: 16px;
  background: #f1f3f4;
}

/* ---- AI Hub dialog ---- */
.ai-hub {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.ai-hub__desc {
  margin: 0 0 4px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
  line-height: 1.5;
}

.ai-hub__btn {
  width: 100%;
  justify-content: flex-start;
}

.ai-hub__hint {
  margin: -4px 0 0;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}

.ai-hub__hint--warn {
  margin: 0;
  color: var(--el-color-warning-dark-2);
  background: var(--el-color-warning-light-9);
  padding: 8px 10px;
  border-radius: 6px;
  line-height: 1.5;
}

.ai-hub__hint--warn code {
  font-size: 11px;
}

/* ---- Schema dialog ---- */
.schema-textarea :deep(.el-textarea__inner) {
  font-family: 'Consolas', 'Monaco', 'Courier New', monospace;
  font-size: 12px;
  line-height: 1.5;
}

.schema-dialog-footer {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
}
</style>

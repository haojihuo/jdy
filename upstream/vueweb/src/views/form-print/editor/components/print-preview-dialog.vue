<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { Download, Printer } from '@element-plus/icons-vue';
import { useAuthStore } from '@/store/modules/auth';
import StandardDialog from '@/components/common/standard-dialog.vue';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import type { FormInstanceData } from '@/views/form-print/types/instance';
import {
  PREVIEW_DEMO_TIER_ROWS,
  PREVIEW_DEMO_TIER_SELECT_OPTIONS,
} from '@/views/form-print/service/preview-demo-instance';
import {
  collectTemplateQrConfigIdsByKind,
  formInstanceRecordId,
  isFieldCodeQrBinding,
  issueEntryQrPreviewOverlay,
  issueQrPrintRootsForInstances,
  templateHasFieldCodeQr,
} from '@/views/form-print/service/qr-studio-print';
import {
  emptySubformPlaceholder,
  fieldQrEditorTipPageUrl,
  fieldQrNeedCubeDataBanner,
} from '@/views/form-print/service/user-facing-messages';
import { encodeQrDataUrl } from '@/views/form-print/utils/qr-encode';
import type { Cell, CellStyle, MergeRegion, PageHeaderFooter, TemplateData } from '../types';
import type { PreviewBlock, PreviewCell, PreviewHeaderBand } from '../utils/preview-expand-types';
import { expandLooseSubformRows } from '../utils/preview-loose-subform-expand';
import {
  type SubformRegionExpandCtx,
  expandSubformRowsV2,
  joinSubformRecords,
} from '../utils/preview-subform-region-expand';
import {
  buildMergeMap,
  colLeftPx,
  collectMaxRowHeights,
  collectMaxRowLineHeights,
  computeFillImageSlice,
  estimateTextLines,
  findFillImageMergeBlockAt,
  findLastUsedCol,
  findLastUsedColOutsideFillBands,
  findLastUsedRow,
  galleryWidthMmOf,
  getCollapsedRowVerticalBorderOverheadPx,
  measurePreviewSliceBudget,
  previewLineHeightPx,
  pxToMm,
  resolveBandPaintSpan,
  resolveMeasuredPreviewRowHeight,
  resolveMergeOnPage,
  resolvePaintColWidths,
  resolvePreviewRowLineHeightPx,
  resolvePreviewRowMeasuredCellHeight,
  rowNeedsMeasuredContentHeight,
  shouldCommitPreviewPage,
  shouldMovePreviewRowToNextPage,
  sliceRowAcrossPages,
  sumColWidth,
  textForHeightEstimate,
} from '../utils/preview-page-geometry';
import {
  previewCellBorderCss as cellBorderCss,
  previewCellCssStyle as cellCssStyle,
  removeDuplicateTopBorder,
} from '../utils/preview-cell-style';
import {
  cellUsesFillSlotImage,
  isFillSlotImageConfig,
  resolveObjectPosition,
} from '../utils/image-fill-slot';
import { isImageFieldCell } from '../utils/sheet-cell-display';
import { evaluateFormula } from '../composables/use-formula-engine';
import { jdy2SanitizeHtml } from '@/utils/jdy2-safe-url'; // jdy2-audit: Z-108 import
import {
  type PrintFormatContext,
  buildFieldMap,
  formatPrintValue,
} from '../utils/print-value-formatter';
import {
  buildFieldKeyAliasMap,
  lookupRecordValue,
  lookupRecordValueLoose,
  mirrorSubformValueKeys,
} from '../utils/print-instance-lookup';
import { resolveSystemFieldValue } from '../utils/system-field-resolver';
import { usePrintDataResolver } from '../composables/use-print-data-resolver';
import {
  getPaperSizeMm,
  getPreviewPaginationBodyHeightPx,
  getPrintableContentSizePx,
} from '../utils/paper-size';

defineOptions({ name: 'PrintPreviewDialog' });

const props = defineProps<{
  templateData: TemplateData;
  templateName: string;
  templateId: number | null;
  /** 保留兼容；截图导出走预览页，不依赖打印服务 */
  systemId?: number | null;
  fields: PersistedFieldSchema[];
  instanceData?: FormInstanceData | null;
  /** 多份单据连续预览（自动接排）；有值时优先于单份 instanceData */
  instanceBatch?: FormInstanceData[] | null;
  /** 当前是否在用内置演示数据（非真实单据） */
  usingBuiltInDemo?: boolean;
  /** 栏目是否有可预览的近期真实单据（用于切换按钮启用态） */
  hasRealPreviewData?: boolean;
  /** 预览数据源：近期单据 / 演示数据 */
  previewDataSource?: 'recent' | 'demo';
  /**
   * 配置页模板预览：字段无值时显示 {{标签}}，避免纸面空白。
   * 批量真打勿开（空值应如实为空）。
   */
  emptyAsPlaceholder?: boolean;
  /** 弹窗标题；配置页用「模板预览」，批量打印可用「打印预览」 */
  dialogTitle?: string;
  /**
   * 非演示数据时的单据来源。
   * recent：配置页近期单据；selected：运行页勾选的单据。
   */
  previewRecordSource?: 'recent' | 'selected';
  /** 演示明细行数档位（仅 usingBuiltInDemo 时有效） */
  demoTier?: 'short' | 'medium' | 'long';
}>();

const emit = defineEmits<{
  'update:demoTier': [value: 'short' | 'medium' | 'long'];
  'update:previewDataSource': [value: 'recent' | 'demo'];
}>();

const previewRecordCaption = computed(() => {
  if (props.usingBuiltInDemo) {
    return {
      text: `· 演示数据${props.hasRealPreviewData === false ? '·暂无单据' : ''}`,
      title:
        props.hasRealPreviewData === false
          ? '栏目暂无真实单据，当前为演示数据'
          : '当前为演示数据，可切回近期单据',
    };
  }
  if (props.previewRecordSource === 'selected') {
    return {
      text: '· 所选单据',
      title: '当前预览的是列表里勾选的单据',
    };
  }
  return {
    text: '· 最近真实单据',
    title: '使用本栏目最近更新的真实单据预览排版',
  };
});

const browserPrintTitle = computed(() => {
  const source = props.usingBuiltInDemo
    ? '用演示数据'
    : props.previewRecordSource === 'selected'
      ? '用所选单据'
      : '用近期单据';
  return `${source}浏览器打印；需要 PDF 时选择“另存为 PDF”，边距选“无”`;
});

/** 子表无行时的占位文案（真实单据 vs 演示） */
function emptySfText(): string {
  return emptySubformPlaceholder(Boolean(props.usingBuiltInDemo));
}

const visible = defineModel<boolean>({ required: true });
/** 预览固定全屏，避免关闭后变成小弹窗 */
const fullscreen = ref(true);
const previewRef = ref<HTMLDivElement | null>(null);
const exporting = ref(false);
// 暂停不稳定的截图式 PDF 导出；待外部图片跨域读取完成实际验收后再开放。
const pdfExportEnabled = false;

const demoRowHint = computed(
  () =>
    PREVIEW_DEMO_TIER_ROWS[(props.demoTier || 'medium') as keyof typeof PREVIEW_DEMO_TIER_ROWS] ??
    10,
);

function onDemoTierChange(v: string | number | boolean | undefined): void {
  if (v === 'short' || v === 'medium' || v === 'long') {
    emit('update:demoTier', v);
  }
}

function onPreviewDataSourceChange(v: string | number | boolean | undefined): void {
  if (v === 'recent' || v === 'demo') {
    emit('update:previewDataSource', v);
  }
}

watch(visible, (open) => {
  if (open) fullscreen.value = true;
});

const authStore = useAuthStore();
/** QRStudio 签发结果：recordId → qrUrl / imageUrl */
const qrIssuedRoots = ref<Map<string, Record<string, unknown>>>(new Map());
/** 真实取码进行中（不伪造成功态） */
const qrIssuing = ref(false);
/** 本轮取码后仍有格子缺码 */
const qrIssueIncomplete = ref(false);
/** 字段值即码：真实编码缓存 */
const qrImageMap = ref<Map<string, string>>(new Map());
const qrImagePending = new Set<string>();

function qrImageCacheKey(text: string, size: number): string {
  return `${Math.max(64, Math.round(size))}\0${text}`;
}

function isQrPlaceholderText(text: string): boolean {
  const t = text.trim();
  if (!t) return true;
  if (t.startsWith('{{') && t.endsWith('}}')) return true;
  if (t === '[二维码]' || t === '[入口码]') return true;
  return false;
}

const previewHasFieldCodeQr = computed(() => templateHasFieldCodeQr(props.templateData || {}));
const showFieldQrNeedCubeHint = computed(
  () => Boolean(props.usingBuiltInDemo) && previewHasFieldCodeQr.value,
);

function lookupQrImage(text: string, size: number): string | undefined {
  return qrImageMap.value.get(qrImageCacheKey(text, size));
}

function requestQrImage(text: string, size: number): void {
  const payload = text.trim();
  if (isQrPlaceholderText(payload)) return;
  const key = qrImageCacheKey(payload, size);
  if (qrImageMap.value.has(key) || qrImagePending.has(key)) return;
  qrImagePending.add(key);
  void encodeQrDataUrl(payload, size)
    .then((url) => {
      const next = new Map(qrImageMap.value);
      next.set(key, url);
      qrImageMap.value = next;
    })
    .catch(() => {
      /* 编不出就不画假图 */
    })
    .finally(() => {
      qrImagePending.delete(key);
    });
}

function issuedQrValue(recordId: string, key: string, cfgId?: string): string {
  const pick = (overlay: Record<string, unknown> | undefined): string => {
    if (!overlay) return '';
    if (cfgId) {
      const scoped = overlay[`${key}:${cfgId}`];
      if (scoped != null && String(scoped).trim()) return String(scoped);
    }
    const plain = overlay[key];
    return plain != null && String(plain).trim() ? String(plain) : '';
  };
  const direct = pick(recordId ? qrIssuedRoots.value.get(recordId) : undefined);
  if (direct) return direct;
  // 入口码可能挂在 _preview_ 或任意一份 overlay 上（不依赖单据 id）
  for (const overlay of qrIssuedRoots.value.values()) {
    const hit = pick(overlay);
    if (hit) return hit;
  }
  return '';
}

let qrIssueSeq = 0;
watch(
  () =>
    [
      visible.value,
      props.usingBuiltInDemo,
      props.templateData,
      props.instanceData,
      props.instanceBatch,
    ] as const,
  async () => {
    qrIssueSeq += 1;
    const seq = qrIssueSeq;
    if (!visible.value) {
      qrIssuedRoots.value = new Map();
      qrIssuing.value = false;
      qrIssueIncomplete.value = false;
      return;
    }
    const { entryIds, fieldIds } = collectTemplateQrConfigIdsByKind(props.templateData);
    const instances =
      props.instanceBatch && props.instanceBatch.length > 0
        ? props.instanceBatch
        : props.instanceData
          ? [props.instanceData]
          : [];
    if (!entryIds.length && !fieldIds.length) {
      qrIssuedRoots.value = new Map();
      qrIssuing.value = false;
      qrIssueIncomplete.value = false;
      return;
    }
    qrIssuing.value = true;
    qrIssueIncomplete.value = false;
    try {
      const companyId = authStore.userInfo.companyId ?? undefined;
      const entryOverlay = entryIds.length
        ? await issueEntryQrPreviewOverlay({ qrConfigIds: entryIds, companyId })
        : {};
      if (seq !== qrIssueSeq) return;

      const next = new Map<string, Record<string, unknown>>();
      // 字段码：仅真实单据签发；演示/无单据不签发（格子编码 tip 页）
      if (!props.usingBuiltInDemo && fieldIds.length && instances.length) {
        const fieldMap = await issueQrPrintRootsForInstances({
          qrConfigIds: fieldIds,
          instances,
          companyId,
        });
        if (seq !== qrIssueSeq) return;
        for (const [rid, ov] of fieldMap) {
          next.set(rid, { ...entryOverlay, ...ov });
        }
      }

      const recordIds = [...new Set(instances.map((i) => formInstanceRecordId(i)).filter(Boolean))];
      const attachIds = recordIds.length > 0 ? recordIds : ['_preview_'];
      for (const rid of attachIds) {
        next.set(rid, { ...entryOverlay, ...(next.get(rid) ?? {}) });
      }

      qrIssuedRoots.value = next;

      let incomplete = false;
      if (entryIds.length) {
        for (const cfgId of entryIds) {
          const url = String(entryOverlay[`qrUrl:${cfgId}`] ?? '').trim();
          const img = String(entryOverlay[`imageUrl:${cfgId}`] ?? '').trim();
          if (!url && !img) {
            incomplete = true;
            break;
          }
        }
      }
      if (!incomplete && !props.usingBuiltInDemo && fieldIds.length) {
        for (const rid of recordIds) {
          const overlay = next.get(rid);
          if (!overlay) {
            incomplete = true;
            break;
          }
          for (const cfgId of fieldIds) {
            const url = String(overlay[`qrUrl:${cfgId}`] ?? '').trim();
            const img = String(overlay[`imageUrl:${cfgId}`] ?? '').trim();
            if (!url && !img) {
              incomplete = true;
              break;
            }
          }
          if (incomplete) break;
        }
      }
      qrIssueIncomplete.value = incomplete;
    } catch {
      if (seq === qrIssueSeq) {
        qrIssuedRoots.value = new Map();
        qrIssueIncomplete.value = true;
      }
    } finally {
      if (seq === qrIssueSeq) qrIssuing.value = false;
    }
  },
  { immediate: true },
);

/** 当前正在排版的那一份实例（多份接排时切换） */
/** 批量排版时按页携带实例，避免共享可变全局导致串单 */
let activePreviewInstance: FormInstanceData | null | undefined = null;

function withPreviewInstance<T>(instance: FormInstanceData | null | undefined, run: () => T): T {
  const prev = activePreviewInstance;
  activePreviewInstance = instance ?? null;
  try {
    return run();
  } finally {
    activePreviewInstance = prev;
  }
}

const printFieldMap = computed(() => buildFieldMap(props.fields as any[]));
const fieldKeyAliases = computed(() => buildFieldKeyAliasMap(props.fields));
const printFieldDefs = computed(() => {
  const uniq = new Map<
    string,
    { code: string; type: string; label: string; specialSettings?: Record<string, unknown> }
  >();
  for (const def of printFieldMap.value.values()) {
    uniq.set(def.code, def);
  }
  return [...uniq.values()];
});
const instancesForResolver = computed(() => {
  if (props.instanceBatch?.length) return props.instanceBatch;
  return props.instanceData ? [props.instanceData] : [];
});

/** 演示假数据自带 name，不打组织接口 */
const resolveRemoteNames = computed(() => !props.usingBuiltInDemo);

const {
  memberNameMap,
  deptNameMap,
  resolving: resolvingNames,
} = usePrintDataResolver({
  fields: printFieldDefs,
  instances: instancesForResolver,
  enabled: resolveRemoteNames,
});

const printFormatCtx = computed<PrintFormatContext>(() => ({
  fieldMap: printFieldMap.value,
  memberNameMap: memberNameMap.value,
  deptNameMap: deptNameMap.value,
}));

const paperSizes: Record<string, { w: number; h: number }> = {
  A4: { w: 210, h: 297 },
  A3: { w: 297, h: 420 },
  A5: { w: 148, h: 210 },
  B5: { w: 176, h: 250 },
};

function getMargins(p: typeof props.templateData.paper) {
  const def = { top: 19.1, bottom: 19.1, left: 17.8, right: 17.8 };
  return p.margins ?? def;
}

const paperOuterStyle = computed(() => {
  const { w, h } = getPaperSizeMm(props.templateData.paper);
  // 固定纸张高度，导出/预览分页尺寸一致（勿只用 minHeight，短内容时纸面会偏矮）
  return {
    width: `${w}mm`,
    height: `${h}mm`,
    minHeight: `${h}mm`,
  };
});

/** 正文区宽度（mm）= 与编辑器红线同源的 rounded printablePx，再转 mm，避免亚像素缝 */
const printableContentWidthMm = computed(() => {
  const printablePx = getPrintableContentSizePx(props.templateData.paper).width;
  return Math.max(1, Number(pxToMm(printablePx).toFixed(4)));
});

const marginStyles = computed(() => {
  const m = getMargins(props.templateData.paper);
  // 上下页眉/页脚区水平内边距与正文左右页边距一致，左/中/右三列才会对齐正文
  return {
    top: {
      height: `${m.top}mm`,
      paddingLeft: `${m.left}mm`,
      paddingRight: `${m.right}mm`,
    },
    bottom: {
      height: `${m.bottom}mm`,
      paddingLeft: `${m.left}mm`,
      paddingRight: `${m.right}mm`,
    },
    left: { width: `${m.left}mm` },
    right: { width: `${m.right}mm` },
  };
});

const paperStyle = computed(() => {
  const p = props.templateData.paper;
  const base = paperSizes[p.type] ?? paperSizes.A4;
  const landscape = p.orientation === 'landscape';
  const w = landscape ? base.h : base.w;
  const h = landscape ? base.w : base.h;
  const m = getMargins(p);
  return {
    width: `${w}mm`,
    minHeight: `${h}mm`,
    padding: `${m.top}mm ${m.right}mm ${m.bottom}mm ${m.left}mm`,
    margin: '0 auto',
  };
});

const pageRule = computed(() => {
  const dims = resolvePaperMm();
  // 页边距已在 .preview-paper 内部画好，@page 再加边距会挤版、改页数
  return `@page { size: ${dims.w}mm ${dims.h}mm; margin: 0; }`;
});

/** 预览顶栏展示的纸张说明（与工具栏纸张设置一致） */
const paperSummaryText = computed(() => {
  const paper = props.templateData.paper;
  const { w, h } = getPaperSizeMm(paper);
  const m = getMargins(paper);
  const orient = paper.orientation === 'landscape' ? '横向' : '纵向';
  const typeLabel =
    paper.type === 'custom' ? `自定义 ${w}×${h}mm` : `${paper.type || 'A4'} ${orient}`;
  return `${typeLabel} · 页边距 上${m.top}/下${m.bottom}/左${m.left}/右${m.right}mm`;
});

function resolvePaperMm(): { w: number; h: number } {
  const p = props.templateData.paper;
  let w: number;
  let h: number;
  if (p.type === 'custom') {
    w = p.customWidth || 210;
    h = p.customHeight || 297;
  } else {
    const base = paperSizes[p.type] ?? paperSizes.A4;
    w = base.w;
    h = base.h;
  }
  if (p.orientation === 'landscape') {
    return { w: h, h: w };
  }
  return { w, h };
}

/** 独立打印文档样式：纸张尺寸来自模板（任意规格），分页按「逻辑页」而非硬编码减高 */
function buildPrintDocumentCss(): string {
  const { w, h } = resolvePaperMm();
  const m = getMargins(props.templateData.paper);
  return `
@page { size: ${w}mm ${h}mm; margin: 0; }
html, body {
  margin: 0;
  padding: 0;
  background: #fff;
  width: ${w}mm !important;
  min-width: ${w}mm !important;
  max-width: ${w}mm !important;
  height: auto !important;
}
* {
  -webkit-print-color-adjust: exact !important;
  print-color-adjust: exact !important;
  color-adjust: exact !important;
  box-sizing: border-box;
}
.preview-pages {
  display: block;
  width: ${w}mm !important;
  max-width: ${w}mm !important;
  height: auto !important;
  margin: 0;
  padding: 0;
}
/* 高度跟内容走，由 @page 决定纸型；禁止「元素=整页高」触发浏览器多出空白页 */
.preview-paper {
  width: ${w}mm !important;
  height: auto !important;
  min-height: 0 !important;
  max-height: ${h}mm !important;
  box-sizing: border-box !important;
  background: #fff !important;
  box-shadow: none !important;
  margin: 0 !important;
  padding: 0 !important;
  page-break-after: auto !important;
  break-after: auto !important;
  page-break-inside: avoid;
  break-inside: avoid;
  overflow: hidden;
  position: relative;
  display: flex;
  flex-direction: column;
}
.preview-paper + .preview-paper {
  page-break-before: always;
  break-before: page;
}
.preview-paper-guide,
.page-number,
.preview-empty { display: none !important; }
.paper-margin {
  flex-shrink: 0;
  box-sizing: border-box;
  width: 100%;
  align-self: stretch;
}
.paper-margin--top {
  display: flex;
  flex-direction: column;
  justify-content: flex-end;
  border: none !important;
  height: ${m.top}mm;
  padding: 0 ${m.right}mm 0 ${m.left}mm;
  box-sizing: border-box;
}
.paper-margin--bottom {
  display: flex;
  flex-direction: column;
  justify-content: flex-start;
  border: none !important;
  margin-top: auto;
  height: ${m.bottom}mm;
  padding: 0 ${m.right}mm 0 ${m.left}mm;
  box-sizing: border-box;
}
.paper-margin--side { flex-shrink: 0; display: block; }
.paper-content-row {
  flex: 0 0 auto;
  display: flex;
  width: ${w}mm;
  min-height: 0;
}
.paper-content-body {
  flex: 0 0 ${printableContentWidthMm.value}mm;
  width: ${printableContentWidthMm.value}mm !important;
  max-width: ${printableContentWidthMm.value}mm !important;
  min-width: 0;
  overflow: hidden;
}
.watermark-layer {
  position: absolute; inset: 0; z-index: 10; pointer-events: none; overflow: hidden;
  background-repeat: repeat;
}
.preview-table { border-collapse: collapse; table-layout: fixed; }
.preview-table > tbody > tr { box-sizing: border-box; }
.preview-table > tbody > tr > td { box-sizing: border-box; vertical-align: middle; }
/* 表宽按存库列宽；超出可打印宽度由正文容器裁切，不压缩各列。 */
.paper-content-body > .preview-table {
  max-width: none !important;
  margin-left: 0 !important;
  margin-right: 0 !important;
}
.paper-margin--top > .hf-table,
.paper-margin--bottom > .hf-table {
  width: ${printableContentWidthMm.value}mm !important;
  max-width: ${printableContentWidthMm.value}mm !important;
  margin-left: 0 !important;
  margin-right: 0 !important;
}
.hf-table { width: 100% !important; table-layout: fixed !important; border-collapse: collapse; }
.hf-cell { font-size: 10px; color: #666; vertical-align: middle; }
.preview-cell {
  box-sizing: border-box; padding: 2px 4px; font-size: 12px;
  font-family: 'Microsoft YaHei', sans-serif; line-height: 1.4; vertical-align: middle;
  white-space: nowrap; overflow: hidden; text-overflow: clip;
}
.preview-cell--wrap {
  white-space: pre-wrap; word-break: break-word; overflow-wrap: break-word; overflow: visible;
}
/* 跨页切片必须裁切，否则 wrap 的 overflow:visible 会把邻片文字画进本页造成重叠 */
.preview-cell--sliced {
  overflow: hidden !important;
  vertical-align: top !important;
  padding: 0 !important;
}
.preview-cell__clip--active {
  box-sizing: border-box;
  width: 100%;
  overflow: hidden;
}
.preview-cell--sliced .preview-cell__shift {
  padding: 2px 4px;
  box-sizing: border-box;
}
.preview-cell--fill-image {
  padding: 0 !important; line-height: 0; overflow: hidden !important; vertical-align: top;
  position: relative; box-sizing: border-box;
}
.preview-fill-image-slot {
  position: relative; width: 100%; overflow: hidden; line-height: 0;
}
.preview-fill-image-slot--merge {
  position: absolute; left: 0; right: 0; top: 0; width: 100%;
}
.preview-cell--fill-image > img,
.preview-fill-image-slot > img {
  position: absolute; inset: 0; display: block; width: 100%; height: 100%;
  max-width: none !important; max-height: none !important;
  object-fit: cover; object-position: center;
}
.preview-fill-image-slot--sliced > img {
  inset: auto !important; left: 0; right: 0; max-width: none !important; max-height: none !important;
}
.preview-cell--image-gallery {
  white-space: normal !important; overflow: visible !important; vertical-align: top;
}
.print-richtext { max-width: 100%; }
.print-image-gallery {
  display: flex; flex-wrap: wrap; align-items: flex-start; gap: 8px;
  max-width: none; white-space: normal; line-height: 0; box-sizing: border-box;
}
.print-image-gallery__slot {
  display: block; flex: 0 0 auto; background: #f1f5f9; overflow: hidden; border-radius: 2px; line-height: 0;
}
.print-image-gallery__img {
  display: block; max-width: 160px !important; max-height: 120px !important;
  width: auto; height: auto; object-fit: contain;
}
img { max-width: 100%; }
.print-image-gallery img {
  max-width: 160px !important; max-height: 120px !important; width: auto !important; height: auto !important;
}
.print-image-gallery--column { flex-direction: column; }
.print-image-gallery--thumb .print-image-gallery__img,
.print-image-gallery--thumb img { max-width: 72px !important; max-height: 72px !important; }
`.trim();
}

function onGalleryImgLoad(e: Event): void {
  (e.target as HTMLImageElement | null)?.classList.add('is-loaded');
}

/** 缓存命中时可能不触发 load，挂载时补上可见态 */
function markGalleryImgIfComplete(el: unknown): void {
  const img = el as HTMLImageElement | null;
  if (img?.complete && img.naturalWidth > 0) img.classList.add('is-loaded');
}

function onPrint(): void {
  const el = previewRef.value;
  if (!el) return;

  const paper = props.templateData.paper;
  const { w, h } = resolvePaperMm();
  const paperLabel =
    paper.type === 'custom'
      ? `自定义 ${w}×${h}mm`
      : `${paper.type || 'A4'}${paper.orientation === 'landscape' ? ' 横向' : ' 纵向'}`;

  // 浏览器无法强制 1:1，打印前提示用户核对实际纸张和缩放设置。
  void import('element-plus').then(({ ElMessage }) => {
    ElMessage({
      type: 'warning',
      duration: 8000,
      message: `需要 PDF 时，请在浏览器打印目标中选择「另存为 PDF」。并确认边距「无」、缩放「实际大小」（网页无法强制）。纸张 ${paperLabel}。`,
    });
  });

  // 独立 iframe 隔离宿主页面；复用预览已分页的 DOM 和表宽，避免输出入口再次改写表格几何。
  const css = buildPrintDocumentCss();
  const title = (props.templateName || '打印模板').replace(/[<>&"]/g, '');
  const { w: paperWmm, h: paperHmm } = resolvePaperMm();
  const printableWidth = printableContentWidthMm.value;
  const papers = el.querySelectorAll('.preview-paper');
  const bodyHtml = papers.length
    ? Array.from(papers)
        .map((n) => {
          const node = n.cloneNode(true) as HTMLElement;
          // 打印页按内容流布局，由 @page 决定纸高；纸张外尺寸和正文区重新锁定。
          node.style.removeProperty('height');
          node.style.removeProperty('min-height');
          node.style.removeProperty('max-height');
          node.style.removeProperty('margin');
          node.style.removeProperty('padding');
          node.style.width = `${paperWmm}mm`;
          node.style.maxWidth = `${paperWmm}mm`;
          node.style.boxSizing = 'border-box';
          node.querySelectorAll('.preview-paper-guide').forEach((g) => g.remove());
          node.querySelectorAll('.page-number').forEach((g) => g.remove());
          node.querySelectorAll<HTMLElement>('.paper-content-row').forEach((row) => {
            row.style.width = `${paperWmm}mm`;
            row.style.flex = '0 0 auto';
            row.style.display = 'flex';
          });
          node.querySelectorAll<HTMLElement>('.paper-content-body').forEach((body) => {
            body.style.width = `${printableWidth}mm`;
            body.style.maxWidth = `${printableWidth}mm`;
            body.style.flex = `0 0 ${printableWidth}mm`;
            body.style.overflow = 'hidden';
          });
          node
            .querySelectorAll<HTMLElement>('.paper-content-body > .preview-table')
            .forEach((table) => {
              // 列宽与预览/编辑器保持一致，超出的部分交给正文容器裁切。
              const w = Number.parseFloat(table.style.width) || printableWidth;
              table.style.width = `${w}mm`;
              table.style.maxWidth = 'none';
              table.style.marginLeft = '0';
              table.style.marginRight = '0';
            });
          node
            .querySelectorAll<HTMLElement>(
              '.paper-margin--top > .hf-table, .paper-margin--bottom > .hf-table',
            )
            .forEach((table) => {
              table.style.width = `${printableWidth}mm`;
              table.style.maxWidth = `${printableWidth}mm`;
              table.style.marginLeft = '0';
              table.style.marginRight = '0';
            });
          return node.outerHTML;
        })
        .join('')
    : el.innerHTML;
  const html = `<!DOCTYPE html><html><head><meta charset="utf-8"><title>${title}</title><style>${css}</style></head><body><div class="preview-pages">${bodyHtml}</div></body></html>`;

  const prev = document.getElementById('print-template-silent-frame');
  if (prev) prev.remove();

  const iframe = document.createElement('iframe');
  iframe.id = 'print-template-silent-frame';
  iframe.setAttribute('aria-hidden', 'true');
  // 不可用 0×0：部分浏览器会按零尺寸算布局，打印时整页被缩小，四周出现假空白。
  iframe.style.cssText = `position:fixed;left:-10000px;top:0;width:${paperWmm}mm;height:${paperHmm}mm;border:0;opacity:0;pointer-events:none;`;
  document.body.appendChild(iframe);

  const doc = iframe.contentDocument || iframe.contentWindow?.document;
  if (!doc) {
    iframe.remove();
    window.print();
    return;
  }

  doc.open();
  doc.write(html);
  doc.close();

  const cleanup = () => {
    const node = document.getElementById('print-template-silent-frame');
    if (node) {
      try {
        node.remove();
      } catch {
        /* ignore */
      }
    }
  };

  const run = () => {
    try {
      iframe.contentWindow?.focus();
      iframe.contentWindow?.print();
    } catch {
      window.print();
    }
    iframe.contentWindow?.addEventListener?.('afterprint', cleanup, { once: true });
    setTimeout(cleanup, 1500);
  };

  setTimeout(run, 50);
}

/** 页码依赖分页结果。正文在切页前解析，先留占位，分页后由 previewPagesWithHf 再填。 */
const PAGE_FIELD_PLACEHOLDER: Record<string, string> = {
  page_number: '{{当前页码}}',
  pageNumber: '{{当前页码}}',
  当前页码: '{{当前页码}}',
  页码: '{{页码}}',
  total_pages: '{{总页数}}',
  totalPages: '{{总页数}}',
  总页数: '{{总页数}}',
};

function systemFieldValue(key: string, pageCtx?: { page: number; total: number }): string {
  if (!pageCtx) {
    const pending = PAGE_FIELD_PLACEHOLDER[key];
    if (pending) return pending;
  }
  // 配置页演示预览：系统字段也填演示值（含页码），方便对版；批量打印仍走真实解析
  return resolveSystemFieldValue(key, {
    placeholderMode: false,
    instance: activePreviewInstance ?? props.instanceData,
    fields: props.fields,
    platformUserNameMap: memberNameMap.value,
    page: pageCtx?.page,
    totalPages: pageCtx?.total,
  });
}

/** 明文占位 ${printDate} 等（种子模板未绑 system binding 时兜底） */
function resolvePlainPlaceholders(text: string): string {
  if (!text || !text.includes('${')) return text;
  return text.replace(/\$\{([a-zA-Z_][a-zA-Z0-9_]*)\}/g, (full, key: string) => {
    if (key === 'printDate' || key === 'print_date') return systemFieldValue('print_date');
    if (key === 'printUser' || key === 'print_user') return systemFieldValue('created_by');
    if (key === 'printNo' || key === 'print_no') return systemFieldValue('serial_number');
    const mapped = systemFieldValue(key);
    return mapped.startsWith('{{') ? full : mapped;
  });
}

function demoFallbackValue(fieldCode: string, fieldLabel?: string): string {
  const label = String(fieldLabel || fieldCode || '字段').trim() || '字段';
  return `【演示】${label}-1`;
}

/** 配置页/演示：空值不留白；批量真打：允许空 */
function shouldFillEmptyPlaceholder(): boolean {
  return Boolean(props.emptyAsPlaceholder || props.usingBuiltInDemo);
}

function isBlankPrintValue(value: unknown): boolean {
  if (value === null || value === undefined || value === '') return true;
  if (Array.isArray(value) && value.length === 0) return true;
  return false;
}

/** 字段槽位占位：演示文案或 {{标签}} */
function fieldSlotPlaceholder(fieldCode: string, fieldLabel?: string): string {
  if (props.usingBuiltInDemo) return demoFallbackValue(fieldCode, fieldLabel);
  const label = String(fieldLabel || fieldCode || '字段').trim() || '字段';
  return `{{${label}}}`;
}

/** 真实/演示共用：把残留 {{中文名}} 尽量解析掉（页码等依赖 pageCtx） */
function resolveResidualPlaceholders(
  text: string,
  pageCtx?: { page: number; total: number },
): string {
  if (!text || !text.includes('{{')) return text;
  const sysByLabel: Record<string, string> = {
    创建人: 'created_by',
    填写人: 'created_by',
    创建时间: 'created_at',
    填写时间: 'created_at',
    最后修改时间: 'updated_at',
    流水号: 'serial_number',
    打印日期: 'print_date',
    当前页码: 'page_number',
    页码: 'page_number',
    总页数: 'total_pages',
  };
  return text.replace(/\{\{\s*([^}]+?)\s*\}\}/g, (_full, raw: string) => {
    const inner = String(raw).trim();
    const sysKey = sysByLabel[inner];
    if (sysKey) {
      const v = systemFieldValue(sysKey, pageCtx);
      if (v) return v;
      return shouldFillEmptyPlaceholder() ? demoFallbackValue(inner, inner) : '';
    }
    const label = inner.includes('.') ? inner.split('.').pop()!.trim() : inner;
    const { value, found } = resolveFieldValue(inner, label);
    if (found && !isBlankPrintValue(value)) {
      const formatted = formatPrintValue(inner, value, printFormatCtx.value).text;
      if (formatted) return formatted;
      if (typeof value === 'object' && value) {
        const obj = value as Record<string, unknown>;
        const name = String(obj.name ?? obj.display_name ?? obj.label ?? '').trim();
        if (name) return name;
      }
      return typeof value === 'object' ? '' : String(value);
    }
    if (shouldFillEmptyPlaceholder()) return fieldSlotPlaceholder(inner, label);
    return '';
  });
}

function finalizeDemoText(text: string, pageCtx?: { page: number; total: number }): string {
  return resolveResidualPlaceholders(text, pageCtx);
}

function resolveFieldValue(fieldCode: string, fieldLabel?: string): { value: any; found: boolean } {
  const data = activePreviewInstance ?? props.instanceData;
  const hit = lookupRecordValueLoose(
    data?.root_values,
    fieldCode,
    fieldLabel,
    fieldKeyAliases.value,
    props.fields,
  );

  // 演示：空值用演示文案顶上。真实样例单据：原样返回（空值由 resolveCellContent 填 {{标签}}）
  if (!props.usingBuiltInDemo) return hit;

  if (hit.found && !isBlankPrintValue(hit.value)) return hit;

  return { value: demoFallbackValue(fieldCode, fieldLabel), found: true };
}

interface CellContentResult {
  value: string;
  imgSrc?: string;
  imageUrls?: string[];
  imageLayout?: 'row' | 'column' | 'thumb';
  isHtml: boolean;
  isQrCode?: boolean;
  /** 配置页为真实单据的空字段显示的标签，不代表纸面实际内容。 */
  measureIgnore?: boolean;
}

function resolveCellContent(
  cell: Cell,
  allCells?: Cell[][],
  pageCtx?: { page: number; total: number },
): CellContentResult {
  const finish = (result: CellContentResult): CellContentResult => {
    if (result.imgSrc) return result;
    return { ...result, value: resolveResidualPlaceholders(result.value, pageCtx) };
  };

  // 子表扩行烘焙的图片（binding 已清空）
  if (cell.previewMedia?.imageUrls && cell.previewMedia.imageUrls.length > 1) {
    return {
      value: '',
      imageUrls: cell.previewMedia.imageUrls,
      imageLayout: cell.previewMedia.layout ?? 'row',
      isHtml: false,
    };
  }
  if (cell.previewMedia?.imageUrl) {
    return { value: '', imgSrc: cell.previewMedia.imageUrl, isHtml: false };
  }
  if (cell.previewAsHtml) {
    // jdy2-audit: Z-108 sanitize —— previewAsHtml 可能是模板 JSON 里自带的，不能假定它已经净化过
    return finish({ value: jdy2SanitizeHtml(cell.value), isHtml: true });
  }

  if (cell.binding) {
    if (cell.binding.type === 'static_image') {
      return {
        value: '',
        imgSrc: cell.binding.dataUrl || '',
        isHtml: false,
      };
    }
    if (cell.binding.type === 'field') {
      const { value, found } = resolveFieldValue(cell.binding.fieldCode, cell.binding.fieldLabel);
      if (found) {
        const result = formatPrintValue(
          cell.binding.fieldCode,
          value,
          printFormatCtx.value,
          cell.binding.fieldType,
        );
        if (result.imageUrls && result.imageUrls.length > 1) {
          return {
            value: '',
            imageUrls: result.imageUrls,
            imageLayout: cell.binding.imageConfig?.layout ?? 'row',
            isHtml: false,
          };
        }
        if (result.isImage && result.imageUrl) {
          return { value: '', imgSrc: result.imageUrl, isHtml: false };
        }
        let text = result.text;
        const isHtml = result.isHtml;
        // 历史/异常：gallery HTML 绝不能当纯文本或富文本露出
        if (
          typeof text === 'string' &&
          (text.includes('print-image-gallery') || text.includes('<div class="print-i'))
        ) {
          if (result.imageUrls && result.imageUrls.length) {
            return {
              value: '',
              imageUrls: result.imageUrls,
              imageLayout: cell.binding.imageConfig?.layout ?? 'row',
              imgSrc: result.imageUrls.length === 1 ? result.imageUrls[0] : undefined,
              isHtml: false,
            };
          }
          text = '';
        }
        // 0 / false 等也要显示；format 空串时尽量回退可读文案（勿 JSON.stringify）
        if (!text && !isBlankPrintValue(value)) {
          if (typeof value === 'object' && value && !Array.isArray(value)) {
            const obj = value as Record<string, unknown>;
            text = String(obj.name ?? obj.display_name ?? obj.label ?? '').trim();
          } else if (value === 0 || value === false) {
            text = String(value);
          } else if (typeof value !== 'object') {
            text = String(value);
          }
        }
        // 配置页模板预览：空值不留白（含首条真实单据里未填的图片/附件/关联等）
        if (!text && shouldFillEmptyPlaceholder()) {
          return finish({
            value: fieldSlotPlaceholder(cell.binding.fieldCode, cell.binding.fieldLabel),
            isHtml: false,
            measureIgnore: !props.usingBuiltInDemo,
          });
        }
        return finish({ value: text, isHtml });
      }
      return finish({
        value: shouldFillEmptyPlaceholder()
          ? fieldSlotPlaceholder(cell.binding.fieldCode, cell.binding.fieldLabel)
          : '',
        isHtml: false,
        measureIgnore: shouldFillEmptyPlaceholder() && !props.usingBuiltInDemo,
      });
    }
    if (cell.binding.type === 'system') {
      return finish({ value: systemFieldValue(cell.binding.systemKey, pageCtx), isHtml: false });
    }
    if (cell.binding.type === 'qrcode') {
      const b = cell.binding as import('../types').QrCodeBinding;
      let qrText = '';
      let imgSrc: string | undefined;
      const cfgId = b.qrConfigId;
      const recordId = formInstanceRecordId(activePreviewInstance ?? props.instanceData);
      const pick = (key: string) => {
        const issued = issuedQrValue(recordId, key, cfgId);
        if (issued) return issued;
        if (cfgId) {
          const scoped = resolveFieldValue(`${key}:${cfgId}`, b.fieldLabel);
          if (scoped.found && scoped.value != null && scoped.value !== '') {
            return String(scoped.value);
          }
        }
        const hit = resolveFieldValue(key, b.fieldLabel);
        if (hit.found && hit.value != null && hit.value !== '') return String(hit.value);
        return '';
      };

      if (b.qrMode === 'entry' || b.qrMode === 'config' || (b.qrMode as string) === 'studio') {
        const imageUrl = pick('imageUrl');
        const qrUrl = pick('qrUrl');
        if (imageUrl) {
          imgSrc = imageUrl;
        } else if (qrUrl) {
          qrText = qrUrl;
          const size = b.size || 60;
          imgSrc = lookupQrImage(qrUrl, size);
          if (!imgSrc) requestQrImage(qrUrl, size);
        } else if (isFieldCodeQrBinding(b) && (props.usingBuiltInDemo || !recordId)) {
          // 仅字段码：无单据时编码移动端提示页；入口码不走这里
          qrText = fieldQrEditorTipPageUrl();
          const size = b.size || 60;
          imgSrc = lookupQrImage(qrText, size);
          if (!imgSrc) requestQrImage(qrText, size);
        } else {
          qrText = `{{${b.qrConfigName || b.label || b.fieldLabel || '二维码'}}}`;
        }
      } else if (b.qrMode === 'field' && b.fieldCode) {
        if (b.subformFieldId) {
          qrText = props.usingBuiltInDemo
            ? demoFallbackValue(b.fieldCode, b.fieldLabel)
            : `{{${b.fieldLabel || b.fieldCode}}}`;
        } else {
          const { value, found } = resolveFieldValue(b.fieldCode, b.fieldLabel);
          qrText = found
            ? String(value)
            : props.usingBuiltInDemo
              ? demoFallbackValue(b.fieldCode, b.fieldLabel)
              : `{{${b.fieldLabel || b.fieldCode}}}`;
        }
        if (!isQrPlaceholderText(qrText)) {
          const size = b.size || 60;
          imgSrc = lookupQrImage(qrText, size);
          if (!imgSrc) requestQrImage(qrText, size);
        }
      } else {
        qrText = b.label || '';
        if (!isQrPlaceholderText(qrText)) {
          const size = b.size || 60;
          imgSrc = lookupQrImage(qrText, size);
          if (!imgSrc) requestQrImage(qrText, size);
        }
      }
      if (imgSrc) {
        return { value: '', imgSrc, isHtml: false, isQrCode: true };
      }
      return finish({
        value: qrText || `{{${b.qrConfigName || b.label || b.fieldLabel || '二维码'}}}`,
        isHtml: false,
        isQrCode: true,
      });
    }
    if (cell.binding.type === 'formula' && allCells) {
      try {
        return finish({ value: evaluateFormula(cell.binding.expression, allCells), isHtml: false });
      } catch {
        return finish({ value: '#ERROR', isHtml: false });
      }
    }
    if (cell.binding.type === 'formula') {
      return finish({ value: `[=${cell.binding.expression}]`, isHtml: false });
    }
  }
  return finish({
    value: (() => {
      const raw = resolvePlainPlaceholders(cell.value || '');
      if (raw.includes('print-image-gallery') || raw.includes('<div class="print-i')) return '';
      return raw;
    })(),
    isHtml: false,
  });
}

type HeaderBand = PreviewHeaderBand;

function resolveFillImageStyle(
  sourceCell: Cell,
  slice?: { offsetY: number; totalH: number; fragmentH: number },
): { imgStyle: string; fillCellImage: boolean; fillImageSliced: boolean } | null {
  const binding = sourceCell.binding;
  const sliced = Boolean(slice && (slice.offsetY > 0.5 || slice.totalH > slice.fragmentH + 0.5));
  const sliceBox =
    sliced && slice
      ? `position:absolute;left:0;right:0;width:100%;height:${slice.totalH}px;top:${-slice.offsetY}px;max-width:none;max-height:none;`
      : `position:absolute;inset:0;display:block;width:100%;height:100%;max-width:none;max-height:none;`;
  if (binding?.type === 'static_image') {
    const fit = binding.imageConfig?.objectFit ?? 'cover';
    const pos = resolveObjectPosition(binding.imageConfig);
    return {
      fillCellImage: true,
      fillImageSliced: sliced,
      imgStyle: `${sliceBox}object-fit:${fit};object-position:${pos};`,
    };
  }
  if (
    binding?.type === 'field' &&
    (isImageFieldCell(sourceCell) || Boolean(binding.imageConfig)) &&
    isFillSlotImageConfig(binding.imageConfig)
  ) {
    const fit = binding.imageConfig?.objectFit ?? 'cover';
    const pos = resolveObjectPosition(binding.imageConfig);
    return {
      fillCellImage: true,
      fillImageSliced: sliced,
      imgStyle: `${sliceBox}object-fit:${fit};object-position:${pos};`,
    };
  }
  if (sourceCell.previewMedia?.imageUrl && !binding) {
    return {
      fillCellImage: true,
      fillImageSliced: sliced,
      imgStyle: `${sliceBox}object-fit:cover;object-position:center;`,
    };
  }
  if (binding?.type === 'field') {
    const cfg = binding.imageConfig;
    const maxW = cfg?.maxWidthPercent ?? 100;
    const maxH = cfg?.maxHeightPx ?? 200;
    const fit = cfg?.objectFit ?? 'contain';
    const pos = resolveObjectPosition(cfg);
    return {
      fillCellImage: false,
      fillImageSliced: false,
      imgStyle: `max-width:${maxW}%;max-height:${maxH}px;object-fit:${fit};object-position:${pos}`,
    };
  }
  return null;
}

function sumMergeRowHeightPx(
  startR: number,
  rowspan: number,
  pageRows: number[],
  rowHeightPx: number,
  rowHAt?: (r: number) => number,
): number {
  if (!rowHAt || rowspan <= 1) return Math.max(20, rowHeightPx);
  const startIdx = pageRows.indexOf(startR);
  if (startIdx < 0) return Math.max(20, rowHeightPx);
  let total = 0;
  for (let i = 0; i < rowspan; i += 1) {
    const rr = pageRows[startIdx + i];
    if (rr === undefined) break;
    total += rowHAt(rr);
  }
  return Math.max(20, total || rowHeightPx);
}

/**
 * 预览表格行高锁定（与分页 rowHAt / 编辑器 fastSumRows 同源）。
 * 仅写 tr 不够：rowspan 的 td 若再写「合并总高」，浏览器常把首行撑满、后续行被压扁。
 */
function previewRowLockStyle(heightPx: string | undefined): Record<string, string> | undefined {
  if (!heightPx) return undefined;
  return {
    height: heightPx,
    minHeight: heightPx,
    maxHeight: heightPx,
  };
}

function previewRowMeasureKey(row: PreviewCell[]): string | undefined {
  return row.find((cell) => cell.measureKey)?.measureKey;
}

function previewRowSliceOffset(row: PreviewCell[]): number {
  return row.find((cell) => cell.sliced)?.contentShiftPx ?? 0;
}

function previewRowIsSliced(row: PreviewCell[]): boolean {
  return row.some((cell) => cell.sliced);
}

/**
 * 单行 td：锁本行高。多行 rowspan：td 不设总高，合并视觉高度交给绝对定位 slot。
 */
function markOversizedSlice(
  cells: PreviewCell[],
  heightPx: number,
  shiftPx: number,
  fullHeightPx: number,
  measureKey?: string,
): PreviewCell[] {
  if (shiftPx <= 0.5 && heightPx >= fullHeightPx - 0.5) {
    // 动态行即使首次估高判定为“未超高”，也要先从真实 DOM 读取完整内容高度；
    // 否则估算偏小时，这一行不会进入切片流程，长文本会被纸张底部直接裁掉。
    if (!measureKey) return cells;
    return cells.map((cell) => {
      if (cell.skip || cell.measureIgnore || cell.rowspan > 1) return cell;
      return { ...cell, measureKey };
    });
  }
  const hPx = `${Math.max(20, heightPx)}px`;
  return cells.map((cell) => {
    if (cell.skip || cell.measureIgnore || cell.rowspan > 1) return cell;
    return {
      ...cell,
      height: hPx,
      minHeight: hPx,
      overflow: 'hidden',
      sliced: true,
      measureKey,
      contentShiftPx: shiftPx,
      style: { ...cell.style, verticalAlign: 'top' },
    };
  });
}

function previewTdSizeStyle(
  cell: PreviewCell,
  rowHeightPx: string | undefined,
): Record<string, string> {
  const base: Record<string, string> = {
    minWidth: '0',
    maxWidth: cell.imageUrls?.length ? 'none' : '100%',
  };
  if (cell.overflow) base.overflow = cell.overflow;
  if (cell.rowspan > 1) return base;
  // A sliced cell's clip is content height; the TR separately accounts for
  // collapsed borders in its outer height.
  const h = cell.sliced ? cell.height : rowHeightPx || cell.height;
  if (h) {
    base.height = h;
    base.minHeight = h;
    base.maxHeight = h;
  }
  return base;
}

interface PreviewPage {
  /** 展平行（兼容空页判断）；渲染以 blocks 为准 */
  rows: PreviewCell[][];
  blocks: PreviewBlock[];
  /** 本页对应的单据实例（批量预览防串单） */
  instance?: FormInstanceData | null;
}

function buildRowCells(
  r: number,
  maxC: number,
  cells: Cell[][],
  colWidths: number[],
  mergeMap: ReturnType<typeof buildMergeMap>,
  rowHeightPx: number,
  isDynamic: boolean,
  printablePx: number,
  pageRows: number[],
  rowHAt?: (rr: number) => number,
): PreviewCell[] {
  const row: PreviewCell[] = [];
  for (let c = 0; c <= maxC; c += 1) {
    const cell = cells[r]?.[c];
    if (!cell) {
      const hPx = `${Math.max(20, rowHeightPx)}px`;
      const w = `${pxToMm(colWidths[c] ?? 80).toFixed(4)}mm`;
      row.push({
        value: '',
        style: {},
        borderStyle: '',
        rowspan: 1,
        colspan: 1,
        skip: false,
        width: w,
        height: hPx,
        minHeight: hPx,
        overflow: isDynamic ? 'visible' : 'hidden',
        wrap: false,
      });
      continue;
    }
    const mergeView = resolveMergeOnPage(r, c, mergeMap, pageRows);
    if (mergeView.skip) {
      row.push({
        value: '',
        style: {},
        borderStyle: '',
        rowspan: 1,
        colspan: 1,
        skip: true,
        width: '',
        height: '',
      });
      continue;
    }
    const rowspan = mergeView.rowspan;
    const colspan = Math.min(mergeView.colspan, maxC - c + 1);
    // 续页锚点：内容取原合并锚点，避免左侧标签丢失
    const sourceCell = cells[mergeView.anchorR]?.[mergeView.anchorC] ?? cell;
    const content = resolveCellContent(sourceCell, cells);
    const fieldLayout =
      sourceCell.binding?.type === 'field' ? sourceCell.binding.imageConfig?.layout : undefined;
    // 多图一律走画廊；缺 layout 时默认横排，避免只塞第一张再 cover 成细条，或把 HTML 当文本露出
    const wantsGallery = Boolean(content.imageUrls && content.imageUrls.length > 1);
    const fillSrc =
      content.imgSrc ||
      (!wantsGallery && content.imageUrls?.length ? content.imageUrls[0] : undefined);
    const hasGallery = wantsGallery;
    const hasHardBreak = !content.isHtml && content.value.includes('\n');
    const wrap =
      previewTextWraps(
        sourceCell.style,
        hasGallery,
        isDynamic,
        sourceCell.binding?.type === 'field',
      ) || hasHardBreak;
    const widthMm = `${pxToMm(sumColWidth(colWidths, c, colspan)).toFixed(4)}mm`;
    const fullMerge = mergeMap.anchors.get(`${mergeView.anchorR}:${mergeView.anchorC}`);
    const slice = rowHAt
      ? computeFillImageSlice(fullMerge, r, rowspan, pageRows, rowHAt)
      : undefined;
    let imgStyle: string | undefined;
    let fillCellImage = false;
    let fillImageSliced = false;
    if (fillSrc) {
      const resolved = resolveFillImageStyle(sourceCell, slice);
      if (resolved) {
        imgStyle = resolved.imgStyle;
        fillCellImage = resolved.fillCellImage;
        fillImageSliced = resolved.fillImageSliced;
      }
    }
    if (hasGallery) {
      fillCellImage = false;
      fillImageSliced = false;
    }
    const heightPx = fillCellImage
      ? (slice?.fragmentH ?? sumMergeRowHeightPx(r, rowspan, pageRows, rowHeightPx, rowHAt))
      : Math.max(20, rowHeightPx);
    const hPx = `${heightPx}px`;
    row.push({
      value: fillSrc || hasGallery ? '' : content.value,
      imgSrc: hasGallery ? undefined : fillSrc,
      imageUrls: hasGallery ? content.imageUrls : undefined,
      imageLayout: hasGallery ? content.imageLayout || fieldLayout || 'row' : undefined,
      galleryWidthMm: hasGallery ? galleryWidthMmOf(colWidths, c, colspan, printablePx) : undefined,
      imgStyle,
      fillCellImage,
      fillImageSliced,
      isHtml: hasGallery ? false : content.isHtml,
      style: previewPaintStyle(sourceCell.style, wrap),
      borderStyle: cellBorderCss(sourceCell.style),
      rowspan,
      colspan,
      skip: false,
      width: widthMm,
      height: hPx,
      minHeight: hPx,
      overflow: fillCellImage ? 'hidden' : isDynamic ? 'visible' : 'hidden',
      wrap,
      measureIgnore: content.measureIgnore,
    });
  }
  return row;
}

function buildFillBandRowCells(
  r: number,
  cells: Cell[][],
  band: HeaderBand,
  fittedWidths: number[],
  leftWidths: number[],
  mergeMap: ReturnType<typeof buildMergeMap>,
  rowHeightPx: number,
  isDynamic: boolean,
  printablePx: number,
  pageRows: number[],
  rowHAt?: (rr: number) => number,
): PreviewCell[] {
  const trimmed = resolveBandPaintSpan(band);
  const anchorC = trimmed.anchorCol;
  // 列数以绘制宽度为准（fillWidthsOf 已按完整 region 跨度 identity/fill）
  const spanCols = Math.max(1, fittedWidths.length);
  const bandEnd = anchorC + spanCols - 1;
  const row: PreviewCell[] = [];
  const hPxBase = `${Math.max(20, rowHeightPx)}px`;

  const absLeftPx = (c: number): number => {
    if (c < anchorC) {
      let x = 0;
      for (let i = 0; i < c; i += 1) x += leftWidths[i] ?? 80;
      return x;
    }
    let x = 0;
    for (let i = 0; i < leftWidths.length; i += 1) x += leftWidths[i] ?? 80;
    for (let local = 0; local < c - anchorC; local += 1) x += fittedWidths[local] ?? 80;
    return x;
  };

  const pushCell = (c: number, widths: number[], widthIndex: number, cMax: number) => {
    const cell = cells[r]?.[c];
    const mergeView = resolveMergeOnPage(r, c, mergeMap, pageRows);
    if (cell && mergeView.skip) {
      row.push({
        value: '',
        style: {},
        borderStyle: '',
        rowspan: 1,
        colspan: 1,
        skip: true,
        width: '',
        height: '',
      });
      return;
    }
    if (!cell) {
      const w = `${pxToMm(widths[widthIndex] ?? 80).toFixed(4)}mm`;
      row.push({
        value: '',
        style: {},
        borderStyle: '',
        rowspan: 1,
        colspan: 1,
        skip: false,
        width: w,
        height: hPxBase,
        minHeight: hPxBase,
        overflow: isDynamic ? 'visible' : 'hidden',
        wrap: false,
      });
      return;
    }
    const rowspan = mergeView.rowspan;
    let colspan = mergeView.colspan;
    // 带内列裁剪：合并不能超出本带右缘
    if (colspan > 1) {
      const c2 = Math.min(c + colspan - 1, cMax);
      colspan = Math.max(1, c2 - c + 1);
    }
    const sourceCell = cells[mergeView.anchorR]?.[mergeView.anchorC] ?? cell;
    const content = resolveCellContent(sourceCell, cells);
    let widthPx = 0;
    for (let i = 0; i < colspan; i += 1) widthPx += widths[widthIndex + i] ?? 80;
    const fieldLayout =
      sourceCell.binding?.type === 'field' ? sourceCell.binding.imageConfig?.layout : undefined;
    const wantsGallery = Boolean(content.imageUrls && content.imageUrls.length > 1);
    const fillSrc =
      content.imgSrc ||
      (!wantsGallery && content.imageUrls?.length ? content.imageUrls[0] : undefined);
    const hasGallery = wantsGallery;
    const hasHardBreak = !content.isHtml && content.value.includes('\n');
    const wrap =
      previewTextWraps(
        sourceCell.style,
        hasGallery,
        isDynamic,
        sourceCell.binding?.type === 'field',
      ) || hasHardBreak;
    const toPaper = Math.max(0, printablePx - absLeftPx(c));
    const fullMerge = mergeMap.anchors.get(`${mergeView.anchorR}:${mergeView.anchorC}`);
    const slice = rowHAt
      ? computeFillImageSlice(fullMerge, r, rowspan, pageRows, rowHAt)
      : undefined;
    let imgStyle: string | undefined;
    let fillCellImage = false;
    let fillImageSliced = false;
    if (fillSrc) {
      const resolved = resolveFillImageStyle(sourceCell, slice);
      if (resolved) {
        imgStyle = resolved.imgStyle;
        fillCellImage = resolved.fillCellImage;
        fillImageSliced = resolved.fillImageSliced;
      }
    }
    if (hasGallery) {
      fillCellImage = false;
      fillImageSliced = false;
    }
    const heightPx = fillCellImage
      ? (slice?.fragmentH ?? sumMergeRowHeightPx(r, rowspan, pageRows, rowHeightPx, rowHAt))
      : Math.max(20, rowHeightPx);
    const hPx = `${heightPx}px`;
    row.push({
      value: fillSrc || hasGallery ? '' : content.value,
      imgSrc: hasGallery ? undefined : fillSrc,
      imageUrls: hasGallery ? content.imageUrls : undefined,
      imageLayout: hasGallery ? content.imageLayout || fieldLayout || 'row' : undefined,
      galleryWidthMm: hasGallery
        ? Number(pxToMm(Math.max(widthPx, toPaper)).toFixed(4))
        : undefined,
      imgStyle,
      fillCellImage,
      fillImageSliced,
      isHtml: hasGallery ? false : content.isHtml,
      style: previewPaintStyle(sourceCell.style, wrap),
      borderStyle: cellBorderCss(sourceCell.style),
      rowspan,
      colspan,
      skip: false,
      width: `${pxToMm(widthPx).toFixed(4)}mm`,
      height: hPx,
      minHeight: hPx,
      overflow: fillCellImage ? 'hidden' : isDynamic ? 'visible' : 'hidden',
      wrap,
      measureIgnore: content.measureIgnore,
    });
  };

  // 左侧列：保持原表内容，不因铺满而整段丢掉
  for (let c = 0; c < anchorC; c += 1) {
    pushCell(c, leftWidths, c, anchorC - 1);
  }
  for (let local = 0; local < spanCols; local += 1) {
    pushCell(anchorC + local, fittedWidths, local, bandEnd);
  }
  return row;
}

/**
 * 估行高：编辑器行高作下限；内容多则换行长高，不丢数据。
 * 内容装得下时不强行抬高，避免「拖高了行预览对不齐」。
 */
function previewTextWraps(
  style: CellStyle | undefined,
  hasGallery: boolean,
  isDynamic: boolean,
  isFieldBound = false,
): boolean {
  if (style?.writingMode === 'vertical-rl') return false;
  if (hasGallery || style?.wrap === true || isDynamic) return true;
  return isFieldBound && style?.wrap !== false;
}

function previewPaintStyle(style: CellStyle | undefined, wrap: boolean): Record<string, string> {
  const base = style ?? {};
  return cellCssStyle(wrap ? { ...base, wrap: true } : base);
}

function estimateRowHeightPx(
  r: number,
  maxC: number,
  cells: Cell[][],
  colWidths: number[],
  baseH: number,
  mergeMap: ReturnType<typeof buildMergeMap>,
  printablePx = 0,
  dynamicHeight = false,
): number {
  const base = Math.max(20, baseH);
  let contentH = 0;
  for (let c = 0; c <= maxC; c += 1) {
    const cell = cells[r]?.[c];
    if (!cell) continue;
    const mk = `${r}:${c}`;
    if (mergeMap.children.has(mk)) continue;
    const anchor = mergeMap.anchors.get(mk);
    const colspan = anchor ? anchor.c2 - anchor.c1 + 1 : 1;
    const content = resolveCellContent(cell, cells);
    if (content.imgSrc) {
      // 铺满格图片：高度跟编辑器，不要硬抬到 80px（否则框高变、cover 裁切也变）
      if (cellUsesFillSlotImage(cell) || cell.previewMedia?.imageUrl) {
        continue;
      }
      contentH = Math.max(contentH, 80);
      continue;
    }
    if (content.imageUrls?.length) {
      const n = content.imageUrls.length;
      const layout = content.imageLayout ?? 'row';
      const cellW = sumColWidth(colWidths, c, colspan);
      const availW = Math.max(
        cellW,
        printablePx > 0 ? Math.max(0, printablePx - colLeftPx(colWidths, c)) : cellW,
      );
      if (layout === 'column') {
        contentH = Math.max(contentH, n * 128);
      } else if (layout === 'thumb') {
        const perRow = Math.max(1, Math.floor((availW + 8) / 80));
        contentH = Math.max(contentH, Math.ceil(n / perRow) * 80);
      } else {
        // 横排：统一高度，按可用纸宽估算换行
        const perRow = Math.max(1, Math.floor((availW + 8) / 168));
        contentH = Math.max(contentH, Math.ceil(n / perRow) * 128);
      }
      continue;
    }
    const text = textForHeightEstimate(content.value || '', content.isHtml);
    if (content.measureIgnore) continue;
    if (!text) continue;
    const w = sumColWidth(colWidths, c, colspan);
    const fontSize = cell.style?.fontSize ?? 12;
    // 固定高度按字段绑定/明确换行估高；动态高度按列宽换行撑高（竖排除外）
    if (cell.style?.writingMode === 'vertical-rl') continue;
    const wraps = cell.style?.wrap ?? cell.binding?.type === 'field';
    if (!wraps && !dynamicHeight) continue;
    // 与 .preview-cell padding: 2px 4px 对齐（左右各 4 → 可用宽 w-8）
    const lines = estimateTextLines(text, Math.max(8, w - 8), fontSize);
    const linePx = previewLineHeightPx(fontSize);
    // +1 行余量：宁多估一截，配合实测行高回收空尾页，避免尾文丢失
    contentH = Math.max(contentH, Math.ceil(lines * linePx) + 4 + linePx);
  }
  if (contentH <= 0) return base;
  return Math.max(base, contentH);
}

function formatSubformCellValue(
  fieldCode: string,
  val: unknown,
  fieldLabel?: string,
  fieldType?: string,
): {
  text: string;
  imageUrl?: string;
  imageUrls?: string[];
  isHtml?: boolean;
} {
  const result = formatPrintValue(fieldCode, val, printFormatCtx.value, fieldType);
  if (result.imageUrls && result.imageUrls.length > 1) {
    return { text: '', imageUrl: result.imageUrls[0], imageUrls: result.imageUrls };
  }
  if (result.isImage && result.imageUrl) {
    return { text: '', imageUrl: result.imageUrl };
  }
  // 防御：历史路径若把 gallery HTML 塞进 text，绝不写入格子（否则 binding 清空后会当纯文本露出）
  const text = result.text || '';
  if (text.includes('print-image-gallery') || text.includes('<div class="print-i')) {
    return { text: '' };
  }
  if (text) return { text, isHtml: result.isHtml };
  if (shouldFillEmptyPlaceholder()) return { text: fieldSlotPlaceholder(fieldCode, fieldLabel) };
  return { text: '' };
}

function buildSubformExpandCtx(): SubformRegionExpandCtx {
  return {
    fields: props.fields as Array<{ id?: string; code?: string; type?: string }>,
    fieldKeyAliases: fieldKeyAliases.value,
    usingBuiltInDemo: Boolean(props.usingBuiltInDemo),
    emptySfText,
    formatSubformCellValue,
    demoFallbackValue,
    shouldFillEmptyPlaceholder,
    isBlankPrintValue,
    fieldSlotPlaceholder,
    systemFieldValue: (key) => systemFieldValue(key),
  };
}

/** 切片行实测全文高：key = `${batchIndex}:${row}`，用于收紧估高、去掉空尾页并补全丢尾 */
const measuredRowHeights = ref<Record<string, number>>({});
/** 从实际渲染单元格读取 line-height，分页切口与当前字体/CSS行框保持一致。 */
const measuredRowLineHeights = ref<Record<string, number>>({});
/** 切片分页预算直接来自上一轮渲染的正文底边和 TR/文字裁切框几何。 */
const measuredSlicedRowRooms = ref<
  Record<string, { firstRoomPx: number; nextRoomPx?: number; frameOverheadPx: number }>
>({});

function layoutPagesForInstance(
  instanceData: FormInstanceData | null | undefined,
  batchIndex = 0,
): {
  pages: PreviewPage[];
  tableWidthPx: number;
  colWidthsPx: number[];
  tableWidthMm: number;
  colWidthsMm: number[];
} {
  return withPreviewInstance(instanceData, () =>
    layoutPagesForInstanceInner(instanceData, batchIndex),
  );
}

function layoutPagesForInstanceInner(
  instanceData: FormInstanceData | null | undefined,
  batchIndex = 0,
): {
  pages: PreviewPage[];
  tableWidthPx: number;
  colWidthsPx: number[];
  tableWidthMm: number;
  colWidthsMm: number[];
} {
  const {
    cells: rawCells,
    rowHeights: rawRowHeights,
    colWidths: rawColWidths,
    merges: rawMerges,
    paper,
    repeatRows,
  } = props.templateData;
  if (!rawCells?.length) {
    return { pages: [], tableWidthPx: 0, colWidthsPx: [], tableWidthMm: 0, colWidthsMm: [] };
  }

  const regionExpanded = expandSubformRowsV2(
    rawCells,
    rawRowHeights,
    rawColWidths,
    rawMerges,
    props.templateData.subformRegions,
    instanceData,
    buildSubformExpandCtx(),
    props.templateData.fillWidthBands,
  );
  const loose = expandLooseSubformRows(
    regionExpanded.cells,
    regionExpanded.rowHeights,
    regionExpanded.colWidths,
    regionExpanded.merges,
    instanceData,
    {
      fields: props.fields as Array<{ id?: string; code?: string; type?: string }>,
      fieldKeyAliases: fieldKeyAliases.value,
      emptySfText,
      formatSubformCellValue,
    },
    regionExpanded.headerBands,
    props.templateData.subformRegions,
  );
  const cells = loose.cells;
  const rowHeights = loose.rowHeights;
  const colWidths = loose.colWidths;
  const merges = loose.merges;
  const headerBands = loose.headerBands;

  const maxR = findLastUsedRow(cells, merges);
  const lastUsedC = findLastUsedCol(cells, merges);
  if (maxR < 0 || lastUsedC < 0) {
    return { pages: [], tableWidthPx: 0, colWidthsPx: [], tableWidthMm: 0, colWidthsMm: [] };
  }

  const printable = getPrintableContentSizePx(paper);
  const printablePx = printable.width;
  // 与纸内正文容器共用同一高度：页眉/页脚/页码已在上下边距盒子内，不能再从正文重复扣减。
  const pageContentH = getPreviewPaginationBodyHeightPx(paper);

  // 与编辑器一致：只渲染到最后有内容的列，不要用空列去「凑满」红线（会改变列比例）
  const maxC = lastUsedC;

  const mergeMap = buildMergeMap(merges, maxR, maxC, cells);
  // 与纸张设置一致：固定高度跟编辑器；动态高度才估内容撑高
  const isDynamic = (props.templateData.printOptions?.heightMode ?? 'fixed') === 'dynamic';

  const docRepeat = [...new Set(repeatRows ?? [])].filter((r) => r <= maxR).sort((a, b) => a - b);

  const printableMm = Number(pxToMm(printablePx).toFixed(4));
  const fillBandAt = (r: number): HeaderBand | undefined =>
    headerBands.find((b) => Boolean(b.regionColWidths?.length) && r >= b.from && r <= b.to);

  // 共用列宽只看「非独立带宽」行：子表带常有很多列，若算进 lastUsedC 再 shrink，
  // 会把上面主表（原本贴红线）一起压窄，右侧空一截。
  const lastUsedCNormal = findLastUsedColOutsideFillBands(cells, headerBands, maxR);
  const maxCNormal = lastUsedCNormal >= 0 ? lastUsedCNormal : maxC;

  // 渲染列宽：存库原样；超红线由 .paper-content-body overflow 裁剪，不静默 shrink
  const editorColWidths = Array.from({ length: maxCNormal + 1 }, (_, c) => colWidths[c] ?? 80);
  const renderColWidths = resolvePaintColWidths(editorColWidths, printablePx, 'identity');
  const renderColTotal = renderColWidths.reduce((a, b) => a + b, 0);
  const tableWidthPx = renderColTotal;
  const colWidthsMm = renderColWidths.map((w) => Number(pxToMm(w).toFixed(4)));
  const tableWidthMm = Number(pxToMm(tableWidthPx).toFixed(4));

  const leftWidthsOf = (band: HeaderBand): number[] => {
    const painted = resolveBandPaintSpan(band);
    const a = painted.anchorCol;
    // 与编辑器一致：左侧用原表列宽；超红线裁剪，不 shrink
    const raw = Array.from({ length: a }, (_, c) => Math.max(1, colWidths[c] ?? 80));
    return resolvePaintColWidths(raw, printablePx, 'identity');
  };

  const fittedFillWidths = new Map<HeaderBand, number[]>();
  const fillWidthsOf = (band: HeaderBand): number[] => {
    let fitted = fittedFillWidths.get(band);
    if (fitted) return fitted;
    const painted = resolveBandPaintSpan(band);
    const span = Math.max(1, painted.spanCols);
    const raw = Array.from({ length: span }, (_, i) =>
      Math.max(1, painted.regionColWidths[i] || 80),
    );
    // 铺满目标 = 红线内剩余宽；未铺满则原样绘制
    const leftPx = leftWidthsOf(band).reduce((a, b) => a + b, 0);
    const target = Math.max(span, Math.round(printablePx - leftPx));
    fitted = resolvePaintColWidths(raw, target, band.fillPaperWidth ? 'fill' : 'identity');
    fittedFillWidths.set(band, fitted);
    return fitted;
  };

  const rowHeightCache = new Map<number, number>();
  const rowResolvedContentCache = new Map<
    number,
    Array<{ cell: Cell; content: CellContentResult }>
  >();
  const rowResolvedContentAt = (r: number) => {
    const cached = rowResolvedContentCache.get(r);
    if (cached) return cached;
    const resolved = (cells[r] ?? []).map((cell) => ({
      cell,
      content: resolveCellContent(cell, cells),
    }));
    rowResolvedContentCache.set(r, resolved);
    return resolved;
  };
  const rowNeedsContentMeasurement = (r: number) =>
    rowNeedsMeasuredContentHeight(
      rowResolvedContentAt(r).map(({ cell, content }) => ({
        value: content.value,
        style: cell.style,
        binding: cell.binding,
        measureIgnore: content.measureIgnore,
      })),
    );
  const rowWrapFontSizesPtAt = (r: number) =>
    rowResolvedContentAt(r)
      .filter(({ cell, content }) => {
        if (content.measureIgnore || content.imgSrc || content.imageUrls?.length) return false;
        const hasHardBreak = !content.isHtml && content.value.includes('\n');
        return (
          previewTextWraps(cell.style, false, isDynamic, cell.binding?.type === 'field') ||
          hasHardBreak
        );
      })
      .map(({ cell }) => cell.style?.fontSize);
  const rowLineHeightPxAt = (r: number) =>
    measuredRowLineHeights.value[`${batchIndex}:${r}`] ??
    resolvePreviewRowLineHeightPx(rowWrapFontSizesPtAt(r));
  const rowHAt = (r: number) => {
    const cached = rowHeightCache.get(r);
    if (cached !== null && cached !== undefined) return cached;
    const baseH = rowHeights[r] ?? 24;
    const measured = measuredRowHeights.value[`${batchIndex}:${r}`];
    const resolvedMeasured = resolveMeasuredPreviewRowHeight(baseH, measured, isDynamic);
    if (resolvedMeasured !== null) {
      rowHeightCache.set(r, resolvedMeasured);
      return resolvedMeasured;
    }
    // 固定模式继续保留不换行单元格的裁切语义；明确换行/多行内容则
    // 需要按真实渲染高度参与分页，不能先按模板行高排入页面再被纸底截掉。
    if (!isDynamic && !rowNeedsContentMeasurement(r)) {
      rowHeightCache.set(r, baseH);
      return baseH;
    }
    const band = fillBandAt(r);
    const h = band
      ? estimateRowHeightPx(
          r,
          (() => {
            const painted = resolveBandPaintSpan(band);
            return painted.anchorCol + painted.spanCols - 1;
          })(),
          cells,
          (() => {
            const pad = Array.from({ length: maxC + 1 }, (_, c) => renderColWidths[c] ?? 80);
            const painted = resolveBandPaintSpan(band);
            const a = painted.anchorCol;
            const left = leftWidthsOf(band);
            for (let i = 0; i < left.length; i += 1) pad[i] = left[i]!;
            const widths = fillWidthsOf(band);
            for (let i = 0; i < widths.length; i += 1) pad[a + i] = widths[i]!;
            return pad;
          })(),
          baseH,
          mergeMap,
          printablePx,
          isDynamic,
        )
      : estimateRowHeightPx(
          r,
          maxCNormal,
          cells,
          renderColWidths,
          baseH,
          mergeMap,
          printablePx,
          isDynamic,
        );
    rowHeightCache.set(r, h);
    return h;
  };

  const buildPreviewRow = (r: number, pageRows: number[]): PreviewCell[] => {
    const band = fillBandAt(r);
    if (band) {
      return buildFillBandRowCells(
        r,
        cells,
        band,
        fillWidthsOf(band),
        leftWidthsOf(band),
        mergeMap,
        rowHAt(r),
        isDynamic,
        printablePx,
        pageRows,
        rowHAt,
      );
    }
    return buildRowCells(
      r,
      maxCNormal,
      cells,
      renderColWidths,
      mergeMap,
      rowHAt(r),
      isDynamic,
      printablePx,
      pageRows,
      rowHAt,
    );
  };

  const rowBorderOverheadCache = new Map<number, number>();
  const rowBorderOverheadAt = (r: number): number => {
    const cached = rowBorderOverheadCache.get(r);
    if (cached !== undefined) return cached;
    const overhead = getCollapsedRowVerticalBorderOverheadPx(buildPreviewRow(r, [r]));
    rowBorderOverheadCache.set(r, overhead);
    return overhead;
  };

  const headersForContinuation = (dataRow: number): number[] => {
    const rows: number[] = [];
    for (const band of headerBands) {
      if (band.from < dataRow && dataRow <= band.to) {
        for (const h of band.headerRows) {
          if (!rows.includes(h) && !docRepeat.includes(h)) rows.push(h);
        }
      }
    }
    return rows.sort((a, b) => a - b);
  };

  const toBlocks = (
    entries: { r: number; cells: PreviewCell[]; heightPx: number }[],
  ): PreviewBlock[] => {
    const blocks: PreviewBlock[] = [];
    let cur: PreviewBlock | null = null;
    let curBand: HeaderBand | undefined;
    for (const entry of entries) {
      const band = fillBandAt(entry.r);
      const mode: 'normal' | 'fill' = band ? 'fill' : 'normal';
      const same = cur && cur.mode === mode && (!band || band === curBand);
      if (!same) {
        if (cur) blocks.push(cur);
        if (band) {
          const leftPx = leftWidthsOf(band);
          const fitted = fillWidthsOf(band);
          const allPx = [...leftPx, ...fitted];
          let mm = allPx.map((w) => Number(pxToMm(w).toFixed(4)));
          const sumMm = mm.reduce((a, b) => a + b, 0);
          // 仅铺满带拉到红线；未铺满保持存库宽，超宽由 body overflow 裁剪
          if (
            sumMm > 0 &&
            mm.length &&
            Boolean(band.fillPaperWidth) &&
            Math.abs(sumMm - printableMm) > 0.05
          ) {
            const sc = printableMm / sumMm;
            let acc = 0;
            mm = mm.map((v, i) => {
              if (i === mm.length - 1) return Number((printableMm - acc).toFixed(4));
              const next = Number((v * sc).toFixed(4));
              acc += next;
              return next;
            });
          }
          cur = {
            mode: 'fill',
            fillPaperWidth: Boolean(band.fillPaperWidth),
            rows: [],
            rowHeights: [],
            colWidthsMm: mm,
            tableWidthMm: Number(mm.reduce((a, b) => a + b, 0).toFixed(4)),
          };
          curBand = band;
        } else {
          cur = {
            mode: 'normal',
            rows: [],
            rowHeights: [],
            colWidthsMm: [...colWidthsMm],
            tableWidthMm,
          };
          curBand = undefined;
        }
      }
      cur!.rows.push(entry.cells);
      cur!.rowHeights?.push(`${Math.max(20, entry.heightPx)}px`);
    }
    if (cur) blocks.push(cur);
    if (!blocks.length) {
      return [{ mode: 'normal', rows: [], rowHeights: [], colWidthsMm, tableWidthMm }];
    }
    return blocks.map((block, index) => {
      if (index === 0) return block;
      const previousBlock = blocks[index - 1]!;
      const previousLastRow = previousBlock.rows.at(-1);
      const firstRow = block.rows[0];
      if (!previousLastRow || !firstRow) return block;
      const rows = [...block.rows];
      const previousWidthMm = previousBlock.colWidthsMm.reduce((sum, width) => sum + width, 0);
      const nextWidthMm = block.colWidthsMm.reduce((sum, width) => sum + width, 0);
      rows[0] = removeDuplicateTopBorder(previousLastRow, firstRow, previousWidthMm, nextWidthMm);
      return { ...block, rows };
    });
  };

  // 先按行高分页；铺满图合并整块不下拆（拆开会 cover 成续页细条，像消失/极小）
  type PageRowPiece = {
    r: number;
    /** TR/outer frame height; contributes to page occupancy. */
    heightPx: number;
    /** Text clip height; excludes collapsed border contribution. */
    clipHeightPx?: number;
    shiftPx: number;
  };
  const pageRowLists: PageRowPiece[][] = [];
  let currentPieces: PageRowPiece[] = [];
  let usedH = 0;
  let pageIndex = 0;
  let currentPageHasBody = false;
  /** 已承诺放在本页的图片合并区结束行；区内禁止再因单行高度换页 */
  let keepTogetherUntil = -1;

  const flushRowIndexes = () => {
    // 分页头（文档重复行/子表列头）本身不是一页内容。不能把它单独
    // flush 成用户看到的空白数据页。
    const committed = shouldCommitPreviewPage(currentPieces.length, currentPageHasBody);
    if (committed) pageRowLists.push(currentPieces);
    currentPieces = [];
    usedH = 0;
    currentPageHasBody = false;
    keepTogetherUntil = -1;
    return committed;
  };

  const appendFullRows = (indexes: number[]) => {
    for (const ri of indexes) {
      currentPieces.push({ r: ri, heightPx: rowHAt(ri), shiftPx: 0 });
    }
  };

  const startNewPageWithHeaders = (dataRow: number) => {
    if (flushRowIndexes()) pageIndex += 1;
    appendFullRows(docRepeat);
    for (const ri of docRepeat) usedH += rowHAt(ri);
    const contHeaders = headersForContinuation(dataRow);
    appendFullRows(contHeaders);
    for (const ri of contHeaders) usedH += rowHAt(ri);
    return contHeaders;
  };

  const freshPageRoom = (dataRow: number) => {
    let headerH = 0;
    for (const ri of docRepeat) headerH += rowHAt(ri);
    for (const ri of headersForContinuation(dataRow)) headerH += rowHAt(ri);
    return Math.max(0, pageContentH - headerH);
  };

  for (let r = 0; r <= maxR; r += 1) {
    if (docRepeat.includes(r) && pageIndex === 0) {
      appendFullRows([r]);
      usedH += rowHAt(r);
      continue;
    }

    // 铺满图合并：能整块放进一页则不拆；高于一页则允许拆，预览按切片裁切
    if (r > keepTogetherUntil) {
      const imageBlock = findFillImageMergeBlockAt(r, maxC, cells, mergeMap);
      if (imageBlock && imageBlock.r1 === r) {
        let blockH = 0;
        for (let rr = imageBlock.r1; rr <= imageBlock.r2; rr += 1) {
          blockH += rowHAt(rr);
        }
        if (blockH <= pageContentH) {
          if (usedH + blockH > pageContentH && currentPieces.length > 0) {
            startNewPageWithHeaders(r);
            if (usedH + blockH > pageContentH && currentPieces.length > 0) {
              startNewPageWithHeaders(r);
            }
          }
          keepTogetherUntil = imageBlock.r2;
        }
      }
    }

    const rh = rowHAt(r);
    const inKeepTogether = r <= keepTogetherUntil;
    const linePx = rowLineHeightPxAt(r);

    // 普通行若能在新页（含重复表头）完整容纳，则整体移页；
    // 连新页都放不下的超高行不可避免要拆，应先用当前页真实剩余正文空间。
    const currentRoom = Math.max(0, pageContentH - usedH);
    if (
      !inKeepTogether &&
      shouldMovePreviewRowToNextPage(rh, currentRoom, freshPageRoom(r), currentPageHasBody)
    ) {
      startNewPageWithHeaders(r);
    }

    if (!docRepeat.includes(r) || pageIndex === 0) {
      let room = pageContentH - usedH;
      if (!inKeepTogether && rh > room + 0.5) {
        const measuredRoom = measuredSlicedRowRooms.value[`${batchIndex}:${r}`];
        const borderH = measuredRoom?.frameOverheadPx ?? rowBorderOverheadAt(r);
        let slices = sliceRowAcrossPages(
          rh,
          Math.max((measuredRoom?.firstRoomPx ?? room) - borderH, 0),
          Math.max((measuredRoom?.nextRoomPx ?? freshPageRoom(r)) - borderH, 0),
          linePx,
        );
        if (!slices.length) {
          // 当前页连一整行字都容不下：换到新页。若子表列头仍挤掉了
          // 一整行空间，只在这个极端页面省略列头，不生成“只有表头”的页面。
          startNewPageWithHeaders(r);
          const continuationHeaders = new Set(headersForContinuation(r));
          if (continuationHeaders.size) {
            currentPieces = currentPieces.filter((piece) => !continuationHeaders.has(piece.r));
            usedH = currentPieces.reduce((sum, piece) => sum + piece.heightPx, 0);
          }
          room = pageContentH - usedH;
          const refreshedRoom = measuredSlicedRowRooms.value[`${batchIndex}:${r}`];
          const restartedRoom = refreshedRoom?.nextRoomPx ?? freshPageRoom(r);
          slices = sliceRowAcrossPages(
            rh,
            Math.max(restartedRoom - borderH, 0),
            Math.max(restartedRoom - borderH, 0),
            linePx,
          );
        }
        // 极端配置（重复文档头本身几乎占满纸张）下仍保留数据行，避免静默丢行。
        if (!slices.length) slices = [{ heightPx: rh, shiftPx: 0 }];
        for (let index = 0; index < slices.length; index += 1) {
          const slice = slices[index]!;
          if (index > 0) startNewPageWithHeaders(r);
          const isSliced = index > 0 || slices.length > 1;
          const outerHeightPx = isSliced ? slice.heightPx + borderH : slice.heightPx;
          currentPieces.push({
            r,
            heightPx: outerHeightPx,
            ...(isSliced ? { clipHeightPx: slice.heightPx } : {}),
            shiftPx: slice.shiftPx,
          });
          usedH += outerHeightPx;
          currentPageHasBody = true;
        }
      } else {
        currentPieces.push({ r, heightPx: rh, shiftPx: 0 });
        usedH += rh;
        currentPageHasBody = true;
      }
    }
  }
  if (currentPieces.length) flushRowIndexes();

  const pages: PreviewPage[] = pageRowLists.map((pieces) => {
    const rowIndexes = pieces.map((piece) => piece.r);
    const entries = pieces.map((piece) => ({
      r: piece.r,
      heightPx: piece.heightPx,
      cells: markOversizedSlice(
        buildPreviewRow(piece.r, rowIndexes),
        piece.clipHeightPx ?? piece.heightPx,
        piece.shiftPx,
        rowHAt(piece.r),
        isDynamic || rowNeedsContentMeasurement(piece.r) ? `${batchIndex}:${piece.r}` : undefined,
      ),
    }));
    return {
      rows: entries.map((e) => e.cells),
      blocks: toBlocks(entries),
      instance: instanceData ?? null,
    };
  });

  return {
    pages: pages.length
      ? pages
      : [
          {
            rows: [],
            blocks: [{ mode: 'normal', rows: [], rowHeights: [], colWidthsMm, tableWidthMm }],
            instance: instanceData ?? null,
          },
        ],
    tableWidthPx,
    colWidthsPx: renderColWidths,
    tableWidthMm,
    colWidthsMm,
  };
}

const previewLayout = computed(() => {
  // 依赖成员/部门名解析：解析完成后重排，刷新「创建人」等系统字段
  void memberNameMap.value;
  void deptNameMap.value;
  void printFormatCtx.value;
  void qrIssuedRoots.value;
  void qrImageMap.value;
  void measuredRowHeights.value;

  const batch =
    props.instanceBatch && props.instanceBatch.length > 0
      ? props.instanceBatch
      : [props.instanceData ?? null];

  const pages: PreviewPage[] = [];
  let tableWidthPx = 0;
  let colWidthsPx: number[] = [];
  let tableWidthMm = 0;
  let colWidthsMm: number[] = [];

  batch.forEach((inst, batchIndex) => {
    const part = layoutPagesForInstance(inst, batchIndex);
    if (part.pages.length) pages.push(...part.pages);
    if (part.tableWidthPx > 0) {
      tableWidthPx = part.tableWidthPx;
      colWidthsPx = part.colWidthsPx;
      tableWidthMm = part.tableWidthMm;
      colWidthsMm = part.colWidthsMm;
    }
  });

  return {
    pages: pages.length ? pages : [{ rows: [], blocks: [] }],
    tableWidthPx,
    colWidthsPx,
    tableWidthMm,
    colWidthsMm,
    docCount: batch.length,
  };
});

const previewPages = computed(() => previewLayout.value.pages);

watch(
  () =>
    [
      visible.value,
      props.templateData,
      props.instanceData,
      props.instanceBatch,
      props.previewDataSource,
    ] as const,
  () => {
    measuredRowHeights.value = {};
    measuredRowLineHeights.value = {};
    measuredSlicedRowRooms.value = {};
  },
);

watch(
  [
    visible,
    previewPages,
    () => measuredRowHeights.value,
    () => measuredRowLineHeights.value,
    () => measuredSlicedRowRooms.value,
  ],
  async () => {
    if (!visible.value || !previewRef.value) return;
    await nextTick();
    const root = previewRef.value;
    if (!root) return;
    const nodes = root.querySelectorAll<HTMLElement>('[data-row-measure-key]');
    if (!nodes.length) return;
    const measuredHeights = collectMaxRowHeights(
      Array.from(nodes, (el) => {
        const row = el.closest<HTMLTableRowElement>('tr[data-preview-row-layout-key]');
        const sliced = row?.getAttribute('data-preview-row-sliced') === 'true';
        const sliceOffset = Number(row?.getAttribute('data-preview-row-slice-offset') ?? 0);
        const shift = el.querySelector<HTMLElement>('.preview-cell__shift');
        const td = el.parentElement;
        const tdStyle = td ? getComputedStyle(td) : null;
        const height = resolvePreviewRowMeasuredCellHeight({
          clipScrollHeightPx: el.scrollHeight,
          shiftScrollHeightPx: shift?.scrollHeight,
          sliced,
          sliceOffsetPx: sliceOffset,
          paddingTopPx: Number.parseFloat(tdStyle?.paddingTop || '0'),
          paddingBottomPx: Number.parseFloat(tdStyle?.paddingBottom || '0'),
        });
        return { key: el.getAttribute('data-row-measure-key'), height };
      }),
    );

    const roomGroups = new Map<
      string,
      Array<{ offsetPx: number; roomPx: number; overheadPx: number }>
    >();
    for (const row of Array.from(
      root.querySelectorAll<HTMLTableRowElement>(
        'tr[data-preview-row-layout-key][data-preview-row-sliced="true"]',
      ),
    )) {
      const key = row.getAttribute('data-preview-row-layout-key');
      const body = row.closest<HTMLElement>('.paper-content-body');
      const clip = row.querySelector<HTMLElement>('.preview-cell__clip--active');
      if (!key || !body || !clip) continue;
      const bodyRect = body.getBoundingClientRect();
      const rowRect = row.getBoundingClientRect();
      const clipRect = clip.getBoundingClientRect();
      const bodyCssHeight = Number.parseFloat(getComputedStyle(body).height || '0');
      const scaleY = bodyCssHeight > 0 ? bodyRect.height / bodyCssHeight : 1;
      const budget = measurePreviewSliceBudget({
        bodyBottomPx: bodyRect.bottom,
        rowTopPx: rowRect.top,
        rowOuterHeightPx: rowRect.height,
        clipHeightPx: clipRect.height,
        scaleY,
      });
      if (!budget) continue;
      const offsetPx = Number(row.getAttribute('data-preview-row-slice-offset') ?? 0);
      const list = roomGroups.get(key) ?? [];
      list.push({ offsetPx, roomPx: budget.outerRoomPx, overheadPx: budget.frameOverheadPx });
      roomGroups.set(key, list);
    }
    const nextSlicedRooms: typeof measuredSlicedRowRooms.value = {};
    for (const [key, occurrences] of roomGroups) {
      const first = occurrences.find((item) => item.offsetPx <= 0.5);
      if (!first) continue;
      const continuations = occurrences.filter((item) => item.offsetPx > 0.5);
      nextSlicedRooms[key] = {
        firstRoomPx: first.roomPx,
        ...(continuations.length
          ? { nextRoomPx: Math.min(...continuations.map((item) => item.roomPx)) }
          : {}),
        frameOverheadPx: Math.max(...occurrences.map((item) => item.overheadPx)),
      };
    }
    const measuredLineHeights = collectMaxRowLineHeights(
      Array.from(nodes, (el) => {
        const key = el.getAttribute('data-row-measure-key');
        const textContent = el.querySelector<HTMLElement>('.preview-cell__shift');
        const candidates = textContent
          ? [textContent, ...Array.from(textContent.querySelectorAll<HTMLElement>('*'))]
          : [];
        const lineHeight = candidates.reduce((max, node) => {
          const parsed = Number.parseFloat(getComputedStyle(node).lineHeight);
          return Number.isFinite(parsed) ? Math.max(max, parsed) : max;
        }, 0);
        return { key, lineHeight };
      }),
    );
    const next = { ...measuredRowHeights.value };
    const nextLineHeights = { ...measuredRowLineHeights.value };
    let heightsChanged = false;
    let lineHeightsChanged = false;
    for (const [key, measuredHeight] of measuredHeights) {
      const h = Math.ceil(measuredHeight);
      if (h < 8) continue;
      const prev = next[key] ?? 0;
      if (Math.abs(prev - h) > 1) {
        next[key] = h;
        heightsChanged = true;
      }
    }
    for (const [key, lineHeight] of measuredLineHeights) {
      const prev = nextLineHeights[key] ?? 0;
      if (Math.abs(prev - lineHeight) > 0.01) {
        nextLineHeights[key] = lineHeight;
        lineHeightsChanged = true;
      }
    }
    if (heightsChanged) measuredRowHeights.value = next;
    if (lineHeightsChanged) measuredRowLineHeights.value = nextLineHeights;
    const roomKeys = new Set([
      ...Object.keys(measuredSlicedRowRooms.value),
      ...Object.keys(nextSlicedRooms),
    ]);
    const roomsChanged = [...roomKeys].some((key) => {
      const oldRoom = measuredSlicedRowRooms.value[key];
      const newRoom = nextSlicedRooms[key];
      if (!oldRoom || !newRoom) return oldRoom !== newRoom;
      return (
        Math.abs(oldRoom.firstRoomPx - newRoom.firstRoomPx) > 0.25 ||
        Math.abs((oldRoom.nextRoomPx ?? 0) - (newRoom.nextRoomPx ?? 0)) > 0.25 ||
        Math.abs(oldRoom.frameOverheadPx - newRoom.frameOverheadPx) > 0.25
      );
    });
    if (roomsChanged) measuredSlicedRowRooms.value = nextSlicedRooms;
  },
  { flush: 'post' },
);
const previewTableWidthMm = computed(() => previewLayout.value.tableWidthMm);
const previewColWidthsMm = computed(() => previewLayout.value.colWidthsMm);
const previewDocCount = computed(() => previewLayout.value.docCount);

/** 真实单据预览：模板有明细区且当前样例无行时，顶部再提示一句，避免误以为绑定失败 */
const previewEmptySubformHint = computed(() => {
  if (props.usingBuiltInDemo) return false;
  const regions = props.templateData.subformRegions;
  if (!regions?.length) return false;
  const batch =
    props.instanceBatch && props.instanceBatch.length > 0
      ? props.instanceBatch
      : [props.instanceData ?? null];
  for (const inst of batch) {
    if (!inst) continue;
    const sfValues = mirrorSubformValueKeys(
      inst.subform_values,
      props.fields as Array<{ id?: string; code?: string; type?: string }>,
    );
    for (const region of regions) {
      if (!region.tables?.length) continue;
      const rows = joinSubformRecords(region, sfValues, buildSubformExpandCtx());
      if (!rows.length) return true;
    }
  }
  return false;
});

const watermarkStyle = computed(() => {
  const opts = props.templateData.printOptions;
  if (!opts?.watermarkEnabled || !opts.watermarkText) return null;
  const text = String(opts.watermarkText)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&apos;');
  const angle = opts.watermarkAngle ?? -30;
  const opacity = (100 - (opts.watermarkOpacity ?? 20)) / 100;
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="200" height="200"><text x="100" y="100" text-anchor="middle" dominant-baseline="middle" fill="#999" opacity="${opacity}" font-size="22" font-family="Microsoft YaHei, sans-serif" transform="rotate(${angle}, 100, 100)">${text}</text></svg>`;
  return {
    backgroundImage: `url("data:image/svg+xml,${encodeURIComponent(svg)}")`,
  };
});

function buildHFRows(
  hf: PageHeaderFooter | undefined | null,
  pageIndex0: number,
  totalPages: number,
  instance?: FormInstanceData | null,
): PreviewCell[][] {
  if (!hf?.enabled || !hf.cells?.length) return [];
  // 首页不显示页眉/页脚
  if (hf.excludeFirstPage && pageIndex0 === 0) return [];

  return withPreviewInstance(instance, () => {
    // 首页排除时，逻辑页码从第二页开始算 1
    const logicalPage = hf.excludeFirstPage ? pageIndex0 : pageIndex0 + 1;
    const pageCtx = { page: Math.max(1, logicalPage), total: Math.max(1, totalPages) };
    const colCount = Math.max(3, ...hf.cells.map((r) => r?.length ?? 0));

    const rows: PreviewCell[][] = [];
    for (let r = 0; r < hf.cells.length; r += 1) {
      const row: PreviewCell[] = [];
      const hasContent = hf.cells[r]?.some((c) => c.value || c.binding);
      if (!hasContent) continue;
      for (let c = 0; c < colCount; c += 1) {
        const cell = hf.cells[r]?.[c];
        const defaultAlign = c === 0 ? 'left' : c === colCount - 1 ? 'right' : 'center';
        const widthPct = `${(100 / colCount).toFixed(4)}%`;
        if (!cell) {
          row.push({
            value: '',
            style: { textAlign: defaultAlign },
            borderStyle: '',
            rowspan: 1,
            colspan: 1,
            skip: false,
            width: widthPct,
            height: `${hf.rowHeights[r] ?? 28}px`,
          });
          continue;
        }
        const style = cellCssStyle(cell.style);
        // 左/中/右三列：显式对齐（未设置时按列位默认），确保预览能看到工具栏「居中」等设置
        style.textAlign = cell.style.align || defaultAlign;
        row.push({
          value: resolveCellContent(cell, undefined, pageCtx).value,
          style,
          borderStyle: cellBorderCss(cell.style),
          rowspan: 1,
          colspan: 1,
          skip: false,
          width: widthPct,
          height: `${hf.rowHeights[r] ?? 28}px`,
        });
      }
      rows.push(row);
    }
    return rows;
  });
}

/** 预计算每页页眉/页脚，避免模板里反复调函数 + 渲染期副作用 */
const previewPagesWithHf = computed(() => {
  const pages = previewPages.value;
  const total = pages.length;
  const excludeFirst =
    props.templateData.pageHeader?.excludeFirstPage ||
    props.templateData.pageFooter?.excludeFirstPage;

  const patchCells = (
    rows: PreviewCell[][],
    pageCtx: { page: number; total: number },
    instance?: FormInstanceData | null,
  ) => {
    return withPreviewInstance(instance, () =>
      rows.map((row) =>
        row.map((cell) => ({
          ...cell,
          value: resolveResidualPlaceholders(cell.value || '', pageCtx),
        })),
      ),
    );
  };

  const patchBlocks = (
    blocks: PreviewBlock[] | undefined,
    pageCtx: { page: number; total: number },
    instance?: FormInstanceData | null,
  ) => {
    if (!blocks?.length) return blocks;
    return blocks.map((b) => ({
      ...b,
      rows: patchCells(b.rows, pageCtx, instance),
    }));
  };

  return pages.map((page, pi) => {
    const logicalPage = excludeFirst ? Math.max(1, pi) : pi + 1;
    const pageCtx = { page: Math.max(1, logicalPage), total: Math.max(1, total) };
    const inst = page.instance ?? props.instanceData ?? null;
    return {
      page: {
        ...page,
        rows: patchCells(page.rows, pageCtx, inst),
        blocks: patchBlocks(page.blocks, pageCtx, inst) ?? page.blocks,
      },
      pi,
      logicalPage,
      showPageNumber: !(excludeFirst && pi === 0),
      headerRows: buildHFRows(props.templateData.pageHeader, pi, total, inst),
      footerRows: buildHFRows(props.templateData.pageFooter, pi, total, inst),
    };
  });
});

/** 等实测行高、实际分页预算稳定且图片加载完再截图，避免 PDF 取到旧切片 */
async function waitForPreviewStable(maxMs = 1200): Promise<void> {
  const started = Date.now();
  await nextTick();
  // 给实测 watch 一轮重排时间
  await new Promise<void>((r) => {
    window.setTimeout(r, 80);
  });
  await nextTick();

  const root = previewRef.value;
  if (!root) return;

  const imgs = Array.from(root.querySelectorAll('img')) as HTMLImageElement[];
  await Promise.all(
    imgs.map(
      (img) =>
        new Promise<void>((resolve) => {
          if (img.complete && img.naturalWidth > 0) {
            resolve();
            return;
          }
          const done = () => {
            img.removeEventListener('load', done);
            img.removeEventListener('error', done);
            resolve();
          };
          img.addEventListener('load', done);
          img.addEventListener('error', done);
          window.setTimeout(done, Math.max(0, maxMs - (Date.now() - started)));
        }),
    ),
  );

  // 再等最多一轮实测收敛
  const layoutMeasurementSignature = () =>
    JSON.stringify({
      heights: measuredRowHeights.value,
      lineHeights: measuredRowLineHeights.value,
      slicedRooms: measuredSlicedRowRooms.value,
      pages: previewPages.value.length,
    });
  let prev = layoutMeasurementSignature();
  while (Date.now() - started < maxMs) {
    await new Promise<void>((r) => {
      window.setTimeout(r, 60);
    });
    await nextTick();
    const cur = layoutMeasurementSignature();
    if (cur === prev) break;
    prev = cur;
  }
}

async function onExportPdf(): Promise<void> {
  exporting.value = true;
  try {
    const { ElMessage } = await import('element-plus');
    const name = props.templateName || '打印模板';
    // 正式路径：按当前预览页截图导出（不依赖线上 Gotenberg）
    await waitForPreviewStable();
    await exportPdfByScreenshot(name);
    ElMessage.success('PDF 已导出');
  } catch (e: any) {
    console.error('PDF export failed:', e);
    const { ElMessage } = await import('element-plus');
    ElMessage.error(`PDF 导出失败：${e?.message || '未知错误'}`);
  } finally {
    exporting.value = false;
  }
}

function blobToDataUrl(blob: Blob): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result || ''));
    reader.onerror = () => reject(reader.error || new Error('read failed'));
    reader.readAsDataURL(blob);
  });
}

async function fetchImageAsDataUrl(src: string): Promise<string> {
  const attempts: RequestInit[] = [
    { mode: 'cors', credentials: 'include' },
    { mode: 'cors', credentials: 'same-origin' },
    { mode: 'cors', credentials: 'omit' },
  ];
  let lastErr: unknown;
  for (const init of attempts) {
    try {
      const resp = await fetch(src, init);
      if (!resp.ok) throw new Error(`fetch ${resp.status}`);
      return blobToDataUrl(await resp.blob());
    } catch (e) {
      lastErr = e;
    }
  }
  throw lastErr instanceof Error ? lastErr : new Error('fetch image failed');
}

async function waitForImageDecode(img: HTMLImageElement, timeoutMs = 8000): Promise<void> {
  if (typeof img.decode === 'function') {
    await new Promise<void>((resolve, reject) => {
      const timeout = window.setTimeout(() => reject(new Error('image decode timeout')), timeoutMs);
      img.decode().then(
        () => {
          window.clearTimeout(timeout);
          resolve();
        },
        (error) => {
          window.clearTimeout(timeout);
          reject(error);
        },
      );
    });
  } else if (!img.complete) {
    await new Promise<void>((resolve, reject) => {
      const timeout = window.setTimeout(() => finish(new Error('image load timeout')), timeoutMs);
      const onLoad = () => finish();
      const onError = () => finish(new Error('image load failed'));
      const finish = (error?: Error) => {
        window.clearTimeout(timeout);
        img.removeEventListener('load', onLoad);
        img.removeEventListener('error', onError);
        if (error) reject(error);
        else resolve();
      };
      img.addEventListener('load', onLoad, { once: true });
      img.addEventListener('error', onError, { once: true });
    });
  }
  if (img.naturalWidth <= 0 || img.naturalHeight <= 0) {
    throw new Error('image has no decoded pixels');
  }
}

/** 把预览里的图片内联成 data URL；任一图片无法读取时取消导出，避免交付灰块 PDF。 */
async function inlinePreviewImagesForCapture(
  root: HTMLElement,
  restores: Array<() => void>,
): Promise<void> {
  const imgs = Array.from(root.querySelectorAll('img')) as HTMLImageElement[];
  const failures: string[] = [];

  await Promise.all(
    imgs.map(async (img) => {
      const src = img.currentSrc || img.src;
      if (!src) return;
      if (src.startsWith('data:') || src.startsWith('blob:')) {
        try {
          await waitForImageDecode(img);
        } catch {
          failures.push('内嵌图片');
        }
        return;
      }
      const prevSrc = img.getAttribute('src');
      const prevCross = img.getAttribute('crossorigin');
      const prevSrcset = img.getAttribute('srcset');
      const prevSizes = img.getAttribute('sizes');
      try {
        let dataUrl = '';
        if (img.complete && img.naturalWidth > 0 && img.naturalHeight > 0) {
          try {
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, img.naturalWidth);
            canvas.height = Math.max(1, img.naturalHeight);
            const ctx = canvas.getContext('2d');
            if (!ctx) throw new Error('no ctx');
            ctx.drawImage(img, 0, 0);
            dataUrl = canvas.toDataURL('image/png');
          } catch {
            dataUrl = '';
          }
        }
        if (!dataUrl.startsWith('data:')) {
          dataUrl = await fetchImageAsDataUrl(src);
        }
        if (!dataUrl.startsWith('data:')) throw new Error('image could not be inlined');
        restores.push(() => {
          if (prevSrc == null) img.removeAttribute('src');
          else img.setAttribute('src', prevSrc);
          if (prevCross == null) img.removeAttribute('crossorigin');
          else img.setAttribute('crossorigin', prevCross);
          if (prevSrcset == null) img.removeAttribute('srcset');
          else img.setAttribute('srcset', prevSrcset);
          if (prevSizes == null) img.removeAttribute('sizes');
          else img.setAttribute('sizes', prevSizes);
        });
        img.removeAttribute('crossorigin');
        // A remaining srcset can override the inlined src during capture.
        img.removeAttribute('srcset');
        img.removeAttribute('sizes');
        img.setAttribute('src', dataUrl);
        await waitForImageDecode(img);
      } catch {
        let host = '图片资源';
        try {
          host = new URL(src, window.location.href).host || host;
        } catch {
          // Do not include the full source URL because it may contain a signed query string.
        }
        failures.push(host);
      }
    }),
  );
  if (failures.length) {
    const hosts = [...new Set(failures)];
    throw new Error(
      `图片无法嵌入 PDF（${hosts.join('、')}），已取消导出以避免生成缺图文件；请检查图片地址和跨域读取配置。`,
    );
  }
}

async function exportPdfByScreenshot(name: string): Promise<void> {
  if (!previewRef.value) {
    throw new Error('预览尚未就绪');
  }
  const papers = Array.from(previewRef.value.querySelectorAll('.preview-paper')) as HTMLElement[];
  if (!papers.length) {
    throw new Error('没有可导出的预览页');
  }

  const [{ default: html2canvas }, { default: jsPDF }] = await Promise.all([
    import('html2canvas'),
    import('jspdf'),
  ]);

  const p = props.templateData.paper;
  const isLandscape = p.orientation === 'landscape';
  const formatMap: Record<string, string | number[]> = {
    A3: 'a3',
    A4: 'a4',
    A5: 'a5',
    B5: 'b5',
  };
  const format =
    p.type === 'custom' ? [p.customWidth || 210, p.customHeight || 297] : formatMap[p.type] || 'a4';

  const PdfCtor = jsPDF;
  const pdf = new PdfCtor({
    orientation: isLandscape ? 'landscape' : 'portrait',
    unit: 'mm',
    format,
  });
  const pdfW = pdf.internal.pageSize.getWidth();
  const pdfH = pdf.internal.pageSize.getHeight();

  const hideNodes = Array.from(
    previewRef.value.querySelectorAll('.page-number, .preview-paper-guide'),
  ) as HTMLElement[];
  const hidePrev = hideNodes.map((el) => el.style.display);
  const guideNodes = Array.from(
    previewRef.value.querySelectorAll('.paper-margin--top, .paper-margin--bottom'),
  ) as HTMLElement[];
  const guidePrev = guideNodes.map((el) => el.style.border);
  const paperPrevShadow = papers.map((paper) => paper.style.boxShadow);
  const imageRestores: Array<() => void> = [];

  try {
    hideNodes.forEach((el) => {
      el.style.display = 'none';
    });
    guideNodes.forEach((el) => {
      el.style.border = 'none';
    });
    papers.forEach((paper) => {
      paper.style.boxShadow = 'none';
    });
    await inlinePreviewImagesForCapture(previewRef.value, imageRestores);
    await nextTick();

    for (let i = 0; i < papers.length; i += 1) {
      const paper = papers[i]!;
      const canvas = await html2canvas(paper, {
        // 1.5：清晰度与速度折中；图片已内联为 data URL
        scale: 1.5,
        useCORS: true,
        allowTaint: false,
        logging: false,
        backgroundColor: '#ffffff',
        imageTimeout: 8000,
        width: paper.offsetWidth,
        height: Math.max(paper.offsetHeight, paper.scrollHeight),
        windowWidth: paper.offsetWidth,
        windowHeight: Math.max(paper.offsetHeight, paper.scrollHeight),
      });
      const imgData = canvas.toDataURL('image/jpeg', 0.92);
      if (i > 0) {
        pdf.addPage(format, isLandscape ? 'landscape' : 'portrait');
      }
      pdf.addImage(imgData, 'JPEG', 0, 0, pdfW, pdfH, undefined, 'FAST');
    }
  } finally {
    for (const restore of imageRestores.reverse()) restore();
    hideNodes.forEach((el, idx) => {
      el.style.display = hidePrev[idx] ?? '';
    });
    guideNodes.forEach((el, idx) => {
      el.style.border = guidePrev[idx] ?? '';
    });
    papers.forEach((paper, idx) => {
      paper.style.boxShadow = paperPrevShadow[idx] ?? '';
    });
  }

  pdf.save(`${name}.pdf`);
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    v-model:fullscreen="fullscreen"
    :title="dialogTitle || '打印预览'"
    width="900px"
    :show-fullscreen="false"
    :reset-fullscreen-on-close="false"
  >
    <template #header-extra>
      <ElRadioGroup
        v-if="previewDataSource != null"
        :model-value="hasRealPreviewData === false ? 'demo' : previewDataSource"
        size="small"
        class="preview-source"
        @update:model-value="onPreviewDataSourceChange"
      >
        <ElRadioButton value="recent" :disabled="hasRealPreviewData === false">
          近期单据
        </ElRadioButton>
        <ElRadioButton value="demo">演示数据</ElRadioButton>
      </ElRadioGroup>
      <ElButton
        v-if="pdfExportEnabled"
        type="primary"
        :icon="Download"
        :loading="exporting"
        title="按当前预览页生成 PDF 文件下载"
        @click="onExportPdf"
      >
        导出 PDF
      </ElButton>
      <ElButton :icon="Printer" plain :title="browserPrintTitle" @click="onPrint">
        浏览器打印
      </ElButton>
    </template>

    <div class="preview-container">
      <div class="preview-meta">
        <div class="preview-meta__info">
          <span>共 {{ previewPages.length }} 页</span>
          <span v-if="(previewDocCount ?? 1) > 1">· {{ previewDocCount }} 份单据连续输出</span>
          <span class="preview-meta__paper" :title="paperSummaryText">
            · {{ paperSummaryText }}
          </span>
          <span class="preview-meta__demo" :title="previewRecordCaption.title">
            {{ previewRecordCaption.text }}
          </span>
          <span
            v-if="previewEmptySubformHint"
            class="preview-meta__empty-sf"
            title="子表单区已绑定；当前样例单据没有子表行，属数据为空而非版式错误"
          >
            · 本单据无子表单行
          </span>
          <span
            v-if="showFieldQrNeedCubeHint"
            class="preview-meta__qr-status preview-meta__qr-status--warn"
            :title="fieldQrNeedCubeDataBanner()"
          >
            · 字段码请到 Cube 选数据后打印
          </span>
          <span v-if="qrIssuing" class="preview-meta__qr-status" title="正在获取真实二维码短链">
            · 二维码取码中…
          </span>
          <span
            v-else-if="qrIssueIncomplete"
            class="preview-meta__qr-status preview-meta__qr-status--warn"
            title="部分记录尚未签发成功，对应格子会显示占位而非假码"
          >
            · 部分二维码未就绪
          </span>
          <span
            class="preview-meta__print-tip"
            title="点“浏览器打印”，需要 PDF 时在打印目标中选择“另存为 PDF”"
          >
            · PDF 请用浏览器打印中的“另存为 PDF”
          </span>
        </div>
        <div
          v-if="usingBuiltInDemo"
          class="preview-meta__tier"
          title="仅影响演示数据里每个子表单生成多少行，便于对版分页；真实单据行数以实际数据为准"
        >
          <span class="preview-meta__tier-label">子表单演示行数</span>
          <ElSelect
            :model-value="demoTier || 'medium'"
            size="small"
            class="preview-tier"
            placeholder="行数"
            @update:model-value="onDemoTierChange"
          >
            <ElOption
              v-for="opt in PREVIEW_DEMO_TIER_SELECT_OPTIONS"
              :key="opt.value"
              :label="opt.label"
              :value="opt.value"
            />
          </ElSelect>
        </div>
      </div>
      <div v-if="resolvingNames" class="resolving-hint">正在解析成员/部门信息...</div>
      <div ref="previewRef" class="preview-pages">
        <div
          v-for="item in previewPagesWithHf"
          :key="item.pi"
          class="preview-paper"
          :style="paperOuterStyle"
        >
          <div v-if="watermarkStyle" class="watermark-layer" :style="watermarkStyle" />

          <!-- Top margin with header：水平边距与正文左右边距一致，三列等宽铺满 -->
          <div class="paper-margin paper-margin--top" :style="marginStyles.top">
            <table
              v-if="item.headerRows.length"
              class="preview-table hf-table"
              cellspacing="0"
              cellpadding="0"
            >
              <colgroup>
                <col
                  v-for="(cell, hci) in item.headerRows[0]"
                  :key="`hc-${hci}`"
                  :style="{ width: cell.width }"
                />
              </colgroup>
              <tbody>
                <tr v-for="(row, hri) in item.headerRows" :key="`h-${item.pi}-${hri}`">
                  <td
                    v-for="(cell, hci) in row"
                    :key="hci"
                    :style="[
                      cell.style,
                      cell.borderStyle,
                      { width: cell.width, minWidth: 0, height: cell.height },
                    ]"
                    class="preview-cell hf-cell"
                  >
                    {{ cell.value }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Content row: left margin + body + right margin -->
          <div class="paper-content-row">
            <div class="paper-margin paper-margin--side" :style="marginStyles.left" />
            <div
              class="paper-content-body"
              :style="{
                width: `${printableContentWidthMm}mm`,
                maxWidth: `${printableContentWidthMm}mm`,
              }"
            >
              <!-- 可打印区右缘（与编辑器红线同义）；超宽裁剪，不静默压窄整表 -->
              <div class="preview-paper-guide" title="可打印宽度" />
              <template v-if="item.page.blocks?.length || item.page.rows.length">
                <table
                  v-for="(block, bi) in item.page.blocks?.length
                    ? item.page.blocks
                    : [
                        {
                          mode: 'normal',
                          fillPaperWidth: false,
                          rows: item.page.rows,
                          rowHeights: [],
                          colWidthsMm: previewColWidthsMm,
                          tableWidthMm: previewTableWidthMm,
                        },
                      ]"
                  :key="`b-${bi}`"
                  class="preview-table"
                  :class="{ 'preview-table--fill': Boolean(block.fillPaperWidth) }"
                  cellspacing="0"
                  cellpadding="0"
                  :style="{
                    width: `${block.tableWidthMm || printableContentWidthMm}mm`,
                    maxWidth: 'none',
                  }"
                >
                  <colgroup>
                    <col
                      v-for="(cw, cwi) in block.colWidthsMm"
                      :key="cwi"
                      :style="{ width: `${cw}mm` }"
                    />
                  </colgroup>
                  <tbody>
                    <tr
                      v-for="(row, ri) in block.rows"
                      :key="ri"
                      :data-preview-row-layout-key="previewRowMeasureKey(row)"
                      :data-preview-row-sliced="previewRowIsSliced(row) ? 'true' : undefined"
                      :data-preview-row-slice-offset="previewRowSliceOffset(row)"
                      :style="previewRowLockStyle(block.rowHeights?.[ri])"
                    >
                      <template v-for="(cell, ci) in row" :key="ci">
                        <td
                          v-if="!cell.skip"
                          :rowspan="cell.rowspan > 1 ? cell.rowspan : undefined"
                          :colspan="cell.colspan > 1 ? cell.colspan : undefined"
                          :style="[
                            cell.style,
                            cell.borderStyle,
                            previewTdSizeStyle(cell, block.rowHeights?.[ri]),
                          ]"
                          class="preview-cell"
                          :class="{
                            'preview-cell--wrap': cell.wrap,
                            'preview-cell--sliced': cell.sliced,
                            'preview-cell--image-gallery': Boolean(cell.imageUrls?.length),
                            'preview-cell--fill-image': Boolean(cell.fillCellImage),
                          }"
                        >
                          <div
                            class="preview-cell__clip"
                            :class="{ 'preview-cell__clip--active': cell.sliced }"
                            :data-row-measure-key="cell.measureKey"
                            :style="
                              cell.sliced
                                ? {
                                    height: cell.height,
                                    maxHeight: cell.height,
                                    overflow: 'hidden',
                                  }
                                : undefined
                            "
                          >
                            <div
                              class="preview-cell__shift"
                              :style="
                                typeof cell.contentShiftPx === 'number'
                                  ? { marginTop: `-${cell.contentShiftPx}px` }
                                  : { display: 'contents' }
                              "
                            >
                              <div
                                v-if="cell.imageUrls?.length"
                                class="print-image-gallery print-image-gallery--vue"
                                :class="`print-image-gallery--${cell.imageLayout || 'row'}`"
                                :style="
                                  cell.galleryWidthMm
                                    ? {
                                        width: `${cell.galleryWidthMm}mm`,
                                        maxWidth: `${cell.galleryWidthMm}mm`,
                                      }
                                    : undefined
                                "
                              >
                                <span
                                  v-for="(src, ii) in cell.imageUrls"
                                  :key="`${item.pi}-${ri}-${ci}-${ii}`"
                                  class="print-image-gallery__slot"
                                >
                                  <img
                                    :ref="markGalleryImgIfComplete"
                                    :src="src"
                                    alt=""
                                    class="print-image-gallery__img"
                                    loading="eager"
                                    decoding="async"
                                    @load="onGalleryImgLoad"
                                    @error="onGalleryImgLoad"
                                  />
                                </span>
                              </div>
                              <div
                                v-else-if="cell.imgSrc && cell.fillCellImage"
                                class="preview-fill-image-slot"
                                :class="{
                                  'preview-fill-image-slot--sliced': cell.fillImageSliced,
                                  'preview-fill-image-slot--merge': cell.rowspan > 1,
                                }"
                                :style="{
                                  height: cell.height,
                                  minHeight: cell.height,
                                  maxHeight: cell.height,
                                }"
                              >
                                <img
                                  :src="cell.imgSrc"
                                  :style="
                                    cell.imgStyle ||
                                    'position:absolute;inset:0;width:100%;height:100%;object-fit:cover'
                                  "
                                  loading="eager"
                                  decoding="async"
                                />
                              </div>
                              <img
                                v-else-if="cell.imgSrc"
                                :src="cell.imgSrc"
                                :style="
                                  cell.imgStyle ||
                                  'max-width:100%;max-height:200px;object-fit:contain'
                                "
                                loading="eager"
                                decoding="async"
                              />
                              <div
                                v-else-if="cell.isHtml"
                                class="print-richtext"
                                v-html="cell.value"
                              />
                              <template v-else>{{ cell.value }}</template>
                            </div>
                          </div>
                        </td>
                      </template>
                    </tr>
                  </tbody>
                </table>
              </template>
              <div v-else class="preview-empty">模板为空，请先在编辑器中设计模板内容</div>
            </div>
            <div class="paper-margin paper-margin--side" :style="marginStyles.right" />
          </div>

          <!-- Bottom margin：页脚 + 页码（页码必须在边距内，避免与正文表格重叠） -->
          <div class="paper-margin paper-margin--bottom" :style="marginStyles.bottom">
            <table
              v-if="item.footerRows.length"
              class="preview-table hf-table"
              cellspacing="0"
              cellpadding="0"
            >
              <colgroup>
                <col
                  v-for="(cell, fci) in item.footerRows[0]"
                  :key="`fc-${fci}`"
                  :style="{ width: cell.width }"
                />
              </colgroup>
              <tbody>
                <tr v-for="(row, fri) in item.footerRows" :key="`f-${item.pi}-${fri}`">
                  <td
                    v-for="(cell, fci) in row"
                    :key="fci"
                    :style="[
                      cell.style,
                      cell.borderStyle,
                      { width: cell.width, minWidth: 0, height: cell.height },
                    ]"
                    class="preview-cell hf-cell"
                  >
                    {{ cell.value }}
                  </td>
                </tr>
              </tbody>
            </table>
            <div v-if="item.showPageNumber" class="page-number">
              第 {{ item.logicalPage }} 页 / 共 {{ previewPages.length }} 页
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- eslint-disable-next-line vue/require-component-is -- 动态注入打印 CSS，静态 style 无法插值 pageRule -->
    <component is="style" type="text/css">
      @media print {
      {{ pageRule }}
      * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important;
      color-adjust: exact !important; box-sizing: border-box !important; } /*
      兜底：若误走主窗口打印，仍按纸型 mm 出纸，禁止把预览卡片缩进页心 */ html, body { margin: 0
      !important; padding: 0 !important; background: #fff !important; } body * { visibility: hidden
      !important; } .preview-pages, .preview-pages * { visibility: visible !important; }
      .preview-pages { position: absolute; left: 0; top: 0; gap: 0 !important; width: auto
      !important; margin: 0 !important; padding: 0 !important; align-items: flex-start !important; }
      .preview-paper { box-shadow: none !important; margin: 0 !important; page-break-after: auto
      !important; break-after: auto !important; page-break-inside: avoid; break-inside: avoid;
      background: #fff !important; } .preview-paper + .preview-paper { page-break-before: always;
      break-before: page; } .paper-margin--top, .paper-margin--bottom { border: none !important; }
      .preview-container { overflow: visible !important; background: transparent !important;
      padding: 0 !important; } .preview-meta, .preview-hint, .resolving-hint { display: none
      !important; } .el-dialog, .el-overlay { display: contents !important; }
      .standard-dialog__header, .standard-dialog__footer, .el-dialog__header { display: none
      !important; } .page-number, .preview-paper-guide { display: none !important; } }
    </component>
  </StandardDialog>
</template>

<style scoped lang="scss">
.preview-container {
  overflow: auto;
  max-height: calc(100vh - 120px);
  background: #f0f0f0;
  padding: 20px;
}

.preview-pages {
  display: flex;
  flex-direction: column;
  gap: 20px;
  align-items: center;
}

.preview-paper {
  background: #fff;
  box-shadow: 0 2px 12px rgba(0, 0, 0, 0.12);
  position: relative;
  overflow: hidden;
  display: flex;
  flex-direction: column;
}

.paper-margin {
  flex-shrink: 0;
  box-sizing: border-box;
  width: 100%;
  align-self: stretch;
}

.paper-margin--top {
  display: flex;
  flex-direction: column;
  justify-content: flex-end;
  border-bottom: 1px dashed #ddd;
  /* paddingLeft/Right 由 marginStyles 注入，与正文左右页边距一致 */
}

.paper-margin--bottom {
  display: flex;
  flex-direction: column;
  justify-content: flex-start;
  border-top: 1px dashed #ddd;
  margin-top: auto;
  overflow: hidden;
}

.paper-margin--side {
  flex-shrink: 0;
  display: block;
  padding: 0;
}

.paper-content-row {
  flex: 1;
  display: flex;
  width: 100%;
  min-height: 0;
  box-sizing: border-box;
}

.paper-content-body {
  position: relative;
  flex: 0 0 auto;
  min-width: 0;
  box-sizing: border-box;
  /* 存库宽原样绘制；超红线在此裁剪（与编辑器一致，不再靠 shrink 压窄） */
  overflow: hidden;
}

.preview-paper-guide {
  position: absolute;
  top: 0;
  bottom: 0;
  right: 0;
  width: 0;
  border-right: 1px dashed #e11d48;
  pointer-events: none;
  z-index: 5;
}

.preview-table {
  border-collapse: collapse;
  table-layout: fixed;
  box-sizing: border-box;
}

.preview-table > tbody > tr {
  box-sizing: border-box;
}

.preview-table > tbody > tr > td {
  box-sizing: border-box;
  vertical-align: middle;
}

.preview-table--fill {
  width: 100%;
  margin: 0;
}

.watermark-layer {
  position: absolute;
  inset: 0;
  z-index: 10;
  pointer-events: none;
  overflow: hidden;
  display: flex;
  flex-wrap: wrap;
  align-content: space-around;
  justify-content: space-around;
  gap: 40px;
  padding: 20px;
}

.watermark-text {
  font-size: 22px;
  color: #000;
  white-space: nowrap;
  user-select: none;
  pointer-events: none;
}

.preview-cell {
  box-sizing: border-box;
  padding: 2px 4px;
  font-size: 12px;
  font-family: 'Microsoft YaHei', sans-serif;
  line-height: 1.4;
  vertical-align: middle;
  /* 与编辑器默认一致：不换行；仅 cell.wrap 时加 preview-cell--wrap */
  white-space: nowrap;
  overflow: hidden;
  text-overflow: clip;
}

.preview-cell--wrap {
  white-space: pre-wrap;
  word-break: break-word;
  overflow-wrap: break-word;
  overflow: visible;
  text-overflow: clip;
}

/* Keep on-screen preview box geometry identical to the generated print CSS. */
.preview-cell--sliced {
  overflow: hidden !important;
  vertical-align: top !important;
  padding: 0 !important;
}

.preview-cell__clip--active {
  box-sizing: border-box;
  width: 100%;
  overflow: hidden;
}

.preview-cell--sliced .preview-cell__shift {
  padding: 2px 4px;
  box-sizing: border-box;
}

.preview-cell--image-gallery {
  white-space: normal !important;
  overflow: visible !important;
  vertical-align: top;
}

.preview-cell--fill-image {
  padding: 0 !important;
  line-height: 0;
  overflow: hidden !important;
  vertical-align: top;
  position: relative;
  box-sizing: border-box;
}

.preview-fill-image-slot {
  position: relative;
  width: 100%;
  overflow: hidden;
  line-height: 0;
}

/* 多行合并：槽位绝对定位铺满合并区，高度用行高之和，不写在 rowspan td 上 */
.preview-fill-image-slot--merge {
  position: absolute;
  left: 0;
  right: 0;
  top: 0;
  width: 100%;
}

.preview-cell--fill-image > img,
.preview-fill-image-slot > img {
  position: absolute;
  inset: 0;
  display: block;
  width: 100%;
  height: 100%;
  max-width: none !important;
  max-height: none !important;
  object-fit: cover;
  object-position: center;
}

.preview-fill-image-slot--sliced > img {
  inset: auto !important;
  left: 0;
  right: 0;
  max-width: none !important;
  max-height: none !important;
}

.resolving-hint {
  text-align: center;
  padding: 8px 0;
  font-size: 13px;
  color: var(--el-color-primary);
}

.preview-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px 12px;
  margin-bottom: 10px;
  padding: 8px 10px;
  border-radius: 6px;
  background: var(--el-fill-color-light);
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.preview-meta__info {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0 2px;
  min-width: 0;
  flex: 1 1 220px;
  line-height: 1.5;
}

.preview-meta__tier {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  flex: 0 0 auto;
  padding: 2px 4px 2px 8px;
  border-radius: 4px;
  background: var(--el-bg-color);
  border: 1px solid var(--el-border-color-lighter);
}

.preview-meta__tier-label {
  font-size: 12px;
  color: var(--el-text-color-regular);
  white-space: nowrap;
}

.preview-meta__demo {
  color: var(--el-text-color-placeholder);
}

.preview-meta__paper {
  color: var(--el-text-color-regular);
}

.preview-meta__print-tip {
  color: var(--el-color-primary);
}

.preview-meta__empty-sf {
  color: #b45309;
}

.preview-meta__qr-status {
  color: var(--el-text-color-secondary);
}

.preview-meta__qr-status--warn {
  color: #b45309;
}

.preview-source {
  margin-right: 8px;
}

.preview-tier {
  width: 88px;

  :deep(.el-select__wrapper) {
    min-height: 26px;
    box-shadow: none !important;
    background: transparent;
  }
}

.print-richtext {
  font-size: inherit;
  line-height: inherit;

  :deep(ul) {
    list-style: disc;
    margin: 0.25em 0;
    padding-left: 1.5em;
  }

  :deep(ol) {
    list-style: decimal;
    margin: 0.25em 0;
    padding-left: 1.5em;
  }
  /* 富文本单图可撑满；多图 gallery 缩略图不要被这条压成 100% 竖叠 */
  :deep(img:not(.print-image-gallery__img)) {
    max-width: 100%;
    height: auto;
  }
  :deep(.print-image-gallery) {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 8px;
    max-width: none;
    white-space: normal;
    line-height: 0;
  }
  :deep(.print-image-gallery__slot) {
    display: block;
    flex: 0 0 auto;
    background: #f1f5f9;
    overflow: hidden;
    border-radius: 2px;
    line-height: 0;
  }
  :deep(.print-image-gallery__img),
  :deep(.print-image-gallery img) {
    display: block;
    max-width: 160px;
    max-height: 120px;
    width: auto;
    height: auto;
    object-fit: contain;
  }
  :deep(table) {
    width: 100%;
    border-collapse: collapse;
  }
  :deep(p) {
    margin: 2px 0;
  }
}

.print-image-gallery--vue {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  gap: 8px;
  box-sizing: border-box;
  max-width: none;
  white-space: normal;
  line-height: 0;
  position: relative;
  z-index: 1;
}

.print-image-gallery--vue .print-image-gallery__slot {
  display: block;
  flex: 0 0 auto;
  background: #f1f5f9;
  overflow: hidden;
  border-radius: 2px;
  line-height: 0;
}

.print-image-gallery--vue .print-image-gallery__img {
  display: block;
  max-width: 160px;
  max-height: 120px;
  width: auto;
  height: auto;
  object-fit: contain;
  opacity: 0;
  transition: opacity 0.15s ease;
}

.print-image-gallery--vue .print-image-gallery__img.is-loaded {
  opacity: 1;
}

.print-image-gallery--column {
  flex-direction: column;
}

.print-image-gallery--column .print-image-gallery__slot {
  margin: 0;
}

.print-image-gallery--thumb .print-image-gallery__img {
  max-width: 72px !important;
  max-height: 72px !important;
}

.print-image-gallery--thumb.print-image-gallery--vue .print-image-gallery__img {
  max-width: 72px;
  max-height: 72px;
}

.preview-empty {
  padding: 60px 0;
  text-align: center;
  color: var(--el-text-color-placeholder);
  font-size: 14px;
}

.page-number {
  flex-shrink: 0;
  margin-top: auto;
  text-align: center;
  font-size: 11px;
  line-height: 1.2;
  color: var(--el-text-color-secondary);
  padding: 4px 0 2px;
}

.hf-table {
  width: 100% !important;
  max-width: 100%;
  margin-bottom: 4px;
  table-layout: fixed !important;
  border-collapse: collapse;
  align-self: stretch;
}

.paper-margin--bottom .hf-table {
  margin-bottom: 0;
}

.hf-footer {
  margin-bottom: 0;
  margin-top: auto;
}

.hf-cell {
  font-size: 10px;
  color: #666;
  vertical-align: middle;
  word-break: break-word;
  overflow: hidden;
}
</style>

<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import type {
  CellStyle,
  PaperMargins,
  PaperSettings,
  PrintOptions,
  ReferenceBackground,
} from '../types';
import { STYLE_PRESET_LIST } from '../utils/style-presets';
import { getPrintableContentSizePx } from '../utils/paper-size';
import { compressImageFile } from '../utils/compress-image';
import PrintImageCropDialog from './print-image-crop-dialog.vue';

defineOptions({ name: 'PrintTemplateSheetToolbar' });

const props = defineProps<{
  canUndo: boolean;
  canRedo: boolean;
  activeStyle: CellStyle;
  paper: PaperSettings;
  printOptions: PrintOptions;
  /** 自动保存（默认开） */
  autoSaveEnabled?: boolean;
  /** 选中明细表时显示子表工具项 */
  activeSubformLabel?: string | null;
  /** 跨页重复表头，默认 true */
  repeatHeaderOnNewPage?: boolean;
  /** 编辑器对照排版底图（不参与打印） */
  referenceBackground?: ReferenceBackground | null;
  /** 当前选中为图片字段时显示多图排列 */
  showImageLayoutTools?: boolean;
  /** 当前图片字段的多图排列方式 */
  imageLayout?: 'row' | 'column' | 'thumb';
  /** 插入打印图裁剪比例（宽/高）；有值则锁定为当前格子形状 */
  imageCropAspectRatio?: number;
  /** 当前选中行为打印跨页标题行 */
  repeatRowActive?: boolean;
}>();

const emit = defineEmits<{
  undo: [];
  redo: [];
  styleChange: [patch: Partial<CellStyle>];
  toggleBold: [];
  toggleItalic: [];
  toggleUnderline: [];
  fitSelectionToPaper: [];
  toggleAutoSave: [];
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
  borderChange: [mode: string];
  paperChange: [patch: Partial<PaperSettings>];
  printOptionsChange: [patch: Partial<PrintOptions>];
  toggleRepeatRow: [];
  clearContent: [];
  clearFormat: [];
  referenceBackgroundChange: [value: ReferenceBackground | null];
  applyStylePreset: [presetId: string];
  printPreview: [];
  headerFooter: [];
  toggleSubformRepeatHeader: [value: boolean];
  imageLayoutChange: [layout: 'row' | 'column' | 'thumb'];
  /** 插入可打印静态图片到当前选中格 */
  insertStaticImage: [payload: { dataUrl: string; fileName: string }];
}>();

const showSubformTools = computed(() => Boolean(props.activeSubformLabel));
const showImageLayoutTools = computed(() => Boolean(props.showImageLayoutTools));
const currentImageLayout = computed(() => props.imageLayout ?? 'row');

const paperPopVisible = ref(false);
const customWidthDraft = ref('');
const customHeightDraft = ref('');
const customWidthFocused = ref(false);
const customHeightFocused = ref(false);

watch(
  () => props.paper.customWidth,
  (width) => {
    if (customWidthFocused.value) return;
    customWidthDraft.value = width != null && Number.isFinite(width) ? String(width) : '';
  },
  { immediate: true },
);

watch(
  () => props.paper.customHeight,
  (height) => {
    if (customHeightFocused.value) return;
    customHeightDraft.value = height != null && Number.isFinite(height) ? String(height) : '';
  },
  { immediate: true },
);

function commitCustomPaperSize(axis: 'width' | 'height', raw: string): void {
  const focused = axis === 'width' ? customWidthFocused : customHeightFocused;
  const draft = axis === 'width' ? customWidthDraft : customHeightDraft;
  const current = axis === 'width' ? props.paper.customWidth : props.paper.customHeight;
  focused.value = false;
  const n = Number(String(raw).trim());
  if (!Number.isFinite(n)) {
    draft.value = current != null && Number.isFinite(current) ? String(current) : '';
    return;
  }
  const size = Math.min(1000, Math.max(50, n));
  draft.value = String(size);
  if (size === current) return;
  emit('paperChange', axis === 'width' ? { customWidth: size } : { customHeight: size });
}

watch(paperPopVisible, (open) => {
  if (!open) flushMarginsNow();
});
const watermarkPopVisible = ref(false);
const localMargins = reactive<PaperMargins>({ top: 19.1, bottom: 19.1, left: 17.8, right: 17.8 });

watch(
  () => props.paper.margins,
  (m) => {
    if (m) Object.assign(localMargins, m);
  },
  { immediate: true, deep: true },
);

function commitMargins(): void {
  emit('paperChange', { margins: { ...localMargins } });
}

let marginCommitTimer: ReturnType<typeof setTimeout> | null = null;

function flushMarginsNow(): void {
  if (marginCommitTimer) {
    clearTimeout(marginCommitTimer);
    marginCommitTimer = null;
  }
  commitMargins();
}

function onMarginInput(key: keyof PaperMargins, val: number | undefined): void {
  localMargins[key] = val ?? 0;
  // 防抖：避免每点一下就 pushHistory + 自动保存
  if (marginCommitTimer) clearTimeout(marginCommitTimer);
  marginCommitTimer = setTimeout(() => {
    marginCommitTimer = null;
    commitMargins();
  }, 400);
}

const FONT_FAMILIES = [
  { label: '微软雅黑', value: 'Microsoft YaHei' },
  { label: '黑体', value: 'SimHei' },
  { label: '宋体', value: 'SimSun' },
  { label: '楷体', value: 'KaiTi' },
  { label: '仿宋', value: 'FangSong' },
  { label: '等线', value: 'DengXian' },
  { label: '华文细黑', value: 'STXihei' },
  { label: '华文宋体', value: 'STSong' },
  { label: '华文楷体', value: 'STKaiti' },
  { label: '华文仿宋', value: 'STFangsong' },
  { label: '华文中宋', value: 'STZhongsong' },
  { label: 'Arial', value: 'Arial' },
  { label: 'Times New Roman', value: 'Times New Roman' },
  { label: 'Calibri', value: 'Calibri' },
];

/** 字号：pt 数字 + 常用中文号数（单独选项，不带括号数字） */
const FONT_SIZE_PT: number[] = [
  8, 9, 10, 10.5, 11, 12, 14, 15, 16, 18, 20, 22, 24, 26, 28, 36, 42, 48, 56, 72,
];
/** 中文字号 → pt（与 WPS/Word 常用对照） */
const FONT_SIZE_CN: { label: string; value: number }[] = [
  { label: '初号', value: 42 },
  { label: '小初', value: 36 },
  { label: '一号', value: 26 },
  { label: '小一', value: 24 },
  { label: '二号', value: 22 },
  { label: '小二', value: 18 },
  { label: '三号', value: 16 },
  { label: '小三', value: 15 },
  { label: '四号', value: 14 },
  { label: '小四', value: 12 },
  { label: '五号', value: 10.5 },
  { label: '小五', value: 9 },
  { label: '六号', value: 7.5 },
  { label: '小六', value: 6.5 },
  { label: '七号', value: 5.5 },
  { label: '八号', value: 5 },
];
const FONT_SIZES: { label: string; value: number; key: string }[] = [
  ...FONT_SIZE_PT.map((n) => ({ label: String(n), value: n, key: `pt-${n}` })),
  ...FONT_SIZE_CN.map((item) => ({ ...item, key: `cn-${item.label}` })),
];

const THEME_COLORS = [
  [
    '#000000',
    '#44546A',
    '#4472C4',
    '#ED7D31',
    '#A5A5A5',
    '#FFC000',
    '#5B9BD5',
    '#70AD47',
    '#7030A0',
    '#FF0000',
  ],
  [
    '#F2F2F2',
    '#D6DCE4',
    '#D9E2F3',
    '#FCE4D6',
    '#EDEDED',
    '#FFF2CC',
    '#DEEBF7',
    '#E2EFDA',
    '#E8D5F5',
    '#FCE4EC',
  ],
  [
    '#D9D9D9',
    '#ADB9CA',
    '#B4C6E7',
    '#F8CBAD',
    '#DBDBDB',
    '#FFE599',
    '#BDD7EE',
    '#C6EFCE',
    '#D1ABE8',
    '#F8BBD0',
  ],
  [
    '#BFBFBF',
    '#8496B0',
    '#8EAADB',
    '#F4B084',
    '#C0C0C0',
    '#FFD966',
    '#9DC3E6',
    '#A9D18E',
    '#BA82DB',
    '#F48FB1',
  ],
  [
    '#A6A6A6',
    '#5B6F8E',
    '#6889C7',
    '#F0945E',
    '#A0A0A0',
    '#FFC733',
    '#5B9BD5',
    '#70AD47',
    '#A35DC8',
    '#E91E63',
  ],
  [
    '#808080',
    '#44546A',
    '#4472C4',
    '#ED7D31',
    '#808080',
    '#FFC000',
    '#2E75B6',
    '#548235',
    '#7030A0',
    '#C62828',
  ],
];

const STANDARD_COLORS = [
  '#C00000',
  '#FF0000',
  '#FFC000',
  '#FFFF00',
  '#92D050',
  '#00B050',
  '#00B0F0',
  '#0070C0',
  '#002060',
  '#7030A0',
];

type RowColCommand =
  | 'insertRowAbove'
  | 'insertRowBelow'
  | 'deleteRow'
  | 'insertColLeft'
  | 'insertColRight'
  | 'insertCellShiftRight'
  | 'insertCellShiftDown'
  | 'insertCellShiftLeft'
  | 'insertCellShiftUp'
  | 'deleteCellShiftLeft'
  | 'deleteCellShiftUp'
  | 'deleteCellShiftRight'
  | 'deleteCellShiftDown'
  | 'deleteCol';

function handleInsertCommand(cmd: string): void {
  const valid: RowColCommand[] = [
    'insertRowAbove',
    'insertRowBelow',
    'insertColLeft',
    'insertColRight',
    'insertCellShiftRight',
    'insertCellShiftDown',
    'insertCellShiftLeft',
    'insertCellShiftUp',
  ];
  if (valid.includes(cmd as RowColCommand)) emit(cmd as RowColCommand as any);
}

function handleDeleteCommand(cmd: string): void {
  const valid: RowColCommand[] = [
    'deleteRow',
    'deleteCol',
    'deleteCellShiftLeft',
    'deleteCellShiftUp',
    'deleteCellShiftRight',
    'deleteCellShiftDown',
  ];
  if (valid.includes(cmd as RowColCommand)) emit(cmd as RowColCommand as any);
}

const fontColorPopVisible = ref(false);
const bgColorPopVisible = ref(false);
const referenceFileInput = ref<HTMLInputElement | null>(null);
const printImageFileInput = ref<HTMLInputElement | null>(null);
const printImageCropVisible = ref(false);
const printImageCropSourceUrl = ref('');
const printImageCropFileName = ref('image.jpg');

async function onReferenceFileChange(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = '';
  if (!file) return;
  if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) {
    ElMessage.warning('底图仅支持 PNG、JPG、JPEG 或 WebP');
    return;
  }
  if (file.size > 10 * 1024 * 1024) {
    ElMessage.warning('底图文件不能超过 10MB');
    return;
  }
  try {
    const dataUrl = await compressImageFile(file, {
      maxEdge: 2000,
      jpegQuality: 0.82,
      maxBytes: 1.5 * 1024 * 1024,
      mime: file.type === 'image/png' ? 'image/png' : 'image/jpeg',
    });
    // 默认放在可打印区红线右侧，避免叠在表格上造成「对不齐」的歧义
    const offsetX = Math.round(getPrintableContentSizePx(props.paper).width) + 16;
    emit('referenceBackgroundChange', {
      dataUrl,
      fileName: file.name,
      opacity: props.referenceBackground?.opacity ?? 35,
      visible: true,
      fit: props.referenceBackground?.fit ?? 'contain',
      offsetX,
      offsetY: 0,
      scale: 1,
    });
    ElMessage.success('对照排版底图已添加：仅编辑器可见，不打印，云端模板不保存大图');
  } catch (error: any) {
    ElMessage.error(error?.message || '底图上传失败');
  }
}

async function onPrintImageFileChange(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = '';
  if (!file) return;
  if (!['image/png', 'image/jpeg', 'image/webp', 'image/gif'].includes(file.type)) {
    ElMessage.warning('请上传 PNG / JPG / WEBP / GIF 图片');
    return;
  }
  if (file.size > 8 * 1024 * 1024) {
    ElMessage.warning('图片请小于 8MB');
    return;
  }
  try {
    if (printImageCropSourceUrl.value.startsWith('blob:')) {
      URL.revokeObjectURL(printImageCropSourceUrl.value);
    }
    printImageCropSourceUrl.value = URL.createObjectURL(file);
    printImageCropFileName.value = file.name || 'image.jpg';
    printImageCropVisible.value = true;
  } catch (error: any) {
    ElMessage.error(error?.message || '图片读取失败');
  }
}

function onPrintImageCropConfirm(payload: { dataUrl: string; fileName: string }): void {
  if (printImageCropSourceUrl.value.startsWith('blob:')) {
    URL.revokeObjectURL(printImageCropSourceUrl.value);
  }
  printImageCropSourceUrl.value = '';
  emit('insertStaticImage', payload);
}

function onPrintImageCropCancel(): void {
  if (printImageCropSourceUrl.value.startsWith('blob:')) {
    URL.revokeObjectURL(printImageCropSourceUrl.value);
  }
  printImageCropSourceUrl.value = '';
}

function onReferenceBgCommand(cmd: string): void {
  if (cmd === 'toggle' && props.referenceBackground) {
    emit('referenceBackgroundChange', {
      ...props.referenceBackground,
      visible: !props.referenceBackground.visible,
    });
    return;
  }
  if (cmd === 'replace') {
    referenceFileInput.value?.click();
    return;
  }
  if (cmd === 'remove') {
    void confirmDelete({
      title: '移除底图',
      message: '确定移除对照排版底图？',
      confirmButtonText: '移除',
    })
      .then((accepted) => {
        if (accepted) emit('referenceBackgroundChange', null);
      })
      .catch(() => {
        ElMessage.error('无法打开移除确认，请稍后重试');
      });
  }
}

function onMoreCommand(cmd: string): void {
  if (cmd === 'autosave') {
    emit('toggleAutoSave');
    return;
  }
  if (cmd === 'repeat-row') {
    emit('toggleRepeatRow');
    return;
  }
  if (cmd === 'clear-content') {
    emit('clearContent');
    return;
  }
  if (cmd === 'clear-format') {
    emit('clearFormat');
    return;
  }
  if (cmd.startsWith('style:')) {
    emit('applyStylePreset', cmd.slice('style:'.length));
    return;
  }
  if (cmd === 'ref-upload' || cmd === 'ref-replace') {
    referenceFileInput.value?.click();
    return;
  }
  if (cmd === 'ref-toggle') {
    onReferenceBgCommand('toggle');
    return;
  }
  if (cmd === 'ref-remove') {
    onReferenceBgCommand('remove');
  }
}

function pickFontColor(color: string): void {
  emit('styleChange', { color });
  fontColorPopVisible.value = false;
}

function pickBgColor(color: string): void {
  emit('styleChange', { fill: color });
  bgColorPopVisible.value = false;
}

function clearBgColor(): void {
  emit('styleChange', { fill: '' });
  bgColorPopVisible.value = false;
}
</script>

<template>
  <div class="sheet-toolbar">
    <input
      ref="referenceFileInput"
      class="reference-bg-panel__file"
      type="file"
      accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp"
      @change="onReferenceFileChange"
    />
    <input
      ref="printImageFileInput"
      class="reference-bg-panel__file"
      type="file"
      accept=".png,.jpg,.jpeg,.webp,.gif,image/png,image/jpeg,image/webp,image/gif"
      @change="onPrintImageFileChange"
    />
    <PrintImageCropDialog
      v-model:visible="printImageCropVisible"
      :source-url="printImageCropSourceUrl"
      :file-name="printImageCropFileName"
      :aspect-ratio="props.imageCropAspectRatio"
      @confirm="onPrintImageCropConfirm"
      @cancel="onPrintImageCropCancel"
    />
    <div class="toolbar-row">
      <!-- 撤销/重做 -->
      <div class="toolbar-group">
        <ElTooltip content="撤销 (Ctrl+Z)" :show-after="400">
          <button class="tb-btn" :disabled="!canUndo" @click="emit('undo')">
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path
                d="M12.5 8c-2.65 0-5.05.99-6.9 2.6L2 7v9h9l-3.62-3.62c1.39-1.16 3.16-1.88 5.12-1.88 3.54 0 6.55 2.31 7.6 5.5l2.37-.78C21.08 11.03 17.15 8 12.5 8z"
                fill="currentColor"
              />
            </svg>
          </button>
        </ElTooltip>
        <ElTooltip content="重做 (Ctrl+Y)" :show-after="400">
          <button class="tb-btn" :disabled="!canRedo" @click="emit('redo')">
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path
                d="M18.4 10.6C16.55 8.99 14.15 8 11.5 8c-4.65 0-8.58 3.03-9.96 7.22L3.9 16c1.05-3.19 4.05-5.5 7.6-5.5 1.95 0 3.73.72 5.12 1.88L13 16h9V7l-3.6 3.6z"
                fill="currentColor"
              />
            </svg>
          </button>
        </ElTooltip>
      </div>

      <div class="toolbar-sep" />

      <!-- 字体 -->
      <div class="toolbar-group">
        <ElSelect
          :model-value="activeStyle.fontFamily || 'Microsoft YaHei'"
          size="small"
          class="tb-font-family"
          @change="(v: string) => emit('styleChange', { fontFamily: v })"
        >
          <ElOption
            v-for="f in FONT_FAMILIES"
            :key="f.value"
            :label="f.label"
            :value="f.value"
            :style="{ fontFamily: f.value }"
          />
        </ElSelect>
      </div>

      <!-- 字号（pt 数字 + 中文号数） -->
      <div class="toolbar-group">
        <ElSelect
          :model-value="activeStyle.fontSize ?? 10.5"
          size="small"
          class="tb-font-size"
          filterable
          allow-create
          default-first-option
          @change="
            (v: number | string) => {
              const n = typeof v === 'number' ? v : Number(v);
              if (!Number.isFinite(n) || n < 5 || n > 72) return;
              emit('styleChange', { fontSize: Math.round(n * 10) / 10 });
            }
          "
        >
          <ElOption v-for="s in FONT_SIZES" :key="s.key" :label="s.label" :value="s.value" />
        </ElSelect>
      </div>

      <div class="toolbar-sep" />

      <!-- 加粗 -->
      <ElTooltip content="加粗 (Ctrl+B)" :show-after="400">
        <button class="tb-btn" :class="{ active: activeStyle.bold }" @click="emit('toggleBold')">
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path
              d="M15.6 10.79c.97-.67 1.65-1.77 1.65-2.79 0-2.26-1.75-4-4-4H7v14h7.04c2.09 0 3.71-1.7 3.71-3.79 0-1.52-.86-2.82-2.15-3.42zM10 6.5h3c.83 0 1.5.67 1.5 1.5s-.67 1.5-1.5 1.5h-3v-3zm3.5 9H10v-3h3.5c.83 0 1.5.67 1.5 1.5s-.67 1.5-1.5 1.5z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>

      <!-- 斜体 -->
      <ElTooltip content="斜体 (Ctrl+I)" :show-after="400">
        <button
          class="tb-btn"
          :class="{ active: activeStyle.italic }"
          @click="emit('toggleItalic')"
        >
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path d="M10 4v3h2.21l-3.42 8H6v3h8v-3h-2.21l3.42-8H18V4z" fill="currentColor" />
          </svg>
        </button>
      </ElTooltip>

      <!-- 下划线 -->
      <ElTooltip content="下划线 (Ctrl+U)" :show-after="400">
        <button
          class="tb-btn"
          :class="{ active: activeStyle.underline }"
          @click="emit('toggleUnderline')"
        >
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path
              d="M12 17c3.31 0 6-2.69 6-6V3h-2.5v8c0 1.93-1.57 3.5-3.5 3.5S8.5 12.93 8.5 11V3H6v8c0 3.31 2.69 6 6 6zm-7 2v2h14v-2H5z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>

      <div class="toolbar-sep" />

      <!-- 字体颜色 -->
      <ElPopover
        :visible="fontColorPopVisible"
        placement="bottom-start"
        :width="240"
        :offset="4"
        @update:visible="fontColorPopVisible = $event"
      >
        <template #reference>
          <button
            class="tb-btn tb-color-btn"
            title="字体颜色"
            @click="fontColorPopVisible = !fontColorPopVisible"
          >
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path
                d="M11.1 3L6 18h2.4l1.2-3.2h5.8L16.6 18H19L13.9 3h-2.8zM10.2 13l2.3-6.1h.1L14.9 13H10.2z"
                fill="currentColor"
              />
            </svg>
            <span class="tb-color-bar" :style="{ background: activeStyle.color || '#000' }" />
          </button>
        </template>
        <div class="color-panel">
          <div class="color-panel__section">主题颜色</div>
          <div v-for="(row, ri) in THEME_COLORS" :key="ri" class="color-row">
            <button
              v-for="c in row"
              :key="c"
              class="color-swatch"
              :style="{ background: c }"
              :title="c"
              @click="pickFontColor(c)"
            />
          </div>
          <div class="color-panel__section">标准色</div>
          <div class="color-row">
            <button
              v-for="c in STANDARD_COLORS"
              :key="c"
              class="color-swatch"
              :style="{ background: c }"
              :title="c"
              @click="pickFontColor(c)"
            />
          </div>
        </div>
      </ElPopover>

      <!-- 背景颜色 -->
      <ElPopover
        :visible="bgColorPopVisible"
        placement="bottom-start"
        :width="240"
        :offset="4"
        @update:visible="bgColorPopVisible = $event"
      >
        <template #reference>
          <button
            class="tb-btn tb-color-btn"
            title="背景颜色"
            @click="bgColorPopVisible = !bgColorPopVisible"
          >
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path
                d="M18 4V3c0-.55-.45-1-1-1H5c-.55 0-1 .45-1 1v4c0 .55.45 1 1 1h12c.55 0 1-.45 1-1V6h1v4H9v11c0 .55.45 1 1 1h2c.55 0 1-.45 1-1v-9h8V4h-3z"
                fill="currentColor"
              />
            </svg>
            <span class="tb-color-bar" :style="{ background: activeStyle.fill || 'transparent' }" />
          </button>
        </template>
        <div class="color-panel">
          <button class="color-panel__clear" @click="clearBgColor">无填充色</button>
          <div class="color-panel__section">主题颜色</div>
          <div v-for="(row, ri) in THEME_COLORS" :key="ri" class="color-row">
            <button
              v-for="c in row"
              :key="c"
              class="color-swatch"
              :style="{ background: c }"
              :title="c"
              @click="pickBgColor(c)"
            />
          </div>
          <div class="color-panel__section">标准色</div>
          <div class="color-row">
            <button
              v-for="c in STANDARD_COLORS"
              :key="c"
              class="color-swatch"
              :style="{ background: c }"
              :title="c"
              @click="pickBgColor(c)"
            />
          </div>
        </div>
      </ElPopover>

      <div class="toolbar-sep" />

      <!-- 水平对齐 -->
      <ElTooltip content="左对齐" :show-after="400">
        <button
          class="tb-btn"
          :class="{ active: (activeStyle.align ?? 'left') === 'left' }"
          @click="emit('styleChange', { align: 'left' })"
        >
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path
              d="M15 15H3v2h12v-2zm0-8H3v2h12V7zM3 13h18v-2H3v2zM3 21h18v-2H3v2zM3 3v2h18V3H3z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>
      <ElTooltip content="居中对齐" :show-after="400">
        <button
          class="tb-btn"
          :class="{ active: activeStyle.align === 'center' }"
          @click="emit('styleChange', { align: 'center' })"
        >
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path
              d="M7 15v2h10v-2H7zm-4 6h18v-2H3v2zm0-8h18v-2H3v2zm4-6v2h10V7H7zM3 3v2h18V3H3z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>
      <ElTooltip content="右对齐" :show-after="400">
        <button
          class="tb-btn"
          :class="{ active: activeStyle.align === 'right' }"
          @click="emit('styleChange', { align: 'right' })"
        >
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path
              d="M3 21h18v-2H3v2zm6-4h12v-2H9v2zm-6-4h18v-2H3v2zm6-4h12V7H9v2zM3 3v2h18V3H3z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>

      <div class="toolbar-sep" />

      <!-- 垂直对齐 -->
      <ElTooltip content="顶部对齐" :show-after="400">
        <button
          class="tb-btn"
          :class="{ active: activeStyle.vAlign === 'top' }"
          @click="emit('styleChange', { vAlign: 'top' })"
        >
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path d="M8 11h3v10h2V11h3l-4-4-4 4zM4 3v2h16V3H4z" fill="currentColor" />
          </svg>
        </button>
      </ElTooltip>
      <ElTooltip content="垂直居中" :show-after="400">
        <button
          class="tb-btn"
          :class="{ active: (activeStyle.vAlign ?? 'middle') === 'middle' }"
          @click="emit('styleChange', { vAlign: 'middle' })"
        >
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path
              d="M8 19h3v4h2v-4h3l-4-4-4 4zm8-14h-3V1h-2v4H8l4 4 4-4zM4 11v2h16v-2H4z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>
      <ElTooltip content="底部对齐" :show-after="400">
        <button
          class="tb-btn"
          :class="{ active: activeStyle.vAlign === 'bottom' }"
          @click="emit('styleChange', { vAlign: 'bottom' })"
        >
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path d="M16 13h-3V3h-2v10H8l4 4 4-4zM4 19v2h16v-2H4z" fill="currentColor" />
          </svg>
        </button>
      </ElTooltip>

      <div class="toolbar-sep" />

      <!-- 边框 -->
      <ElDropdown trigger="click" @command="(cmd: string) => emit('borderChange', cmd)">
        <button class="tb-btn tb-btn--dropdown" title="边框">
          <svg viewBox="0 0 20 20" class="tb-icon">
            <rect
              x="1"
              y="1"
              width="18"
              height="18"
              fill="none"
              stroke="currentColor"
              stroke-width="1.6"
            />
            <line x1="1" y1="10" x2="19" y2="10" stroke="currentColor" stroke-width="1" />
            <line x1="10" y1="1" x2="10" y2="19" stroke="currentColor" stroke-width="1" />
          </svg>
          <svg viewBox="0 0 10 6" class="tb-arrow">
            <path d="M1 1l4 4 4-4" stroke="currentColor" fill="none" stroke-width="1.2" />
          </svg>
        </button>
        <template #dropdown>
          <ElDropdownMenu class="border-dropdown">
            <ElDropdownItem command="none">
              <svg viewBox="0 0 20 20" class="dd-icon">
                <rect
                  x="2"
                  y="2"
                  width="16"
                  height="16"
                  rx="1"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1"
                  stroke-dasharray="2 2"
                />
              </svg>
              <span>无框线(N)</span>
            </ElDropdownItem>
            <ElDropdownItem command="all">
              <svg viewBox="0 0 20 20" class="dd-icon">
                <rect
                  x="2"
                  y="2"
                  width="16"
                  height="16"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.5"
                />
                <line x1="10" y1="2" x2="10" y2="18" stroke="currentColor" stroke-width="1" />
                <line x1="2" y1="10" x2="18" y2="10" stroke="currentColor" stroke-width="1" />
              </svg>
              <span>所有框线(A)</span>
            </ElDropdownItem>
            <ElDropdownItem command="outer">
              <svg viewBox="0 0 20 20" class="dd-icon">
                <rect
                  x="2"
                  y="2"
                  width="16"
                  height="16"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.5"
                />
              </svg>
              <span>外侧框线(S)</span>
            </ElDropdownItem>
            <ElDropdownItem command="thick">
              <svg viewBox="0 0 20 20" class="dd-icon">
                <rect
                  x="2"
                  y="2"
                  width="16"
                  height="16"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="2.5"
                />
              </svg>
              <span>粗匣框线(T)</span>
            </ElDropdownItem>
            <ElDropdownItem command="allThick">
              <svg viewBox="0 0 20 20" class="dd-icon">
                <rect
                  x="2"
                  y="2"
                  width="16"
                  height="16"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="2.5"
                />
                <line x1="10" y1="2" x2="10" y2="18" stroke="currentColor" stroke-width="1" />
                <line x1="2" y1="10" x2="18" y2="10" stroke="currentColor" stroke-width="1" />
              </svg>
              <span>全表框线(Q)</span>
            </ElDropdownItem>
            <ElDropdownItem divided command="bottom">
              <svg viewBox="0 0 20 20" class="dd-icon">
                <line x1="2" y1="18" x2="18" y2="18" stroke="currentColor" stroke-width="1.5" />
              </svg>
              <span>下框线(O)</span>
            </ElDropdownItem>
            <ElDropdownItem command="top">
              <svg viewBox="0 0 20 20" class="dd-icon">
                <line x1="2" y1="2" x2="18" y2="2" stroke="currentColor" stroke-width="1.5" />
              </svg>
              <span>上框线(P)</span>
            </ElDropdownItem>
            <ElDropdownItem command="left">
              <svg viewBox="0 0 20 20" class="dd-icon">
                <line x1="2" y1="2" x2="2" y2="18" stroke="currentColor" stroke-width="1.5" />
              </svg>
              <span>左框线(L)</span>
            </ElDropdownItem>
            <ElDropdownItem command="right">
              <svg viewBox="0 0 20 20" class="dd-icon">
                <line x1="18" y1="2" x2="18" y2="18" stroke="currentColor" stroke-width="1.5" />
              </svg>
              <span>右框线(R)</span>
            </ElDropdownItem>
          </ElDropdownMenu>
        </template>
      </ElDropdown>

      <div class="toolbar-sep" />

      <!-- 合并 -->
      <ElTooltip content="合并/取消合并单元格" :show-after="400">
        <button class="tb-btn" @click="emit('merge')">
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path d="M3 3v18h18V3H3zm16 16H5V5h14v14z" fill="currentColor" />
            <path d="M11 7l-4 4h3v2H7l4 4v-3h2v3l4-4h-3V11h3l-4-4v3h-2V7z" fill="currentColor" />
          </svg>
        </button>
      </ElTooltip>

      <div class="toolbar-sep" />

      <!-- 插入 -->
      <ElDropdown trigger="click" @command="handleInsertCommand">
        <button class="tb-btn tb-btn--dropdown" title="插入">
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path
              d="M4 4h16v2H4V4zm0 4h16v2H4V8zm0 4h10v2H4v-2zm0 4h10v2H4v-2zm14-2v-2h2v2h2v2h-2v2h-2v-2h-2v-2h2z"
              fill="currentColor"
            />
          </svg>
          <svg viewBox="0 0 10 6" class="tb-arrow">
            <path d="M1 1l4 4 4-4" stroke="currentColor" fill="none" stroke-width="1.2" />
          </svg>
        </button>
        <template #dropdown>
          <ElDropdownMenu>
            <ElDropdownItem command="insertCellShiftRight">插入单元格，右移</ElDropdownItem>
            <ElDropdownItem command="insertCellShiftDown">插入单元格，下移</ElDropdownItem>
            <ElDropdownItem command="insertCellShiftLeft">插入单元格，左移</ElDropdownItem>
            <ElDropdownItem command="insertCellShiftUp">插入单元格，上移</ElDropdownItem>
            <ElDropdownItem divided command="insertRowAbove">向上插入行</ElDropdownItem>
            <ElDropdownItem command="insertRowBelow">向下插入行</ElDropdownItem>
            <ElDropdownItem command="insertColLeft">向左插入列</ElDropdownItem>
            <ElDropdownItem command="insertColRight">向右插入列</ElDropdownItem>
          </ElDropdownMenu>
        </template>
      </ElDropdown>

      <!-- 删除 -->
      <ElDropdown trigger="click" @command="handleDeleteCommand">
        <button class="tb-btn tb-btn--dropdown" title="删除">
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path
              d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"
              fill="currentColor"
            />
          </svg>
          <svg viewBox="0 0 10 6" class="tb-arrow">
            <path d="M1 1l4 4 4-4" stroke="currentColor" fill="none" stroke-width="1.2" />
          </svg>
        </button>
        <template #dropdown>
          <ElDropdownMenu>
            <ElDropdownItem command="deleteCellShiftLeft">删除单元格，左移</ElDropdownItem>
            <ElDropdownItem command="deleteCellShiftUp">删除单元格，上移</ElDropdownItem>
            <ElDropdownItem command="deleteCellShiftRight">删除单元格，右移</ElDropdownItem>
            <ElDropdownItem command="deleteCellShiftDown">删除单元格，下移</ElDropdownItem>
            <ElDropdownItem divided command="deleteRow">删除行</ElDropdownItem>
            <ElDropdownItem command="deleteCol">删除列</ElDropdownItem>
          </ElDropdownMenu>
        </template>
      </ElDropdown>

      <div class="toolbar-sep" />

      <!-- 纸张设置 -->
      <ElPopover
        v-model:visible="paperPopVisible"
        placement="bottom"
        :width="260"
        trigger="click"
        popper-class="paper-settings-popover"
      >
        <template #reference>
          <button class="tb-btn tb-btn--dropdown" title="纸张设置">
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path
                d="M14 2H6c-1.1 0-2 .9-2 2v16c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V8l-6-6zM6 20V4h7v5h5v11H6z"
                fill="currentColor"
              />
              <path d="M8 13h8v1.5H8V13zm0 3h5v1.5H8V16z" fill="currentColor" />
            </svg>
            <svg viewBox="0 0 10 6" class="tb-arrow">
              <path d="M1 1l4 4 4-4" stroke="currentColor" fill="none" stroke-width="1.2" />
            </svg>
          </button>
        </template>

        <div class="paper-panel">
          <div class="paper-panel__row">
            <span class="paper-panel__label">纸张大小</span>
            <ElSelect
              :model-value="paper.type"
              size="small"
              class="paper-panel__select"
              @change="(v: string) => emit('paperChange', { type: v as PaperSettings['type'] })"
            >
              <ElOption label="A4 (210×297mm)" value="A4" />
              <ElOption label="A3 (297×420mm)" value="A3" />
              <ElOption label="A5 (148×210mm)" value="A5" />
              <ElOption label="B5 (176×250mm)" value="B5" />
              <ElOption label="自定义" value="custom" />
            </ElSelect>
          </div>

          <div v-if="paper.type === 'custom'" class="paper-panel__row" style="gap: 8px">
            <span class="paper-panel__label">宽×高</span>
            <ElInput
              :model-value="customWidthDraft"
              size="small"
              style="width: 70px"
              placeholder="宽"
              @focus="customWidthFocused = true"
              @input="(v: string) => (customWidthDraft = String(v))"
              @change="(v: string) => commitCustomPaperSize('width', v)"
            />
            <span>×</span>
            <ElInput
              :model-value="customHeightDraft"
              size="small"
              style="width: 70px"
              placeholder="高"
              @focus="customHeightFocused = true"
              @input="(v: string) => (customHeightDraft = String(v))"
              @change="(v: string) => commitCustomPaperSize('height', v)"
            />
            <span style="font-size: 12px; color: var(--el-text-color-secondary)">mm</span>
          </div>

          <div class="paper-panel__row">
            <span class="paper-panel__label">纸张方向</span>
            <ElRadioGroup
              :model-value="paper.orientation"
              size="small"
              @change="
                (v: string) => emit('paperChange', { orientation: v as 'portrait' | 'landscape' })
              "
            >
              <ElRadioButton value="portrait">纵向</ElRadioButton>
              <ElRadioButton value="landscape">横向</ElRadioButton>
            </ElRadioGroup>
          </div>

          <div class="paper-panel__divider" />

          <div class="paper-panel__section-title">单元格高度</div>
          <div
            class="paper-panel__row"
            style="flex-direction: column; align-items: stretch; gap: 6px"
          >
            <ElRadioGroup
              :model-value="printOptions.heightMode ?? 'fixed'"
              size="small"
              @change="
                (v: string) => emit('printOptionsChange', { heightMode: v as 'dynamic' | 'fixed' })
              "
            >
              <ElRadio value="fixed">
                <span class="height-mode-label">固定高度</span>
              </ElRadio>
              <ElRadio value="dynamic">
                <span class="height-mode-label">动态高度</span>
              </ElRadio>
            </ElRadioGroup>
            <div class="height-mode-hint">
              {{
                (printOptions.heightMode ?? 'fixed') === 'fixed'
                  ? '字段内容超宽会换行并撑高；其他内容超出裁切'
                  : '内容超出时自动撑高'
              }}
            </div>
          </div>

          <div class="paper-panel__divider" />

          <div class="paper-panel__section-title">页边距</div>
          <div
            class="paper-panel__hint"
            style="
              margin: 0 0 8px;
              font-size: 12px;
              color: var(--el-text-color-secondary);
              line-height: 1.4;
            "
          >
            调整页边距不会改变列宽。可用「铺满纸宽」贴红线，或「调整列宽」重新对齐。
          </div>
          <div class="paper-panel__margins">
            <div class="margin-field">
              <span class="margin-field__label">上：</span>
              <ElInputNumber
                :model-value="localMargins.top"
                size="small"
                :min="0"
                :max="100"
                :step="0.1"
                :precision="1"
                :controls="false"
                class="margin-field__input"
                @update:model-value="(v: number | undefined) => onMarginInput('top', v)"
              />
              <span class="margin-field__unit">mm</span>
            </div>
            <div class="margin-field">
              <span class="margin-field__label">下：</span>
              <ElInputNumber
                :model-value="localMargins.bottom"
                size="small"
                :min="0"
                :max="100"
                :step="0.1"
                :precision="1"
                :controls="false"
                class="margin-field__input"
                @update:model-value="(v: number | undefined) => onMarginInput('bottom', v)"
              />
              <span class="margin-field__unit">mm</span>
            </div>
            <div class="margin-field">
              <span class="margin-field__label">左：</span>
              <ElInputNumber
                :model-value="localMargins.left"
                size="small"
                :min="0"
                :max="100"
                :step="0.1"
                :precision="1"
                :controls="false"
                class="margin-field__input"
                @update:model-value="(v: number | undefined) => onMarginInput('left', v)"
              />
              <span class="margin-field__unit">mm</span>
            </div>
            <div class="margin-field">
              <span class="margin-field__label">右：</span>
              <ElInputNumber
                :model-value="localMargins.right"
                size="small"
                :min="0"
                :max="100"
                :step="0.1"
                :precision="1"
                :controls="false"
                class="margin-field__input"
                @update:model-value="(v: number | undefined) => onMarginInput('right', v)"
              />
              <span class="margin-field__unit">mm</span>
            </div>
          </div>
        </div>
      </ElPopover>

      <!-- 水印设置 -->
      <ElPopover
        v-model:visible="watermarkPopVisible"
        placement="bottom"
        :width="260"
        trigger="click"
      >
        <template #reference>
          <button class="tb-btn tb-btn--dropdown" title="水印设置">
            <svg viewBox="0 0 24 24" class="tb-icon">
              <rect
                x="3"
                y="3"
                width="18"
                height="18"
                rx="2"
                fill="none"
                stroke="currentColor"
                stroke-width="1.5"
              />
              <line
                x1="3"
                y1="9"
                x2="9"
                y2="3"
                stroke="currentColor"
                stroke-width=".9"
                stroke-dasharray="1.5 1.5"
                opacity=".55"
              />
              <line
                x1="3"
                y1="13"
                x2="13"
                y2="3"
                stroke="currentColor"
                stroke-width=".9"
                stroke-dasharray="1.5 1.5"
                opacity=".55"
              />
              <line
                x1="3"
                y1="17"
                x2="17"
                y2="3"
                stroke="currentColor"
                stroke-width=".9"
                stroke-dasharray="1.5 1.5"
                opacity=".55"
              />
              <line
                x1="3"
                y1="21"
                x2="21"
                y2="3"
                stroke="currentColor"
                stroke-width=".9"
                stroke-dasharray="1.5 1.5"
                opacity=".55"
              />
              <line
                x1="7"
                y1="21"
                x2="21"
                y2="7"
                stroke="currentColor"
                stroke-width=".9"
                stroke-dasharray="1.5 1.5"
                opacity=".55"
              />
              <line
                x1="11"
                y1="21"
                x2="21"
                y2="11"
                stroke="currentColor"
                stroke-width=".9"
                stroke-dasharray="1.5 1.5"
                opacity=".55"
              />
              <line
                x1="15"
                y1="21"
                x2="21"
                y2="15"
                stroke="currentColor"
                stroke-width=".9"
                stroke-dasharray="1.5 1.5"
                opacity=".55"
              />
            </svg>
            <svg viewBox="0 0 10 6" class="tb-arrow">
              <path d="M1 1l4 4 4-4" stroke="currentColor" fill="none" stroke-width="1.2" />
            </svg>
          </button>
        </template>
        <div class="paper-panel">
          <div class="paper-panel__row">
            <span class="paper-panel__label">启用水印</span>
            <ElSwitch
              :model-value="printOptions.watermarkEnabled"
              @change="(v: boolean) => emit('printOptionsChange', { watermarkEnabled: v })"
            />
          </div>
          <div class="paper-panel__row">
            <span class="paper-panel__label">水印文字</span>
            <ElInput
              :model-value="printOptions.watermarkText"
              size="small"
              style="width: 140px"
              placeholder="请输入水印文字"
              :disabled="!printOptions.watermarkEnabled"
              @input="(v: string) => emit('printOptionsChange', { watermarkText: v })"
            />
          </div>
          <div
            class="paper-panel__row"
            style="flex-direction: column; align-items: stretch; gap: 4px"
          >
            <span class="paper-panel__label">透明度 ({{ printOptions.watermarkOpacity }}%)</span>
            <ElSlider
              :model-value="printOptions.watermarkOpacity"
              :min="5"
              :max="80"
              :disabled="!printOptions.watermarkEnabled"
              @input="(v: number) => emit('printOptionsChange', { watermarkOpacity: v })"
            />
          </div>
          <div
            class="paper-panel__row"
            style="flex-direction: column; align-items: stretch; gap: 4px"
          >
            <span class="paper-panel__label">旋转角度 ({{ printOptions.watermarkAngle }}°)</span>
            <ElSlider
              :model-value="printOptions.watermarkAngle"
              :min="-90"
              :max="0"
              :disabled="!printOptions.watermarkEnabled"
              @input="(v: number) => emit('printOptionsChange', { watermarkAngle: v })"
            />
          </div>
        </div>
      </ElPopover>

      <div class="toolbar-sep" />

      <!-- 模板预览：只验排版；字段码真数据请到 Cube 批量打印 -->
      <ElTooltip
        content="模板预览：演示或近期单据。字段码请到 Cube 勾选数据后批量打印，扫码才对应具体单据。"
        :show-after="400"
      >
        <button class="tb-btn" title="模板预览" @click="emit('printPreview')">
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path
              d="M19 8H5c-1.66 0-3 1.34-3 3v6h4v4h12v-4h4v-6c0-1.66-1.34-3-3-3zm-3 11H8v-5h8v5zm3-7c-.55 0-1-.45-1-1s.45-1 1-1 1 .45 1 1-.45 1-1 1zm-1-9H6v4h12V3z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>

      <!-- 页眉页脚 -->
      <ElTooltip content="页眉页脚" :show-after="400">
        <button class="tb-btn" title="页眉页脚" @click="emit('headerFooter')">
          <svg viewBox="0 0 24 24" class="tb-icon">
            <path
              d="M4 6h16v2H4zm0 4h16v2H4zm0 4h10v2H4zm14 0v4h-4v-2h2v-2h-2v-2h6z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>

      <div class="toolbar-sep" />

      <template v-if="showSubformTools">
        <div class="toolbar-group">
          <ElTooltip
            :content="
              (activeSubformLabel ? `${activeSubformLabel} · ` : '') +
              (repeatHeaderOnNewPage !== false ? '关闭跨页表头' : '开启跨页表头')
            "
            :show-after="400"
          >
            <button
              class="tb-btn"
              :class="{ active: repeatHeaderOnNewPage !== false }"
              :title="repeatHeaderOnNewPage !== false ? '关闭跨页表头' : '开启跨页表头'"
              @click="emit('toggleSubformRepeatHeader', repeatHeaderOnNewPage === false)"
            >
              <svg viewBox="0 0 24 24" class="tb-icon">
                <path
                  d="M4 4h16v3H4V4zm0 5h16v2H4V9zm0 4h10v2H4v-2zm0 4h16v2H4v-2z"
                  fill="currentColor"
                  opacity="0.35"
                />
                <path d="M4 4h16v3H4V4z" fill="currentColor" />
                <path d="M18 14v-2.5l3.5 3L18 17.5V15h-3v-1h3z" fill="currentColor" />
              </svg>
            </button>
          </ElTooltip>
        </div>
        <div class="toolbar-sep" />
      </template>

      <div class="toolbar-group">
        <ElTooltip content="选中行贴红线（图片格框一并贴齐）" :show-after="400">
          <button class="tb-btn" @click="emit('fitSelectionToPaper')">
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path d="M4 6h16v12H4V6z" fill="none" stroke="currentColor" stroke-width="1.6" />
              <path
                d="M8 6v12M16 6v12"
                fill="none"
                stroke="currentColor"
                stroke-width="1.4"
                stroke-dasharray="2 2"
              />
              <path
                d="M4 12h3M17 12h3"
                fill="none"
                stroke="currentColor"
                stroke-width="1.8"
                stroke-linecap="round"
              />
            </svg>
          </button>
        </ElTooltip>
      </div>

      <template v-if="showImageLayoutTools">
        <div class="toolbar-sep" />
        <div class="toolbar-group">
          <ElDropdown
            trigger="click"
            @command="(cmd: string) => emit('imageLayoutChange', cmd as 'row' | 'column' | 'thumb')"
          >
            <button class="tb-btn tb-btn--dropdown" type="button" title="多图排列">
              <svg v-if="currentImageLayout === 'column'" viewBox="0 0 24 24" class="tb-icon">
                <rect x="7" y="3" width="10" height="5" rx="1" fill="currentColor" />
                <rect x="7" y="10" width="10" height="5" rx="1" fill="currentColor" />
                <rect x="7" y="17" width="10" height="5" rx="1" fill="currentColor" />
              </svg>
              <svg v-else-if="currentImageLayout === 'thumb'" viewBox="0 0 24 24" class="tb-icon">
                <rect x="3" y="3" width="4" height="4" rx="0.5" fill="currentColor" />
                <rect x="10" y="3" width="4" height="4" rx="0.5" fill="currentColor" />
                <rect x="17" y="3" width="4" height="4" rx="0.5" fill="currentColor" />
                <rect x="3" y="10" width="4" height="4" rx="0.5" fill="currentColor" />
                <rect x="10" y="10" width="4" height="4" rx="0.5" fill="currentColor" />
                <rect x="17" y="10" width="4" height="4" rx="0.5" fill="currentColor" />
                <rect x="3" y="17" width="4" height="4" rx="0.5" fill="currentColor" />
                <rect x="10" y="17" width="4" height="4" rx="0.5" fill="currentColor" />
                <rect x="17" y="17" width="4" height="4" rx="0.5" fill="currentColor" />
              </svg>
              <svg v-else viewBox="0 0 24 24" class="tb-icon">
                <rect x="3" y="8" width="5" height="8" rx="1" fill="currentColor" />
                <rect x="10" y="8" width="5" height="8" rx="1" fill="currentColor" />
                <rect x="17" y="8" width="5" height="8" rx="1" fill="currentColor" />
              </svg>
              <svg viewBox="0 0 10 6" class="tb-arrow">
                <path d="M1 1l4 4 4-4" stroke="currentColor" fill="none" stroke-width="1.2" />
              </svg>
            </button>
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem
                  command="row"
                  :class="{ 'is-active-layout': currentImageLayout === 'row' }"
                >
                  <svg viewBox="0 0 24 24" class="dd-icon">
                    <rect x="3" y="8" width="5" height="8" rx="1" fill="currentColor" />
                    <rect x="10" y="8" width="5" height="8" rx="1" fill="currentColor" />
                    <rect x="17" y="8" width="5" height="8" rx="1" fill="currentColor" />
                  </svg>
                  横排
                </ElDropdownItem>
                <ElDropdownItem
                  command="column"
                  :class="{ 'is-active-layout': currentImageLayout === 'column' }"
                >
                  <svg viewBox="0 0 24 24" class="dd-icon">
                    <rect x="7" y="3" width="10" height="5" rx="1" fill="currentColor" />
                    <rect x="7" y="10" width="10" height="5" rx="1" fill="currentColor" />
                    <rect x="7" y="17" width="10" height="5" rx="1" fill="currentColor" />
                  </svg>
                  竖排
                </ElDropdownItem>
                <ElDropdownItem
                  command="thumb"
                  :class="{ 'is-active-layout': currentImageLayout === 'thumb' }"
                >
                  <svg viewBox="0 0 24 24" class="dd-icon">
                    <rect x="3" y="3" width="4" height="4" rx="0.5" fill="currentColor" />
                    <rect x="10" y="3" width="4" height="4" rx="0.5" fill="currentColor" />
                    <rect x="17" y="3" width="4" height="4" rx="0.5" fill="currentColor" />
                    <rect x="3" y="10" width="4" height="4" rx="0.5" fill="currentColor" />
                    <rect x="10" y="10" width="4" height="4" rx="0.5" fill="currentColor" />
                    <rect x="17" y="10" width="4" height="4" rx="0.5" fill="currentColor" />
                    <rect x="3" y="17" width="4" height="4" rx="0.5" fill="currentColor" />
                    <rect x="10" y="17" width="4" height="4" rx="0.5" fill="currentColor" />
                    <rect x="17" y="17" width="4" height="4" rx="0.5" fill="currentColor" />
                  </svg>
                  缩略图
                </ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
        </div>
      </template>

      <div class="toolbar-sep" />

      <div class="toolbar-group">
        <ElTooltip content="清除内容" :show-after="400">
          <button class="tb-btn" title="清除内容" @click="emit('clearContent')">
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path
                d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"
                fill="currentColor"
              />
            </svg>
          </button>
        </ElTooltip>
        <ElTooltip content="清除格式" :show-after="400">
          <button class="tb-btn" title="清除格式" @click="emit('clearFormat')">
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path
                d="M3.27 5L2 6.27l6.97 6.97L6.5 19h3l1.57-3.66L16.73 21 18 19.73 3.27 5zM6.5 5v1.5h4.3L14.5 5H6.5zM12.5 7.5H18v2h-3.2l-2.3 3.8 1.5 1.5L18 9.5V5h-8.7l3.2 2.5z"
                fill="currentColor"
              />
            </svg>
          </button>
        </ElTooltip>
      </div>

      <div class="toolbar-sep" />

      <div class="toolbar-group">
        <ElTooltip content="设为跨页标题行" :show-after="400">
          <button
            class="tb-btn"
            :class="{ active: props.repeatRowActive }"
            title="设为打印跨页标题行"
            @click="emit('toggleRepeatRow')"
          >
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path
                d="M4 7h16v2H4V7zm0 4h10v2H4v-2zm0 4h16v2H4v-2zm14-1.5V11l4 3.5-4 3.5V15.5z"
                fill="currentColor"
              />
            </svg>
          </button>
        </ElTooltip>
        <ElTooltip
          :content="autoSaveEnabled !== false ? '关闭自动保存' : '开启自动保存'"
          :show-after="400"
        >
          <button
            class="tb-btn"
            :class="{ active: autoSaveEnabled !== false }"
            :title="autoSaveEnabled !== false ? '关闭自动保存' : '开启自动保存'"
            @click="emit('toggleAutoSave')"
          >
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path
                d="M17 3H5c-1.11 0-2 .9-2 2v14c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V7l-4-4zm-5 16c-1.66 0-3-1.34-3-3s1.34-3 3-3 3 1.34 3 3-1.34 3-3 3zm3-10H5V5h10v4z"
                fill="currentColor"
              />
            </svg>
          </button>
        </ElTooltip>
      </div>

      <div class="toolbar-sep" />

      <div class="toolbar-group">
        <ElDropdown trigger="click" @command="onMoreCommand">
          <button class="tb-btn tb-btn--dropdown" title="套用样式">
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path
                d="M12 3c-4.97 0-9 4.03-9 9s4.03 9 9 9c.83 0 1.5-.67 1.5-1.5 0-.39-.15-.74-.39-1.01-.23-.26-.38-.61-.38-.99 0-.83.67-1.5 1.5-1.5H16c2.76 0 5-2.24 5-5 0-4.42-4.03-8-9-8zm-5.5 9c-.83 0-1.5-.67-1.5-1.5S5.67 9 6.5 9 8 9.67 8 10.5 7.33 12 6.5 12zm3-4C8.67 8 8 7.33 8 6.5S8.67 5 9.5 5s1.5.67 1.5 1.5S10.33 8 9.5 8zm5 0c-.83 0-1.5-.67-1.5-1.5S13.67 5 14.5 5s1.5.67 1.5 1.5S15.33 8 14.5 8zm3 4c-.83 0-1.5-.67-1.5-1.5S16.67 9 17.5 9s1.5.67 1.5 1.5-.67 1.5-1.5 1.5z"
                fill="currentColor"
              />
            </svg>
            <svg viewBox="0 0 10 6" class="tb-arrow">
              <path d="M1 1l4 4 4-4" stroke="currentColor" fill="none" stroke-width="1.2" />
            </svg>
          </button>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem v-for="p in STYLE_PRESET_LIST" :key="p.id" :command="`style:${p.id}`">
                样式：{{ p.name }}
              </ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>
      </div>

      <div class="toolbar-sep" />

      <div class="toolbar-group">
        <ElTooltip content="插入图片" :show-after="400">
          <button class="tb-btn" @click="printImageFileInput?.click()">
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path
                d="M21 19V5c0-1.1-.9-2-2-2H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2zM8.5 13.5l2.5 3.01L14.5 12l4.5 6H5l3.5-4.5z"
                fill="currentColor"
              />
              <path
                d="M17 3v4M15 5h4"
                fill="none"
                stroke="currentColor"
                stroke-width="1.8"
                stroke-linecap="round"
              />
            </svg>
          </button>
        </ElTooltip>
        <template v-if="!referenceBackground?.dataUrl">
          <ElTooltip content="上传对照排版底图，仅编辑时可见" :show-after="400">
            <button class="tb-btn" title="上传对照排版底图" @click="referenceFileInput?.click()">
              <svg viewBox="0 0 24 24" class="tb-icon">
                <path
                  d="M4 6h12a2 2 0 0 1 2 2v10H6a2 2 0 0 1-2-2V6z"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.6"
                />
                <path
                  d="M8 6V4h12a2 2 0 0 1 2 2v10h-2"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.6"
                />
                <path d="M7 14l2.2-2.8 1.8 1.6L14 10l3 4H7z" fill="currentColor" opacity="0.85" />
              </svg>
            </button>
          </ElTooltip>
        </template>
        <ElDropdown v-else trigger="click" @command="onMoreCommand">
          <button class="tb-btn tb-btn--dropdown" title="对照排版底图">
            <svg viewBox="0 0 24 24" class="tb-icon">
              <path
                d="M4 6h12a2 2 0 0 1 2 2v10H6a2 2 0 0 1-2-2V6z"
                fill="none"
                stroke="currentColor"
                stroke-width="1.6"
              />
              <path
                d="M8 6V4h12a2 2 0 0 1 2 2v10h-2"
                fill="none"
                stroke="currentColor"
                stroke-width="1.6"
              />
              <path d="M7 14l2.2-2.8 1.8 1.6L14 10l3 4H7z" fill="currentColor" opacity="0.85" />
            </svg>
            <svg viewBox="0 0 10 6" class="tb-arrow">
              <path d="M1 1l4 4 4-4" stroke="currentColor" fill="none" stroke-width="1.2" />
            </svg>
          </button>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem command="ref-toggle">
                {{ referenceBackground.visible ? '隐藏对照底图' : '显示对照底图' }}
              </ElDropdownItem>
              <ElDropdownItem command="ref-replace">更换对照底图…</ElDropdownItem>
              <ElDropdownItem divided command="ref-remove">删除对照底图</ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.sheet-toolbar {
  display: block;
  padding: 4px 12px;
  background: #fff;
  flex-shrink: 0;
  min-height: 36px;
  min-width: 0;
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
}

.toolbar-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  align-content: flex-start;
  gap: 2px 2px;
  min-width: 0;
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
}

.toolbar-group {
  display: flex;
  align-items: center;
  gap: 2px;
  flex-shrink: 0;
}

.tb-label {
  font-size: 12px;
  color: #6b7280;
  padding: 0 4px 0 2px;
  white-space: nowrap;
  user-select: none;
}

/* Tooltip / Dropdown 触发器参与 flex 换行，避免提前折行留白 */
.toolbar-row > :deep(.el-tooltip__trigger),
.toolbar-row > :deep(.el-dropdown) {
  flex-shrink: 0;
}

.tb-btn--danger {
  width: auto;
  padding: 0 8px;
  font-size: 12px;
  color: #f56c6c;

  &:hover:not(:disabled) {
    background: #fef0f0;
    color: #f56c6c;
  }
}

.toolbar-sep {
  width: 1px;
  height: 20px;
  background: #dbeafe;
  margin: 0 3px;
  flex-shrink: 0;
}

.tb-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 2px;
  width: 30px;
  height: 30px;
  border: none;
  border-radius: 4px;
  background: transparent;
  color: #374151;
  cursor: pointer;
  padding: 0;
  transition: all 0.15s;

  &:hover:not(:disabled) {
    background: #eff6ff;
    color: #2563eb;
  }

  &:active:not(:disabled) {
    background: #dbeafe;
  }

  &.active {
    background: #dbeafe;
    color: #2563eb;
  }

  &:disabled {
    opacity: 0.35;
    cursor: not-allowed;
  }
}

.tb-text-icon {
  font-size: 13px;
  font-weight: 700;
  line-height: 1;
  font-family: 'SimSun', 'Songti SC', serif;
}

.tb-btn--dropdown {
  width: auto;
  padding: 0 6px;
  gap: 2px;
}

.tb-color-btn {
  flex-direction: column;
  width: 34px;
  height: 30px;
  gap: 0;
}

.tb-color-bar {
  display: block;
  width: 16px;
  height: 3px;
  border-radius: 1px;
  margin-top: -1px;
}

.tb-icon {
  width: 20px;
  height: 20px;
  flex-shrink: 0;
}

.tb-arrow {
  width: 8px;
  height: 6px;
  flex-shrink: 0;
  opacity: 0.6;
}

.tb-font-family {
  width: 100px;

  :deep(.el-select__wrapper) {
    min-height: 26px;
    font-size: 12px;
  }
}

.tb-font-size {
  width: 64px;

  :deep(.el-select__wrapper) {
    min-height: 26px;
    font-size: 12px;
  }
}

/* Color Panel */
.color-panel {
  padding: 4px 0;
}

.color-panel__section {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  padding: 4px 4px 2px;
}

.color-panel__clear {
  display: block;
  width: 100%;
  padding: 4px 8px;
  border: none;
  background: transparent;
  text-align: left;
  font-size: 12px;
  color: var(--el-text-color-primary);
  cursor: pointer;
  border-radius: 4px;

  &:hover {
    background: var(--el-fill-color-light);
  }
}

.color-row {
  display: flex;
  gap: 2px;
  padding: 1px 4px;
}

.color-swatch {
  width: 18px;
  height: 18px;
  border: 1px solid #ddd;
  border-radius: 2px;
  cursor: pointer;
  padding: 0;
  transition: transform 0.1s;

  &:hover {
    transform: scale(1.25);
    z-index: 1;
    border-color: #999;
  }
}

/* Border dropdown icons */
.border-dropdown {
  :deep(.el-dropdown-menu__item) {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
  }
}

.dd-icon {
  width: 20px;
  height: 20px;
  flex-shrink: 0;
  color: var(--el-text-color-primary);
}

:deep(.el-dropdown-menu__item.is-active-layout) {
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
}

/* Paper settings panel */
.paper-panel {
  padding: 4px 0;
}

.paper-panel__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 6px 0;
}

.paper-panel__label {
  font-size: 13px;
  color: var(--el-text-color-primary);
  white-space: nowrap;
  flex-shrink: 0;
}

.paper-panel__select {
  width: 150px;
}

.paper-panel__divider {
  height: 1px;
  background: var(--el-border-color-lighter);
  margin: 6px 0;
}

.paper-panel__section-title {
  font-size: 13px;
  font-weight: 500;
  color: var(--el-text-color-primary);
  padding: 4px 0 6px;
}

.paper-panel__margins {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
}

.margin-field {
  display: flex;
  align-items: center;
  gap: 4px;
}

.margin-field__label {
  font-size: 12px;
  color: var(--el-text-color-regular);
  white-space: nowrap;
  width: 20px;
  text-align: right;
}

.margin-field__input {
  width: 68px;
}

.margin-field__input :deep(.el-input__wrapper) {
  padding: 0 6px;
}

.margin-field__unit {
  font-size: 11px;
  color: var(--el-text-color-secondary);
}

.height-mode-label {
  display: inline-flex;
  align-items: center;
}

.height-mode-hint {
  font-size: 11px;
  color: var(--el-text-color-placeholder);
  line-height: 1.3;
  padding-left: 2px;
}

.reference-bg-panel__file {
  display: none;
}

.style-preset-item {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 220px;
  padding: 4px 0;
}

.style-preset-item__text {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.style-preset-item__name {
  font-size: 13px;
  font-weight: 600;
  color: var(--el-text-color-primary);
  line-height: 1.3;
}

.style-preset-item__desc {
  font-size: 11px;
  color: var(--el-text-color-secondary);
  line-height: 1.35;
}

.style-preset-thumb {
  flex-shrink: 0;
  width: 56px;
  height: 40px;
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  grid-template-rows: repeat(3, 1fr);
  gap: 0;
  border-radius: 4px;
  overflow: hidden;
  background: #fff;
  box-shadow: inset 0 0 0 1px #e5e7eb;
}

.style-preset-thumb__h,
.style-preset-thumb__d {
  min-width: 0;
  min-height: 0;
}

.style-preset-thumb[data-preview='table'] {
  gap: 0;
  box-shadow: none;
  border: 1px solid #646c7a;
}

.style-preset-thumb[data-preview='table'] .style-preset-thumb__h {
  background: #f2f3f5;
  box-shadow: inset 0 0 0 0.5px #646c7a;
}

.style-preset-thumb[data-preview='table'] .style-preset-thumb__d {
  background: #fff;
  box-shadow: inset 0 0 0 0.5px #646c7a;
}

.style-preset-thumb[data-preview='minimal'] .style-preset-thumb__h,
.style-preset-thumb[data-preview='minimal'] .style-preset-thumb__d {
  background: transparent;
  box-shadow: inset 0 -1px 0 #646c7a;
}

.style-preset-thumb[data-preview='formal'] .style-preset-thumb__h {
  background: transparent;
}

.style-preset-thumb[data-preview='formal'] .style-preset-thumb__d {
  background: #fff;
  box-shadow: inset 0 0 0 0.5px #646c7a;
}
</style>

<style lang="scss">
.style-preset-dropdown {
  .style-preset-dd-item {
    padding: 6px 12px !important;
    line-height: 1.2 !important;
  }

  .style-preset-dd-item:hover .style-preset-thumb {
    outline: 1px solid var(--el-color-primary);
  }
}
</style>

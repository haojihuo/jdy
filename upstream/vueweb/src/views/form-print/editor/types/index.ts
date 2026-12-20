export interface CellStyle {
  fontFamily?: string;
  fontSize?: number;
  bold?: boolean;
  italic?: boolean;
  underline?: boolean;
  color?: string;
  fill?: string;
  align?: 'left' | 'center' | 'right';
  vAlign?: 'top' | 'middle' | 'bottom';
  wrap?: boolean;
  textIndent?: number;
  /** 竖排文字（如「安全措施」侧栏） */
  writingMode?: 'horizontal-tb' | 'vertical-rl';
  border?: {
    top?: boolean;
    right?: boolean;
    bottom?: boolean;
    left?: boolean;
  };
  borderWidth?: number;
}

export type CellBindingType = 'field' | 'system' | 'formula';

export interface ImageConfig {
  maxWidthPercent: number;
  maxHeightPx: number;
  objectFit: 'contain' | 'cover' | 'fill';
  /** 铺满格时的取景位置，如 `50% 40%`；拖移图片时写入 */
  objectPosition?: string;
  /**
   * 多图排列：
   * - row: 横排可换行（默认，正常尺寸）
   * - column: 竖排
   * - thumb: 小缩略图横排
   */
  layout?: 'row' | 'column' | 'thumb';
}

export interface FieldBinding {
  type: 'field';
  fieldCode: string;
  fieldLabel: string;
  format?: string;
  /** 1-based index mapping to a specific subform record (e.g. 1 = first record) */
  recordIndex?: number;
  fieldType?: string;
  imageConfig?: ImageConfig;
  /** 子表字段所属的子表字段 ID */
  subformFieldId?: string;
}

export interface SystemBinding {
  type: 'system';
  systemKey: string;
  label: string;
}

export interface FormulaBinding {
  type: 'formula';
  expression: string;
}

/** 格子内静态图片（会打印 / 进 PDF，与对照底图不同） */
export interface StaticImageBinding {
  type: 'static_image';
  dataUrl: string;
  fileName?: string;
  imageConfig?: ImageConfig;
}

/** 二维码绑定：入口码 / 旧「字段值即码」/ QRStudio 字段码配置 */
export interface QrCodeBinding {
  type: 'qrcode';
  /**
   * entry  = 系统入口二维码（QRStudio scanAction=entrance）
   * config = 字段码配置（查看数据等，打印前签发 qrUrl）
   * field  = 兼容旧行为：把表单字段当前值直接编成码
   */
  qrMode: 'entry' | 'field' | 'config';
  /** QRStudio 配置 id（entry / config） */
  qrConfigId?: string;
  qrConfigName?: string;
  /** 扫码行为，便于预览文案 */
  scanAction?: 'entrance' | 'form_edit' | 'view_data' | 'redirect';
  /** 查看数据子类型（列表 / 单条） */
  viewMode?: 'list' | 'record';
  fieldCode?: string;
  fieldLabel?: string;
  /** 字段模式时可选，便于缺字段对照 */
  fieldType?: string;
  subformFieldId?: string;
  size?: number;
  label?: string;
}

export type CellBinding =
  | FieldBinding
  | SystemBinding
  | FormulaBinding
  | QrCodeBinding
  | StaticImageBinding;

export interface MergeAnchor {
  rows: number;
  cols: number;
}

export interface MergeChild {
  parent: string;
}

export type MergeMarker = MergeAnchor | MergeChild;

export interface Cell {
  value: string;
  style: CellStyle;
  merge: MergeMarker | null;
  binding: CellBinding | null;
  /**
   * 仅预览扩行时使用：子表图片字段解析后的资源。
   * 不参与编辑器持久化语义；模板保存仍以 binding 为准。
   */
  previewMedia?: {
    imageUrl?: string;
    imageUrls?: string[];
    layout?: 'row' | 'column' | 'thumb';
  };
  /**
   * 仅预览扩行时使用：子表多行/富文本已格式化为 HTML。
   * 不参与编辑器持久化。
   */
  previewAsHtml?: boolean;
}

export interface MergeRegion {
  r1: number;
  c1: number;
  r2: number;
  c2: number;
}

export interface SelectionRange {
  r1: number;
  c1: number;
  r2: number;
  c2: number;
}

export interface ActiveCell {
  r: number;
  c: number;
}

/** 打印用途：单据打印 / 明细标签 */
export type PrintPurpose = 'document' | 'detail_label';

/**
 * 模版挂接的 QRStudio 配置（方案 A：模版级勾选启用）。
 * 签发在打印时做；displayFields 属于扫码页，不是纸面布局。
 */
export interface QrStudioTemplateBinding {
  /** 本模版启用的配置 id 列表 */
  enabledConfigIds: string[];
  /** @deprecated 早期单配置，读入时会并入 enabledConfigIds */
  qrConfigId?: string;
  qrConfigName?: string;
}

export interface PrintOptions {
  backgroundEnabled: boolean;
  watermarkEnabled: boolean;
  watermarkText: string;
  watermarkOpacity: number;
  watermarkAngle: number;
  heightMode: 'dynamic' | 'fixed';
  repeatHeader: boolean;
  /** 默认 document：一条主表记录生成一份打印文件 */
  printPurpose?: PrintPurpose;
  /**
   * 挂接的 QRStudio 字段码配置（排版无关）。
   * displayFields 属于扫码结果页，不是纸面布局。
   */
  qrStudio?: QrStudioTemplateBinding | null;
}

export interface PaperMargins {
  top: number;
  bottom: number;
  left: number;
  right: number;
}

export interface PaperSettings {
  type: 'A4' | 'A3' | 'A5' | 'B5' | 'custom';
  orientation: 'portrait' | 'landscape';
  margins: PaperMargins;
  zoom: number;
  customWidth?: number; // mm, only for custom type
  customHeight?: number; // mm, only for custom type
}

/** 编辑器对照排版底图：仅用于照图排版，不参与打印和 PDF 导出。 */
export interface ReferenceBackground {
  dataUrl: string;
  fileName: string;
  opacity: number;
  visible: boolean;
  fit: 'contain' | 'cover' | 'fill';
  /** 底图在画布上的水平偏移（px）；上传默认在可打印红线右侧 */
  offsetX?: number;
  /** 底图在画布上的垂直偏移（px），默认 0 */
  offsetY?: number;
  /** 底图缩放比例（1 = 原始尺寸适配纸张），默认 1 */
  scale?: number;
}

export interface PageHeaderFooter {
  enabled: boolean;
  height: number;
  cells: Cell[][];
  rowHeights: number[];
  colWidths: number[];
  merges: MergeRegion[];
  /** 首页不显示该页眉/页脚（含页码） */
  excludeFirstPage?: boolean;
}

/** @deprecated Use SubformRegionV2 instead. Kept for migration of old templates. */
export interface SubformRegionLegacy {
  subformFieldCode: string;
  subformLabel: string;
  headerRowIndex?: number;
  dataRowRange: { start: number; end: number };
  columnRange: { start: number; end: number };
}

export interface SubformJoinCondition {
  primaryFieldCode: string;
  foreignFieldCode: string;
}

export interface SubformTableConfig {
  subformFieldId: string;
  subformFieldCode: string;
  subformLabel: string;
  isPrimary: boolean;
  joinCondition?: SubformJoinCondition;
}

export interface SubformRegionV2 {
  id: string;
  /** 关联表数量语义：single=单子表区域，multi=多子表 join。 */
  mode: 'single' | 'multi';
  displayDirection: 'row' | 'column';
  showHeaders: boolean;
  tables: SubformTableConfig[];
  cells: Cell[][];
  rowHeights: number[];
  colWidths: number[];
  merges: MergeRegion[];
  anchorRow: number;
  anchorCol: number;
  spanRows: number;
  spanCols: number;
  /** 数据范围：all=全部数据, limit=仅前N条 */
  dataRangeMode?: 'all' | 'limit';
  /** 数据范围限制条数（dataRangeMode='limit' 时生效） */
  dataRangeLimit?: number;
  /** 分页策略：auto=根据纸张高度自动分页, maxPerPage=每页最多N条 */
  pageBreakMode?: 'auto' | 'maxPerPage';
  /** 每页最多条数（pageBreakMode='maxPerPage' 时生效） */
  maxPerPage?: number;
  /** 跨页重复表头 */
  repeatHeaderOnNewPage?: boolean;
  /** 明细行不跨页拆分 */
  preventRowSplit?: boolean;
  /**
   * 子表带列宽独立于整表共用列宽（铺满 / 调整列宽都只改 region.colWidths）。
   * 预览对该带单独排版，fillPaperWidth 时拉满红线。
   */
  fillPaperWidth?: boolean;
  /** 汇总范围：all=全部数据, printed=本次打印数据 */
  summaryScope?: 'all' | 'printed';
  /**
   * 子表左侧侧栏标签（如「安全措施」）。
   * 编辑器写入左侧合并竖排格；打印扩行时把该侧栏合并拉高到全部明细行。
   */
  sideLabel?: {
    text: string;
    /** 相对 anchorCol 向左偏移列数，默认 1 */
    colOffset?: number;
    /** 侧栏列宽（px），仅作用于子表行带，不写全局 colWidths */
    width?: number;
    writingMode?: 'horizontal-tb' | 'vertical-rl';
    includeHeader?: boolean;
    /** 侧栏实际占用的行带（行内插入栏时不等于整个子表 span） */
    bandR1?: number;
    bandR2?: number;
  };
}

export type SubformRegion = SubformRegionV2;

/**
 * 任意行选区的「铺满纸宽」覆盖（历史/侧栏等）：只影响这些行的渲染列宽。
 * 主表新铺满改为写共用 colWidths 并清掉相交带；子表带用 SubformRegionV2.colWidths。
 */
export interface FillWidthBand {
  id: string;
  r1: number;
  r2: number;
  c1: number;
  c2: number;
  colWidths: number[];
  /** 仅明确执行「铺满纸宽」的行带才随纸宽再次缩放；手动调宽保持实际像素。 */
  fillPaperWidth?: boolean;
}

export interface TemplateData {
  cells: Cell[][];
  rowHeights: number[];
  colWidths: number[];
  merges: MergeRegion[];
  printOptions: PrintOptions;
  paper: PaperSettings;
  referenceBackground?: ReferenceBackground | null;
  repeatRows?: number[];
  pageHeader?: PageHeaderFooter;
  pageFooter?: PageHeaderFooter;
  subformRegions?: SubformRegionV2[];
  /** 主表等任意行的铺满纸宽带 */
  fillWidthBands?: FillWidthBand[];
  /**
   * 散落子表字段行的侧栏「栏」元数据（与 SubformRegion.sideLabel 并列，落格仍在主网格）。
   */
  looseSideLabels?: LooseSideLabelEntry[];
}

/** 主网格上、非整表快捷的子表字段行侧栏 */
export interface LooseSideLabelEntry {
  id: string;
  subformFieldId: string;
  labelCol: number;
  /** 侧栏右侧内容区最左列（第一个子表字段列） */
  contentCol: number;
  text: string;
  width?: number;
  bandR1: number;
  bandR2: number;
  writingMode?: 'vertical-rl';
}

export interface SheetConstants {
  rows: number;
  cols: number;
  defaultColWidth: number;
  defaultRowHeight: number;
}

export const SHEET_DEFAULTS: SheetConstants = {
  rows: 50,
  cols: 20,
  /** 略宽于 Excel 默认观感，A4 约可容纳 6～7 列主内容 */
  defaultColWidth: 108,
  defaultRowHeight: 28,
};

export function makeCell(): Cell {
  return { value: '', style: {}, merge: null, binding: null };
}

export function makeDefaultPrintOptions(): PrintOptions {
  return {
    backgroundEnabled: false,
    watermarkEnabled: false,
    watermarkText: '内部资料',
    watermarkOpacity: 20,
    watermarkAngle: -30,
    // 固定高度：预览严格跟编辑器行列尺寸；需要撑开内容时再在纸张设置里改「动态高度」
    heightMode: 'fixed',
    repeatHeader: false,
    printPurpose: 'document',
  };
}

export function makeDefaultPaper(): PaperSettings {
  return {
    type: 'A4',
    orientation: 'portrait',
    margins: { top: 19.1, bottom: 19.1, left: 17.8, right: 17.8 },
    zoom: 1,
  };
}

export function isMergeChild(marker: MergeMarker): marker is MergeChild {
  return 'parent' in marker;
}

export function isMergeAnchor(marker: MergeMarker): marker is MergeAnchor {
  return 'rows' in marker;
}

export function colName(index: number): string {
  if (!Number.isFinite(index) || index < 0) return '';
  let n = Math.floor(index) + 1;
  let s = '';
  while (n > 0) {
    const m = (n - 1) % 26;
    s = String.fromCharCode(65 + m) + s;
    n = Math.floor((n - 1) / 26);
  }
  return s;
}

export function keyOf(r: number, c: number): string {
  return `${r}:${c}`;
}

export function makeSubformRegionId(): string {
  return `sf_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
}

export function makeLooseSideLabelId(): string {
  return `lsl_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
}

export function isLegacySubformRegion(r: unknown): boolean {
  return Boolean(r) && typeof r === 'object' && 'subformFieldCode' in r && !('id' in r);
}

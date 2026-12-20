/** 子表跨页重复表头带：仅当续打行落在 (from, to] 时注入 headerRows */
export interface PreviewHeaderBand {
  headerRows: number[];
  from: number;
  to: number;
  /** 用户是否为该独立带配置铺满纸宽（与编辑器 region.fillPaperWidth 同步） */
  fillPaperWidth?: boolean;
  /** 子表带列宽（相对带内 0..spanCols-1） */
  regionColWidths?: number[];
  anchorCol?: number;
  spanCols?: number;
}

export interface PreviewCell {
  value: string;
  imgSrc?: string;
  /** 多图横铺（结构渲染，不依赖 v-html） */
  imageUrls?: string[];
  imageLayout?: 'row' | 'column' | 'thumb';
  /** 多图可用宽（从本列左缘铺到红线），避免窄列把横排挤成竖排 */
  galleryWidthMm?: number;
  imgStyle?: string;
  /** 静态打印图：铺满格子（预览去内边距） */
  fillCellImage?: boolean;
  /** 跨页切片：img 用整块高度 + 负 top，而不是 cover 进本页细条 */
  fillImageSliced?: boolean;
  isHtml?: boolean;
  style: Record<string, string>;
  borderStyle: string;
  rowspan: number;
  colspan: number;
  skip: boolean;
  width: string;
  height: string;
  minHeight?: string;
  overflow?: string;
  /** 预览强制换行，避免数据截断 */
  wrap?: boolean;
  /** 超高行跨页：本段从全文顶部下移的像素，格子只显示这一段 */
  contentShiftPx?: number;
  /** 本格处于跨页切片窗，强制裁切（覆盖 wrap 的 overflow:visible） */
  sliced?: boolean;
  /** 实测全文高用的键：batchIndex:row */
  measureKey?: string;
  /** 真实单据预览中的空字段提示只供编辑器识别字段，不参与行高测量。 */
  measureIgnore?: boolean;
}

export interface PreviewBlock {
  /** normal/fill 标识版式块；是否整宽必须由用户配置单独决定。 */
  mode: 'normal' | 'fill';
  /** 仅用户明确勾选“铺满纸宽”的带为 true。 */
  fillPaperWidth?: boolean;
  rows: PreviewCell[][];
  /** 与编辑器相同的每个源行高度；预览表格不能再让浏览器自动重分配 rowspan 行高 */
  rowHeights?: string[];
  colWidthsMm: number[];
  tableWidthMm: number;
}

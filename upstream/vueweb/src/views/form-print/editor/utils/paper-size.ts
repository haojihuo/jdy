import type { PaperSettings } from '../types';

/** CSS px per mm at 96dpi（与编辑器页边线、预览一致） */
export const MM_TO_PX = 96 / 25.4;

const PAPER_SIZES_MM: Record<string, { w: number; h: number }> = {
  A4: { w: 210, h: 297 },
  A3: { w: 297, h: 420 },
  A5: { w: 148, h: 210 },
  B5: { w: 176, h: 250 },
};

/** 纸张物理尺寸（mm），已按方向旋转 */
export function getPaperSizeMm(paper: PaperSettings): { w: number; h: number } {
  let w: number;
  let h: number;
  if (paper.type === 'custom') {
    w = paper.customWidth || 210;
    h = paper.customHeight || 297;
  } else {
    const base = PAPER_SIZES_MM[paper.type] ?? PAPER_SIZES_MM.A4;
    w = base.w;
    h = base.h;
  }
  if (paper.orientation === 'landscape') {
    return { w: h, h: w };
  }
  return { w, h };
}

/** 扣除页边距后的可打印区域（px），与 sheet-grid 红线一致 */
export function getPrintableContentSizePx(paper: PaperSettings): { width: number; height: number } {
  const { w, h } = getPaperSizeMm(paper);
  const m = paper.margins ?? { top: 19.1, bottom: 19.1, left: 17.8, right: 17.8 };
  return {
    width: Math.round((w - m.left - m.right) * MM_TO_PX),
    height: Math.round((h - m.top - m.bottom) * MM_TO_PX),
  };
}

/**
 * 预览分页器可用的正文高度。
 * 页眉、页脚和页码都绘制在固定的上下页边距区域中，正文只扣除纸张页边距，不能再次扣除它们。
 */
export function getPreviewPaginationBodyHeightPx(paper: PaperSettings): number {
  const { h } = getPaperSizeMm(paper);
  const margins = paper.margins ?? { top: 19.1, bottom: 19.1, left: 17.8, right: 17.8 };
  // CSS paper/margin dimensions are in mm and resolve to fractional CSS px.
  // Keep the fractional height here so the pagination cut exactly matches the rendered body;
  // getPrintableContentSizePx intentionally rounds for editor grid coordinates.
  return (h - margins.top - margins.bottom) * MM_TO_PX;
}

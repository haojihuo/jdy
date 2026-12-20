import type { CellStyle } from '../types';

export function previewCellCssStyle(style: CellStyle): Record<string, string> {
  const css: Record<string, string> = {};
  if (style.fontFamily) css.fontFamily = style.fontFamily;
  if (style.fontSize) css.fontSize = `${style.fontSize}pt`;
  if (style.bold) css.fontWeight = 'bold';
  if (style.italic) css.fontStyle = 'italic';
  if (style.underline) css.textDecoration = 'underline';
  if (style.color) css.color = style.color;
  if (style.fill) css.backgroundColor = style.fill;
  if (style.align) css.textAlign = style.align;
  if (style.vAlign) css.verticalAlign = style.vAlign;
  // 与编辑器 / 分页估高一致：默认不换行；仅 wrap 时 pre-wrap（否则估高偏矮会半截切断）
  if (style.wrap) {
    css.whiteSpace = 'pre-wrap';
    css.wordBreak = 'break-word';
    css.overflowWrap = 'break-word';
    css.overflow = 'visible';
  } else {
    css.whiteSpace = 'nowrap';
    css.overflow = 'hidden';
  }
  if (style.writingMode === 'vertical-rl') {
    css.writingMode = 'vertical-rl';
    css.textOrientation = 'upright';
    css.whiteSpace = 'nowrap';
  }
  return css;
}

export function previewCellBorderCss(style: CellStyle): string {
  const b = style.border;
  if (!b) return '';
  const w = `${style.borderWidth ?? 1}px`;
  const parts: string[] = [];
  if (b.top) parts.push(`border-top: ${w} solid #646C7A`);
  if (b.right) parts.push(`border-right: ${w} solid #646C7A`);
  if (b.bottom) parts.push(`border-bottom: ${w} solid #646C7A`);
  if (b.left) parts.push(`border-left: ${w} solid #646C7A`);
  return parts.join('; ');
}

export interface PreviewBorderCell {
  skip?: boolean;
  borderStyle?: string;
}

/**
 * Adjacent layout blocks render as separate tables, so CSS cannot collapse the
 * previous block's bottom edge with the next block's top edge. When the prior
 * row already draws a complete bottom rule, keep that rule as the shared seam.
 */
export function removeDuplicateTopBorder<T extends PreviewBorderCell>(
  previousRow: T[],
  nextRow: T[],
  previousTableWidthMm: number,
  nextTableWidthMm: number,
): T[] {
  const previousCells = previousRow.filter((cell) => !cell.skip);
  if (
    previousTableWidthMm + 0.05 < nextTableWidthMm ||
    !previousCells.length ||
    !previousCells.every((cell) => hasBorderSide(cell.borderStyle, 'bottom'))
  ) {
    return nextRow;
  }

  return nextRow.map((cell) => {
    if (cell.skip || !cell.borderStyle || !hasBorderSide(cell.borderStyle, 'top')) return cell;
    const borderStyle = cell.borderStyle
      .split(';')
      .filter((part) => !/^\s*border-top\s*:/i.test(part))
      .map((part) => part.trim())
      .filter(Boolean)
      .join('; ');
    return { ...cell, borderStyle };
  });
}

function hasBorderSide(borderStyle: string | undefined, side: 'top' | 'bottom'): boolean {
  if (!borderStyle) return false;
  const edgePattern = new RegExp(
    `(?:^|;)\\s*border-${side}\\s*:\\s*\\d+(?:\\.\\d+)?px\\s+solid\\b`,
    'i',
  );
  return edgePattern.test(borderStyle);
}

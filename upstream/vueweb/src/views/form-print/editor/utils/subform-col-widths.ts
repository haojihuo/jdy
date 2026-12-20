import { SHEET_DEFAULTS, type SubformRegionV2 } from '../types';

/** 保证子表 region.colWidths 与 spanCols 对齐，供拖边/铺满/渲染共用 */
export function ensureSubformRegionColWidths(
  region: SubformRegionV2,
  sharedColWidths: number[],
): void {
  const span = region.spanCols;
  if (!span || span < 1) return;

  const prev = region.colWidths;
  if (Array.isArray(prev) && prev.length === span) {
    for (let i = 0; i < span; i += 1) {
      if (!prev[i] || prev[i]! < 1) {
        prev[i] = sharedColWidths[region.anchorCol + i] ?? SHEET_DEFAULTS.defaultColWidth;
      }
    }
    return;
  }

  region.colWidths = Array.from({ length: span }, (_, j) => {
    const fromPrev = prev?.[j];
    if (fromPrev && fromPrev >= 1) return fromPrev;
    return sharedColWidths[region.anchorCol + j] ?? SHEET_DEFAULTS.defaultColWidth;
  });
}

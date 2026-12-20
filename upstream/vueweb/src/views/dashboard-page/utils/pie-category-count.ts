import { PIE_MAX_SLICES } from './pie-label-layout';

export const PIE_CATEGORY_OVERFLOW_HINT = '饼图最多展示 10 个分类，超出部分合并为「其他」。';

export type PieCategoryCountState = {
  isPie: boolean;
  /** 查询尚未结束。不能当成已经查到 0 类。 */
  pending: boolean;
  /** 查询失败且没有可展示的成功结果。 */
  failed: boolean;
  /** 合并「其他」之前的分类。null 表示还没有成功结果。 */
  labels: readonly string[] | null;
};

/** 只在饼图查询成功后返回合并前的分类数。 */
export function resolvePieSourceCategoryCount(input: PieCategoryCountState): number | null {
  if (!input.isPie || input.pending || input.failed || !input.labels) return null;
  return input.labels.length;
}

export function showPieCategoryOverflowHint(count: number | null | undefined): boolean {
  return typeof count === 'number' && Number.isFinite(count) && count > PIE_MAX_SLICES;
}

export function rememberPieCategoryCount(
  counts: Record<string, number | null>,
  payload: { widgetId: string; count: number | null },
): Record<string, number | null> {
  const widgetId = payload.widgetId.trim();
  if (!widgetId) return counts;
  if (counts[widgetId] === payload.count) return counts;
  return { ...counts, [widgetId]: payload.count };
}

export function pieCategoryCountForWidget(
  counts: Record<string, number | null>,
  widgetId: string,
): number | null {
  if (!widgetId || !Object.hasOwn(counts, widgetId)) return null;
  const count = counts[widgetId];
  return typeof count === 'number' && Number.isFinite(count) ? count : null;
}

export function prunePieCategoryCounts(
  counts: Record<string, number | null>,
  widgetIds: readonly string[],
): Record<string, number | null> {
  const alive = new Set(widgetIds);
  const next: Record<string, number | null> = {};
  for (const [widgetId, count] of Object.entries(counts)) {
    if (alive.has(widgetId)) next[widgetId] = count;
  }
  return next;
}

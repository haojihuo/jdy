export type RankingBarPolarity = 'non-negative' | 'non-positive' | 'mixed' | 'none';

export interface RankingBarScale {
  polarity: RankingBarPolarity;
  /** 当前展示数据里有限数值的最大绝对值。没有可缩放数值时为 0。 */
  magnitude: number;
}

export type RankingBarOrigin = 'start' | 'end' | 'center-positive' | 'center-negative' | 'none';

export interface RankingBarLayout {
  /** 相对整条轨道的宽度百分比，始终为非负数。 */
  widthPercent: number;
  origin: RankingBarOrigin;
  draw: boolean;
}

export interface RankingBarAxis {
  show: boolean;
  zero: 'start' | 'end' | 'center';
  positive: boolean;
  negative: boolean;
}

function finiteValues(values: readonly (number | null | undefined)[]): number[] {
  return values.filter(
    (value): value is number => typeof value === 'number' && Number.isFinite(value),
  );
}

/** 只用当前展示的有限数值决定零点位置。空值不参与，真实 0 也不放大比例。 */
export function resolveRankingBarScale(
  values: readonly (number | null | undefined)[],
): RankingBarScale {
  const finite = finiteValues(values);
  if (!finite.length) return { polarity: 'none', magnitude: 0 };
  const hasPositive = finite.some((value) => value > 0);
  const hasNegative = finite.some((value) => value < 0);
  if (!hasPositive && !hasNegative) return { polarity: 'non-negative', magnitude: 0 };
  const magnitude = Math.max(...finite.map((value) => Math.abs(value)));
  if (hasPositive && hasNegative) return { polarity: 'mixed', magnitude };
  if (hasNegative) return { polarity: 'non-positive', magnitude };
  return { polarity: 'non-negative', magnitude };
}

function clampPercent(value: number, max: number): number {
  if (!Number.isFinite(value) || value <= 0) return 0;
  return Math.min(max, value);
}

/** 条宽只表示长度。负方向靠零点的哪一侧表达，不使用负宽度。 */
export function layoutRankingBar(
  value: number | null | undefined,
  scale: RankingBarScale,
): RankingBarLayout {
  const hidden: RankingBarLayout = { widthPercent: 0, origin: 'none', draw: false };
  if (typeof value !== 'number' || !Number.isFinite(value) || value === 0) return hidden;
  if (scale.magnitude <= 0 || scale.polarity === 'none') return hidden;
  const ratio = Math.abs(value) / scale.magnitude;
  if (scale.polarity === 'mixed') {
    return {
      widthPercent: clampPercent(ratio * 50, 50),
      origin: value > 0 ? 'center-positive' : 'center-negative',
      draw: true,
    };
  }
  if (scale.polarity === 'non-positive') {
    return { widthPercent: clampPercent(ratio * 100, 100), origin: 'end', draw: true };
  }
  return { widthPercent: clampPercent(ratio * 100, 100), origin: 'start', draw: true };
}

/** 零点和正负方向只在排行榜底部标一次，位置与公共轨道对齐。 */
export function rankingBarAxis(polarity: RankingBarPolarity): RankingBarAxis {
  if (polarity === 'none') return { show: false, zero: 'start', positive: false, negative: false };
  if (polarity === 'non-positive') {
    return { show: true, zero: 'end', positive: false, negative: true };
  }
  if (polarity === 'mixed') return { show: true, zero: 'center', positive: true, negative: true };
  return { show: true, zero: 'start', positive: true, negative: false };
}

/**
 * 在已经格式化的数值文本里选最宽的一条。
 * 比较的是完整显示文本，包含负号、小数、千分位和单位，而不是数值大小。
 */
export function widestRankingValueLabel(
  labels: readonly string[],
  measure: (text: string) => number,
): { text: string; width: number } {
  let text = '';
  let width = 0;
  for (const label of labels) {
    const next = measure(label);
    if (Number.isFinite(next) && next > width) {
      text = label;
      width = next;
    }
  }
  return { text, width };
}

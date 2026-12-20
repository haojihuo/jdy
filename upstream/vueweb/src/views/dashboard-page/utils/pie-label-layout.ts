export type PieLabelLayout = 'outer' | 'inside' | 'legend';

export const PIE_MAX_SLICES = 10;
const PIE_TOP_BEFORE_OTHERS = 9;

/** ≤10 块全部展示；超过时占比最大的 9 块 +「其他」。 */
export function limitPieSlices<T extends { label: string; value: number }>(rows: T[]): T[] {
  const sorted = [...rows].sort((a, b) => b.value - a.value);
  if (sorted.length <= PIE_MAX_SLICES) return sorted;
  const rest = sorted.slice(PIE_TOP_BEFORE_OTHERS);
  return [
    ...sorted.slice(0, PIE_TOP_BEFORE_OTHERS),
    {
      ...rest[0],
      label: '其他',
      value: rest.reduce((sum, row) => sum + row.value, 0),
    },
  ];
}

/** 卡片被拖小后外侧标签没有落脚点，降级成只画图形 + 图例。 */
export function pieBoxIsCompact(width: number, height: number): boolean {
  return width < 260 || height < 160;
}

export function pieBoxIsTiny(width: number, height: number): boolean {
  return width < 150 || height < 110;
}

/**
 * 实际生效的扇区标签布局。只按卡片尺寸降级，不按扇区数量关闭标签：
 * 外侧标签靠 ECharts 避让排布，扇区内标签保持全部显示。
 */
export function resolvePieLabelLayout(input: {
  layout: PieLabelLayout;
  compact: boolean;
  tiny: boolean;
}): PieLabelLayout {
  if (input.layout === 'legend' || input.tiny) return 'legend';
  if (input.layout === 'outer' && input.compact) return 'legend';
  return input.layout;
}

/** 外侧标签宽度与两段引导线长度，随卡片宽度收放。 */
export function pieOuterLabelMetrics(width: number): {
  labelWidth: number;
  lineLength: number;
  lineLength2: number;
} {
  return {
    labelWidth: Math.max(56, Math.min(156, Math.round(width * 0.22))),
    lineLength: Math.max(8, Math.min(18, Math.round(width * 0.03))),
    lineLength2: Math.max(10, Math.min(22, Math.round(width * 0.04))),
  };
}

/** 图形几何：先按外侧标签、顶部图例占位算出可用区域，再定半径与圆心。 */
export function resolvePieGeometry(input: {
  width: number;
  height: number;
  outsideLabels: boolean;
  legendTopRoom: number;
  donut: boolean;
}): { radius: [number, number]; center: [string, number] } {
  const { width, height, legendTopRoom } = input;
  const metrics = pieOuterLabelMetrics(width);
  const sideRoom = input.outsideLabels
    ? metrics.labelWidth + metrics.lineLength + metrics.lineLength2 + 6
    : 8;
  const verticalRoom = input.outsideLabels ? 30 : 8;
  const usableWidth = Math.max(72, width - sideRoom * 2);
  const usableHeight = Math.max(64, height - legendTopRoom - verticalRoom * 2);
  const outer = Math.max(26, Math.floor(Math.min(usableWidth, usableHeight) / 2));
  const inner = input.donut ? Math.round(outer * 0.58) : 0;
  return {
    radius: [inner, outer],
    center: ['50%', Math.round(legendTopRoom + (height - legendTopRoom) / 2)],
  };
}

/**
 * 扇区标签与引导线配置。外侧标签开启避让、只移动不隐藏；
 * 扇区内标签不能被自动隐藏。
 */
export function buildPieSeriesLabelOptions(input: {
  layout: PieLabelLayout;
  width: number;
  fontColor: string;
  lineColor: string;
  texts: string[];
}) {
  const outside = input.layout === 'outer';
  const inside = input.layout === 'inside';
  const metrics = pieOuterLabelMetrics(input.width);
  return {
    minAngle: 3,
    label: {
      show: outside || inside,
      // 'outer' 才会触发 alignTo 的同侧对齐，写 'outside' 时该逻辑会被跳过
      position: outside ? ('outer' as const) : ('inside' as const),
      color: outside ? input.fontColor : '#ffffff',
      fontSize: inside ? 11 : 12,
      lineHeight: inside ? 14 : 15,
      ...(outside
        ? {
            alignTo: 'labelLine' as const,
            edgeDistance: 4,
            bleedMargin: 4,
            distanceToLabelLine: 4,
            minMargin: 6,
            width: metrics.labelWidth,
            overflow: 'break' as const,
            fontWeight: 400 as const,
          }
        : {
            align: 'center' as const,
            fontWeight: 700 as const,
          }),
      formatter: (params: { dataIndex?: number }) => input.texts[params.dataIndex ?? 0] ?? '',
    },
    labelLine: {
      show: outside,
      length: metrics.lineLength,
      length2: metrics.lineLength2,
      smooth: false,
      lineStyle: { color: input.lineColor, width: 1 },
    },
    avoidLabelOverlap: outside,
    labelLayout: { hideOverlap: false },
  };
}

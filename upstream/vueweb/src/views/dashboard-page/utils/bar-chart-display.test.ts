import assert from 'node:assert/strict';
import { test } from 'node:test';
import * as echarts from 'echarts';
import {
  barSeriesValueFormat,
  barSharedValueFormat,
  buildBarValueAxisSpec,
  formatBarAxisTooltip,
} from './bar-chart-display';
import { formatDashboardValue } from './number-format';

type SeriesInput = {
  name: string;
  calculation?: 'none' | 'ratio' | 'mom' | 'yoy';
  values: number[];
};

function displayValues(mode: string, series: SeriesInput[]): number[][] {
  if (mode !== 'percent_stack') return series.map((item) => item.values);
  return series.map((item) =>
    item.values.map((value, index) => {
      const total = series.reduce((sum, row) => sum + (row.values[index] || 0), 0);
      return total ? (value / total) * 100 : 0;
    }),
  );
}

function renderBar(input: {
  mode?: string;
  orientation: 'horizontal' | 'vertical';
  series: SeriesInput[];
  decimalPlaces?: string;
  manualMin?: number;
  manualMax?: number;
}) {
  const mode = input.mode ?? 'group';
  const categories = ['甲', '乙'];
  const shared = barSharedValueFormat({
    series: input.series,
    decimalPlaces: input.decimalPlaces ?? 'auto',
    unit: 'auto',
    unitSuffix: '',
  });
  const shown = displayValues(mode, input.series);
  const formats = input.series.map((series, index) =>
    barSeriesValueFormat({
      mode,
      shared,
      series: { calculation: series.calculation, values: shown[index] },
    }),
  );
  const spec = buildBarValueAxisSpec({
    mode,
    format: shared,
    values: mode === 'percent_stack' ? [] : shown.flat(),
    manualMin: input.manualMin,
    manualMax: input.manualMax,
  });
  const valueAxis = {
    type: 'value' as const,
    min: spec.min,
    max: spec.max,
    interval: spec.interval,
    ...(spec.scale ? { scale: true as const } : {}),
    axisLabel: { formatter: spec.formatLabel },
  };
  const categoryAxis = { type: 'category' as const, data: categories };
  const horizontal = input.orientation === 'horizontal';
  const tooltipFormatter = (
    params: Array<{
      seriesName?: string;
      value?: number | string | null;
      seriesIndex?: number;
      marker?: string;
      name?: string;
    }>,
  ) => formatBarAxisTooltip(params, formats);
  const chart = echarts.init(null, null, {
    renderer: 'svg',
    ssr: true,
    width: 720,
    height: 420,
  });
  chart.setOption({
    animation: false,
    tooltip: { trigger: 'axis', formatter: tooltipFormatter },
    xAxis: horizontal ? valueAxis : categoryAxis,
    yAxis: horizontal ? categoryAxis : valueAxis,
    series: input.series.map((series, index) => ({
      type: 'bar',
      name: series.name,
      data: shown[index],
      label: {
        show: true,
        formatter: (params: { value?: number | string | null }) =>
          formatDashboardValue(
            typeof params.value === 'number' ? params.value : Number(params.value),
            formats[index],
          ),
      },
      labelLayout: { hideOverlap: false },
    })),
  });
  const svg = chart.renderToSVGString();
  const axisName = horizontal ? 'xAxis' : 'yAxis';
  const ticks = chart
    .getModel()
    .getComponent(axisName, 0)
    .axis.scale.getTicks()
    .map((tick: { value: number }) => tick.value);
  const axisLabels = ticks.map((value: number) => spec.formatLabel(value));
  const renderedAxisLabels = chart
    .getModel()
    .getComponent(axisName, 0)
    .axis.getViewLabels()
    .map((label: { formattedLabel: string }) => label.formattedLabel);
  const hoverParams = input.series.map((series, seriesIndex) => ({
    seriesName: series.name,
    value: shown[seriesIndex][0],
    seriesIndex,
    marker: '',
    name: categories[0],
  }));
  const tooltip = tooltipFormatter(hoverParams);
  chart.dispose();
  return { shared, spec, formats, svg, axisLabels, renderedAxisLabels, tooltip, shown, ticks };
}

test('横纵柱图手动窄范围省略重复文字，正数、负数、跨零及百分比均不改范围', () => {
  for (const orientation of ['vertical', 'horizontal'] as const) {
    for (const item of [
      { min: 6.1, max: 6.4, calculation: 'none' as const, label: '6' },
      { min: 0.1, max: 0.2, calculation: 'none' as const, label: '0' },
      { min: -0.4, max: -0.1, calculation: 'none' as const, label: '0' },
      { min: -0.1, max: 0.1, calculation: 'none' as const, label: '0' },
      { min: 0.1, max: 0.2, calculation: 'ratio' as const, label: '0%' },
    ]) {
      const rendered = renderBar({
        orientation,
        decimalPlaces: '0',
        manualMin: item.min,
        manualMax: item.max,
        series: [{ name: '指标', calculation: item.calculation, values: [item.min, item.max] }],
      });
      assert.equal(rendered.spec.min, item.min);
      assert.equal(rendered.spec.max, item.max);
      assert.deepEqual(rendered.axisLabels, [item.label, '']);
      assert.deepEqual(rendered.renderedAxisLabels, [item.label, '']);
      // ECharts 可能反复或倒序调用 formatter，不依赖前一次调用留下的状态。
      assert.deepEqual([...rendered.ticks].reverse().map(rendered.spec.formatLabel), [
        '',
        item.label,
      ]);
      assert.deepEqual(rendered.ticks.map(rendered.spec.formatLabel), [item.label, '']);
      assert.ok(rendered.tooltip.includes(`指标：${item.label}`));
    }
    const oneDecimal = renderBar({
      orientation,
      decimalPlaces: '1',
      manualMin: 6.11,
      manualMax: 6.14,
      series: [{ name: '金额', values: [6.12, 6.13] }],
    });
    assert.deepEqual(oneDecimal.renderedAxisLabels, ['6.1', '']);

    const distinct = renderBar({
      orientation,
      decimalPlaces: '0',
      manualMin: 6.4,
      manualMax: 6.6,
      series: [{ name: '金额', values: [6.4, 6.6] }],
    });
    assert.deepEqual(distinct.renderedAxisLabels, ['6', '7']);

    const restored = renderBar({
      orientation,
      decimalPlaces: '0',
      manualMin: 0,
      manualMax: 10,
      series: [{ name: '金额', values: [7, 8] }],
    });
    assert.deepEqual(restored.renderedAxisLabels, ['0', '2', '4', '6', '8', '10']);
  }
});

test('普通数值与占比、同比、环比混合时，轴不显示百分比，系列标签和悬停保持各自格式', () => {
  const cases = [
    {
      series: [
        { name: '金额', calculation: 'none' as const, values: [1.2, 1.23456] },
        { name: '环比', calculation: 'mom' as const, values: [5, 10] },
      ],
      amount: ['1.20000', '1.23456'],
      other: ['5.00%', '10.00%'],
    },
    {
      series: [
        { name: '金额', calculation: 'none' as const, values: [1.2, 1.23456] },
        { name: '同比', calculation: 'yoy' as const, values: [14.3, -5] },
      ],
      amount: ['1.20000', '1.23456'],
      other: ['14.30%', '-5.00%'],
    },
    {
      series: [
        { name: '金额', calculation: 'none' as const, values: [1.2, 1.23456] },
        { name: '占比', calculation: 'ratio' as const, values: [25, 75] },
      ],
      amount: ['1.20000', '1.23456'],
      other: ['25.00%', '75.00%'],
    },
  ];
  for (const item of cases) {
    for (const orientation of ['vertical', 'horizontal'] as const) {
      const rendered = renderBar({ orientation, series: item.series });
      assert.equal(rendered.shared.calculation, 'none', orientation);
      assert.ok(rendered.axisLabels.length > 1);
      assert.equal(new Set(rendered.axisLabels).size, rendered.axisLabels.length);
      for (const label of rendered.axisLabels) {
        assert.equal(label.includes('%'), false, `${orientation}:${rendered.axisLabels.join(',')}`);
        assert.ok(rendered.svg.includes(label), label);
      }
      item.amount.forEach((label) => assert.ok(rendered.svg.includes(label), label));
      item.other.forEach((label) => assert.ok(rendered.svg.includes(label), label));
      assert.ok(rendered.tooltip.includes(`金额：${item.amount[0]}`));
      assert.ok(rendered.tooltip.includes(`${item.series[1].name}：${item.other[0]}`));
      assert.equal(rendered.tooltip.includes(`金额：${item.amount[0]}%`), false);
    }
  }
});

test('纯普通数值轴不带百分号，纯百分比轴和系列都带百分号', () => {
  for (const orientation of ['vertical', 'horizontal'] as const) {
    const plain = renderBar({
      orientation,
      series: [{ name: '金额', calculation: 'none', values: [1.2, 1.23456] }],
    });
    assert.equal(plain.shared.calculation, 'none');
    for (const label of plain.axisLabels) assert.equal(label.includes('%'), false);
    assert.ok(plain.svg.includes('1.20000'));
    assert.ok(plain.svg.includes('1.23456'));
    assert.ok(plain.tooltip.includes('金额：1.20000'));
    assert.equal(plain.tooltip.includes('%'), false);

    const growth = renderBar({
      orientation,
      series: [{ name: '同比', calculation: 'yoy', values: [14.3, -5] }],
    });
    assert.equal(growth.shared.calculation, 'yoy');
    assert.ok(growth.axisLabels.every((label) => label.endsWith('%')));
    for (const label of growth.axisLabels) assert.ok(growth.svg.includes(label));
    assert.ok(growth.svg.includes('14.30%'));
    assert.ok(growth.svg.includes('-5.00%'));
    assert.ok(growth.tooltip.includes('同比：14.30%'));
  }
});

test('百分比堆叠保持 0～100 百分比轴，横纵柱图的系列标签和悬停都是占比', () => {
  for (const orientation of ['vertical', 'horizontal'] as const) {
    const rendered = renderBar({
      mode: 'percent_stack',
      orientation,
      series: [
        { name: '已完成', calculation: 'none', values: [1, 3] },
        { name: '未完成', calculation: 'none', values: [3, 1] },
      ],
    });
    assert.equal(rendered.spec.min, 0);
    assert.equal(rendered.spec.max, 100);
    assert.equal(rendered.spec.interval, 20);
    assert.deepEqual(rendered.axisLabels, [
      '0.00%',
      '20.00%',
      '40.00%',
      '60.00%',
      '80.00%',
      '100.00%',
    ]);
    for (const label of rendered.axisLabels) assert.ok(rendered.svg.includes(label));
    assert.ok(rendered.svg.includes('25.00%'));
    assert.ok(rendered.svg.includes('75.00%'));
    assert.ok(rendered.tooltip.includes('已完成：25.00%'));
    assert.ok(rendered.tooltip.includes('未完成：75.00%'));
  }
});

test('占比与同比或环比混合时，柱图共享轴仍显示两位百分比', () => {
  const cases = [
    {
      series: [
        { name: '占比', calculation: 'ratio' as const, values: [25, 75] },
        { name: '环比', calculation: 'mom' as const, values: [12.3, 40] },
      ],
    },
    {
      series: [
        { name: '占比', calculation: 'ratio' as const, values: [25, 75] },
        { name: '同比', calculation: 'yoy' as const, values: [12.3, 40] },
      ],
    },
  ];
  for (const item of cases) {
    for (const orientation of ['vertical', 'horizontal'] as const) {
      const rendered = renderBar({ orientation, series: item.series });
      assert.notEqual(rendered.shared.calculation, 'none');
      assert.ok(rendered.axisLabels.length > 1);
      for (const label of rendered.axisLabels) {
        assert.match(label, /^-?\d+\.\d{2}%$/);
        assert.ok(rendered.svg.includes(label), `${orientation}:${label}`);
      }
      assert.ok(rendered.svg.includes('25.00%'));
      assert.ok(rendered.svg.includes('12.30%'));
      assert.ok(rendered.tooltip.includes('占比：25.00%'));
      assert.ok(rendered.tooltip.includes(`${item.series[1].name}：12.30%`));
    }
  }
});

test('百分比混合轴手动位数优先，手动范围保持不变', () => {
  const integers = renderBar({
    orientation: 'vertical',
    decimalPlaces: '0',
    series: [
      { name: '占比', calculation: 'ratio', values: [20, 40] },
      { name: '环比', calculation: 'mom', values: [60, 80] },
    ],
  });
  assert.ok(integers.axisLabels.every((label) => /^-?\d+%$/.test(label)));

  const ranged = renderBar({
    orientation: 'horizontal',
    decimalPlaces: '4',
    manualMin: 0,
    manualMax: 100,
    series: [
      { name: '占比', calculation: 'ratio', values: [25, 50] },
      { name: '同比', calculation: 'yoy', values: [12.3, 40] },
    ],
  });
  assert.equal(ranged.spec.min, 0);
  assert.equal(ranged.spec.max, 100);
  assert.ok(ranged.axisLabels.every((label) => /^-?\d+\.\d{4}%$/.test(label)));
  for (const label of ranged.axisLabels) assert.ok(ranged.svg.includes(label));
  assert.ok(ranged.tooltip.includes('占比：25.0000%'));
  assert.ok(ranged.tooltip.includes('同比：12.3000%'));
});

test('混合系列仍保留手动轴范围，且不把普通轴刻度改成百分比', () => {
  const rendered = renderBar({
    orientation: 'vertical',
    decimalPlaces: '0',
    manualMin: 5.5,
    series: [
      { name: '金额', calculation: 'none', values: [8, 7] },
      { name: '环比', calculation: 'mom', values: [9, 6] },
    ],
  });
  assert.equal(rendered.shared.calculation, 'none');
  assert.equal(rendered.spec.min, 5.5);
  assert.ok((rendered.spec.max ?? 0) >= 9);
  for (const label of rendered.axisLabels) assert.equal(label.includes('%'), false);
  assert.equal(new Set(rendered.axisLabels).size, rendered.axisLabels.length);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import * as echarts from 'echarts';
import {
  createDistinctAxisLabelFormatter,
  resolveAxisLabelDecimalPlaces,
  resolveChartValueAxisScale,
} from './chart-axis';
import {
  formatDashboardValue,
  resolveChartAxisDecimalPlaces,
  resolveSeriesDisplayCalculation,
  resolveSharedAxisCalculation,
} from './number-format';

type SeriesInput = {
  name: string;
  calculation?: 'none' | 'ratio' | 'mom' | 'yoy';
  values: number[];
};

function renderLine(input: {
  series: SeriesInput[];
  decimalPlaces?: string;
  manualMin?: number;
  manualMax?: number;
}) {
  const decimalPlaces = input.decimalPlaces ?? 'auto';
  const calculation = resolveSharedAxisCalculation(
    input.series.map((series) => series.calculation),
  );
  const axisDecimal = resolveChartAxisDecimalPlaces(decimalPlaces, calculation, 'auto');
  const scale = resolveChartValueAxisScale({
    values: input.series.flatMap((series) => series.values),
    manualMin: input.manualMin,
    manualMax: input.manualMax,
    decimalPlaces: axisDecimal,
  });
  const places = resolveAxisLabelDecimalPlaces(scale, axisDecimal);
  const axisFormat = {
    decimalPlaces: places === null ? axisDecimal : String(places),
    unit: 'auto',
    unitSuffix: '',
    calculation,
  };
  const seriesFormats = input.series.map((series) => ({
    decimalPlaces,
    unit: 'auto',
    unitSuffix: '',
    calculation: resolveSeriesDisplayCalculation(series.calculation),
    precisionValues: series.values,
  }));
  const formatLabel = createDistinctAxisLabelFormatter(scale, (value) =>
    formatDashboardValue(value, axisFormat),
  );
  const categories = ['甲', '乙'];
  const chart = echarts.init(null, null, {
    renderer: 'svg',
    ssr: true,
    width: 720,
    height: 420,
  });
  chart.setOption({
    animation: false,
    tooltip: {
      trigger: 'axis',
      formatter: (
        params: Array<{
          seriesName?: string;
          value?: number | string | null;
          seriesIndex?: number;
          name?: string;
        }>,
      ) => {
        const rows = Array.isArray(params) ? params : [params];
        const lines = rows.map((item) => {
          const format = seriesFormats[item.seriesIndex ?? 0];
          const numeric = typeof item.value === 'number' ? item.value : Number(item.value);
          const text = formatDashboardValue(Number.isFinite(numeric) ? numeric : null, format);
          return `${item.seriesName ?? ''}：${text}`;
        });
        return [rows[0]?.name ?? '', ...lines].join('<br/>');
      },
    },
    xAxis: { type: 'category', data: categories },
    yAxis: {
      type: 'value',
      min: scale.min,
      max: scale.max,
      interval: scale.interval,
      scale: true,
      axisLabel: { formatter: formatLabel },
    },
    series: input.series.map((series, index) => ({
      type: 'line',
      name: series.name,
      data: series.values,
      label: {
        show: true,
        formatter: (params: { value?: number | string | null }) =>
          formatDashboardValue(
            typeof params.value === 'number' ? params.value : Number(params.value),
            seriesFormats[index],
          ),
      },
      labelLayout: { hideOverlap: false },
    })),
  });
  const svg = chart.renderToSVGString();
  const ticks = chart
    .getModel()
    .getComponent('yAxis', 0)
    .axis.scale.getTicks()
    .map((tick: { value: number }) => tick.value);
  const axisLabels = ticks.map((value: number) => formatLabel(value));
  const renderedAxisLabels = chart
    .getModel()
    .getComponent('yAxis', 0)
    .axis.getViewLabels()
    .map((label: { formattedLabel: string }) => label.formattedLabel);
  const tooltip = (
    chart.getOption().tooltip as Array<{
      formatter: (params: unknown) => string;
    }>
  )[0].formatter(
    input.series.map((series, seriesIndex) => ({
      seriesName: series.name,
      value: series.values[0],
      seriesIndex,
      name: categories[0],
    })),
  );
  chart.dispose();
  return { calculation, scale, svg, axisLabels, renderedAxisLabels, tooltip };
}

test('折线手动窄范围省略重复刻度文字，保留范围、数据标签和悬停', () => {
  const rendered = renderLine({
    decimalPlaces: '0',
    manualMin: 6.1,
    manualMax: 6.4,
    series: [{ name: '金额', calculation: 'none', values: [6.2, 6.3] }],
  });
  assert.equal(rendered.scale.min, 6.1);
  assert.equal(rendered.scale.max, 6.4);
  assert.deepEqual(rendered.axisLabels, ['6', '']);
  assert.deepEqual(rendered.renderedAxisLabels, ['6', '']);
  assert.ok(rendered.svg.includes('6'));
  assert.ok(rendered.tooltip.includes('金额：6'));
});

test('折线占比与同比或环比混合时，共享轴显示两位百分比', () => {
  const cases = [
    [
      { name: '占比', calculation: 'ratio' as const, values: [25, 75] },
      { name: '环比', calculation: 'mom' as const, values: [12.3, 40] },
    ],
    [
      { name: '占比', calculation: 'ratio' as const, values: [25, 75] },
      { name: '同比', calculation: 'yoy' as const, values: [12.3, 40] },
    ],
  ];
  for (const series of cases) {
    const rendered = renderLine({ series });
    assert.notEqual(rendered.calculation, 'none');
    for (const label of rendered.axisLabels) {
      assert.match(label, /^-?\d+\.\d{2}%$/);
      assert.ok(rendered.svg.includes(label), label);
    }
    assert.ok(rendered.svg.includes('25.00%'));
    assert.ok(rendered.svg.includes('12.30%'));
    assert.ok(rendered.tooltip.includes('占比：25.00%'));
    assert.ok(rendered.tooltip.includes(`${series[1].name}：12.30%`));
  }
});

test('折线含普通数值时轴不带百分号，同类百分比轴仍带百分号', () => {
  const mixed = renderLine({
    series: [
      { name: '金额', calculation: 'none', values: [1.2, 1.23456] },
      { name: '环比', calculation: 'mom', values: [5, 10] },
    ],
  });
  assert.equal(mixed.calculation, 'none');
  for (const label of mixed.axisLabels) assert.equal(label.includes('%'), false);
  assert.ok(mixed.svg.includes('1.20000'));
  assert.ok(mixed.svg.includes('1.23456'));
  assert.ok(mixed.svg.includes('5.00%'));
  assert.ok(mixed.tooltip.includes('金额：1.20000'));
  assert.ok(mixed.tooltip.includes('环比：5.00%'));
  assert.equal(mixed.tooltip.includes('金额：1.20000%'), false);

  const same = renderLine({
    series: [
      { name: '同比', calculation: 'yoy', values: [14.3, 8] },
      { name: '同比2', calculation: 'yoy', values: [12.3, 6] },
    ],
  });
  assert.equal(same.calculation, 'yoy');
  assert.ok(same.axisLabels.every((label) => label.endsWith('%')));
  assert.ok(same.svg.includes('14.30%'));
  assert.ok(same.svg.includes('12.30%'));
  assert.ok(same.tooltip.includes('同比：14.30%'));
});

test('折线百分比混合轴手动位数优先，手动范围保持不变', () => {
  const rendered = renderLine({
    decimalPlaces: '4',
    manualMin: 0,
    manualMax: 100,
    series: [
      { name: '占比', calculation: 'ratio', values: [25, 50] },
      { name: '环比', calculation: 'mom', values: [12.3, 40] },
    ],
  });
  assert.equal(rendered.scale.min, 0);
  assert.equal(rendered.scale.max, 100);
  assert.ok(rendered.axisLabels.every((label) => /^-?\d+\.\d{4}%$/.test(label)));
  for (const label of rendered.axisLabels) assert.ok(rendered.svg.includes(label));
  assert.ok(rendered.tooltip.includes('占比：25.0000%'));
  assert.ok(rendered.tooltip.includes('环比：12.3000%'));
});

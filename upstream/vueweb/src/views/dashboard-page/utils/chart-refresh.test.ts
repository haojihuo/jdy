import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { DashboardFieldRef, DashboardMetricRef } from '../types/schema';
import {
  type ChartQueryDrawInput,
  acceptAggregateView,
  applyChartFontColor,
  chartQueryDrawKey,
  createChartDrawScheduler,
  metricAggregateQueries,
  resolveChartDisplayMetrics,
  resolveRankingAggregateSort,
} from './chart-refresh';

function metric(patch: Partial<DashboardMetricRef> = {}): DashboardMetricRef {
  return {
    fieldId: 'amount',
    fieldName: '金额',
    aggregation: 'sum',
    alias: '金额',
    calculation: 'none',
    ...patch,
  };
}

function dimension(patch: Partial<DashboardFieldRef> = {}): DashboardFieldRef {
  return { fieldId: 'day', fieldName: '日期', dateGranularity: 'year_month_day', ...patch };
}

function drawInput(patch: Partial<ChartQueryDrawInput> = {}): ChartQueryDrawInput {
  return {
    useServerAggregate: true,
    datasetId: 'form:1',
    formQueryTick: 1,
    dimensions: [dimension()],
    metrics: [metric()],
    chartSort: 'metric_desc',
    chartLimit: 6,
    limitEnabled: true,
    committedMetrics: [metric()],
    committedDimensions: [dimension()],
    ...patch,
  };
}

test('服务端修改汇总、计算、排序、粒度、指标和数量时不提前重绘', () => {
  const current = JSON.stringify(chartQueryDrawKey(drawInput()));
  assert.equal(
    JSON.stringify(chartQueryDrawKey(drawInput({ metrics: [metric({ aggregation: 'avg' })] }))),
    current,
  );
  assert.equal(
    JSON.stringify(
      chartQueryDrawKey(
        drawInput({ metrics: [metric({ calculation: 'ratio' })], chartSort: 'metric_asc' }),
      ),
    ),
    current,
  );
  assert.equal(
    JSON.stringify(chartQueryDrawKey(drawInput({ chartSort: 'dimension_asc' }))),
    current,
  );
  assert.equal(
    JSON.stringify(
      chartQueryDrawKey(
        drawInput({
          dimensions: [dimension({ dateGranularity: 'year_month', dateFormat: 'YYYY-MM' })],
        }),
      ),
    ),
    current,
  );
  assert.equal(
    JSON.stringify(
      chartQueryDrawKey(
        drawInput({ metrics: [metric({ fieldId: 'score', fieldName: '成绩', alias: '成绩' })] }),
      ),
    ),
    current,
  );
  assert.equal(
    JSON.stringify(chartQueryDrawKey(drawInput({ chartLimit: 3, limitEnabled: true }))),
    current,
  );
});

test('显示名和数值格式在查询口径未变时立即进入重绘签名', () => {
  const current = JSON.stringify(chartQueryDrawKey(drawInput()));
  assert.notEqual(
    JSON.stringify(chartQueryDrawKey(drawInput({ metrics: [metric({ alias: '合计' })] }))),
    current,
  );
  assert.notEqual(
    JSON.stringify(
      chartQueryDrawKey(drawInput({ metrics: [metric({ numberFormat: 'percent' })] })),
    ),
    current,
  );
  const shown = resolveChartDisplayMetrics({
    useServerAggregate: true,
    view: [metric()],
    live: [metric({ alias: '合计', numberFormat: 'percent' })],
  });
  assert.equal(shown[0]?.alias, '合计');
  assert.equal(shown[0]?.numberFormat, 'percent');
  assert.equal(shown[0]?.aggregation, 'sum');
});

test('计算方式或指标替换时，绘制仍使用已提交的配置', () => {
  const shown = resolveChartDisplayMetrics({
    useServerAggregate: true,
    view: [metric({ calculation: 'none', alias: '金额' })],
    live: [metric({ calculation: 'ratio', alias: '占比' })],
  });
  assert.equal(shown[0]?.calculation, 'none');
  assert.equal(shown[0]?.alias, '金额');
  const replaced = resolveChartDisplayMetrics({
    useServerAggregate: true,
    view: [metric()],
    live: [metric({ fieldId: 'score', alias: '成绩' })],
  });
  assert.equal(replaced[0]?.fieldId, 'amount');
});

test('本地查询仍随汇总和排序立即重绘', () => {
  const current = chartQueryDrawKey(drawInput({ useServerAggregate: false }));
  const next = chartQueryDrawKey(
    drawInput({
      useServerAggregate: false,
      metrics: [metric({ aggregation: 'avg' })],
      chartSort: 'metric_asc',
    }),
  );
  assert.notEqual(JSON.stringify(current), JSON.stringify(next));
});

test('排行榜按变化率排序时，原值切到环比或同比只发一次变化率查询', () => {
  assert.equal(
    resolveRankingAggregateSort({
      calculation: 'none',
      rankingSortBy: 'change',
      sortOrder: 'desc',
    }),
    'metric_desc',
  );
  assert.equal(
    resolveRankingAggregateSort({
      calculation: 'mom',
      rankingSortBy: 'change',
      sortOrder: 'desc',
    }),
    'change_desc',
  );
  assert.equal(
    resolveRankingAggregateSort({
      calculation: 'yoy',
      rankingSortBy: 'change',
      sortOrder: 'asc',
    }),
    'change_asc',
  );
  const requested = [
    resolveRankingAggregateSort({
      calculation: 'mom',
      rankingSortBy: 'change',
      sortOrder: 'desc',
    }),
  ];
  assert.deepEqual(requested, ['change_desc']);
});

test('进度图只改显示名或数值格式时不改变查询字段', () => {
  const current = metric({ alias: '当前', numberFormat: 'number', fieldName: '当前值' });
  const renamed = metric({
    alias: '完成额',
    numberFormat: 'percent',
    fieldName: '完成额',
  });
  assert.deepEqual(metricAggregateQueries([current]), metricAggregateQueries([renamed]));
  assert.deepEqual(metricAggregateQueries(undefined), []);
  assert.notDeepEqual(
    metricAggregateQueries([current]),
    metricAggregateQueries([metric({ aggregation: 'avg' })]),
  );
  assert.notDeepEqual(
    metricAggregateQueries([current]),
    metricAggregateQueries([metric({ calculation: 'mom' })]),
  );
});

test('主题同时改配色和字体色时，非饼图只排一次全量绘制', () => {
  const frames: Array<() => void> = [];
  let draws = 0;
  const scheduler = createChartDrawScheduler({
    draw: () => {
      draws += 1;
    },
    afterTick: (callback) => {
      callback();
    },
    requestFrame: (callback) => {
      frames.push(callback);
      return frames.length;
    },
    cancelFrame: () => {},
  });
  scheduler.schedule();
  applyChartFontColor({
    widgetType: 'bar',
    color: '#112233',
    showPieOutsideLabels: false,
    scheduleFullDraw: () => {
      scheduler.schedule();
    },
    patchPieLabel: () => {
      throw new Error('柱状图不应走饼图颜色补丁');
    },
  });
  assert.equal(frames.length, 1);
  frames[0]?.();
  assert.equal(draws, 1);
});

test('饼图字体色只补外侧标签，不触发全量绘制', () => {
  let scheduled = 0;
  let patched = '';
  applyChartFontColor({
    widgetType: 'pie',
    color: '#445566',
    showPieOutsideLabels: true,
    scheduleFullDraw: () => {
      scheduled += 1;
    },
    patchPieLabel: (color) => {
      patched = color;
    },
  });
  assert.equal(scheduled, 0);
  assert.equal(patched, '#445566');
  applyChartFontColor({
    widgetType: 'pie',
    color: '#778899',
    showPieOutsideLabels: false,
    scheduleFullDraw: () => {
      scheduled += 1;
    },
    patchPieLabel: () => {
      patched = 'patched';
    },
  });
  assert.equal(scheduled, 0);
  assert.equal(patched, '#445566');
});

test('过期响应不提交绘制配置', () => {
  const view = { sort: 'metric_desc' };
  assert.equal(acceptAggregateView(1, 2, view), null);
  assert.equal(acceptAggregateView(2, 2, view), view);
});

test('同一帧的重复绘制只执行一次，卸载时取消尚未执行的绘制', () => {
  const frames: Array<() => void> = [];
  let draws = 0;
  let cancelled = 0;
  const scheduler = createChartDrawScheduler({
    draw: () => {
      draws += 1;
    },
    afterTick: (callback) => {
      callback();
    },
    requestFrame: (callback) => {
      frames.push(callback);
      return frames.length;
    },
    cancelFrame: () => {
      cancelled += 1;
    },
  });
  scheduler.schedule();
  scheduler.schedule();
  assert.equal(frames.length, 1);
  frames[0]?.();
  assert.equal(draws, 1);

  const pending = createChartDrawScheduler({
    draw: () => {
      draws += 1;
    },
    afterTick: (callback) => {
      callback();
    },
    requestFrame: (callback) => {
      frames.push(callback);
      return 7;
    },
    cancelFrame: (handle) => {
      assert.equal(handle, 7);
      cancelled += 1;
    },
  });
  pending.schedule();
  pending.cancel();
  frames.at(-1)?.();
  assert.equal(draws, 1);
  assert.equal(cancelled, 1);
});

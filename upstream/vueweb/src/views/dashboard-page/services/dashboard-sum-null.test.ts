import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { DashboardMetricRef } from '../types/schema';
import {
  type DashboardWidgetAggregateResult,
  metricValueFromAggregate,
  readDashboardAggregateTotal,
} from './dashboard-query-engine';

function metric(
  fieldId: string,
  aggregation: DashboardMetricRef['aggregation'],
): DashboardMetricRef {
  return { fieldId, fieldName: fieldId, aggregation };
}

function result(input: {
  fieldId: string;
  aggregation: string;
  values: Array<number | null>;
  total: number | null;
}): DashboardWidgetAggregateResult {
  const { fieldId, aggregation, values, total } = input;
  return {
    categories: values.length ? ['全部'] : [],
    periods: [],
    series: [{ fieldId, name: fieldId, aggregation, values }],
    totals: { [fieldId]: total },
  };
}

test('全空 SUM 在指标卡保持空值，真实 0、抵消 0 和混合求和仍显示数值', () => {
  assert.equal(
    metricValueFromAggregate(
      result({ fieldId: 'amount', aggregation: 'sum', values: [null], total: null }),
      metric('amount', 'sum'),
    ),
    null,
  );
  assert.equal(
    metricValueFromAggregate(
      result({ fieldId: 'amount', aggregation: 'sum', values: [0], total: 0 }),
      metric('amount', 'sum'),
    ),
    0,
  );
  assert.equal(
    metricValueFromAggregate(
      result({ fieldId: 'follow', aggregation: 'sum', values: [8], total: 8 }),
      metric('follow', 'sum'),
    ),
    8,
  );
});

test('金额和跟进次数全空时指标卡为空，商机数仍为 1', () => {
  const aggregate: DashboardWidgetAggregateResult = {
    categories: ['全部'],
    periods: [],
    series: [
      { fieldId: 'amount', name: '金额', aggregation: 'sum', values: [null] },
      { fieldId: 'follow', name: '跟进次数', aggregation: 'sum', values: [null] },
      { fieldId: 'deals', name: '商机数', aggregation: 'count', values: [1] },
    ],
    totals: { amount: null, follow: null, deals: 1 },
  };
  assert.equal(metricValueFromAggregate(aggregate, metric('amount', 'sum'), 0), null);
  assert.equal(metricValueFromAggregate(aggregate, metric('follow', 'sum'), 1), null);
  assert.equal(metricValueFromAggregate(aggregate, metric('deals', 'count'), 2), 1);
  assert.equal(readDashboardAggregateTotal(aggregate.totals.amount), null);
  assert.equal(readDashboardAggregateTotal(aggregate.totals.deals), 1);
});

test('筛选后无记录仍显示 0，COUNT 不因金额为空变成空值', () => {
  const empty = result({ fieldId: 'amount', aggregation: 'sum', values: [], total: 0 });
  assert.equal(metricValueFromAggregate(empty, metric('amount', 'sum')), 0);
  assert.equal(
    metricValueFromAggregate(
      result({ fieldId: 'count', aggregation: 'count', values: [1], total: 1 }),
      metric('count', 'count'),
    ),
    1,
  );
  assert.equal(
    metricValueFromAggregate(
      result({ fieldId: 'count', aggregation: 'count', values: [], total: 0 }),
      metric('count', 'count'),
    ),
    0,
  );
});

test('合计读取保留 JSON null，不把 null 收成 0', () => {
  assert.equal(readDashboardAggregateTotal(null), null);
  assert.equal(readDashboardAggregateTotal(0), 0);
  assert.equal(readDashboardAggregateTotal(1), 1);
  assert.equal(readDashboardAggregateTotal(''), 0);
  assert.equal(readDashboardAggregateTotal(undefined), 0);
});

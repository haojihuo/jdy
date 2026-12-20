import assert from 'node:assert/strict';
import test from 'node:test';
import { inferFilterDatePrecision, matchFilterDateOperator } from './filter-date-compare';

test('提交时间等于某一天：当天任意时分秒都命中', () => {
  assert.equal(
    matchFilterDateOperator({
      raw: '2026-10-26T14:32:08+08:00',
      operator: 'eq',
      value: '2026-10-26',
    }),
    true,
  );
});

test('提交时间等于某一天：隔天不命中', () => {
  assert.equal(
    matchFilterDateOperator({
      raw: '2026-10-27 09:00:00',
      operator: 'eq',
      value: '2026-10-26',
    }),
    false,
  );
});

test('年-月等于：同月命中', () => {
  assert.equal(inferFilterDatePrecision('2026-10'), 'month');
  assert.equal(
    matchFilterDateOperator({
      raw: '2026-10-15',
      operator: 'eq',
      value: '2026-10',
    }),
    true,
  );
});

test('日期范围为：结束日含当天整天', () => {
  assert.equal(
    matchFilterDateOperator({
      raw: '2026-10-26 23:10:00',
      operator: 'between',
      value: '2026-10-26',
      valueEnd: '2026-10-26',
    }),
    true,
  );
});

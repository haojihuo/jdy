import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { DashboardWidget } from '../types/schema';
import { mappedRuntimeFilter } from '../services/dashboard-query-engine';
import {
  type DashboardFilterState,
  isFilterActive,
  matchesDashboardFilter,
  parseFilterNumber,
  serializeDashboardFilter,
  updateFilterRuntime,
} from './filter';

const samples = [
  { id: '01', raw: '100' },
  { id: '02', raw: '-2.5' },
  { id: '03', raw: '0' },
  { id: '04', raw: 'ABC' },
  { id: '05', raw: '' },
];

function matched(operator: string, value: unknown, match?: 'number'): string[] {
  return samples
    .filter((row) =>
      matchesDashboardFilter({
        raw: row.raw,
        fieldType: 'text',
        filter: { fieldId: 'text', operator, value, ...(match ? { match } : {}) },
      }),
    )
    .map((row) => row.id);
}

function rangeWidget(): DashboardWidget {
  return {
    widgetId: 'range1',
    widgetType: 'filter',
    rendererKey: 'filter',
    title: '区间',
    position: { x: 0, y: 0, w: 8, h: 2 },
    style: { filterKind: 'range', filterFieldType: 'text' },
    dataBinding: {
      dimensions: [{ fieldId: 'text', fieldName: '文本' }],
      metrics: [],
      filters: [{ fieldId: 'text', operator: 'neq' }],
      filterMatchMode: 'all',
    },
  };
}

test('区间不等于0只保留可解析且不等于0的数字', () => {
  assert.deepEqual(matched('neq', ['0'], 'number'), ['01', '02']);
  assert.deepEqual(matched('is_not_empty', [], 'number'), ['01', '02', '03', '04']);
  assert.deepEqual(matched('gt', ['0'], 'number'), ['01']);
  assert.deepEqual(matched('between', ['-3', '0'], 'number'), ['02', '03']);
  assert.equal(
    isFilterActive({ fieldId: 'text', operator: 'neq', value: [''], match: 'number' }),
    false,
  );
  assert.deepEqual(matched('neq', [''], 'number'), ['01', '02', '03', '04', '05']);
});

test('普通文本不等于0仍包含非数字和空值', () => {
  assert.deepEqual(matched('neq', ['0']), ['01', '02', '04', '05']);
  assert.equal(
    serializeDashboardFilter({ fieldId: 'text', operator: 'neq', value: ['0'] }).match,
    undefined,
  );
});

test('已核对样例：不等于0命中01和02，页面金额合计为100.05', () => {
  assert.deepEqual(matched('neq', ['0'], 'number'), ['01', '02']);
});

test('NaN、无穷、溢出、进制写法和空白按同一筛选规则处理', () => {
  const neqZero = { fieldId: 'text', operator: 'neq', value: ['0'], match: 'number' as const };
  for (const raw of ['NaN', 'Infinity', '-Infinity', '1e309', '0x10', '0b10', '0o10', '   ']) {
    assert.equal(parseFilterNumber(raw), null, raw);
    assert.equal(matchesDashboardFilter({ raw, fieldType: 'text', filter: neqZero }), false, raw);
  }
  assert.equal(parseFilterNumber('1e-16'), 1e-16);
  assert.equal(parseFilterNumber('1e308'), 1e308);
  assert.equal(parseFilterNumber('\t1e-16\n'), 1e-16);
  assert.equal(
    matchesDashboardFilter({
      raw: '1e-16',
      fieldType: 'text',
      filter: { fieldId: 'text', operator: 'gt', value: ['0'], match: 'number' },
    }),
    true,
  );
  assert.equal(
    matchesDashboardFilter({
      raw: '1e308',
      fieldType: 'text',
      filter: { fieldId: 'text', operator: 'neq', value: ['0'], match: 'number' },
    }),
    true,
  );
  assert.equal(
    matchesDashboardFilter({
      raw: '0',
      fieldType: 'text',
      filter: { fieldId: 'text', operator: 'is_not_empty', match: 'number' },
    }),
    true,
  );
});

test('0.0、-0 和带空格的数字按数值参与区间比较', () => {
  const numberMatch = { fieldId: 'text', operator: 'neq', value: ['0'], match: 'number' as const };
  for (const raw of ['0.0', '-0', ' 0 ', '0.00']) {
    assert.equal(
      matchesDashboardFilter({ raw, fieldType: 'text', filter: numberMatch }),
      false,
      raw,
    );
  }
  assert.equal(
    matchesDashboardFilter({
      raw: ' 100 ',
      fieldType: 'text',
      filter: { fieldId: 'text', operator: 'gt', value: ['0'], match: 'number' },
    }),
    true,
  );
  assert.equal(
    matchesDashboardFilter({
      raw: '   ',
      fieldType: 'text',
      filter: numberMatch,
    }),
    false,
  );
  assert.equal(
    matchesDashboardFilter({
      raw: 'ABC',
      fieldType: 'text',
      filter: { fieldId: 'text', operator: 'is_not_empty', match: 'number' },
    }),
    true,
  );
});

test('保存重开后区间筛选仍序列化为数字比较，下拉筛选保持文本比较', () => {
  const widget = rangeWidget();
  const reopened = JSON.parse(JSON.stringify(widget)) as DashboardWidget;
  const state: DashboardFilterState = {};
  updateFilterRuntime([reopened], state, {
    widgetId: 'range1',
    operator: 'neq',
    values: ['0'],
  });
  const condition = mappedRuntimeFilter(reopened, 'form:1', state);
  assert.equal(condition?.match, 'number');
  assert.equal(condition?.operator, 'neq');
  assert.deepEqual(serializeDashboardFilter(condition!), {
    fieldId: 'text',
    operator: 'neq',
    value: ['0'],
    match: 'number',
  });

  const dropdown: DashboardWidget = {
    ...rangeWidget(),
    widgetId: 'drop1',
    style: { filterKind: 'dropdown', filterFieldType: 'text' },
  };
  const dropdownState: DashboardFilterState = {};
  updateFilterRuntime([dropdown], dropdownState, {
    widgetId: 'drop1',
    operator: 'neq',
    values: ['0'],
  });
  const textCondition = mappedRuntimeFilter(dropdown, 'form:1', dropdownState);
  assert.equal(textCondition?.match, undefined);
  assert.equal(serializeDashboardFilter(textCondition!).match, undefined);
});

import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  applyRowFilterPreview,
  collectRowFilterValidationErrors,
  isNumericCompareValue,
  readRowFilterConfig,
  remapRowFilterConditions,
} from './rowFilterPreview';

function expect(actual: unknown) {
  return {
    toBe(expected: unknown) {
      assert.equal(actual, expected);
    },
    toEqual(expected: unknown) {
      assert.deepEqual(actual, expected);
    },
    toBeGreaterThan(expected: number) {
      assert.ok(typeof actual === 'number' && actual > expected);
    },
  };
}

const WORK_ORDER = '\u751F\u4EA7\u5DE5\u5355\u53F7';

describe('rowFilterPreview', () => {
  const columns = ['field_2', 'qty', 'amt'];
  const labels = { field_2: WORK_ORDER, qty: 'qty', amt: 'amt' };

  it('remaps a chinese display name onto the preview key', () => {
    const remapped = remapRowFilterConditions(
      [
        {
          fieldCode: WORK_ORDER,
          fieldName: WORK_ORDER,
          fieldType: 'string',
          operator: '=',
          value: 'WO-1',
        },
      ],
      columns,
      labels,
    );
    expect(remapped[0]?.fieldCode).toBe('field_2');
  });

  it('equals zero keeps 0 and drops null and empty string', () => {
    const { rows } = applyRowFilterPreview(
      columns,
      [
        { field_2: 'A', qty: 0, amt: 12.5 },
        { field_2: 'B', qty: null, amt: 0 },
        { field_2: 'C', qty: '', amt: -3.14 },
        { field_2: 'D', qty: '0', amt: null },
      ],
      {
        logic: 'AND',
        conditions: [
          { fieldCode: 'qty', fieldName: 'qty', fieldType: 'integer', operator: '=', value: 0 },
        ],
      },
      labels,
    );
    expect(rows.map((r) => r.field_2)).toEqual(['A', 'D']);
  });

  it('IS NULL treats blank as empty and keeps numeric zero (DF-008 current)', () => {
    const { rows } = applyRowFilterPreview(
      columns,
      [
        { field_2: 'n', qty: null, amt: 1 },
        { field_2: 'e', qty: '', amt: 1 },
        { field_2: 'z', qty: 0, amt: 1 },
      ],
      {
        logic: 'AND',
        conditions: [
          {
            fieldCode: 'qty',
            fieldName: 'qty',
            fieldType: 'integer',
            operator: 'IS NULL',
            value: null,
          },
        ],
      },
      labels,
    );
    expect(rows.map((r) => r.field_2)).toEqual(['n', 'e']);
  });

  it('rejects a field that is not in upstream columns', () => {
    const errs = collectRowFilterValidationErrors(
      {
        logic: 'AND',
        conditions: [
          {
            fieldCode: 'not_a_column',
            fieldName: 'not_a_column',
            fieldType: 'string',
            operator: '=',
            value: 'x',
          },
        ],
      },
      columns,
      labels,
    );
    expect(errs.length).toBeGreaterThan(0);
  });

  it('accepts a chinese label when columns are field_code', () => {
    const errs = collectRowFilterValidationErrors(
      {
        logic: 'AND',
        conditions: [
          {
            fieldCode: WORK_ORDER,
            fieldName: WORK_ORDER,
            fieldType: 'string',
            operator: '=',
            value: 'WO-1',
          },
        ],
      },
      columns,
      labels,
    );
    expect(errs).toEqual([]);
  });

  const dateRows = [
    { id: 'A', field_4: '2028-02-28' },
    { id: 'B', field_4: '2028-02-29' },
    { id: 'C', field_4: '2028-03-01' },
    { id: 'D', field_4: null },
  ];

  function dateIds(operator: string, value: unknown): string[] {
    const { rows } = applyRowFilterPreview(['id', 'field_4'], dateRows, {
      logic: 'AND',
      conditions: [
        { fieldCode: 'field_4', fieldName: 'field_4', fieldType: 'date', operator, value },
      ],
    });
    return rows.map((r) => String(r.id));
  }

  it('date operators hit the same ids as the backend', () => {
    expect(dateIds('=', '2028-02-29')).toEqual(['B']);
    expect(dateIds('!=', '2028-02-29')).toEqual(['A', 'C', 'D']);
    expect(dateIds('>', '2028-02-29')).toEqual(['C']);
    expect(dateIds('>=', '2028-02-29')).toEqual(['B', 'C']);
    expect(dateIds('<', '2028-02-29')).toEqual(['A']);
    expect(dateIds('<=', '2028-02-29')).toEqual(['A', 'B']);
  });

  it('rejects invalid dates and blanks, and includes a midnight datetime on that date', () => {
    for (const bad of ['2028-02-30', '2028-13-01', '2028-00-01', '2028-02-00']) {
      expect(dateIds('>=', bad)).toEqual([]);
    }
    expect(dateIds('>', null)).toEqual([]);
    expect(dateIds('>=', undefined)).toEqual([]);
    expect(dateIds('<=', '')).toEqual([]);
    const { rows } = applyRowFilterPreview(
      ['id', 'field_4'],
      [{ id: 'T', field_4: '2028-02-29 00:00:00' }],
      {
        logic: 'AND',
        conditions: [
          {
            fieldCode: 'field_4',
            fieldName: 'field_4',
            fieldType: 'date',
            operator: '>=',
            value: '2028-02-29',
          },
        ],
      },
    );
    expect(rows.map((r) => r.id)).toEqual(['T']);
    const mixed = applyRowFilterPreview(['id', 'n'], [{ id: 'n1', n: 10 }], {
      logic: 'AND',
      conditions: [
        {
          fieldCode: 'n',
          fieldName: 'n',
          fieldType: 'integer',
          operator: '>',
          value: '2028-02-29',
        },
      ],
    });
    expect(mixed.rows).toEqual([]);
  });

  it('keeps numeric and text filters', () => {
    const nums = [
      { id: 'a', n: 10 },
      { id: 'b', n: 2 },
      { id: 'c', n: 20 },
      { id: 'z', n: 0 },
      { id: 'm', n: -1 },
    ];
    const ids = (operator: string, value: unknown) =>
      applyRowFilterPreview(['id', 'n'], nums, {
        logic: 'AND',
        conditions: [{ fieldCode: 'n', fieldName: 'n', fieldType: 'integer', operator, value }],
      }).rows.map((r) => String(r.id));
    expect(ids('>', 2)).toEqual(['a', 'c']);
    expect(ids('>=', 10)).toEqual(['a', 'c']);
    expect(ids('<', 20)).toEqual(['a', 'b', 'z', 'm']);
    expect(ids('=', 0)).toEqual(['z']);
    expect(ids('<', 0)).toEqual(['m']);

    const text = [
      { id: 't1', name: 'alpha' },
      { id: 't2', name: 'beta' },
      { id: 't3', name: null },
    ];
    const textIds = (operator: string, value: unknown) =>
      applyRowFilterPreview(['id', 'name'], text, {
        logic: 'AND',
        conditions: [
          { fieldCode: 'name', fieldName: 'name', fieldType: 'string', operator, value },
        ],
      }).rows.map((r) => String(r.id));
    expect(textIds('=', 'alpha')).toEqual(['t1']);
    expect(textIds('!=', 'alpha')).toEqual(['t2', 't3']);
    expect(textIds('LIKE', 'lph')).toEqual(['t1']);
    expect(textIds('IN', 'beta,gamma')).toEqual(['t2']);
    expect(textIds('IS NULL', null)).toEqual(['t3']);
  });

  it('compares datetime wall-clock samples without shifting timezone', () => {
    const rows = [
      { id: 't1', orderedAt: '2026-11-01 09:15:23' },
      { id: 't2', orderedAt: '2026-11-01 10:32:08' },
      { id: 't3', orderedAt: '2026-11-02 14:06:41' },
      { id: 't4', orderedAt: '2026-11-02 16:48:12' },
      { id: 't5', orderedAt: '2026-11-03 08:21:55' },
      { id: 't6', orderedAt: '2026-11-03 11:09:37' },
      { id: 't7', orderedAt: '2026-11-03 13:27:19' },
      { id: 't8', orderedAt: '2026-11-03 18:42:03' },
      { id: 't9', orderedAt: '2026-11-04 09:03:46' },
      { id: 't10', orderedAt: '2026-11-04 10:17:30' },
    ];
    const hit = (operator: string, value: unknown) =>
      applyRowFilterPreview(['id', 'orderedAt'], rows, {
        logic: 'AND',
        conditions: [
          {
            fieldCode: 'orderedAt',
            fieldName: 'orderedAt',
            fieldType: 'datetime',
            operator,
            value,
          },
        ],
      }).rows.map((r) => String(r.id));
    expect(hit('>', '2026-11-01 09:15:23')).toEqual([
      't2',
      't3',
      't4',
      't5',
      't6',
      't7',
      't8',
      't9',
      't10',
    ]);
    expect(hit('>=', '2026-11-01 09:15:23')).toEqual([
      't1',
      't2',
      't3',
      't4',
      't5',
      't6',
      't7',
      't8',
      't9',
      't10',
    ]);
    expect(hit('=', '2026-11-01')).toEqual(['t1', 't2']);
    expect(hit('!=', '2026-11-01')).toEqual(['t3', 't4', 't5', 't6', 't7', 't8', 't9', 't10']);
    expect(hit('=', '2026-11-01 09:15:23')).toEqual(['t1']);
    expect(hit('=', '2026-02-30')).toEqual([]);
    expect(hit('>', '2026-11-01 25:00:00')).toEqual([]);
  });

  it('rejects abc on integer and number fields and keeps legal numbers', () => {
    const message = '筛选字段「数字」的「大于」比较值须为数值';
    const columns = ['field_3'];
    for (const fieldType of ['integer', 'number']) {
      const errs = collectRowFilterValidationErrors(
        {
          logic: 'AND',
          conditions: [
            {
              fieldCode: 'field_3',
              fieldName: '数字',
              fieldType,
              operator: '>',
              value: 'abc',
            },
          ],
        },
        columns,
      );
      expect(errs).toEqual([message]);
    }
    for (const value of ['12.5', '-0', '0', '9']) {
      const errs = collectRowFilterValidationErrors(
        {
          logic: 'AND',
          conditions: [
            {
              fieldCode: 'field_3',
              fieldName: '数字',
              fieldType: 'number',
              operator: '>=',
              value,
            },
          ],
        },
        columns,
      );
      expect(errs).toEqual([]);
    }
    expect(isNumericCompareValue('   ')).toBe(false);
    expect(isNumericCompareValue('')).toBe(false);
    expect(isNumericCompareValue('abc')).toBe(false);
    const blank = collectRowFilterValidationErrors(
      {
        logic: 'AND',
        conditions: [
          {
            fieldCode: 'field_3',
            fieldName: '数字',
            fieldType: 'integer',
            operator: '>',
            value: '   ',
          },
        ],
      },
      columns,
    );
    expect(blank).toEqual(['条件「数字」须填写比较值']);
    expect(blank.join('\n').includes('比较值须为数值')).toBe(false);
  });

  it('does not apply the numeric value error to text or date fields', () => {
    const text = collectRowFilterValidationErrors(
      {
        logic: 'AND',
        conditions: [
          {
            fieldCode: 'name',
            fieldName: 'name',
            fieldType: 'string',
            operator: '>',
            value: 'abc',
          },
        ],
      },
      ['name'],
    );
    expect(text).toEqual([]);
    const date = collectRowFilterValidationErrors(
      {
        logic: 'AND',
        conditions: [
          {
            fieldCode: 'field_4',
            fieldName: 'field_4',
            fieldType: 'date',
            operator: '>',
            value: 'abc',
          },
        ],
      },
      ['field_4'],
    );
    expect(date).toEqual([]);
    const fromCatalog = collectRowFilterValidationErrors(
      {
        logic: 'AND',
        conditions: [
          {
            fieldCode: 'field_3',
            fieldName: '数字',
            fieldType: 'string',
            operator: '>',
            value: 'abc',
          },
        ],
      },
      ['field_3'],
      null,
      () => 'number',
    );
    expect(fromCatalog).toEqual(['筛选字段「数字」的「大于」比较值须为数值']);
  });

  it('reads camelCase config keys', () => {
    const cfg = readRowFilterConfig({
      rowFilterLogic: 'OR',
      rowFilterConditions: [{ field_code: 'field_2', operator: '=', value: 'WO-1' }],
    });
    expect(cfg.logic).toBe('OR');
    expect(cfg.conditions[0]?.fieldCode).toBe('field_2');
  });
});

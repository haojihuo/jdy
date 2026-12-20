import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { applyRowFilterPreview } from './rowFilterPreview';

const dateRows = [
  { id: 'A', field_4: '2028-02-28' },
  { id: 'B', field_4: '2028-02-29' },
  { id: 'C', field_4: '2028-03-01' },
  { id: 'D', field_4: null },
];

function ids(
  columns: string[],
  rows: Array<Record<string, unknown>>,
  field: string,
  operator: string,
  value: unknown,
  fieldType = 'date',
): string[] {
  const { rows: hit } = applyRowFilterPreview(columns, rows, {
    logic: 'AND',
    conditions: [{ fieldCode: field, fieldName: field, fieldType, operator, value }],
  });
  return hit.map((r) => String(r.id));
}

describe('row filter date ranges', () => {
  it('hits the same record ids as PHP', () => {
    assert.deepEqual(ids(['id', 'field_4'], dateRows, 'field_4', '=', '2028-02-29'), ['B']);
    assert.deepEqual(ids(['id', 'field_4'], dateRows, 'field_4', '!=', '2028-02-29'), [
      'A',
      'C',
      'D',
    ]);
    assert.deepEqual(ids(['id', 'field_4'], dateRows, 'field_4', '>', '2028-02-29'), ['C']);
    assert.deepEqual(ids(['id', 'field_4'], dateRows, 'field_4', '>=', '2028-02-29'), ['B', 'C']);
    assert.deepEqual(ids(['id', 'field_4'], dateRows, 'field_4', '<', '2028-02-29'), ['A']);
    assert.deepEqual(ids(['id', 'field_4'], dateRows, 'field_4', '<=', '2028-02-29'), ['A', 'B']);
  });

  it('rejects invalid dates, blanks, datetime, and mixed number/date', () => {
    for (const bad of ['2028-02-30', '2028-13-01', '2028-00-01', '2028-02-00']) {
      assert.deepEqual(ids(['id', 'field_4'], dateRows, 'field_4', '>=', bad), []);
    }
    assert.deepEqual(ids(['id', 'field_4'], dateRows, 'field_4', '>', null), []);
    assert.deepEqual(ids(['id', 'field_4'], dateRows, 'field_4', '>=', undefined), []);
    assert.deepEqual(ids(['id', 'field_4'], dateRows, 'field_4', '<=', ''), []);
    assert.deepEqual(
      ids(
        ['id', 'field_4'],
        [{ id: 'T', field_4: '2028-02-29 00:00:00' }],
        'field_4',
        '>=',
        '2028-02-29',
      ),
      ['T'],
    );
    assert.deepEqual(
      ids(['id', 'n'], [{ id: 'n1', n: 10 }], 'n', '>', '2028-02-29', 'integer'),
      [],
    );
  });

  it('keeps numeric and text filters', () => {
    const nums = [
      { id: 'a', n: 10 },
      { id: 'b', n: 2 },
      { id: 'c', n: 20 },
      { id: 'z', n: 0 },
      { id: 'm', n: -1 },
    ];
    assert.deepEqual(ids(['id', 'n'], nums, 'n', '>', 2, 'integer'), ['a', 'c']);
    assert.deepEqual(ids(['id', 'n'], nums, 'n', '>=', 10, 'integer'), ['a', 'c']);
    assert.deepEqual(ids(['id', 'n'], nums, 'n', '<', 20, 'integer'), ['a', 'b', 'z', 'm']);
    assert.deepEqual(ids(['id', 'n'], nums, 'n', '=', 0, 'integer'), ['z']);
    assert.deepEqual(ids(['id', 'n'], nums, 'n', '<', 0, 'integer'), ['m']);

    const text = [
      { id: 't1', name: 'alpha' },
      { id: 't2', name: 'beta' },
      { id: 't3', name: null },
    ];
    assert.deepEqual(ids(['id', 'name'], text, 'name', '=', 'alpha', 'string'), ['t1']);
    assert.deepEqual(ids(['id', 'name'], text, 'name', '!=', 'alpha', 'string'), ['t2', 't3']);
    assert.deepEqual(ids(['id', 'name'], text, 'name', 'LIKE', 'lph', 'string'), ['t1']);
    assert.deepEqual(ids(['id', 'name'], text, 'name', 'IN', 'beta,gamma', 'string'), ['t2']);
    assert.deepEqual(ids(['id', 'name'], text, 'name', 'IS NULL', null, 'string'), ['t3']);
  });
});

const orderRows = [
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

describe('row filter datetime wall clock', () => {
  it('matches the ten preview samples', () => {
    assert.deepEqual(
      ids(['id', 'orderedAt'], orderRows, 'orderedAt', '>', '2026-11-01 09:15:23', 'datetime'),
      ['t2', 't3', 't4', 't5', 't6', 't7', 't8', 't9', 't10'],
    );
    assert.deepEqual(
      ids(['id', 'orderedAt'], orderRows, 'orderedAt', '>=', '2026-11-01 09:15:23', 'datetime'),
      ['t1', 't2', 't3', 't4', 't5', 't6', 't7', 't8', 't9', 't10'],
    );
    assert.deepEqual(
      ids(['id', 'orderedAt'], orderRows, 'orderedAt', '=', '2026-11-01', 'datetime'),
      ['t1', 't2'],
    );
    assert.deepEqual(
      ids(['id', 'orderedAt'], orderRows, 'orderedAt', '!=', '2026-11-01', 'datetime'),
      ['t3', 't4', 't5', 't6', 't7', 't8', 't9', 't10'],
    );
    assert.deepEqual(
      ids(['id', 'orderedAt'], orderRows, 'orderedAt', '=', '2026-11-01 09:15:23', 'datetime'),
      ['t1'],
    );
  });

  it('rejects impossible dates and keeps zoned or text values on the old string path', () => {
    for (const op of ['=', '>', '>=', '<', '<=']) {
      assert.deepEqual(
        ids(['id', 'orderedAt'], orderRows, 'orderedAt', op, '2026-02-30', 'datetime'),
        [],
      );
      assert.deepEqual(
        ids(['id', 'orderedAt'], orderRows, 'orderedAt', op, '2026-11-01 25:00:00', 'datetime'),
        [],
      );
    }
    assert.deepEqual(
      ids(
        ['id', 'orderedAt'],
        [{ id: 'bad', orderedAt: '2026-02-30' }],
        'orderedAt',
        '=',
        '2026-02-30',
        'datetime',
      ),
      [],
    );
    assert.deepEqual(
      ids(
        ['id', 'orderedAt'],
        [{ id: 'bad', orderedAt: '2026-02-30' }],
        'orderedAt',
        '!=',
        '2026-02-30',
        'datetime',
      ),
      [],
    );
    assert.deepEqual(
      ids(
        ['id', 'orderedAt'],
        [{ id: 'z', orderedAt: '2026-11-01 09:15:23Z' }],
        'orderedAt',
        '=',
        '2026-11-01 09:15:23Z',
        'datetime',
      ),
      ['z'],
    );
    assert.deepEqual(
      ids(
        ['id', 'orderedAt'],
        [{ id: 'z', orderedAt: '2026-11-01 09:15:23Z' }],
        'orderedAt',
        '>',
        '2026-11-01',
        'datetime',
      ),
      [],
    );
    assert.deepEqual(
      ids(
        ['id', 'note'],
        [{ id: 'n', note: '2026-11-01 09:15:23' }],
        'note',
        '=',
        '2026-11-01',
        'string',
      ),
      [],
    );
    assert.deepEqual(
      ids(
        ['id', 'note'],
        [{ id: 'n', note: '2026-11-01 09:15:23' }],
        'note',
        '>',
        '2026-11-01 00:00:00',
        'string',
      ),
      [],
    );
  });
});

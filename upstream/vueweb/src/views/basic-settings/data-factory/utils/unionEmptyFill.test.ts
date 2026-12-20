import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { buildUnionStack } from './unionNodeConfig';

function expect(actual: unknown) {
  return {
    toBe(expected: unknown) {
      assert.equal(actual, expected);
    },
  };
}

const shapes = [
  {
    columns: ['key', 'title', 'num'],
    rows: [{ key: 'H24-DF-DATES-1230', title: 'kept', num: 0 }],
  },
  {
    columns: ['title', 'num'],
    rows: [{ title: 'branch-2', num: 1 }],
  },
];

const mappings = [
  { output_key: 'D27_KEY', branch_fields: ['key', ''] },
  { output_key: 'D27_TITLE', branch_fields: ['title', 'title'] },
  { output_key: 'D27_NUM', branch_fields: ['num', 'num'] },
];

describe('buildUnionStack empty fill', () => {
  it('writes an empty string for an unmapped column when empty_string is selected', () => {
    const stacked = buildUnionStack(shapes, mappings, {
      emptyFill: 'empty_string',
      dedupeEnabled: false,
      dedupeFields: [],
    });
    expect(stacked.rows.length).toBe(2);
    expect(stacked.rows[0]?.D27_KEY).toBe('H24-DF-DATES-1230');
    expect(stacked.rows[0]?.D27_NUM).toBe(0);
    expect(stacked.rows[1]?.D27_KEY).toBe('');
    expect(stacked.rows[1]?.D27_TITLE).toBe('branch-2');
    expect(stacked.rows[1]?.D27_NUM).toBe(1);
  });

  it('keeps null for an unmapped column when fill is omitted', () => {
    const stacked = buildUnionStack(shapes, mappings);
    expect(stacked.rows[1]?.D27_KEY).toBe(null);
    expect(stacked.rows[0]?.D27_KEY).toBe('H24-DF-DATES-1230');
    expect(stacked.rows[0]?.D27_NUM).toBe(0);
  });
});

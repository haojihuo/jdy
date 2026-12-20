import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  displayFormulaBracketInner,
  formulaBracketChip,
  hydrateVisiblePreviewColumns,
  normalizeOutputVisibleFieldsForSave,
  persistFormulaBracketInner,
  remapPreviewColumnToken,
  remapPreviewColumnTokens,
  rewriteFormulaBracketsForDisplay,
  rewriteFormulaBracketsForPersist,
} from './previewColumnTokens';

function expect(actual: unknown) {
  return {
    toBe(expected: unknown) {
      assert.equal(actual, expected);
    },
    toEqual(expected: unknown) {
      assert.deepEqual(actual, expected);
    },
  };
}

const WORK_ORDER_NO = '\u751F\u4EA7\u5DE5\u5355\u53F7';
const PICK_QTY_SUM = '\u9886\u6599\u6570\u91CF\u5408\u8BA1';
const MATERIAL_CODE = '\u7269\u6599\u7F16\u7801';

describe('remapPreviewColumnToken', () => {
  const columns = ['field_2', PICK_QTY_SUM, 'field_14_field_17'];
  const labels = {
    field_2: WORK_ORDER_NO,
    [PICK_QTY_SUM]: PICK_QTY_SUM,
    field_14_field_17: MATERIAL_CODE,
  };

  it('keeps an exact preview key', () => {
    expect(remapPreviewColumnToken('field_2', columns, labels)).toBe('field_2');
    expect(remapPreviewColumnToken(PICK_QTY_SUM, columns, labels)).toBe(PICK_QTY_SUM);
  });

  it('maps a chinese display name onto the preview key', () => {
    expect(remapPreviewColumnToken(WORK_ORDER_NO, columns, labels)).toBe('field_2');
    expect(remapPreviewColumnToken(MATERIAL_CODE, columns, labels)).toBe('field_14_field_17');
  });

  it('maps via field meta name/code when labels miss', () => {
    expect(
      remapPreviewColumnToken(WORK_ORDER_NO, columns, {}, [
        { code: 'field_2', name: WORK_ORDER_NO, fieldCode: 'field_2' },
      ]),
    ).toBe('field_2');
  });

  it('file/db columns that are already chinese stay identity', () => {
    const fileCols = [MATERIAL_CODE, PICK_QTY_SUM];
    expect(remapPreviewColumnToken(MATERIAL_CODE, fileCols)).toBe(MATERIAL_CODE);
  });
});

describe('remapPreviewColumnTokens', () => {
  it('maps a mixed saved visible list onto current keys', () => {
    const columns = ['field_2', PICK_QTY_SUM];
    const labels = { field_2: WORK_ORDER_NO, [PICK_QTY_SUM]: PICK_QTY_SUM };
    expect(remapPreviewColumnTokens([WORK_ORDER_NO, PICK_QTY_SUM], columns, labels)).toEqual([
      'field_2',
      PICK_QTY_SUM,
    ]);
  });

  it('drops unmatched tokens instead of inventing keys', () => {
    expect(remapPreviewColumnTokens(['nope', 'field_2'], ['field_2'])).toEqual(['field_2']);
  });
});

describe('hydrateVisiblePreviewColumns', () => {
  const columns = ['field_2', PICK_QTY_SUM];
  const labels = { field_2: WORK_ORDER_NO, [PICK_QTY_SUM]: PICK_QTY_SUM };

  it('defaults to all columns when config is missing', () => {
    expect(hydrateVisiblePreviewColumns(undefined, columns, labels)).toEqual(columns);
    expect(hydrateVisiblePreviewColumns(null, columns, labels)).toEqual(columns);
  });

  it('keeps an explicit empty selection', () => {
    expect(hydrateVisiblePreviewColumns([], columns, labels)).toEqual([]);
  });

  it('remaps saved chinese tokens onto preview keys', () => {
    expect(hydrateVisiblePreviewColumns([WORK_ORDER_NO, PICK_QTY_SUM], columns, labels)).toEqual([
      'field_2',
      PICK_QTY_SUM,
    ]);
  });

  it('does not fall back to all when a saved list maps to nothing', () => {
    expect(hydrateVisiblePreviewColumns(['nope'], columns, labels)).toEqual([]);
  });

  it('keeps an unmatched missing field as identity then drops it from lists', () => {
    expect(remapPreviewColumnToken('not_a_column', columns, labels)).toBe('not_a_column');
    expect(remapPreviewColumnTokens(['not_a_column', 'field_2'], columns, labels)).toEqual([
      'field_2',
    ]);
  });
});

const PLAN_START = '\u8BA1\u5212\u5F00\u59CB\u65E5\u671F';
const ACCEPT_TIME = '\u9A8C\u6536\u65F6\u95F4';
const CREATED_AT = '\u521B\u5EFA\u65F6\u95F4';

describe('formula bracket display vs persist', () => {
  const cubeLabels = { field_9: PLAN_START };
  const fileLabels = { [ACCEPT_TIME]: ACCEPT_TIME };
  const dupLabels = { field_1: CREATED_AT, field_8: CREATED_AT };

  it('CASE-01 cube field_9 displays chinese and persists field_9', () => {
    expect(formulaBracketChip('field_9', cubeLabels)).toEqual({
      persistToken: '[field_9]',
      displayText: `[${PLAN_START}]`,
    });
    expect(displayFormulaBracketInner('field_9', cubeLabels)).toBe(PLAN_START);
    expect(persistFormulaBracketInner('field_9', cubeLabels)).toBe('field_9');
  });

  it('CASE-02 file chinese name stays chinese for display and persist', () => {
    expect(formulaBracketChip(ACCEPT_TIME, fileLabels)).toEqual({
      persistToken: `[${ACCEPT_TIME}]`,
      displayText: `[${ACCEPT_TIME}]`,
    });
  });

  it('CASE-03 historical MONTH([field_9]) reloads as chinese then persists field_9', () => {
    const saved = 'MONTH([field_9])';
    expect(rewriteFormulaBracketsForDisplay(saved, cubeLabels)).toBe(`MONTH([${PLAN_START}])`);
    expect(
      rewriteFormulaBracketsForPersist(
        rewriteFormulaBracketsForDisplay(saved, cubeLabels),
        cubeLabels,
      ),
    ).toBe(saved);
  });

  it('CASE-04 unique typed chinese label persists as preview key', () => {
    expect(rewriteFormulaBracketsForPersist(`MONTH([${PLAN_START}])`, cubeLabels)).toBe(
      'MONTH([field_9])',
    );
  });

  it('CASE-05 duplicate labels are not silently mapped to either key', () => {
    expect(persistFormulaBracketInner(CREATED_AT, dupLabels)).toBe(CREATED_AT);
    expect(rewriteFormulaBracketsForPersist(`YEAR([${CREATED_AT}])`, dupLabels)).toBe(
      `YEAR([${CREATED_AT}])`,
    );
    expect(formulaBracketChip('field_1', dupLabels).persistToken).toBe('[field_1]');
    expect(formulaBracketChip('field_8', dupLabels).persistToken).toBe('[field_8]');
  });
});

describe('normalizeOutputVisibleFieldsForSave', () => {
  const upstream = ['field_1', 'field_2'];

  it('drops a stale third column and keeps the saved order', () => {
    const once = normalizeOutputVisibleFieldsForSave(['field_1', 'field_2', 'field_3'], upstream);
    const twice = normalizeOutputVisibleFieldsForSave(['field_1', 'field_2', 'field_3'], upstream);
    assert.equal(once.status, 'kept');
    assert.deepEqual(once.columns, ['field_1', 'field_2']);
    assert.deepEqual(once, twice);
    assert.deepEqual(
      hydrateVisiblePreviewColumns(['field_1', 'field_2', 'field_3'], upstream),
      once.columns,
    );
  });

  it('keeps a valid partial selection', () => {
    const result = normalizeOutputVisibleFieldsForSave(
      ['field_1'],
      ['field_1', 'field_2', 'field_3'],
    );
    assert.equal(result.status, 'kept');
    assert.deepEqual(result.columns, ['field_1']);
    assert.deepEqual(
      hydrateVisiblePreviewColumns(['field_1'], ['field_1', 'field_2', 'field_3']),
      result.columns,
    );
  });

  it('keeps three columns when input and output both have three', () => {
    const columns = ['field_1', 'field_2', 'field_3'];
    const result = normalizeOutputVisibleFieldsForSave(columns, columns);
    assert.equal(result.status, 'kept');
    assert.deepEqual(result.columns, columns);
  });

  it('does not turn a total miss into every upstream column', () => {
    const result = normalizeOutputVisibleFieldsForSave(['field_3'], upstream);
    assert.equal(result.status, 'none_matched');
    assert.deepEqual(result.columns, []);
    assert.notDeepEqual(result.columns, upstream);
    assert.equal(result.columns.includes('field_3'), false);
  });

  it('leaves null and an explicit empty array distinct from none_matched', () => {
    assert.deepEqual(normalizeOutputVisibleFieldsForSave(null, upstream), {
      status: 'unchanged',
      columns: [],
    });
    assert.deepEqual(normalizeOutputVisibleFieldsForSave([], upstream), {
      status: 'explicit_empty',
      columns: [],
    });
  });
});

import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { buildInputSourcePreviewDisplay } from './previewSubtableJoin';

const entry = {
  columns: ['field_1', 'field_2', 'field_3', 'field_4'],
  rows: [{ field_1: 'a', field_2: 'b', field_3: 'c', field_4: 'd' }],
};

describe('buildInputSourcePreviewDisplay field selection', () => {
  it('???????????', () => {
    const display = buildInputSourcePreviewDisplay(entry, null);
    assert.deepEqual(display.columns, ['field_1', 'field_2', 'field_3', 'field_4']);
    assert.equal(display.rows.length, 1);
    assert.equal(display.rows[0]?.field_1, 'a');
    assert.equal(display.rows[0]?.field_4, 'd');
  });

  it('?????? 0 ? 0 ?', () => {
    const display = buildInputSourcePreviewDisplay(entry, []);
    assert.deepEqual(display.columns, []);
    assert.deepEqual(display.rows, []);
  });

  it('??????????', () => {
    const display = buildInputSourcePreviewDisplay(entry, ['field_2', 'field_4']);
    assert.deepEqual(display.columns, ['field_2', 'field_4']);
    assert.deepEqual(display.rows, [{ field_2: 'b', field_4: 'd' }]);
  });

  it('?????????????????', () => {
    const display = buildInputSourcePreviewDisplay(entry, ['missing_code']);
    assert.deepEqual(display.columns, ['field_1', 'field_2', 'field_3', 'field_4']);
    assert.equal(display.rows.length, 1);
  });
});

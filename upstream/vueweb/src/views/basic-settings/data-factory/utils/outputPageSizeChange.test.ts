import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { outputPagerAfterSizeChange } from './outputPageSizeChange';

function expect(actual: unknown) {
  return {
    toEqual(expected: unknown) {
      assert.deepEqual(actual, expected);
    },
  };
}

describe('outputPagerAfterSizeChange', () => {
  it('reloads page 1 when the size changes on page 2', () => {
    expect(outputPagerAfterSizeChange(2)).toEqual({ page: 1, reload: true });
  });

  it('reloads page 1 when the size changes on page 1', () => {
    expect(outputPagerAfterSizeChange(1)).toEqual({ page: 1, reload: true });
  });
});

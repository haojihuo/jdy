import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { canvasPointerStartsPan } from './canvasPointerStartsPan';

function expect(actual: unknown) {
  return {
    toBe(expected: unknown) {
      assert.equal(actual, expected);
    },
  };
}

function targetInside(...selectors: string[]) {
  return {
    closest(selector: string) {
      return selectors.includes(selector) ? {} : null;
    },
  };
}

describe('canvasPointerStartsPan', () => {
  it('does not start a pan from the zoom toolbar', () => {
    expect(canvasPointerStartsPan(targetInside('.canvas__tools'))).toBe(false);
  });

  it('starts a pan from a blank canvas target', () => {
    expect(canvasPointerStartsPan(targetInside())).toBe(true);
  });

  it('keeps nodes and edge lines excluded', () => {
    expect(canvasPointerStartsPan(targetInside('.node'))).toBe(false);
    expect(canvasPointerStartsPan(targetInside('.canvas__edge-line'))).toBe(false);
  });

  it('does not start a pan when the event target is missing', () => {
    expect(canvasPointerStartsPan(null)).toBe(false);
  });
});

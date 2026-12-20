import assert from 'node:assert/strict';
import { test } from 'vitest';
import {
  countSignificantDigits,
  exceedsNumberDigitLimit,
  fixNumberTextDecimals,
  roundNumberText,
  toStoredNumber,
} from './number-text';

test('counts significant digits ignoring sign, point, exponent and edge zeros', () => {
  for (const [input, expected] of [
    ['123456789012345', 15],
    ['-0.00123', 3],
    ['1000', 1],
    ['12.50', 3],
    ['1.5e10', 2],
    ['0', 0],
    ['abc', 0],
  ] as const) {
    assert.equal(countSignificantDigits(input), expected, input);
  }
  assert.equal(exceedsNumberDigitLimit('123456789012345'), false);
  assert.equal(exceedsNumberDigitLimit('1234567890123456'), true);
  assert.equal(exceedsNumberDigitLimit('0.1234567890123456'), true);
});

test('stored numbers round-trip exactly within 15 significant digits', () => {
  for (const text of ['123456789012345', '0.123456789012345', '-98765.4321', '0.6667']) {
    const stored = toStoredNumber(text);
    assert.equal(typeof stored, 'number');
    assert.equal(String(stored), text);
  }
  assert.equal(toStoredNumber('12.50'), 12.5);
  assert.equal(toStoredNumber(3), 3);
});

test('empty values become null; over-long or non-numeric text is kept as is', () => {
  for (const empty of ['', '  ', null, undefined, Number.NaN]) {
    assert.equal(toStoredNumber(empty), null);
  }
  assert.equal(toStoredNumber('1234567890123456'), '1234567890123456');
  assert.equal(toStoredNumber('abc'), 'abc');
  assert.equal(toStoredNumber('1e999999'), '1e999999');
});

test('rounds half away from zero on text, carrying across the point', () => {
  for (const [input, digits, expected] of [
    ['66.666666667', 2, '66.67'],
    ['1.005', 2, '1.01'],
    ['9.995', 2, '10'],
    ['-2.345', 2, '-2.35'],
    ['-0.004', 2, '0'],
    ['0.125', 0, '0'],
    ['0.5', 0, '1'],
    ['.996', 2, '1'],
    ['1.2', 2, '1.2'],
    ['1e-7', 2, '1e-7'],
  ] as const) {
    assert.equal(roundNumberText(input, digits), expected, `${input} @${digits}`);
  }
});

test('fixes display decimals by rounding then padding zeros', () => {
  assert.equal(fixNumberTextDecimals('66.666666667', 2), '66.67');
  assert.equal(fixNumberTextDecimals('13', 2), '13.00');
  assert.equal(fixNumberTextDecimals('9.995', 2), '10.00');
  assert.equal(fixNumberTextDecimals('3.7', 0), '4');
  assert.equal(fixNumberTextDecimals('abc', 2), 'abc');
});

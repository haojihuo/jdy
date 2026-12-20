import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isNumberText, normalizeNumberText, shiftNumberText } from './number-text';

test('accepts unlimited numeric text without rounding', () => {
  for (const text of [
    '99999999999999999999',
    '000123.4500',
    '-9007199254740991.1',
    '9'.repeat(10000),
    '.00001',
    '1e999999',
  ]) {
    assert.equal(isNumberText(text), true);
    assert.equal(JSON.parse(JSON.stringify({ value: text })).value, text);
  }
  for (const text of ['abc', '-', '.', '1.2.3']) assert.equal(isNumberText(text), false);
});

test('normalizes only insignificant zeros without losing large-number precision', () => {
  for (const [input, expected] of [
    ['000123.4500', '123.45'],
    ['0000.000', '0'],
    ['-000.000', '0'],
    ['+000123', '123'],
    ['0012300.00', '12300'],
    ['.001200', '0.0012'],
    ['00099999999999999999999.4500', '99999999999999999999.45'],
    ['9007199254740991.100', '9007199254740991.1'],
  ])
    assert.equal(normalizeNumberText(input), expected);
});

test('percent conversion uses decimal text and preserves long fractions', () => {
  assert.equal(shiftNumberText('99999999999999999999', -2), '999999999999999999.99');
  assert.equal(shiftNumberText('999999999999999999.99', 2), '99999999999999999999');
  assert.equal(shiftNumberText('0.07', 2), '7');
  assert.equal(shiftNumberText('-12.34567890123456789', -2), '-0.1234567890123456789');
  assert.equal(shiftNumberText('1e999999', -2), '1e999997');
});

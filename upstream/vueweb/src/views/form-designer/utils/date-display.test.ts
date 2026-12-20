import assert from 'node:assert/strict';
import { test } from 'node:test';
import { getDateTimeDefaultPlaceholder, resolveDateTimePlaceholder } from './date-display';

test('date-only formats use the date placeholder', () => {
  assert.equal(getDateTimeDefaultPlaceholder('YYYY-MM'), '请选择日期');
  assert.equal(getDateTimeDefaultPlaceholder('YYYY-MM-DD'), '请选择日期');
});

test('formats with time use the date-time placeholder', () => {
  assert.equal(getDateTimeDefaultPlaceholder('YYYY-MM-DD HH:mm'), '请选择日期时间');
  assert.equal(getDateTimeDefaultPlaceholder('YYYY-MM-DD HH:mm:ss'), '请选择日期时间');
});

test('a stored default placeholder follows the current format', () => {
  assert.equal(resolveDateTimePlaceholder('YYYY-MM-DD HH:mm', '请选择日期'), '请选择日期时间');
  assert.equal(resolveDateTimePlaceholder('YYYY-MM', '请选择日期时间'), '请选择日期');
});

test('a custom placeholder stays as written', () => {
  assert.equal(
    resolveDateTimePlaceholder('YYYY-MM-DD HH:mm:ss', '请选择到货时间'),
    '请选择到货时间',
  );
});

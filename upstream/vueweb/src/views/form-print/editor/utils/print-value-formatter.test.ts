import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { PrintFieldDef, PrintFormatContext } from './print-value-formatter';
import { formatPrintValue } from './print-value-formatter';

function makeNumberContext(specialSettings: Record<string, unknown>): PrintFormatContext {
  const def: PrintFieldDef = {
    code: 'tax_rate',
    type: 'number',
    label: '税率',
    specialSettings,
  };
  return { fieldMap: new Map([['tax_rate', def]]) };
}

test('formatPrintValue：百分比字段按存储比例显示', () => {
  const ctx = makeNumberContext({ numberFormat: 'percent' });
  assert.equal(formatPrintValue('tax_rate', 0.13, ctx).text, '13%');
});

test('formatPrintValue：百分比缩放去掉浮点噪声', () => {
  const ctx = makeNumberContext({ numberFormat: 'percent' });
  assert.equal(formatPrintValue('tax_rate', 0.07, ctx).text, '7%');
});

test('formatPrintValue：百分比精度作用在显示量上', () => {
  const ctx = makeNumberContext({
    numberFormat: 'percent',
    keepDecimalDigits: true,
    precision: 2,
  });
  assert.equal(formatPrintValue('tax_rate', 0.1344, ctx).text, '13.44%');
});

test('formatPrintValue：百分比后保留单位后缀', () => {
  const ctx = makeNumberContext({ numberFormat: 'percent', unit: '含税' });
  assert.equal(formatPrintValue('tax_rate', 0.13, ctx).text, '13% 含税');
});

test('formatPrintValue：普通数字字段不按百分比缩放', () => {
  const ctx = makeNumberContext({ numberFormat: 'number' });
  assert.equal(formatPrintValue('tax_rate', 0.13, ctx).text, '0.13');
});

test('formatPrintValue：普通数字可加千分位', () => {
  const ctx = makeNumberContext({ showThousandsSeparator: true });
  assert.equal(formatPrintValue('tax_rate', 33333322, ctx).text, '33,333,322');
});

test('formatPrintValue：百分比忽略千分位', () => {
  const ctx = makeNumberContext({ numberFormat: 'percent', showThousandsSeparator: true });
  assert.equal(formatPrintValue('tax_rate', 20, ctx).text, '2000%');
});

test('formatPrintValue：附件带网址时输出文件名', () => {
  const ctx: PrintFormatContext = { fieldMap: new Map() };
  const value = [{ name: 'qa-attachment.txt', url: 'https://files.example/qa-attachment.txt' }];
  const result = formatPrintValue('attach', value, ctx, 'attachment');
  assert.equal(result.text, 'qa-attachment.txt');
  assert.equal(result.isImage, false);
  assert.equal(result.imageUrl, undefined);
});

test('formatPrintValue：图片字段仍按图片地址渲染', () => {
  const ctx: PrintFormatContext = { fieldMap: new Map() };
  const value = [{ name: 'colors.png', url: 'https://files.example/colors.png' }];
  const result = formatPrintValue('photo', value, ctx, 'image_upload');
  assert.equal(result.isImage, true);
  assert.equal(result.imageUrl, 'https://files.example/colors.png');
});

test('formatPrintValue：多行文本换行标记为 HTML', () => {
  const ctx: PrintFormatContext = { fieldMap: new Map() };
  const result = formatPrintValue('note', 'QA明细A第一行\nQA明细A第二行', ctx, 'textarea');
  assert.equal(result.isHtml, true);
  assert.equal(result.text, 'QA明细A第一行<br>QA明细A第二行');
});

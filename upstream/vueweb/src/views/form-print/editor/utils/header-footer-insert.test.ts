import assert from 'node:assert/strict';
import test from 'node:test';
import { makeCell } from '../types';
import { headerFooterCellText, insertHeaderFooterField } from './header-footer-insert';

const pageNumber = { type: 'system', systemKey: 'page_number', label: '页码' } as const;
const totalPages = { type: 'system', systemKey: 'total_pages', label: '总页数' } as const;

test('页脚同格连续插入页码和总页数不会覆盖第一个字段', () => {
  const cell = makeCell();
  const first = insertHeaderFooterField(cell, pageNumber);
  cell.value = first.value;
  cell.binding = first.binding;

  const second = insertHeaderFooterField(cell, totalPages, {
    start: first.caret,
    end: first.caret,
  });
  assert.equal(second.value, '{{页码}}{{总页数}}');
  assert.equal(second.binding, null);
  assert.equal(second.caret, second.value.length);
});

test('无光标信息时追加，保留既有绑定文本和手写分隔符', () => {
  const cell = makeCell();
  cell.value = '{{页码}}';
  cell.binding = pageNumber;
  const withSeparator = insertHeaderFooterField(cell, totalPages);
  assert.equal(withSeparator.value, '{{页码}}{{总页数}}');

  cell.value = '{{页码}}/';
  cell.binding = null;
  assert.equal(insertHeaderFooterField(cell, totalPages).value, '{{页码}}/{{总页数}}');
});

test('在光标处插入并可替换选区，单字段仍保留精确绑定', () => {
  const cell = makeCell();
  const first = insertHeaderFooterField(cell, pageNumber);
  assert.deepEqual(first.binding, pageNumber);
  cell.value = '第/页';
  cell.binding = null;
  assert.equal(
    insertHeaderFooterField(cell, pageNumber, { start: 1, end: 1 }).value,
    '第{{页码}}/页',
  );
  assert.equal(
    insertHeaderFooterField(cell, totalPages, { start: 0, end: 2 }).value,
    '{{总页数}}页',
  );
  assert.equal(headerFooterCellText({ ...cell, binding: pageNumber }), '{{页码}}');
});

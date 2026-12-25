import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import {
  SUBFORM_PAGE_SIZE,
  clampSubformPage,
  resolveSubformPageCount,
  resolveSubformPageStart,
} from './subform';

test('resolveSubformPageCount keeps at least one page', () => {
  assert.equal(resolveSubformPageCount(0), 1);
  assert.equal(resolveSubformPageCount(SUBFORM_PAGE_SIZE), 1);
  assert.equal(resolveSubformPageCount(SUBFORM_PAGE_SIZE + 1), 2);
  assert.equal(resolveSubformPageCount(41), 3);
});

test('clampSubformPage pulls the page back after rows are removed', () => {
  assert.equal(clampSubformPage(3, SUBFORM_PAGE_SIZE * 2), 2);
  assert.equal(clampSubformPage(0, 50), 1);
  assert.equal(clampSubformPage(Number.NaN, 50), 1);
  assert.equal(clampSubformPage(2, 0), 1);
  assert.equal(clampSubformPage(2, 41), 2);
});

test('resolveSubformPageStart maps a page to the full row index', () => {
  assert.equal(resolveSubformPageStart(1, 41), 0);
  assert.equal(resolveSubformPageStart(3, 41), SUBFORM_PAGE_SIZE * 2);
  assert.equal(resolveSubformPageStart(5, 41), SUBFORM_PAGE_SIZE * 2);
});

test('runtime subform renders the current page and maps row actions to full row indexes', () => {
  const source = readFileSync(
    fileURLToPath(new URL('../runtime-container.vue', import.meta.url)),
    'utf8',
  );

  assert.match(source, /:data="pagedSubformRows"/);
  assert.match(source, /:index="subformRowIndexLabel"/);
  assert.match(source, /:row-index="subformPageStart \+ \$index"/);
  assert.match(source, /removeSubformRowAt\(subformPageStart \+ \$index\)/);
  assert.equal(source.match(/updateSubformCellValue\(\s*subformPageStart \+ \$index/g)?.length, 2);
  assert.doesNotMatch(source, /updateSubformCellValue\(\$index/);
  assert.match(source, /v-if="subformShowPagination"/);
});

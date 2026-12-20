import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  PIE_CATEGORY_OVERFLOW_HINT,
  pieCategoryCountForWidget,
  prunePieCategoryCounts,
  rememberPieCategoryCount,
  resolvePieSourceCategoryCount,
  showPieCategoryOverflowHint,
} from './pie-category-count';

const names = ['甲', '乙', '丙', '丁', '戊', '己', '庚', '辛', '壬', '癸', '马超'];

test('11 类显示合并提示，不超过 10 类或尚未成功查询时隐藏', () => {
  assert.equal(
    resolvePieSourceCategoryCount({
      isPie: true,
      pending: false,
      failed: false,
      labels: names,
    }),
    11,
  );
  assert.equal(showPieCategoryOverflowHint(11), true);
  assert.equal(showPieCategoryOverflowHint(10), false);
  assert.equal(showPieCategoryOverflowHint(0), false);
  assert.equal(showPieCategoryOverflowHint(null), false);
  assert.equal(showPieCategoryOverflowHint(undefined), false);
  assert.equal(PIE_CATEGORY_OVERFLOW_HINT, '饼图最多展示 10 个分类，超出部分合并为「其他」。');
});

test('加载中和失败不能当成成功查到 0 类', () => {
  assert.equal(
    resolvePieSourceCategoryCount({
      isPie: true,
      pending: true,
      failed: false,
      labels: names,
    }),
    null,
  );
  assert.equal(
    resolvePieSourceCategoryCount({
      isPie: true,
      pending: false,
      failed: true,
      labels: null,
    }),
    null,
  );
  assert.equal(showPieCategoryOverflowHint(null), false);
});

test('筛选后不超过 10 类隐藏，恢复 11 类再次显示，切换组件不串用', () => {
  let counts: Record<string, number | null> = {};
  counts = rememberPieCategoryCount(counts, { widgetId: 'pie-12', count: null });
  assert.equal(showPieCategoryOverflowHint(pieCategoryCountForWidget(counts, 'pie-12')), false);

  counts = rememberPieCategoryCount(counts, { widgetId: 'pie-12', count: 11 });
  assert.equal(showPieCategoryOverflowHint(pieCategoryCountForWidget(counts, 'pie-12')), true);

  counts = rememberPieCategoryCount(counts, { widgetId: 'pie-12', count: null });
  counts = rememberPieCategoryCount(counts, { widgetId: 'pie-12', count: 8 });
  assert.equal(showPieCategoryOverflowHint(pieCategoryCountForWidget(counts, 'pie-12')), false);

  counts = rememberPieCategoryCount(counts, { widgetId: 'pie-12', count: 11 });
  counts = rememberPieCategoryCount(counts, { widgetId: 'pie-9', count: 4 });
  assert.equal(showPieCategoryOverflowHint(pieCategoryCountForWidget(counts, 'pie-9')), false);
  assert.equal(pieCategoryCountForWidget(counts, 'pie-12'), 11);
  assert.equal(pieCategoryCountForWidget(counts, 'missing'), null);

  counts = prunePieCategoryCounts(counts, ['pie-9']);
  assert.equal(pieCategoryCountForWidget(counts, 'pie-12'), null);

  const reopened = pieCategoryCountForWidget({}, 'pie-12');
  assert.equal(reopened, null);
  assert.equal(showPieCategoryOverflowHint(reopened), false);
});

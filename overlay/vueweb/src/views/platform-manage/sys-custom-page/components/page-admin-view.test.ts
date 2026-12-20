/**
 * 平台后台 X5：自定义页面配置页的纯函数单测。
 * 跑法（vueweb 目录下）：npx tsx --test src/views/platform-manage/sys-custom-page/components/page-admin-view.test.ts
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { accessChanges, describeAccess, parseCompanyIds, reasonError, workerRisk } from './page-admin-view';

test('名单解析：多种分隔符、去重排序、挑出非法', () => {
  assert.deepEqual(parseCompanyIds('3, 1，2、3\n 9;x -4 0 07'), { ids: [1, 2, 3, 9], invalid: ['x', '-4', '0', '07'] });
  assert.deepEqual(parseCompanyIds(''), { ids: [], invalid: [] });
  assert.equal(parseCompanyIds('1 2 3 4', 2).ids.length, 2);
});

test('改前改后对比', () => {
  assert.deepEqual(accessChanges({ mode: 'list', company_ids: [1, 2] }, { mode: 'list', ids: [1, 2] }), []);
  assert.deepEqual(accessChanges({ mode: 'list', company_ids: [1, 2] }, { mode: 'plan', ids: [2, 5] }), [
    '开放方式：只按名单 → 按套餐 + 名单',
    '名单新增：5',
    '名单移除：1',
  ]);
});

test('描述与后台进程风险', () => {
  assert.equal(describeAccess('all', []), '全部企业');
  assert.equal(describeAccess('list', []), '名单为空，谁都不能用');
  assert.ok(workerRisk({ env_default: { mode: 'list', company_ids: [] } }, { mode: 'all', ids: [] }));
  assert.ok(!workerRisk({ env_default: { mode: 'list', company_ids: [1] } }, { mode: 'all', ids: [] }));
  assert.ok(!workerRisk({ env_default: { mode: 'list', company_ids: [] } }, { mode: 'list', ids: [] }));
});

test('L2 原因长度', () => {
  assert.notEqual(reasonError(' a '), '');
  assert.equal(reasonError('开放试点'), '');
  assert.notEqual(reasonError('字'.repeat(201)), '');
});

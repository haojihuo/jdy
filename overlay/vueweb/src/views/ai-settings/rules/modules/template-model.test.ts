import assert from 'node:assert/strict';
import test from 'node:test';
import type { AiRuleTemplateItem } from '@/service/api/ai-rules';
import { ALL_GROUP, filterTemplates, remainingSlots, selectable, templateTabs, toggleAll, toggleCode } from './template-model';

const item = (code: string, group: string, title: string, added = false): AiRuleTemplateItem => ({
  code, group, title, content: `${title}的说明`, type: 'other', params: {}, enforced: true, added,
});
const items = [item('a', 'field', '必须有负责人'), item('b', 'field', '金额用数字框', true), item('c', 'flow', '大额要两级审批')];
const view = { groups: [{ key: 'field', label: '字段' }, { key: 'flow', label: '流程' }, { key: 'x', label: '空类' }], items };

test('分类带条数，没有模板的分类不出现', () => {
  assert.deepEqual(templateTabs(view).map((t) => [t.key, t.count]), [[ALL_GROUP, 3], ['field', 2], ['flow', 1]]);
});

test('分类和搜索一起生效，多个词都要对上', () => {
  assert.deepEqual(filterTemplates(items, 'field', '').map((t) => t.code), ['a', 'b']);
  assert.deepEqual(filterTemplates(items, ALL_GROUP, '审批 大额').map((t) => t.code), ['c']);
  assert.deepEqual(filterTemplates(items, 'field', '审批'), []);
});

test('全选跳过已添加的，不影响别的分类', () => {
  const codes = selectable(filterTemplates(items, 'field', ''));
  assert.deepEqual(codes, ['a']);
  const picked = toggleAll(new Set(['c']), codes, true);
  assert.deepEqual([...picked].sort(), ['a', 'c']);
  assert.deepEqual([...toggleAll(picked, codes, false)], ['c']);
});

test('单个勾选来回切，不改原来的集合', () => {
  const before = new Set(['a']);
  assert.deepEqual([...toggleCode(before, 'a')], []);
  assert.deepEqual([...before], ['a']);
});

test('剩余名额：企业上限和单次上限取小的', () => {
  assert.equal(remainingSlots(100, 98), 2);
  assert.equal(remainingSlots(300, 10), 100);
  assert.equal(remainingSlots(100, 120), 0);
});

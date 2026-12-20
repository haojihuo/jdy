import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { GuideRef } from '@/service/api/ai-guide';
import {
  buildSummary,
  buildWarning,
  diffPayloads,
  emptyPayload,
  formatTime,
  groupRefs,
  imageFileError,
  isSafePath,
  linesToList,
  normalizeEval,
  normalizePayload,
  pointMeta,
  supportMeta,
  validatePayload,
  wordsToList,
} from './guide-view';

const ref = (id: string, module: string): GuideRef => ({
  id, entry_id: 1, title: id, module, support: 'yes', audience: 'tenant', confidence: 'high', sources: [], updated_at: null,
}); // prettier-ignore

test('结论标签：颜色对应，认不出的一律按不确定', () => {
  assert.deepEqual(supportMeta('yes'), { key: 'yes', label: '支持', type: 'success' });
  assert.equal(supportMeta('partial').type, 'warning');
  assert.equal(supportMeta('no').type, 'danger');
  for (const v of ['unknown', '', null, undefined, 'toString', 'YES'])
    assert.equal(supportMeta(v).label, '不确定');
});

test('来源按模块归类，编号与正文角标一致', () => {
  const groups = groupRefs([ref('a.1', '表单'), ref('b.1', '审批'), ref('a.2', '表单'), ref('c.1', '')]);
  assert.deepEqual(
    groups.map((g) => [g.module, g.items.map((i) => i.no)]),
    [['表单', [1, 3]], ['审批', [2]], ['其他', [4]]],
  ); // prettier-ignore
});

test('站内地址只放行以 / 开头的普通路径', () => {
  for (const p of ['/home', '/cube?x=1&y=2', '/partner-center/site-kit']) assert.ok(isSafePath(p), p);
  for (const p of ['//evil.com', 'https://evil.com', 'javascript:alert(1)', '/a/../b', '/\\evil.com', '/a#b', '', null])
    assert.ok(!isSafePath(p), String(p));
});

test('保存前检查与后端规则一致', () => {
  const base = { ...emptyPayload(), title: 'T', summary: 'S', questions: ['Q'] };
  assert.deepEqual(validatePayload(base), []);
  assert.equal(validatePayload(emptyPayload()).length, 3);
  assert.equal(validatePayload({ ...base, support: 'partial', can: ['x'] }).length, 2);
  assert.equal(validatePayload({ ...base, support: 'no', cannot: ['x'], alternatives: ['y'] }).length, 0);
  assert.match(validatePayload({ ...base, nav: [{ label: 'A', path: 'http://x' }] })[0], /站内入口/);
});

test('文本框与列表互转', () => {
  assert.deepEqual(linesToList(' 一 \r\n\n二，三'), ['一', '二，三']);
  assert.deepEqual(wordsToList('导入、Excel，导入\n批量'), ['导入', 'Excel', '批量']);
});

test('规整：补齐缺的字段，不改原对象', () => {
  const raw = { title: 'T', can: null as unknown as string[], roles: ['admin'] };
  const p = normalizePayload(raw);
  assert.deepEqual(p.can, []);
  assert.deepEqual(p.images, []);
  p.roles.push('member');
  assert.deepEqual(raw.roles, ['admin']);
  assert.deepEqual(normalizePayload(null), emptyPayload());
});

test('版本对比：只列不同的字段，逐行标出差别', () => {
  const mine = { ...emptyPayload(), title: 'T', can: ['a', 'b'], plans: ['pro'] };
  const code = { ...emptyPayload(), title: 'T', can: ['a', 'c'], support: 'no' as const, plans: ['pro'] };
  const d = diffPayloads(mine, code);
  assert.deepEqual(d.map((x) => x.label), ['支持程度', '能做什么']); // prettier-ignore
  assert.deepEqual(d[1].mine, [{ text: 'a', only: false }, { text: 'b', only: true }]); // prettier-ignore
  assert.deepEqual(d[1].code[1], { text: 'c', only: true });
  assert.deepEqual(diffPayloads(mine, { ...mine }), []);
});

test('图片：格式与 800KB 上限', () => {
  assert.equal(imageFileError({ type: 'image/png', size: 800 * 1024 }), null);
  assert.match(imageFileError({ type: 'image/png', size: 800 * 1024 + 1 }) ?? '', /800 KB/);
  assert.match(imageFileError({ type: 'image/gif', size: 1 }) ?? '', /只支持/);
  assert.equal(imageFileError({ type: 'video/mp4', size: 3 * 1024 * 1024 }), null);
  assert.match(imageFileError({ type: 'video/mp4', size: 5 * 1024 * 1024 }) ?? '', /4 MB/);
});

test('由几项功能拼出来的做法写「可以搭」，不写「支持」', () => {
  assert.equal(pointMeta({ support: 'yes', basis: 'combined' }).label, '可以搭');
  assert.equal(pointMeta({ support: 'yes' }).label, '支持');
  assert.equal(pointMeta({ support: 'partial', basis: 'combined' }).label, '部分支持');
});

test('重建结果的说法', () => {
  assert.equal(buildSummary({ added: 2, updated: 0, conflicts: 1 }), '新增 2 条，1 条需要你选版本');
  assert.equal(buildSummary({ unchanged: 300 }), '没有变化（共 300 条）');
  assert.equal(buildWarning({ semantic: true, embed_missing: 0 }), '');
  assert.match(buildWarning({ semantic: true, embed_missing: 3 }), /3 条/);
  assert.match(buildWarning({ semantic: false }), /按意思查找暂时不可用/);
});

test('评测：有逐题结果时分数和题型从逐题数出来', () => {
  const v = normalizeEval({
    id: 1,
    created_at: null,
    summary: { total: 99, passed: 99 },
    results: [
      { id: 'q1', type: '支持', question: 'A', pass: true },
      { id: 'q2', type: '支持', question: 'B', pass: false, expected: 'no', actual: 'yes', reason: ['结论错', '缺步骤'] },
      { id: 'q3', type: '追问', question: 'C', pass: true },
    ],
  });
  assert.deepEqual([v.total, v.passed, v.score], [3, 2, 66.7]);
  assert.deepEqual(v.types, [
    { name: '支持', total: 2, passed: 1 },
    { name: '追问', total: 1, passed: 1 },
  ]);
  assert.deepEqual(v.wrong, [
    { id: 'q2', type: '支持', question: 'B', expected: '不支持', actual: '支持', reason: '结论错；缺步骤' },
  ]);
});

test('评测：只有汇总时用汇总；空报告不报错', () => {
  const v = normalizeEval({
    id: 1, created_at: null, results: [],
    summary: { total: 10, passed: 9, by_type: { 支持: { total: 10, passed: 9 } } },
  }); // prettier-ignore
  assert.equal(v.score, 90);
  assert.deepEqual(v.types, [{ name: '支持', total: 10, passed: 9 }]);
  assert.equal(normalizeEval({ id: 1, created_at: null, summary: null, results: null }).score, 0);
});

test('时间', () => {
  assert.equal(formatTime(null), '—');
  assert.equal(formatTime('乱写'), '—');
  assert.match(formatTime('2026-12-12T03:04:05+00:00'), /^2026-12-1\d \d\d:04$/);
});

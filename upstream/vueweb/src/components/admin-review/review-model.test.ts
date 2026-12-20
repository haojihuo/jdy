import assert from 'node:assert/strict';
import test from 'node:test';
import { createReviewClient } from './review-client';
import {
  collapseSame,
  diffKind,
  diffStats,
  lineDiff,
  listDiff,
  normalizeChange,
  normalizeList,
  normalizeStatus,
  requesterLabel,
  reviewActions,
  reviewErrorCode,
  reviewErrorMessage,
  toText,
} from './review-model';

const pendingMine = {
  id: 3,
  status: 'pending',
  title: '提示词「澄清」设为生效：库版本 v3',
  requested_by: 900,
  requested_by_name: '张三',
  requested_by_me: true,
  diff: [{ key: 'system_prompt', label: '系统提示词', kind: 'text', before: 'a\nb', after: 'a\nc' }],
};

test('状态统一小写，兼容 CR 的大写与别名', () => {
  assert.equal(normalizeStatus('PENDING'), 'pending');
  assert.equal(normalizeStatus('APPROVED'), 'approved');
  assert.equal(normalizeStatus('REJECTED'), 'rejected');
  assert.equal(normalizeStatus('withdrawn'), 'withdrawn');
  assert.equal(normalizeStatus('cancelled'), 'withdrawn');
  assert.equal(normalizeStatus(undefined), 'pending');
});

test('不能复核自己的：自己提交的只有撤回，别人的只有通过 / 拒绝，后端给的 actions 不能放宽', () => {
  const mine = normalizeChange(pendingMine);
  assert.deepEqual(mine.actions, { approve: false, reject: false, withdraw: true });
  const others = normalizeChange({ ...pendingMine, requested_by_me: false });
  assert.deepEqual(others.actions, { approve: true, reject: true, withdraw: false });
  // 后端说可以复核自己的 → 前端仍然不给
  assert.deepEqual(reviewActions({ status: 'pending', requested_by_me: true, actions: { approve: true, reject: true, withdraw: true } }), {
    approve: false,
    reject: false,
    withdraw: true,
  });
  // 后端说单子已不可复核（如过期）→ 收紧
  assert.equal(normalizeChange({ ...pendingMine, requested_by_me: false, actions: { approve: false } }).actions.approve, false);
  // 处理过的单子什么都不能做
  assert.deepEqual(normalizeChange({ ...pendingMine, status: 'APPROVED' }).actions, { approve: false, reject: false, withdraw: false });
  assert.equal(requesterLabel(mine), '我');
  assert.equal(requesterLabel(others), '张三');
  assert.equal(requesterLabel(normalizeChange({ requested_by: 7 })), '用户 #7');
});

test('缺省字段补齐、列表两种形状都认', () => {
  const c = normalizeChange({ id: '9', status: 'pending', created_at: '2026-12-08T10:00:00+08:00' });
  assert.equal(c.title, '变更单 #9');
  assert.equal(c.requested_at, '2026-12-08T10:00:00+08:00');
  assert.deepEqual(c.diff, []);
  const l1 = normalizeList({ items: [pendingMine], pending_count: 4 });
  assert.equal(l1.pending_count, 4);
  const l2 = normalizeList([pendingMine, { ...pendingMine, id: 4, status: 'REJECTED' }]);
  assert.equal(l2.items.length, 2);
  assert.equal(l2.pending_count, 1);
  assert.deepEqual(normalizeList(null), { items: [], pending_count: 0 });
});

test('按行 diff：剥公共头尾 + LCS，未变段折叠', () => {
  const lines = lineDiff('a\nb\nc\nd', 'a\nB\nc\nd\ne');
  assert.deepEqual(lines, [
    { type: 'same', text: 'a' },
    { type: 'del', text: 'b' },
    { type: 'add', text: 'B' },
    { type: 'same', text: 'c' },
    { type: 'same', text: 'd' },
    { type: 'add', text: 'e' },
  ]);
  assert.deepEqual(diffStats(lines), { added: 2, removed: 1 });
  assert.deepEqual(lineDiff('', 'x'), [{ type: 'add', text: 'x' }]);
  assert.deepEqual(lineDiff('same', 'same'), [{ type: 'same', text: 'same' }]);

  const long = Array.from({ length: 30 }, (_, i) => `L${i}`);
  const changed = [...long];
  changed[15] = 'CHANGED';
  const collapsed = collapseSame(lineDiff(long.join('\n'), changed.join('\n')), 2);
  assert.deepEqual(collapsed[0], { type: 'skip', count: 13 });
  assert.equal(collapsed.filter(l => l.type !== 'skip').length, 6); // 2 + del + add + 2
  assert.deepEqual(collapsed[collapsed.length - 1], { type: 'skip', count: 12 });
});

test('超大文本退化为整段删 + 整段加，不卡死', () => {
  const a = Array.from({ length: 3000 }, (_, i) => `a${i}`).join('\n');
  const b = Array.from({ length: 3000 }, (_, i) => `b${i}`).join('\n');
  const lines = lineDiff(a, b);
  assert.equal(lines.length, 6000);
  assert.equal(lines[0].type, 'del');
  assert.equal(lines[5999].type, 'add');
});

test('diff 类型推断与 JSON / 列表展示', () => {
  assert.equal(diffKind({ key: 'k', label: 'k', before: 1, after: 2 }), 'value');
  assert.equal(diffKind({ key: 'k', label: 'k', before: null, after: 'x\ny' }), 'text');
  assert.equal(diffKind({ key: 'k', label: 'k', before: null, after: { a: 1 } }), 'json');
  assert.equal(diffKind({ key: 'k', label: 'k', before: [1], after: [1, 2] }), 'list');
  assert.equal(diffKind({ key: 'k', label: 'k', kind: 'text', before: 1, after: 2 }), 'text');
  assert.equal(toText({ a: 1 }, 'json'), '{\n  "a": 1\n}');
  assert.equal(toText('{"a":1}', 'json'), '{\n  "a": 1\n}');
  assert.deepEqual(listDiff([12, 15], [15, 20]), { added: ['20'], removed: ['12'], kept: ['15'] });
});

test('错误体 {code, message} 直接给人看', () => {
  const e = { response: { data: { code: 'TWO_PERSON_REQUIRED', message: '不能复核自己提交的申请' } } };
  assert.equal(reviewErrorMessage(e), '不能复核自己提交的申请');
  assert.equal(reviewErrorCode(e), 'TWO_PERSON_REQUIRED');
  assert.equal(reviewErrorMessage({}, '兜底'), '兜底');
  assert.equal(reviewErrorCode(new Error('x')), null);
});

test('客户端：同形接口的路径与请求体', async () => {
  const calls: Array<[string, string, unknown]> = [];
  const api = createReviewClient('/api/v1/ai-generator/platform-content/prompts/', async (method, url, body) => {
    calls.push([method, url, body]);
    if (method === 'get') return { items: [pendingMine, { ...pendingMine, id: 4, subject: { type: 'ai_prompt', id: 'fields' } }], pending_count: 2 };
    return { ...pendingMine, status: url.endsWith('approve') ? 'approved' : url.endsWith('reject') ? 'rejected' : 'withdrawn' };
  });
  assert.equal(api.base, '/api/v1/ai-generator/platform-content/prompts');

  const list = await api.list('pending', 20, 'clarify');
  assert.deepEqual(calls[0], ['get', '/api/v1/ai-generator/platform-content/prompts/changes?status=pending&limit=20&subject_id=clarify', undefined]);
  assert.deepEqual(list.items.map(i => i.id), [3]); // 后端没筛时前端按 subject 再筛
  assert.equal((await api.approve(3, '好')).status, 'approved');
  assert.deepEqual(calls[1], ['post', '/api/v1/ai-generator/platform-content/prompts/changes/3/approve', { note: '好' }]);
  assert.equal((await api.reject(3, '说明不够')).status, 'rejected');
  assert.deepEqual(calls[2], ['post', '/api/v1/ai-generator/platform-content/prompts/changes/3/reject', { reason: '说明不够' }]);
  assert.equal((await api.withdraw(3)).status, 'withdrawn');
  assert.deepEqual(calls[3], ['post', '/api/v1/ai-generator/platform-content/prompts/changes/3/withdraw', {}]);
  await api.approve(3);
  assert.deepEqual(calls[4][2], {});
});

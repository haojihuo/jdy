import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  CONFIRM_TEXT,
  beijingTime,
  closedNote,
  confirmTextMatches,
  contentText,
  isOutcomeUnknown,
  isStateChanged,
  keepText,
  normalizeImpact,
  pickByState,
  shutKindOf,
  visibleRows,
} from './system-close-model.ts';

const http = (status: number, code = '') => ({ response: { status, data: { code } } });

test('确认文字：首尾空格和中英文逗号不计较，其余必须一样', () => {
  for (const text of [CONFIRM_TEXT, ` \u3000${CONFIRM_TEXT}\n`, CONFIRM_TEXT.replace('，', ',')]) {
    assert.equal(confirmTextMatches(text), true);
  }
  for (const text of ['', '我已确认删除', `${CONFIRM_TEXT}。`, CONFIRM_TEXT.replace('，', ' '), CONFIRM_TEXT.replace('，', '， ')]) {
    assert.equal(confirmTextMatches(text), false);
  }
});

test('影响清单：没查到是 null 不是 0，0 条的不列', () => {
  const data = normalizeImpact({
    summary: null,
    can_destroy: 1,
    auto: [
      { key: 'a', label: '甲', count: 0, items: [], unknown: false },
      { key: 'b', label: '乙', count: 0, items: [], unknown: true },
    ],
    yours: [{ key: 'c', label: '丙', count: 3, items: ['一'] }],
  });
  assert.equal(data.canDestroy, false);
  assert.deepEqual(visibleRows(data.auto).map((r) => [r.key, r.count]), [['b', null]]);
  assert.equal(data.yours[0]?.count, 3);
  assert.match(contentText(data.summary), /暂时查不到/);
  assert.throws(() => normalizeImpact({ summary: null }));
  assert.throws(() => normalizeImpact('x'));
});

test('内容数量和保留月数用后端给的', () => {
  const summary = { closed: true, columnCount: 2, formCount: null, recordCount: 1234, keepMonths: 9 };
  assert.equal(contentText(summary), '2 个栏目，表单数量暂时查不到，1,234 条数据');
  assert.match(keepText(summary), /9 个月/);
  assert.doesNotMatch(keepText(null), /\d/);
});

test('错误只按代码认，断网和 502 不说成失败', () => {
  assert.equal(shutKindOf(http(409, 'SYSTEM_CLOSED')), 'closed');
  assert.equal(shutKindOf(http(409, 'SYSTEM_DELETED')), 'deleted');
  assert.equal(shutKindOf(http(409, 'OTHER')), null);
  assert.equal(isOutcomeUnknown(new Error('Network Error')), true);
  assert.equal(isOutcomeUnknown(http(502, 'SYSTEM_CLOSE_UNKNOWN')), true);
  assert.equal(isOutcomeUnknown(http(422, 'SYSTEM_CONFIRM_TEXT')), false);
  assert.equal(isStateChanged(http(409, 'SYSTEM_NOT_CLOSED')), true);
  assert.equal(isStateChanged(http(403, 'SUPER_ADMIN_ONLY')), false);
});

test('按状态挑、时间换成北京时间', () => {
  const rows = [{ id: 1 }, { id: 2, closedAt: '2026-12-24T01:20:00Z' }];
  assert.deepEqual(pickByState(rows, 'active').map((r) => r.id), [1]);
  assert.deepEqual(pickByState(rows, 'closed').map((r) => r.id), [2]);
  assert.equal(pickByState(rows, 'all').length, 2);
  assert.equal(beijingTime('2026-12-23T18:00:00.000000Z'), '2026-12-24 02:00');
  assert.equal(beijingTime('乱写'), '');
  assert.equal(closedNote({ closedAt: '2026-12-24T01:20:00Z' }), '2026-12-24 09:20 关闭');
});

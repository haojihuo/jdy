import assert from 'node:assert/strict';
import { test } from 'node:test';
import { approveOutcome, suggestionOutcome } from './approve-outcome';

test('执行成功', () => assert.deepEqual(approveOutcome({ status: 'EXECUTED' }), { type: 'success', text: '已批准并执行' }));
test('没有 status 的旧接口按成功', () => assert.equal(approveOutcome(null).type, 'success'));
test('执行失败写清原因，不带状态代码', () => {
  const r = approveOutcome({ status: 'FAILED', result: { error: '这个伙伴身份已经不在合作中（EXITED），没有执行' } });
  assert.equal(r.type, 'error');
  assert.equal(r.text, '已批准，但没有执行成功：这个伙伴身份已经不在合作中，没有执行');
});
test('程序报错不外露', () => {
  for (const error of ['SQLSTATE[HY000] 连不上', 'Undefined index', '']) {
    assert.match(approveOutcome({ status: 'FAILED', result: { error } }).text, /请联系技术人员/);
  }
});
test('还差一位审核人不能说成功', () => assert.equal(approveOutcome({ status: 'PENDING' }).type, 'warning'));
test('处罚建议：第一个人确认不等于执行', () => {
  assert.equal(suggestionOutcome({ status: 'CONFIRMED' }, 'confirm').type, 'warning');
  assert.equal(suggestionOutcome({ status: 'EXECUTED' }, 'confirm').text, '已执行');
  assert.equal(suggestionOutcome({ status: 'DISMISSED' }, 'dismiss').text, '已忽略');
});

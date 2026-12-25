import assert from 'node:assert/strict';
import test from 'node:test';
import { advanceLoaded, keepLoaded, pickBaseValues, pickChangedPayload } from './changed-payload';
import { describeActionFailure, describeSaveFailure } from './save-failure';

const p = (root: Record<string, unknown>, sub: Record<string, Array<Record<string, unknown>>> = {}) => ({
  root_values: root,
  subform_values: sub,
});

test('只留改过的；没改返回 null', () => {
  assert.deepEqual(pickChangedPayload(p({ a: '1', b: '2' }), p({ a: '1', b: '3' })), p({ b: '3' }));
  assert.equal(pickChangedPayload(p({ a: '1' }), p({ a: '1' })), null);
});
test('清空算改；本来就空、控件补成空串或空数组不算', () => {
  assert.deepEqual(pickChangedPayload(p({ a: '1' }), p({ a: '' })), p({ a: '' }));
  assert.deepEqual(pickChangedPayload(p({ a: [1] }), p({ a: [] })), p({ a: [] }));
  assert.equal(pickChangedPayload(p({ a: null, c: null }), p({ a: '', b: null, c: [] })), null);
});
test('0 和 false 不当成空', () => {
  assert.deepEqual(pickChangedPayload(p({ a: null, b: null }), p({ a: 0, b: false })), p({ a: 0, b: false }));
});
test('对象不看键的顺序，日期和它的文字算一样', () => {
  const d = new Date('2026-12-23T00:00:00Z');
  assert.equal(pickChangedPayload(p({ a: { x: 1, y: 2 }, d: d.toJSON() }), p({ a: { y: 2, x: 1 }, d })), null);
});
test('明细改一格、加行、换顺序都发整张；没改不发', () => {
  const rows = [{ x: '1' }, { x: '2' }];
  assert.deepEqual(pickChangedPayload(p({}, { s: rows, t: rows }), p({}, { s: rows, t: [{ x: '1' }, { x: '9' }] })), p({}, { t: [{ x: '1' }, { x: '9' }] }));
  assert.deepEqual(pickChangedPayload(p({}, { s: rows }), p({}, { s: [...rows, { x: '' }] })), p({}, { s: [...rows, { x: '' }] }));
  assert.notEqual(pickChangedPayload(p({}, { s: rows }), p({}, { s: [rows[1], rows[0]] })), null);
  assert.equal(pickChangedPayload(p({}, { s: rows }), p({}, { s: rows })), null);
});
test('没有载入时的样子就照旧全发', () => {
  assert.deepEqual(pickChangedPayload(null, p({ a: '1' })), p({ a: '1' }));
});

test('改之前的值：只带改过的字段，原样；接口没给的带 null', () => {
  const loaded = keepLoaded({ a: '1', b: [1], hidden: 'x' }, { s: [{ k: 1 }] });
  assert.deepEqual(pickBaseValues(loaded, p({ b: [2], c: 'n' }, { s: [] })), {
    base_values: { b: [1], c: null },
    base_subform_values: { s: [{ k: 1 }] },
  });
});
test('记下的值是副本，填表改了数组不受影响', () => {
  const list = [1];
  const loaded = keepLoaded({ a: list }, undefined);
  list.push(2);
  assert.deepEqual(loaded, p({ a: [1] }));
});
test('存成功后只更新发出去的字段；别人改的、隐藏的不顶上', () => {
  const loaded = keepLoaded({ a: '旧', b: '旧' }, {});
  const saved = p({ a: '整理过', b: '别人的', hidden: 'x' });
  assert.deepEqual(advanceLoaded(loaded, p({ a: '新' }), saved), p({ a: '整理过', b: '旧' }));
  assert.deepEqual(advanceLoaded(loaded, p({ a: '新' }), null), p({ a: '新', b: '旧' }));
});
const http = (status: number, message: string, code?: string) => ({ response: { status, data: { code, message } } });
test('保存没成怎么说', () => {
  const conflict = describeSaveFailure(http(409, '「意见」已被别人改过，没有保存', 'INSTANCE_FIELD_CONFLICT'), true);
  assert.equal(conflict?.text, '「意见」已被别人改过，没有保存。请先记下您填的内容，再重新打开。');
  assert.match(describeSaveFailure(http(502, '超时', 'APPROVAL_SYNC_FAILED'), true)?.text ?? '', /^内容已保存，审批没有办成，请再点一次/);
  assert.equal(describeSaveFailure(http(422, '必填'), true), null);
});
test('审批没成怎么说', () => {
  assert.equal(describeActionFailure(http(422, 'task is not pending'), true)?.gone, true);
  assert.equal(describeActionFailure(http(422, '请等前一位'), true)?.text, '内容已保存，审批没有办成。原因：请等前一位');
  assert.match(describeActionFailure(http(500, 'approval runtime operation failed'), true)?.text ?? '', /请再点一次。原因：审批服务暂时出错$/);
  assert.match(describeActionFailure(new Error('Network Error'), true)?.text ?? '', /网络没有连上$/);
  assert.match(describeActionFailure(new Error('签名上传失败'), true)?.text ?? '', /原因：签名上传失败$/);
  assert.equal(describeActionFailure(http(500, 'x'), false), null);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { etaOf, percentOf, toHolder, toPlanned, totalOf, toReport } from './map';

const planned = { forms: 12, flows: 3, seconds: { slow: 1200, normal: 600, fast: 300 } };

test('后台只排了前 8 张时，总数、时间、进度都按清单算', () => {
  assert.equal(totalOf(planned, 'form', 8), 12);
  assert.equal(totalOf(planned, 'form', 14), 14);
  assert.equal(totalOf(null, 'form', 8), 8);
  assert.equal(etaOf(planned, 'normal', { kind: 'form', index: 1, total: 8, eta: 200 }), 600);
  assert.equal(etaOf(planned, 'normal', { kind: 'form', index: 7, total: 8, eta: 20 }), 360);
  assert.equal(etaOf(null, 'normal', { kind: 'form', index: 1, total: 8, eta: 200 }), 200);
  assert.equal(etaOf(planned, 'normal', { kind: 'flow', index: 3, total: 3, eta: 12 }), 12);
  assert.equal(percentOf(planned, { kind: 'form', index: 3, done: 99, steps: 100 }), 20);
  assert.equal(percentOf(planned, { kind: 'flow', index: 3, done: 99, steps: 100 }), 99);
  assert.equal(percentOf(null, { kind: 'form', index: 1, done: 1, steps: 4 }), 25);
});

test('别人占着时，后台说能接手的才给「直接接手」', () => {
  const view = (me: boolean, can = false) => ({ lease: { holder_name: '李主任', is_me: me, expires_in: 20, can_takeover: can } }) as any;
  assert.equal(toHolder(view(false))?.canTake, false);
  assert.equal(toHolder(view(false, true))?.canTake, true);
  assert.equal(toHolder(view(true))?.canTake, true);
  assert.equal(toHolder({ lease: null } as any), null);
});

test('点数不够只搭前几张：合计只算这几张和它们的审批流', () => {
  const list = { forms: [{ key: 'a' }, { key: 'b' }, { key: 'c' }, { key: 'd' }], flows: [{ form: 'b' }, { form: 'd' }], seconds: { normal: 80 } } as any;
  assert.deepEqual(toPlanned(list), { forms: 4, flows: 2, seconds: { normal: 80 } });
  assert.deepEqual(toPlanned(list, 2), { forms: 2, flows: 1, seconds: { normal: 40 } });
  assert.deepEqual(toPlanned({ ...list, max_forms: 1 }), { forms: 1, flows: 0, seconds: { normal: 20 } });
  assert.deepEqual(toPlanned({ forms: [], flows: [{ form: 'b' }], seconds: { normal: 9 } } as any), { forms: 0, flows: 1, seconds: { normal: 9 } });
  assert.equal(toPlanned(null), null);
});

test('撤回一张表单以后，它的审批流不算没搭成；别的原因照样说', () => {
  const todo = (id: string, name: string, kind: string, status: string, reason: string) => ({ batch_id: id, name, kind, column_id: null, status, reason });
  const sum = (status: string) => ({ built: [], checks: [], todo: [todo('1', '维修申请', 'form', status, status === 'retracted' ? '已撤回' : '保存没成功'), todo('2', '维修申请 · 审批流', 'approval', 'blocked', '它要用到的「维修申请」没有做成，先放着')] }) as any;
  assert.deepEqual(toReport(sum('retracted')).issues, []);
  assert.equal(toReport(sum('parked')).issues.length, 2);
});

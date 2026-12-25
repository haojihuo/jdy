import assert from 'node:assert/strict';
import { test } from 'node:test';
import { dualFilter, partnerActionName, settle } from './todo-sources';

const g = (...n: string[]) => new Set(n.map((x) => `platform-manage_market-${x}`));

test('一处失败不影响别处；没权限和真失败分开', async () => {
  const no = (e: object) => () => Promise.reject(e);
  const r = await settle({ a: async () => 1, b: no({ status: 403, code: 'OPS_FORBIDDEN', data: { perm: 'ops:market:dispose:create|ops:market:dispose:approve' } }), c: no({ code: 'NOT_READY', status: 404 }), d: no({ status: 500 }), e: null, f: no(new Error('断网')) });
  assert.deepEqual(r.ok, { a: 1 });
  assert.deepEqual(r.denied.sort(), ['b', 'c']);
  assert.deepEqual(r.perms, { b: 'ops:market:dispose:create|ops:market:dispose:approve' });
  assert.deepEqual(r.failed.sort(), ['d', 'f']);
});

test('其他审批：只列原来就看得到的', () => {
  assert.deepEqual(dualFilter(g('orders', 'bundles')), {});
  assert.deepEqual(dualFilter(g('after-sales')), { actions: ['COMPENSATION', 'REFUND_SPECIAL', 'REFUND_SWITCH'] });
  assert.deepEqual(dualFilter(g('price-rules', 'bundles')), { prefix: ['PRICE', 'CURATED', 'BUNDLE'] });
  assert.equal(dualFilter(g('reviews', 'slots')), null);
});

test('伙伴服务的单：只认冻结、清退、停用', () => {
  assert.equal(partnerActionName({ action: 'FLAG_ON', payload: { flag: 'PLATFORM_FROZEN' } }), '冻结伙伴');
  assert.equal(partnerActionName({ action: 'FLAG_ON', payload: { flag: 'EXPELLED' } }), '清退伙伴');
  assert.equal(partnerActionName({ action: 'DEACTIVATE' }), '停用伙伴');
  assert.equal(partnerActionName({ action: 'WALLET_REFUND' }), '');
});

import assert from 'node:assert/strict';
import test from 'node:test';
import { withInboxCompanyCid } from '../shared/inbox-request-scope';

test('平台、企业和全部消息均携带当前企业 cid', () => {
  for (const origin of ['platform', 'company', 'all'] as const) {
    assert.deepEqual(withInboxCompanyCid({ origin, page: 1 }, 18), {
      origin,
      page: 1,
      cid: '18',
    });
  }
});

test('未选企业和 cid=0 不伪造企业作用域', () => {
  assert.deepEqual(withInboxCompanyCid({ origin: 'platform' }, null), { origin: 'platform' });
  assert.deepEqual(withInboxCompanyCid({ origin: 'platform' }, 0), { origin: 'platform' });
});

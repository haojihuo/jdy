import assert from 'node:assert/strict';
import test from 'node:test';
import { LISTING_CLOSED_TITLE, listingGateOf, undeliveredText } from './listing-gate';

test('switch off -> blocked, closed, explicit text', () => {
  const g = listingGateOf({ listing_enabled: false, whitelisted: true });
  assert.ok(g);
  assert.equal(g.blocked, true);
  assert.equal(g.listingClosed, true);
  assert.equal(g.title, LISTING_CLOSED_TITLE);
  assert.equal(undeliveredText(g), `未送达：${LISTING_CLOSED_TITLE}`);
});

test('not whitelisted -> blocked with reason', () => {
  const g = listingGateOf({ listing_enabled: true, whitelisted: false, gates: [{ key: 'WHITELIST', passed: false, detail: '提交「申请上架资格」' }] });
  assert.equal(g?.blocked, true);
  assert.equal(g?.listingClosed, false);
  assert.match(undeliveredText(g), /白名单/);
});

test('other failed gates only warn', () => {
  const g = listingGateOf({ listing_enabled: true, whitelisted: true, gates: [{ key: 'LEVEL', label: '认证档及以上', passed: false, detail: '标准档只能建草稿' }] });
  assert.equal(g?.blocked, false);
  assert.match(g?.title ?? '', /认证档/);
});

test('all good / unknown -> null', () => {
  assert.equal(listingGateOf({ listing_enabled: true, whitelisted: true, gates: [{ key: 'WHITELIST', passed: true }] }), null);
  assert.equal(listingGateOf(null), null);
  assert.match(undeliveredText(null), /重新发送/);
});

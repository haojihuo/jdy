/** 跑法（vueweb 目录下）：npx tsx --test src/components/billing/billing-quote.test.ts */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { quoteServiceExpiry } from './billing-quote';

test('到期日读 breakdown，不读报价自身有效期', () => {
  const q = { expires_at: '2026-12-10T03:32:12+08:00', breakdown: { expires_at: '2027-01-10T03:31:15+08:00' } };
  assert.equal(quoteServiceExpiry(q), '2027-01-10T03:31:15+08:00');
  assert.equal(quoteServiceExpiry({ breakdown: { to_expires_at: '2027-02-01T00:00:00+08:00' } }), '2027-02-01T00:00:00+08:00');
  assert.equal(quoteServiceExpiry({ breakdown: { expires_at: null } }), null);
  assert.equal(quoteServiceExpiry({ breakdown: null }), null);
  assert.equal(quoteServiceExpiry(null), null);
});

/** 跑法（vueweb 目录下）：npx tsx --test src/components/billing/customer-plan-sync.test.ts */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { billingExpiry, editionForPlan } from './customer-plan-sync-model';

test('按 upstream_plan_id 找计费版本', () => {
  const eds = [
    { code: 'FREE', upstream_plan_id: 11 },
    { code: 'PRO', upstream_plan_id: 13 },
    { code: 'SANDBOX', upstream_plan_id: null },
  ];
  assert.equal(editionForPlan(eds, 13)?.code, 'PRO');
  assert.equal(editionForPlan(eds, 99), null);
  assert.equal(editionForPlan(eds, 0), null);
});

test('到期：只认将来的时间', () => {
  const now = Date.parse('2026-12-10T00:00:00Z');
  assert.equal(billingExpiry('2027-12-10 00:00:00', now), '2027-12-10 00:00:00');
  assert.equal(billingExpiry('2027-12-10T00:00:00+08:00', now), '2027-12-10T00:00:00+08:00');
  assert.equal(billingExpiry('2026-01-01 00:00:00', now), null);
  assert.equal(billingExpiry(null, now), null);
  assert.equal(billingExpiry('', now), null);
  assert.equal(billingExpiry('不是日期', now), null);
});

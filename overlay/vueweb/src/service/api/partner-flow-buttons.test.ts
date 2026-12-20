import assert from 'node:assert/strict';
import test from 'node:test';
import { reviewButtonsOf } from './partner-flow-buttons';

test('no buttons config -> approve/reject/return (PARTNER_JOIN 平台审核节点)', () => {
  assert.deepEqual(reviewButtonsOf(undefined), ['approve', 'reject', 'return']);
  assert.deepEqual(reviewButtonsOf({}), ['approve', 'reject', 'return']);
  assert.deepEqual(reviewButtonsOf(null), ['approve', 'reject', 'return']);
});

test('explicit false hides, explicit true adds', () => {
  assert.deepEqual(reviewButtonsOf({ return: false }), ['approve', 'reject']);
  assert.deepEqual(reviewButtonsOf({ transfer: true }), ['approve', 'reject', 'return', 'transfer']);
  assert.deepEqual(reviewButtonsOf({ approve: true, reject: false }), ['approve', 'return']);
});

test('array form is honoured', () => {
  assert.deepEqual(reviewButtonsOf(['approve']), ['approve']);
  assert.deepEqual(reviewButtonsOf([]), ['approve', 'reject', 'return']);
});

import assert from 'node:assert/strict';
import test from 'node:test';
import {
  clearCompanyImmediateSendPending,
  getCompanyImmediateSendPendingExpectation,
  hasCompanyImmediateSendPending,
  rememberCompanyImmediateSendPending,
} from './immediate-send-pending';

test('仅当前企业与任务显示即时发送待核对，确认后清除', () => {
  rememberCompanyImmediateSendPending('2', 'test-45', 1_000);
  assert.equal(hasCompanyImmediateSendPending('2', 'test-45', 2_000), true);
  assert.equal(hasCompanyImmediateSendPending('3', 'test-45', 2_000), false);
  clearCompanyImmediateSendPending('2', 'test-45');
  assert.equal(hasCompanyImmediateSendPending('2', 'test-45', 2_000), false);
});

test('过期待核对标记不会长期掩盖任务真实状态', () => {
  rememberCompanyImmediateSendPending('2', 'test-expired', 1_000);
  assert.equal(hasCompanyImmediateSendPending('2', 'test-expired', 10 * 60 * 1000 + 1_000), false);
});

test('保留多人即时发送的完整接收人名单，不能用一条记录解除待核对', () => {
  const expected = { adminIds: ['216', '218'], channels: ['站内信', '服务号'] };
  rememberCompanyImmediateSendPending('2', 'test-partial', expected);
  assert.deepEqual(getCompanyImmediateSendPendingExpectation('2', 'test-partial'), expected);
  assert.equal(
    hasCompanyImmediateSendPending('2', 'test-partial', Date.now() + 24 * 60 * 60 * 1000),
    true,
  );
  clearCompanyImmediateSendPending('2', 'test-partial');
  assert.equal(getCompanyImmediateSendPendingExpectation('2', 'test-partial'), undefined);
});

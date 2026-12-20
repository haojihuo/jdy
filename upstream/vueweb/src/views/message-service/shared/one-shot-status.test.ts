import assert from 'node:assert/strict';
import test from 'node:test';
import { isOneShotAwaitingEvidence, resolveOneShotStatusDisplay } from './one-shot-status';

const disabledOneShot = {
  taskStatus: 'disabled' as const,
  remindType: 'custom_time',
  repeatCycle: '不重复',
  fixedSendTime: '2099-12-31 23:59',
};

test('此刻发送结果未核实时不闪停用，也不提供启用操作', () => {
  const input = { ...disabledOneShot, immediatePending: true };
  assert.deepEqual(resolveOneShotStatusDisplay(input), {
    label: '发送结果待确认',
    classSuffix: 'sending',
    timeHint: 'none',
  });
  assert.equal(isOneShotAwaitingEvidence(input), true);
  assert.equal(resolveOneShotStatusDisplay(disabledOneShot).label, '已停用');
});

test('有投递记录后服务号任务只标已执行，不冒充微信已成功', () => {
  assert.equal(
    resolveOneShotStatusDisplay({
      ...disabledOneShot,
      sendRecordCount: 1,
      serviceAccountRequested: true,
    }).label,
    '已执行',
  );
  assert.equal(
    resolveOneShotStatusDisplay({ ...disabledOneShot, sendRecordCount: 1 }).label,
    '已发送',
  );
});

test('站内信有失败记录时列表不能仅凭记录数显示已发送', () => {
  const input = { ...disabledOneShot, sendRecordCount: 1 };
  assert.deepEqual(resolveOneShotStatusDisplay({ ...input, inboxDeliveryOutcome: 'failed' }), {
    label: '发送失败',
    classSuffix: 'delivery-failed',
    timeHint: 'none',
  });
  assert.equal(
    resolveOneShotStatusDisplay({ ...input, inboxDeliveryOutcome: 'partial' }).label,
    '部分发送失败',
  );
  assert.equal(
    resolveOneShotStatusDisplay({ ...input, inboxDeliveryOutcome: 'unknown' }).label,
    '结果待核对',
  );
  assert.equal(
    resolveOneShotStatusDisplay({
      ...input,
      serviceAccountRequested: true,
      inboxDeliveryOutcome: 'failed',
    }).label,
    '已执行',
  );
});

test('过点任务详情仍在查记录或查询失败时不误显已过期', () => {
  const past = { ...disabledOneShot, fixedSendTime: '2000-01-01 00:00' };
  assert.equal(resolveOneShotStatusDisplay(past).label, '查询中');
  assert.equal(resolveOneShotStatusDisplay({ ...past, sendEvidenceError: true }).label, '发送异常');
});

test('多人发送只落部分记录时，待核对优先于记录数和成功结果', () => {
  const input = {
    ...disabledOneShot,
    sendRecordCount: 1,
    inboxDeliveryOutcome: 'success' as const,
    immediatePending: true,
  };
  assert.equal(resolveOneShotStatusDisplay(input).label, '发送结果待确认');
  assert.equal(isOneShotAwaitingEvidence(input), true);
});

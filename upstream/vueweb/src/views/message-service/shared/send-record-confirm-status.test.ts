import assert from 'node:assert/strict';
import { test } from 'node:test';
import { resolveSendRecordConfirmStatus } from './send-record-confirm-status';

test('要求确认的已发送记录即使没有确认文案也属于未确认', () => {
  assert.equal(
    resolveSendRecordConfirmStatus({
      requiresConfirm: true,
      confirmend: '0',
      result: '已发送',
      readStatus: 'unread',
    }),
    'unconfirmed',
  );
  assert.equal(
    resolveSendRecordConfirmStatus({
      requiresConfirm: true,
      confirmend: '0',
      result: '已阅读',
      readStatus: 'read',
    }),
    'unconfirmed',
  );
});

test('已确认、无需确认和发送失败分别显示正确状态', () => {
  assert.equal(
    resolveSendRecordConfirmStatus({
      requiresConfirm: true,
      confirmend: '1',
      readStatus: 'read',
    }),
    'confirmed',
  );
  assert.equal(
    resolveSendRecordConfirmStatus({ requiresConfirm: false, readStatus: 'unread' }),
    'none',
  );
  assert.equal(
    resolveSendRecordConfirmStatus({ requiresConfirm: true, readStatus: 'failed' }),
    'none',
  );
});

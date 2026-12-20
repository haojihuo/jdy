import assert from 'node:assert/strict';
import { test } from 'node:test';
import { selectPlatformImmediateAdminIds } from './platform-immediate-admin-ids';

test('同一平台用户属于多家公司仍只发送一次', () => {
  assert.deepEqual(
    selectPlatformImmediateAdminIds([{ adminId: '11' }, { adminId: '11' }, { adminId: '22' }], 2),
    { adminIds: ['11', '22'], overLimit: false },
  );
});

test('超过唯一用户上限时整批阻断，不返回可误发的部分名单', () => {
  assert.deepEqual(
    selectPlatformImmediateAdminIds([{ adminId: '11' }, { adminId: '22' }, { adminId: '33' }], 2),
    { adminIds: [], overLimit: true },
  );
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { buildPlatformTaskPushPayload } from './platform-task-push-payload';

test('平台规则任务一次提交，不按人传 adminid', () => {
  const payload = buildPlatformTaskPushPayload({
    tid: 94,
    pushMethods: ['站内信'],
    message: '测试消息',
  });

  assert.deepEqual(payload, {
    tid: '94',
    cid: '0',
    pushMethods: ['站内信'],
    message: '测试消息',
    content: '测试消息',
  });
  assert.equal('adminid' in payload, false);
});

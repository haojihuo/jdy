import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { TaskMessageDTO } from './message-task';
import { verifyPlatformImmediateTask } from './verify-platform-immediate-task';

const task = {
  sendcompany: 'all',
  sendcompanyids: '26,25,24',
  sendman: 'all_staff',
  sendmanids: '258,252,249',
} as TaskMessageDTO;
const expected = {
  enterpriseScope: 'all' as const,
  companyIds: ['24', '25', '26'],
  receiveTargets: 'all_staff',
};

test('全部企业：企业范围与接收对象正确时允许即时推送', () => {
  assert.equal(verifyPlatformImmediateTask(task, expected), null);
});

test('全部企业：服务端名单与完整目录不一致时阻断即时发送', () => {
  assert.match(
    verifyPlatformImmediateTask({ ...task, sendcompanyids: '26,25' }, expected) || '',
    /全部企业名单与创建前目录不一致/,
  );
  assert.match(
    verifyPlatformImmediateTask({ ...task, sendcompanyids: '26,25,24,27' }, expected) || '',
    /全部企业名单与创建前目录不一致/,
  );
  assert.match(
    verifyPlatformImmediateTask({ ...task, sendcompanyids: '' }, expected) || '',
    /未保存全部企业名单/,
  );
  assert.match(
    verifyPlatformImmediateTask(
      { ...task, sendcompanyids: Array.from({ length: 501 }, (_, i) => String(i + 1)).join(',') },
      expected,
    ) || '',
    /安全上限/,
  );
});

test('全部企业：客户目录 22 家但任务只保存 20 家时不允许部分发送', () => {
  const companyIds = Array.from({ length: 22 }, (_, index) => String(index + 4));
  const saved = companyIds.slice(0, 20).join(',');
  assert.match(
    verifyPlatformImmediateTask({ ...task, sendcompanyids: saved }, { ...expected, companyIds }) ||
      '',
    /全部企业名单与创建前目录不一致/,
  );
});

test('指定企业：落库名单必须与提交配置相符，不按用户名单拦截', () => {
  assert.equal(
    verifyPlatformImmediateTask(
      {
        sendcompany: 'specified',
        sendcompanyids: '88',
        sendman: 'super_admin_and_admin',
        sendmanids: '1001,1002',
      } as TaskMessageDTO,
      {
        enterpriseScope: 'specified',
        companyIds: ['88'],
        receiveTargets: 'super_admin_and_admin',
      },
    ),
    null,
  );
});

test('企业范围、指定企业名单或接收对象错误时仍阻断', () => {
  assert.match(
    verifyPlatformImmediateTask({ ...task, sendcompany: 'specified' }, expected) || '',
    /企业范围/,
  );
  assert.match(
    verifyPlatformImmediateTask({ ...task, sendcompanyids: '26,25,abc' }, expected) || '',
    /无效 ID/,
  );
  assert.match(
    verifyPlatformImmediateTask(
      { ...task, sendcompany: 'specified', sendcompanyids: '26,25' },
      { ...expected, enterpriseScope: 'specified' },
    ) || '',
    /指定企业名单/,
  );
  assert.match(
    verifyPlatformImmediateTask({ ...task, sendman: 'super_admin_only' }, expected) || '',
    /接收对象/,
  );
});

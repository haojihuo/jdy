import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  applyPlatformPushScope,
  matchesPlatformPushScope,
  parsePlatformPushScopeFromRow,
  requiresPlatformPushScope,
} from '../shared/platform-push-scope';
import { parsePlatformPushTargetCompanies } from '../shared/platform-sendtype';
import type { MessageItem } from '../types/message';
import { pickTaskMessageIdFromRow } from '../shared/need-confirm';
import {
  isPackageAutoMessage,
  messageBelongsToCompanyInbox,
  resolveInboxRecordCid,
} from '../shared/inbox-company-filter';

function pushMessage(): MessageItem {
  return {
    id: '0_123',
    type: 'push',
    title: '只发给 A',
    content: '消息正文',
    source: '平台推送',
    origin: 'platform',
    level: 'normal',
    read: false,
    needConfirm: false,
    confirmed: false,
    sendTime: '2026-10-23T00:00:00Z',
    platformPushScopeRequired: true,
  };
}

function sendtypeWithEnterprises(enterprises: Array<{ id: string; name: string }>): string {
  return `平台公告::__meta=${encodeURIComponent(
    JSON.stringify({ version: 1, kind: 'platform_push', enterprises }),
  )}`;
}

test('指定企业按真实收件箱门禁判断：A 可见，B 不可见', () => {
  const scope = parsePlatformPushTargetCompanies({
    sendcompany: 'specified',
    sendcompanyids: '88',
    sendtype: sendtypeWithEnterprises([{ id: '88', name: 'A 公司' }]),
  });
  assert.equal(scope.allCompanies, false);
  assert.deepEqual(scope.companyIds, ['88']);
  const message = applyPlatformPushScope(pushMessage(), scope);
  assert.equal(matchesPlatformPushScope(message, '88'), true);
  assert.equal(matchesPlatformPushScope(message, '99'), false);
});

test('全部企业广播在 A、B 都可见', () => {
  const message = applyPlatformPushScope(
    pushMessage(),
    parsePlatformPushTargetCompanies({ sendcompany: 'all' }),
  );
  assert.equal(matchesPlatformPushScope(message, '88'), true);
  assert.equal(matchesPlatformPushScope(message, '99'), true);
});

test('回查失败或尚无登录企业时，未知范围的平台推送不显示', () => {
  assert.equal(matchesPlatformPushScope(pushMessage(), '99'), false);
  assert.equal(matchesPlatformPushScope(pushMessage(), undefined), false);
});

test('回查失败但记录明确属于 A 时，仅 A 可见', () => {
  const message = { ...pushMessage(), recordCid: '88' };
  assert.equal(matchesPlatformPushScope(message, '88'), true);
  assert.equal(matchesPlatformPushScope(message, '99'), false);
});

test('指定企业缺目标 ID 时，空快照不能被当成全部企业', () => {
  const scope = parsePlatformPushTargetCompanies({
    sendcompany: 'specified',
    sendtype: sendtypeWithEnterprises([]),
  });
  assert.deepEqual(scope, { allCompanies: false, companyIds: [] });
  assert.equal(matchesPlatformPushScope(applyPlatformPushScope(pushMessage(), scope), '99'), false);
});

test('任务目标字段优先于旧快照，且可覆盖收件箱行的过期范围', () => {
  const scope = parsePlatformPushTargetCompanies({
    sendcompany: 'specified',
    sendcompanyids: '88',
    sendtype: sendtypeWithEnterprises([{ id: '99', name: '旧目标 B' }]),
  });
  assert.deepEqual(scope.companyIds, ['88']);
  const stale = applyPlatformPushScope(pushMessage(), { allCompanies: true, companyIds: [] });
  const corrected = applyPlatformPushScope(stale, scope, true);
  assert.equal(matchesPlatformPushScope(corrected, '88'), true);
  assert.equal(matchesPlatformPushScope(corrected, '99'), false);
});

test('嵌套任务字段也能解析出指定企业', () => {
  const raw = {
    types: 'push',
    taskmessage: { sendcompany: 'specified', sendcompanyids: '88' },
  };
  assert.deepEqual(parsePlatformPushScopeFromRow(raw), { allCompanies: false, companyIds: ['88'] });
});

test('任务 id 从任务对象兜底读取，不误用消息正文对象的 id', () => {
  assert.equal(pickTaskMessageIdFromRow({ taskmessage: { id: 123 } }), '123');
  assert.equal(pickTaskMessageIdFromRow({ message: { id: 456 } }), '');
});

test('现网 system/cid=0 收件行必须用 taskMessageId 的任务目标补范围', () => {
  const row = {
    id: '0_556',
    title: '1024-5',
    type: 'system',
    origin: 'platform' as const,
    cid: 0,
    taskMessageId: '54',
    read: false,
  };
  assert.equal(pickTaskMessageIdFromRow(row), '54');
  assert.equal(requiresPlatformPushScope(row, row.origin), true);
  const unresolved = { ...pushMessage(), id: row.id, taskMessageId: '54', recordCid: '0' };
  assert.equal(messageBelongsToCompanyInbox(unresolved, '88'), false);
  const targeted = applyPlatformPushScope(
    unresolved,
    parsePlatformPushTargetCompanies({ sendcompany: 'specified', sendcompanyids: '88' }),
  );
  assert.equal(messageBelongsToCompanyInbox(targeted, '88'), true);
  assert.equal(messageBelongsToCompanyInbox(targeted, '99'), false);
});

test('原始推送行需校验范围，企业消息不进入此门禁', () => {
  const raw = { types: 'push', sendcompany: 'specified', sendcompanyids: '88' };
  assert.equal(requiresPlatformPushScope(raw, 'platform'), true);
  assert.deepEqual(parsePlatformPushScopeFromRow(raw), { allCompanies: false, companyIds: ['88'] });
  assert.equal(requiresPlatformPushScope(raw, 'company'), false);
  assert.equal(requiresPlatformPushScope({ title: '平台通知' }, 'platform'), true);
  assert.equal(requiresPlatformPushScope({ types: 'auto' }, 'platform'), false);
  assert.equal(requiresPlatformPushScope({ title: '套餐到期提醒' }, 'platform'), false);
  assert.equal(
    matchesPlatformPushScope({ ...pushMessage(), platformPushScopeRequired: false }, '99'),
    undefined,
  );
});

function graceMessage(extra: Partial<MessageItem> = {}): MessageItem {
  return {
    id: '0_999',
    type: 'auto',
    title: '套餐宽限提醒',
    content: '【津点云平台】您的企业套餐已进入宽限期，请及时完成续费或充值。',
    source: '平台推送',
    origin: 'platform',
    level: 'important',
    read: false,
    needConfirm: false,
    confirmed: false,
    sendTime: '2026-10-26T07:25:00Z',
    ...extra,
  };
}

test('套餐宽限提醒只给目标企业，cid=0 不能串到其它公司', () => {
  assert.equal(isPackageAutoMessage(graceMessage()), true);
  assert.equal(messageBelongsToCompanyInbox(graceMessage(), '101'), false);
  assert.equal(
    messageBelongsToCompanyInbox(graceMessage({ recordCid: '88', id: '88_12' }), '88'),
    true,
  );
  assert.equal(
    messageBelongsToCompanyInbox(graceMessage({ recordCid: '88', id: '88_12' }), '101'),
    false,
  );
  assert.equal(
    messageBelongsToCompanyInbox(
      applyPlatformPushScope(graceMessage(), { allCompanies: true, companyIds: [] }),
      '101',
    ),
    false,
  );
});

test('套餐宽限提醒 cid=0 但 viewCid=18 时，企业 18 收件箱能看到', () => {
  const row = {
    id: '0_743',
    title: '套餐宽限提醒',
    content: '【津点云平台】您的套餐已进入宽限期，请及时完成续费或充值。',
    type: 'system',
    source: '平台推送',
    origin: 'platform',
    taskMessageId: '105',
    cid: 0,
    viewCid: 18,
    read: false,
  };
  const message = graceMessage({
    id: row.id,
    recordCid: resolveInboxRecordCid(row.id, row),
  });
  assert.equal(message.recordCid, '18');
  assert.equal(messageBelongsToCompanyInbox(message, '18'), true);
  assert.equal(messageBelongsToCompanyInbox(message, '19'), false);
  assert.equal(resolveInboxRecordCid('0_750', { cid: 0, viewCid: 0 }), undefined);
});

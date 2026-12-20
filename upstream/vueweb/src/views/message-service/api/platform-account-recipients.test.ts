import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { PlatformCustomerAccountsDto } from '@/service/api/platform-customers';
import {
  selectPlatformAccountRecipients,
  validatePlatformAccountRoster,
} from './platform-account-recipients';

const targetAccounts: PlatformCustomerAccountsDto = {
  company_id: 88,
  company_name: '目标公司',
  summary: { total: 2, super_admin_count: 2, admin_count: 0, employee_count: 0 },
  items: [
    {
      iam_user_id: 101,
      user_id: 501,
      display_name: '甲',
      mobile: null,
      wechat_bound: false,
      permission_level: 'super_admin',
      is_creator: false,
      remark: null,
    },
    {
      iam_user_id: 102,
      user_id: 502,
      display_name: '乙',
      mobile: null,
      wechat_bound: false,
      permission_level: 'super_admin',
      is_creator: false,
      remark: null,
    },
  ],
};

test('指定企业的超管只从该企业账号取，不追加当前登录企业的人员', () => {
  const recipients = selectPlatformAccountRecipients(
    '88',
    targetAccounts,
    new Set(['super_admin']),
  );
  assert.deepEqual(
    recipients.map(({ adminId, cid }) => ({ adminId, cid })),
    [
      { adminId: '501', cid: '88' },
      { adminId: '502', cid: '88' },
    ],
  );
});

test('目标企业不一致或账号查询失败时不发送给任何人', () => {
  assert.deepEqual(selectPlatformAccountRecipients('99', targetAccounts, null), []);
  assert.deepEqual(selectPlatformAccountRecipients('88', null, null), []);
});

test('账号接口总数与明细不一致时，不能视为完整发送名单', () => {
  assert.equal(validatePlatformAccountRoster('88', targetAccounts), null);
  assert.match(
    validatePlatformAccountRoster('88', {
      ...targetAccounts,
      items: targetAccounts.items.slice(0, 1),
    }) || '',
    /名单不完整/,
  );
  assert.match(validatePlatformAccountRoster('99', targetAccounts) || '', /所属企业不一致/);
});

test('全员账号有缺失的平台用户 ID 时不能悄悄跳过该成员', () => {
  assert.match(
    validatePlatformAccountRoster('88', {
      ...targetAccounts,
      items: [{ ...targetAccounts.items[0], user_id: 0 }, targetAccounts.items[1]],
    }) || '',
    /缺少可推送的平台用户 ID/,
  );
});

test('按角色过滤且按平台 user_id 去重', () => {
  const accounts = {
    ...targetAccounts,
    items: [
      ...targetAccounts.items,
      { ...targetAccounts.items[0], iam_user_id: 103 },
      { ...targetAccounts.items[0], iam_user_id: 104, user_id: 503, permission_level: 'employee' },
    ],
  };
  const recipients = selectPlatformAccountRecipients('88', accounts, new Set(['super_admin']));
  assert.deepEqual(
    recipients.map((item) => item.adminId),
    ['501', '502'],
  );
});

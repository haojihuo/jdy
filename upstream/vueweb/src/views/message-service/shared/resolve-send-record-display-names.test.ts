import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { PlatformCustomerAccountsDto } from '@/service/api/platform-customers';
import {
  type PlatformRecipientDisplayMaps,
  appendPlatformAccountsToDisplayMaps,
} from './platform-recipient-display-map';

function accounts(input: {
  companyId: number;
  companyName: string;
  userId: number;
  iamId: number;
  name: string;
}): PlatformCustomerAccountsDto {
  return {
    company_id: input.companyId,
    company_name: input.companyName,
    summary: { total: 1, super_admin_count: 0, admin_count: 0, employee_count: 1 },
    items: [
      {
        user_id: input.userId,
        iam_user_id: input.iamId,
        display_name: input.name,
        mobile: null,
        wechat_bound: false,
        permission_level: 'employee',
        is_creator: false,
        remark: null,
      },
    ],
  };
}

test('跨企业 IAM ID 与另一人的平台 user_id 同号时不串姓名或公司', () => {
  const maps: PlatformRecipientDisplayMaps = {
    personNameById: new Map(),
    companyNameById: new Map(),
    companiesByAdminId: new Map(),
  };
  appendPlatformAccountsToDisplayMaps(
    maps,
    accounts({ companyId: 10, companyName: '甲公司', userId: 100, iamId: 1, name: '甲成员' }),
  );
  appendPlatformAccountsToDisplayMaps(
    maps,
    accounts({ companyId: 20, companyName: '乙公司', userId: 1, iamId: 200, name: '乙成员' }),
  );
  assert.equal(maps.personNameById.get('1'), '乙成员');
  assert.deepEqual(maps.companiesByAdminId.get('1'), ['乙公司']);
  assert.equal(maps.companyNameById.get('20'), '乙公司');
});

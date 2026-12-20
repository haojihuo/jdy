import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  buildSpecifiedCompanyRoster,
  pickPlatformRecordCompanyName,
  pickPlatformRecordRecipientName,
  pickPlatformRecordTargetCompanyId,
  pickPlatformRecordTargetCompanyIds,
} from './platform-send-record-identity';

test('平台库 cid=0 不能冒充目标企业', () => {
  assert.equal(pickPlatformRecordTargetCompanyId({ cid: 0 }), '');
  assert.equal(pickPlatformRecordTargetCompanyId({ cid: 0, target_company_id: 26 }), '26');
});

test('优先使用记录明确返回的目标企业和收件人快照', () => {
  const record = {
    cid: 0,
    target_cid: '04',
    target_company_name: '甲公司',
    recipient_name: '张三',
  };
  assert.equal(pickPlatformRecordTargetCompanyId(record), '4');
  assert.equal(pickPlatformRecordCompanyName(record), '甲公司');
  assert.equal(pickPlatformRecordRecipientName(record), '张三');
});

test('数字不能误当作姓名', () => {
  assert.equal(pickPlatformRecordRecipientName({ recipient_name: '258' }), '');
});

test('一人跨多家企业时保留本次命中的全部公司，而非随意选一家', () => {
  const record = {
    cid: 0,
    target_companies: [
      { company_id: 26, company_name: '甲公司' },
      { company_id: 25, company_name: '乙公司' },
    ],
  };
  assert.deepEqual(pickPlatformRecordTargetCompanyIds(record), ['26', '25']);
  assert.equal(pickPlatformRecordCompanyName(record), '甲公司、乙公司');
});

test('单家指定企业可用该企业当前账号表按平台 user_id 核对姓名', () => {
  const roster = {
    company_id: 18,
    company_name: '甲公司',
    items: [
      { user_id: 249, display_name: '张三' },
      { user_id: 257, display_name: null },
    ],
  };
  const matched = buildSpecifiedCompanyRoster('18', roster);
  assert.equal(matched?.companyName, '甲公司');
  assert.equal(matched?.userIds.has('249'), true);
  assert.equal(matched?.userIds.has('257'), true);
  assert.equal(matched?.namesByUserId.get('249'), '张三');
  assert.equal(matched?.namesByUserId.has('257'), false);
  assert.equal(buildSpecifiedCompanyRoster('18,19', roster), null);
  assert.equal(buildSpecifiedCompanyRoster('19', roster), null);
});

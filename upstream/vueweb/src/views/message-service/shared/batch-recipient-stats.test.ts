import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  countUniqueRecipients,
  enterpriseRecipientDedupeKey,
  formatBatchStatusDesc,
  platformRecipientDedupeKey,
  summarizeVerifiedPlatformDeliveries,
} from './batch-recipient-stats';

test('平台同账号两家企业各有独立记录时，不误报重复触达', () => {
  assert.equal(
    formatBatchStatusDesc({
      recordCount: 2,
      uniqueCount: 1,
      warnOnRepeatedAccounts: false,
    }),
    '发送记录',
  );
});

test('平台去重优先用 adminId，避免未知企业+未知人员合成一人', () => {
  const rows = [
    { enterprise: '未知企业', receiveRole: '未知人员 · 企业全员', adminId: '11' },
    { enterprise: '未知企业', receiveRole: '未知人员 · 企业全员', adminId: '22' },
    { enterprise: '未知企业', receiveRole: '张三 · 企业全员', adminId: '33' },
  ];
  assert.equal(countUniqueRecipients(rows, platformRecipientDedupeKey), 3);
  assert.equal(platformRecipientDedupeKey(rows[0]!), 'id:11');
});

test('平台已发送人数只按完整记录中的平台 user_id 去重', () => {
  const rows = [
    { adminId: '11', readStatus: 'unread' },
    { adminId: '11', readStatus: 'read' },
    { adminId: '22', readStatus: 'unread' },
    { adminId: '33', readStatus: 'pending' },
  ];
  assert.deepEqual(summarizeVerifiedPlatformDeliveries(rows, 4), {
    recordCount: 4,
    total: 4,
    deliveredRecordCount: 3,
    observedUniquePersonCount: 2,
    uniquePersonCount: 2,
  });
  assert.equal(summarizeVerifiedPlatformDeliveries(rows, 5).uniquePersonCount, null);
  assert.equal(summarizeVerifiedPlatformDeliveries(rows, null).observedUniquePersonCount, 2);
  assert.equal(
    summarizeVerifiedPlatformDeliveries([...rows, { readStatus: 'unread' }], 5).uniquePersonCount,
    null,
  );
});

test('没有 adminId 时仍按公司+人名去重', () => {
  assert.equal(
    platformRecipientDedupeKey({ enterprise: '甲公司', receiveRole: '李四 · 企业全员' }),
    '甲公司::李四',
  );
});

test('没有 adminId 的未知人员按不同发送记录保留，不能合成一人', () => {
  const rows = [
    { id: 'record-1', enterprise: '未知企业', receiveRole: '未知人员 · 企业全员' },
    { id: 'record-2', enterprise: '未知企业', receiveRole: '未知人员 · 企业全员' },
  ];
  assert.equal(countUniqueRecipients(rows, platformRecipientDedupeKey), 2);
});

test('企业端同名不同 user_id 分开统计，同一人多条记录去重', () => {
  const rows = [
    { id: '1', enterprise: '张三', adminId: '11' },
    { id: '2', enterprise: '张三', adminId: '22' },
    { id: '3', enterprise: '张三', adminId: '11' },
  ];
  assert.equal(countUniqueRecipients(rows, enterpriseRecipientDedupeKey), 2);
});

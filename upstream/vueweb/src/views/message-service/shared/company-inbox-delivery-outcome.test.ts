import assert from 'node:assert/strict';
import test from 'node:test';
import { summarizeCompanyInboxDelivery } from './company-inbox-delivery-outcome';

const inbox = { recordid: 2512, adminid: '216', status: 0 };

test('有记录不等于发送成功：失败及部分失败分别显示', () => {
  assert.equal(summarizeCompanyInboxDelivery([{ ...inbox, status: 2 }]), 'failed');
  assert.equal(
    summarizeCompanyInboxDelivery([inbox, { ...inbox, recordid: 2513, result: '发送失败' }]),
    'partial',
  );
  assert.equal(summarizeCompanyInboxDelivery([inbox]), 'success');
});

test('服务号合成行和未返回全量记录时不冒充站内信成功', () => {
  assert.equal(
    summarizeCompanyInboxDelivery([{ adminid: '216', weixin_status: 'sent' }]),
    'unknown',
  );
  assert.equal(summarizeCompanyInboxDelivery([inbox], 2), 'unknown');
  assert.equal(summarizeCompanyInboxDelivery([]), undefined);
});

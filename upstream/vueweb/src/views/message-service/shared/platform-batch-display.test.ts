import assert from 'node:assert/strict';
import test from 'node:test';
import type { PlatformDeliveryBatch } from './platform-delivery-batches';
import {
  batchCompanyLabel,
  batchDeliveryLabel,
  batchFailureLabel,
  batchResult,
} from './platform-batch-display';

const base: PlatformDeliveryBatch = {
  batch_id: 'batch-1',
  snapshot: true,
  trigger: 'package_expiry',
  trigger_label: '套餐到期提醒',
  sent_at: '2026-10-30 00:00:03',
  company_ids: [],
  success_users: 0,
  success_deliveries: 0,
  failed: 0,
  skipped: 0,
  read: 0,
  unread: 0,
  failed_companies: [],
};

test('账号查询失败的企业仍显示在涉及企业中，不误写为未记录', () => {
  const batch = {
    ...base,
    failed: 1,
    failed_companies: [{ company_id: 24, error: 'accounts_http_500' }],
  };
  assert.equal(batchCompanyLabel(batch), '企业 ID 24');
  assert.equal(batchFailureLabel(batch), '企业 ID 24：查询企业账号失败（HTTP 500）');
  assert.deepEqual(batchResult(batch), { label: '未发送（失败）', type: 'danger' });
  assert.equal(batchDeliveryLabel(batch), '未产生成功投递');
});

test('成功与失败企业合并展示但不重复列出，保留部分失败状态', () => {
  const batch = {
    ...base,
    company_ids: ['18', '22'],
    success_users: 1,
    success_deliveries: 2,
    failed: 1,
    failed_companies: [{ company_id: 22, error: 'timeout' }],
  };
  assert.equal(batchCompanyLabel(batch), '企业 ID 18、企业 ID 22');
  const names = new Map([
    ['18', '甲企业'],
    ['22', '乙企业'],
  ]);
  assert.equal(batchCompanyLabel(batch, names), '甲企业、乙企业');
  assert.equal(batchFailureLabel(batch, names), '乙企业：timeout');
  assert.equal(batchDeliveryLabel(batch), '2 条成功投递');
  assert.deepEqual(batchResult(batch), { label: '部分失败', type: 'warning' });
});

test('没有投递和失败证据时不声称发送成功', () => {
  assert.deepEqual(batchResult(base), { label: '无投递', type: 'info' });
  assert.equal(batchCompanyLabel(base), '企业未记录');
});

test('发送状态以实际成功投递条数为准，不受账号统计缺失影响', () => {
  assert.deepEqual(batchResult({ ...base, success_deliveries: 1 }), {
    label: '已发送',
    type: 'success',
  });
});

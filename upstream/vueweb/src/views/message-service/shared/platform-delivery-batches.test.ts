import assert from 'node:assert/strict';
import test from 'node:test';
import { parsePlatformDeliveryBatchPage } from './platform-delivery-batches';

test('按后端批次返回一行，并保留目标企业与人数', () => {
  const page = parsePlatformDeliveryBatchPage({
    list: [
      {
        batch_id: '20261029000003-f99a2c75',
        snapshot: true,
        trigger: 'package_grace',
        trigger_label: '套餐宽限提醒',
        sent_at: '2026-10-29 00:00:03',
        company_ids: [18, 22],
        success_users: 3,
        success_deliveries: 3,
        failed: 1,
        skipped: 0,
        read: 1,
        unread: 2,
      },
    ],
    total: 1,
    page: 1,
    page_size: 10,
  });
  assert.equal(page?.list.length, 1);
  assert.deepEqual(page?.list[0]?.company_ids, ['18', '22']);
  assert.equal(page?.list[0]?.success_users, 3);
});

test('旧批次可展示但缺失批次 ID 或总数时显错', () => {
  const legacy = parsePlatformDeliveryBatchPage({
    list: [{ batch_id: 'legacy-20261029', snapshot: false, success_users: 1 }],
    total: 1,
    page: 1,
    page_size: 10,
  });
  assert.equal(legacy?.list[0]?.snapshot, false);
  assert.equal(legacy?.list[0]?.trigger_label, '历史记录');
  const grace = parsePlatformDeliveryBatchPage({
    list: [{ batch_id: 'grace-1', trigger: 'package_grace', success_users: 1 }],
    total: 1,
    page: 1,
    page_size: 10,
  });
  assert.equal(grace?.list[0]?.trigger_label, '套餐宽限提醒');
  assert.equal(
    parsePlatformDeliveryBatchPage({ list: [{}], total: 1, page: 1, page_size: 10 }),
    null,
  );
  assert.equal(parsePlatformDeliveryBatchPage({ list: [], page: 1, page_size: 10 }), null);
});

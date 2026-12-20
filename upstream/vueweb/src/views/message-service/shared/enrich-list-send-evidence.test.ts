import assert from 'node:assert/strict';
import test from 'node:test';
import { type SendEvidenceListItem, enrichListSendRecordCounts } from './enrich-list-send-evidence';

test('列表补齐时同时保存记录数和真实站内信结果', async () => {
  const items: SendEvidenceListItem[] = [{ id: '46', repeatCycle: '不重复' }];
  await enrichListSendRecordCounts(items, async () => ({
    count: 1,
    inboxDeliveryOutcome: 'failed',
  }));
  assert.equal(items[0]?.sendRecordCount, 1);
  assert.equal(items[0]?.inboxDeliveryOutcome, 'failed');
});

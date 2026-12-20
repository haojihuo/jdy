import assert from 'node:assert/strict';
import test from 'node:test';
import { normalizeMessageChangeRecordList } from '../shared/message-change-record-list';

test('变更记录兼容数组与分页 list 回包', () => {
  assert.deepEqual(normalizeMessageChangeRecordList(null), []);
  assert.equal(normalizeMessageChangeRecordList([{ recordid: '1' }]).length, 1);
  assert.equal(
    normalizeMessageChangeRecordList({
      list: [{ recordid: '2' }, { recordid: '3' }],
      total: 2,
      page: 1,
      page_size: 10,
    }).length,
    2,
  );
});

test('跨版本合并回包保留 taskmessage_id', () => {
  const list = normalizeMessageChangeRecordList([
    { recordid: '10', taskmessage_id: '105', content: '旧版', timer: '2026-10-01 10:00:00' },
    { recordid: '11', taskmessage_id: '108', content: '新版', timer: '2026-10-30 15:00:00' },
  ]);
  assert.deepEqual(
    list.map((item) => item.taskmessage_id),
    ['105', '108'],
  );
});

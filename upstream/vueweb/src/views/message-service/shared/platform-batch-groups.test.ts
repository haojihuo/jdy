import assert from 'node:assert/strict';
import test from 'node:test';
import { splitPlatformRecordsByBatchId } from './platform-batch-groups';

test('同一后端 batch_id 归一批，不能按相近或相远的时间推测批次', () => {
  const result = splitPlatformRecordsByBatchId([
    { id: 1, batch_id: 'first' },
    { id: 2, batch_id: 'second' },
    { id: 3, batch_id: 'first' },
  ]);
  assert.deepEqual(
    result.exact.map((batch) => batch.map((row) => row.id)),
    [[1, 3], [2]],
  );
  assert.deepEqual(result.legacy, []);
});

test('旧记录没有 batch_id 时保留给旧的时间聚类', () => {
  const result = splitPlatformRecordsByBatchId([
    { id: 1, batch_id: null },
    { id: 2, batch_id: 'first' },
    { id: 3 },
  ]);
  assert.deepEqual(
    result.exact.map((batch) => batch.map((row) => row.id)),
    [[2]],
  );
  assert.deepEqual(
    result.legacy.map((row) => row.id),
    [1, 3],
  );
});

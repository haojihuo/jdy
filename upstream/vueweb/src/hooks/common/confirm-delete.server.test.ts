import assert from 'node:assert/strict';
import { test } from 'node:test';

test('没有文档环境时，确认框的空拒绝不会被当成取消', async (t) => {
  if (typeof globalThis.window !== 'undefined') {
    t.skip('该用例必须在未安装 DOM 的独立进程中运行');
    return;
  }

  const { confirmDelete } = await import('./confirm-delete');
  await assert.rejects(() => confirmDelete({ message: '确认删除这条记录？' }));
});

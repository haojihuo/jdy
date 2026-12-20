import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { AiPendingAction } from '@/service/api/ai-actions';
import { actionState, cellText, dangerText, diffRows, impactText, isDeleting, settledText } from './action-view';

const action = (patch: Partial<AiPendingAction> = {}): AiPendingAction => ({
  id: 1,
  kind: 'record_update',
  title: '修改 2 条巡检记录',
  summary: '',
  risk: 'normal',
  preview: {
    columns: [{ key: 'no', label: '编号' }, { key: 'state', label: '状态' }],
    rows: [{ before: { no: 'A1', state: '待处理' }, after: { state: '已完成' } }],
    total: 2,
    notes: [],
  },
  status: 'pending',
  result: null,
  expires_at: '2026-12-15T02:30:00Z',
  created_at: null,
  ...patch,
});

test('过了时间就是已过期，哪怕服务端还写着待确认', () => {
  assert.equal(actionState(action(), Date.parse('2026-12-15T02:29:00Z')), 'pending');
  assert.equal(actionState(action(), Date.parse('2026-12-15T02:30:00Z')), 'expired');
  assert.equal(actionState(action({ status: 'done' }), Date.parse('2027-01-01')), 'done');
});

test('删除类要二次确认', () => {
  assert.equal(isDeleting(action()), false);
  assert.equal(isDeleting(action({ kind: 'record_delete' })), true);
  assert.equal(isDeleting(action({ kind: 'demo_clear' })), true);
  assert.equal(isDeleting(action({ risk: 'danger' })), true);
  assert.equal(dangerText(action({ kind: 'record_delete' })), '确定要删除这 2 条数据吗？');
  assert.equal(impactText(action({ kind: 'rule_create' })), '影响 2 条规则');
});

test('前后对比：没提到的列算不变，拿不变的列认出是哪条', () => {
  const [row] = diffRows(action());
  assert.equal(row.kind, 'update');
  assert.equal(row.title, 'A1');
  assert.deepEqual(row.cells.map((c) => c.changed), [false, true]);
  assert.equal(row.cells[1].after, '已完成');
});

test('新增、删除、只给列名和数组也认', () => {
  const a = action({ preview: { columns: ['姓名', '部门'], rows: [{ after: ['张三', ['安全部', '设备部']] }, { before: { 姓名: '李四' } }], total: 2, notes: [] } });
  const rows = diffRows(a);
  assert.equal(rows[0].kind, 'add');
  assert.equal(rows[0].cells[1].after, '安全部、设备部');
  assert.equal(rows[1].kind, 'remove');
  assert.equal(rows[1].cells[0].before, '李四');
  assert.equal(rows[1].cells[1].before, '（空）');
});

test('值和结果都说人话', () => {
  assert.equal(cellText(null), '（空）');
  assert.equal(cellText(false), '否');
  assert.equal(cellText({ id: 1, name: '张三' }), '张三');
  assert.equal(settledText(action({ result: { message: '已修改 2 条' } }), 'done'), '已修改 2 条');
  // 有一部分已经改了，不能说成没执行
  assert.equal(
    settledText(action({ result: { success: 2, failed: 1, message: '改好 2 条，1 条没改成' } }), 'failed'),
    '只执行了一部分：改好 2 条，1 条没改成',
  );
  assert.match(settledText(action({ result: { error: '记录已被别人改过' } }), 'failed'), /没有执行成功：记录已被别人改过/);
});

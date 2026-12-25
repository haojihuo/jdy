import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { ApprovalFormState } from '@/service/api/approval-runtime';
import {
  EMPTY_APPROVAL_LIST_CELLS,
  buildApprovalListCells,
  keepLatestHeldForms,
} from './approval-list-cells';

const names = new Map([
  [11, '张三'],
  [12, '李四'],
]);
const nameOf = (id: number) => names.get(id) || `用户#${id}`;

function state(overrides: Partial<ApprovalFormState>): ApprovalFormState {
  return {
    form_instance_id: 'f-1',
    instance_id: 1,
    status: 'running',
    current_node_id: 'approval_1',
    current_node_name: '部门经理',
    pending_assignee_ids: [],
    ...overrides,
  };
}

test('没起过审批的行三格都留空', () => {
  assert.deepEqual(buildApprovalListCells(undefined, nameOf), EMPTY_APPROVAL_LIST_CELLS);
  assert.deepEqual(buildApprovalListCells(null, nameOf), EMPTY_APPROVAL_LIST_CELLS);
});

test('审批中给出节点和全部在办审批人，重复的人只出现一次', () => {
  const cells = buildApprovalListCells(state({ pending_assignee_ids: [11, 12, 11] }), nameOf);
  assert.deepEqual(cells, { status: 'running', nodeName: '部门经理', assigneeNames: '张三、李四' });
});

test('名册里找不到的审批人按回退名显示，不丢人', () => {
  const cells = buildApprovalListCells(state({ pending_assignee_ids: [99] }), nameOf);
  assert.equal(cells.assigneeNames, '用户#99');
});

test('退回和暂停保留节点，但不写审批人', () => {
  for (const status of ['returned', 'paused'] as const) {
    const cells = buildApprovalListCells(state({ status, pending_assignee_ids: [11] }), nameOf);
    assert.equal(cells.nodeName, '部门经理', status);
    assert.equal(cells.assigneeNames, '', status);
  }
});

test('已结束的单据不再有当前节点和审批人', () => {
  for (const status of ['approved', 'rejected', 'revoked', 'cancelled'] as const) {
    const cells = buildApprovalListCells(
      state({ status, current_node_name: '流程结束', pending_assignee_ids: [11] }),
      nameOf,
    );
    assert.deepEqual(cells, { status, nodeName: '', assigneeNames: '' }, status);
  }
});

test('撤回后又重新提交的表单不再算在发起人手上', () => {
  const held = new Map([
    ['f-resubmitted', 'revoked' as const],
    ['f-revoked', 'revoked' as const],
    ['f-returned', 'returned' as const],
  ]);
  const latest = [
    state({ form_instance_id: 'f-resubmitted', instance_id: 9, status: 'running' }),
    state({ form_instance_id: 'f-revoked', instance_id: 5, status: 'revoked' }),
    state({ form_instance_id: 'f-returned', instance_id: 6, status: 'returned' }),
  ];

  assert.deepEqual(
    [...keepLatestHeldForms(held, latest)],
    [
      ['f-revoked', 'revoked'],
      ['f-returned', 'returned'],
    ],
  );
});

test('查不到最新状态的表单不放出编辑入口', () => {
  const held = new Map([['f-unknown', 'returned' as const]]);
  assert.equal(keepLatestHeldForms(held, []).size, 0);
});

test('审批中但节点名缺失时节点格留空，审批人照常显示', () => {
  const cells = buildApprovalListCells(
    state({ current_node_name: null, pending_assignee_ids: [12] }),
    nameOf,
  );
  assert.equal(cells.nodeName, '');
  assert.equal(cells.assigneeNames, '李四');
});

import type { ApprovalFormState } from '@/service/api/approval-runtime';

/** 流程表单数据列表上「流程状态 / 当前节点 / 当前审批人」三格的内容；空串表示该格显示占位 */
export interface ApprovalListCells {
  status: string;
  nodeName: string;
  assigneeNames: string;
}

export const EMPTY_APPROVAL_LIST_CELLS: ApprovalListCells = Object.freeze({
  status: '',
  nodeName: '',
  assigneeNames: '',
});

/**
 * 只留下「最新一条审批实例仍是该状态」的表单。
 *
 * 撤回后重新提交会另起一条实例，旧的那条永远停在 revoked；只看「有没有撤回过」
 * 会让已经重新进入审批的单子又冒出编辑入口。查不到最新状态的表单一并去掉，
 * 与后端只认最新实例的放行口径一致。
 */
export function keepLatestHeldForms<S extends string>(
  held: ReadonlyMap<string, S>,
  latest: readonly ApprovalFormState[],
): Map<string, S> {
  const latestStatus = new Map(latest.map((s) => [String(s.form_instance_id), String(s.status)]));
  const out = new Map<string, S>();
  held.forEach((status, formId) => {
    if (latestStatus.get(formId) === status) out.set(formId, status);
  });
  return out;
}

/** 单子还停在某个节点上的状态；已结束的单据没有「当前节点」可言 */
const STATUSES_WITH_NODE = new Set<string>(['running', 'paused', 'returned']);

/**
 * 把一条审批进度折成列表三格。
 *
 * 审批人只在审批中时给：暂停时待办还挂着但没人能办，退回时球在发起人手上，
 * 这两种情况写出审批人名字会让人以为单子卡在他们那里。
 */
export function buildApprovalListCells(
  state: ApprovalFormState | null | undefined,
  nameOf: (userId: number) => string,
): ApprovalListCells {
  if (!state) return EMPTY_APPROVAL_LIST_CELLS;
  const status = String(state.status || '');
  const nodeName = STATUSES_WITH_NODE.has(status)
    ? String(state.current_node_name || '').trim()
    : '';
  const assigneeIds = status === 'running' ? [...new Set(state.pending_assignee_ids || [])] : [];

  return {
    status,
    nodeName,
    assigneeNames: assigneeIds.map(nameOf).join('、'),
  };
}

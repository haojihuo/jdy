import type { ApprovalRuntimeTask } from '@/service/api/approval-runtime';

/** 详情页计算当前处理人所需的字段。列表接口自带 pending_assignee_ids，详情接口只有 tasks。 */
export interface PendingHandlerSource {
  pending_assignee_ids?: number[];
  tasks?: Array<Pick<ApprovalRuntimeTask, 'assignee_id' | 'task_type' | 'status'>>;
}

/**
 * 当前还挂在谁手上。
 *
 * 列表已经给了 pending_assignee_ids 时直接用，空数组也认，避免和后端各算一遍。
 * 详情接口不下发这个字段，就从任务里取：只要审批待办，不要抄送、已办和还没轮到的人。
 */
export function pendingHandlerIds(source: PendingHandlerSource | null | undefined): number[] {
  if (!source) return [];
  if (Array.isArray(source.pending_assignee_ids)) return source.pending_assignee_ids;

  const seen = new Set<number>();
  const ids: number[] = [];
  for (const task of source.tasks ?? []) {
    const id = task.assignee_id;
    const isPendingApprove =
      (task.task_type ?? 'approve') === 'approve' && task.status === 'pending';
    if (isPendingApprove && id > 0 && !seen.has(id)) {
      seen.add(id);
      ids.push(id);
    }
  }
  return ids;
}

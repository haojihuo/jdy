import { describe, expect, it } from 'vitest';
import { pendingHandlerIds } from './pending-handlers';

describe('pendingHandlerIds', () => {
  it('详情没有处理人字段时，取进行中的审批任务', () => {
    expect(
      pendingHandlerIds({
        tasks: [
          { assignee_id: 268, task_type: 'approve', status: 'pending' },
          { assignee_id: 11, task_type: 'cc', status: 'pending' },
          { assignee_id: 12, task_type: 'approve', status: 'done' },
          { assignee_id: 13, task_type: 'approve', status: 'queued' },
        ],
      }),
    ).toEqual([268]);
  });

  it('多人待办按任务顺序去重', () => {
    expect(
      pendingHandlerIds({
        tasks: [
          { assignee_id: 21, task_type: 'approve', status: 'pending' },
          { assignee_id: 22, task_type: 'approve', status: 'pending' },
          { assignee_id: 21, task_type: 'approve', status: 'pending' },
        ],
      }),
    ).toEqual([21, 22]);
  });

  it('接口已经给出处理人时，不再从任务重算', () => {
    expect(
      pendingHandlerIds({
        pending_assignee_ids: [268],
        tasks: [{ assignee_id: 99, task_type: 'approve', status: 'pending' }],
      }),
    ).toEqual([268]);
  });

  it('已结束、没有待办时为空', () => {
    expect(pendingHandlerIds({ pending_assignee_ids: [] })).toEqual([]);
    expect(
      pendingHandlerIds({
        tasks: [{ assignee_id: 268, task_type: 'approve', status: 'done' }],
      }),
    ).toEqual([]);
  });
});

import { describe, expect, it } from 'vitest';
import type { ApprovalRuntimeTask } from '@/service/api/approval-runtime';
import { TODO_TABS, todoSourceLabel, todoTabOf } from './todo-tabs';

function task(patch: Partial<ApprovalRuntimeTask> = {}): ApprovalRuntimeTask {
  return {
    id: 1,
    instance_id: 1,
    node_id: 'node_1',
    node_name: '审核节点',
    assignee_id: 10,
    task_type: 'approve',
    status: 'pending',
    action: null,
    comment: null,
    seq: 1,
    created_at: null,
    completed_at: null,
    ...patch,
  };
}

describe('todoTabOf', () => {
  it('轮到我审的落在待审批', () => {
    expect(todoTabOf(task())).toBe('approve');
  });

  it('转交来的仍是待审批：动作和常规审批一样', () => {
    expect(todoTabOf(task({ source: 'transfer' }))).toBe('approve');
  });

  it('退回到中间节点建的待办落在退回', () => {
    expect(todoTabOf(task({ source: 'rollback' }))).toBe('rollback');
  });

  it('发起人的重提待办落在退回，且不依赖 source', () => {
    expect(todoTabOf(task({ task_type: 'resubmit' }))).toBe('rollback');
  });

  it('加签来的落在加签', () => {
    expect(todoTabOf(task({ sign_mode: 'before' }))).toBe('addsign');
  });

  it('每条待办都能落进某一格，不会漏在标签之外', () => {
    const keys = TODO_TABS.map((t) => t.key);
    const samples = [
      task(),
      task({ source: 'transfer' }),
      task({ source: 'rollback' }),
      task({ task_type: 'resubmit' }),
      task({ sign_mode: 'after' }),
    ];
    for (const t of samples) expect(keys).toContain(todoTabOf(t));
  });
});

describe('todoSourceLabel', () => {
  it('常规待办不标来源', () => {
    expect(todoSourceLabel(task())).toBe('');
  });

  it('转交和退回各自标出来', () => {
    expect(todoSourceLabel(task({ source: 'transfer' }))).toBe('他人转交');
    expect(todoSourceLabel(task({ source: 'rollback' }))).toBe('被退回');
    expect(todoSourceLabel(task({ task_type: 'resubmit' }))).toBe('被退回');
  });

  it('加签连方向一起标', () => {
    expect(todoSourceLabel(task({ sign_mode: 'before' }))).toBe('前加签');
    expect(todoSourceLabel(task({ sign_mode: 'after' }))).toBe('后加签');
    expect(todoSourceLabel(task({ sign_mode: 'parallel' }))).toBe('加签');
  });
});

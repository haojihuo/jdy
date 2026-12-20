import type { ApprovalRuntimeTask } from '@/service/api/approval-runtime';
import { signLabel } from './sign-mode';

/**
 * 待办按「这条单子为什么在我手上」分标签，不按实例状态分。
 *
 * 实例状态答的是另一个问题——单子走到哪一步了。用它分标签会分出「已拒绝」这种
 * 永远空着的格子（拒绝的同时待办就作废了），而真正该分开的两拨人反倒挤在一起：
 * 轮到我审的、被人打回给我的、别人请我来看一眼的，动作和心态都不一样。
 */
export const TODO_TABS = [
  { key: 'all', label: '全部' },
  { key: 'approve', label: '待审批' },
  { key: 'rollback', label: '退回' },
  { key: 'addsign', label: '加签' },
] as const;

export type TodoTabKey = (typeof TODO_TABS)[number]['key'];

/** 一条待办只落一格；三者互斥——加签任务不带 source，退回建的任务不带 sign_mode */
export function todoTabOf(task: ApprovalRuntimeTask): Exclude<TodoTabKey, 'all'> {
  // 重提待办只可能因退回而生，后端补 source 之前的老数据也认得出来
  if (task.source === 'rollback' || task.task_type === 'resubmit') return 'rollback';
  if (task.sign_mode) return 'addsign';
  return 'approve';
}

/** 混在「全部」里时光看标题分不出这条是怎么来的，给非常规来源标一行 */
export function todoSourceLabel(task: ApprovalRuntimeTask): string {
  if (task.sign_mode) return signLabel(task.sign_mode);
  if (task.source === 'transfer') return '他人转交';
  return todoTabOf(task) === 'rollback' ? '被退回' : '';
}

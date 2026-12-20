import { fetchMyPendingTodoCount } from '@/service/api/approval-runtime';

/** 与「我的待办」一致：待审 + 退回重提 */
export async function fetchHomeTodoCount(): Promise<number> {
  return fetchMyPendingTodoCount();
}

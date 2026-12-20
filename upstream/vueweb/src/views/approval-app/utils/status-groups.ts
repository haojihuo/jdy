/**
 * 审批列表的分组词表：一处定义，四个页面共用。
 *
 * 分组名和徽标上的单条状态名是两个层级，不能混用同一个词。徽标要精确到
 * 「已完成 / 已拒绝 / 已撤回 / 已取消」，标签只问「走完了没有」——拿「已完成」
 * 当分组名，同一个词就同时指了「通过了」和「结束了」两件事。
 *
 * 所以分组固定这两个说法：审批中、已结束。别再冒出「进行中」这类同义词。
 */

export const STATUS_GROUP_LABEL = {
  running: '审批中',
  done: '已结束',
} as const;

export type ApprovalStatusGroup = keyof typeof STATUS_GROUP_LABEL;

/** 认得出的终态。没见过的状态一律当成还没走完，免得被埋进「已结束」再没人看 */
const FINISHED = ['approved', 'rejected', 'revoked', 'cancelled'];

export function approvalStatusGroupOf(status: string): ApprovalStatusGroup {
  return FINISHED.includes(status) ? 'done' : 'running';
}

/** 我的已办、抄送我的：单子跟我没关系了，只关心走完没有 */
export const STATUS_GROUP_TABS = [
  { key: 'all', label: '全部' },
  { key: 'running', label: STATUS_GROUP_LABEL.running },
  { key: 'done', label: STATUS_GROUP_LABEL.done },
] as const;

export type StatusGroupTabKey = (typeof STATUS_GROUP_TABS)[number]['key'];

export function matchesStatusGroupTab(status: string, tab: StatusGroupTabKey): boolean {
  return tab === 'all' || approvalStatusGroupOf(status) === tab;
}

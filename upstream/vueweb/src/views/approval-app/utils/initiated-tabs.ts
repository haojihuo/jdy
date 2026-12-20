/**
 * 我发起的：按「球在谁脚下」分标签，不按状态枚举分。
 *
 * 状态一共七种，按枚举一格一格地摆，摆得出来的只有发起人最不关心的那几个终态，
 * 而退回、暂停这两种「卡在他自己手上」的反倒没格子可去，只能在「全部」里翻。
 * 他打开这一页问的是「哪些要我动手、哪些等着就行、哪些了结了」，就按这个分。
 */

import { STATUS_GROUP_LABEL, approvalStatusGroupOf } from './status-groups';

export const INITIATED_TABS = [
  { key: 'all', label: '全部' },
  { key: 'mine', label: '待我处理' },
  { key: 'running', label: STATUS_GROUP_LABEL.running },
  { key: 'done', label: STATUS_GROUP_LABEL.done },
] as const;

export type InitiatedTabKey = (typeof INITIATED_TABS)[number]['key'];

/** 球在发起人自己脚下：退回等他改完重提，暂停等他撤回重发 */
const NEEDS_INITIATOR = ['returned', 'paused'];

/**
 * 退回和暂停本来也属于「审批中」，这里把它们提到单独一格。
 *
 * 只有发起人自己这一页做这个拆分——单子卡在他手上，混在一堆等别人审的里面就看不见了。
 * 已办和抄送那两页他管不着，仍按「审批中 / 已结束」两组来分。
 */
export function initiatedTabOf(status: string): Exclude<InitiatedTabKey, 'all'> {
  if (NEEDS_INITIATOR.includes(status)) return 'mine';

  return approvalStatusGroupOf(status);
}

/**
 * 卡在发起人这儿的两种单子，能做的事不一样：退回的改完直接重提，暂停的只能撤回重发。
 * 标签把它们并在一格，具体怎么办就得在列表项上说清楚。
 */
export function initiatedActionHint(status: string): string {
  if (status === 'returned') return '已退回，改完可重新提交';
  if (status === 'paused') return '流程卡住，需撤回后重新发起';

  return '';
}

/** 流程已经不站在任何节点上时，用状态本身交代单子停在哪一步 */
const ENDED_NODE_NAME: Record<string, string> = {
  approved: '流程结束',
  rejected: '已拒绝',
  returned: '已退回',
  revoked: '已撤回',
  cancelled: '已终止',
  paused: '流程卡住',
};

export function initiatedEndedNodeName(status: string): string {
  return ENDED_NODE_NAME[status] || '';
}

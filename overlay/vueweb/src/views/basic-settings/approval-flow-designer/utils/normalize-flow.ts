import { normalizeEmptyPolicy, normalizeFieldVisibility } from '../types';
import type { ApprovalNode, ButtonKey, ConditionNode, FlowNode } from '../types';
import { pruneBrokenFlowNodes } from './flow-nodes';

/** 旧数据无 enabled 时：同意/拒绝默认开，其余默认关（与新建节点一致） */
const DEFAULT_BUTTON_ENABLED: Record<ButtonKey, boolean> = {
  approve: true,
  reject: true,
  transfer: false,
  addSign: false,
  rollback: false,
};

/** 撤回曾经错放在节点按钮里（从未实现），已挪到流程设置，老数据里的这项直接丢掉 */
const DROPPED_BUTTON_KEYS = new Set(['revoke']);

/** 早期字段权限只有可见/隐藏两档，可见即现在的只读；非法值一并归到只读 */
function normalizeFieldPerms(node: ApprovalNode): void {
  if (!Array.isArray(node.fields)) return;
  for (const perm of node.fields) {
    perm.visibility = normalizeFieldVisibility(perm.visibility);
  }
}

function normalizeApprovalButtons(node: ApprovalNode): void {
  if (!Array.isArray(node.buttons)) return;
  const dropped = node.buttons.filter((btn) => DROPPED_BUTTON_KEYS.has(btn.key));
  for (const btn of dropped) {
    node.buttons.splice(node.buttons.indexOf(btn), 1);
  }
  for (const btn of node.buttons) {
    if (typeof btn.enabled !== 'boolean') {
      btn.enabled = DEFAULT_BUTTON_ENABLED[btn.key] ?? false;
    }
    // 退回的三项配置是后加的，老版本流程里没有，补默认值否则面板绑不上
    if (btn.key === 'rollback') {
      btn.scope ??= 'all_before';
      btn.resumeMode ??= 'restart';
      btn.commentRequired ??= true;
    }
    // 转交、加签的候选人同理，老流程里没有这一项
    if (btn.key === 'transfer' || btn.key === 'addSign') {
      btn.candidates ??= [];
    }
  }
}

/** 高级设置整块可能缺失（很老的快照），补齐后再把空审批人策略归一化 */
function normalizeAdvanced(node: ApprovalNode): void {
  node.advanced ??= { autoApprove: [], emptyPolicy: 'pause', emptyPolicyMembers: [] };
  node.advanced.autoApprove ??= [];
  node.advanced.emptyPolicyMembers ??= [];
  node.advanced.emptyPolicy = normalizeEmptyPolicy(node.advanced.emptyPolicy);
}

/** 手写签名是后加的，老流程里没有；关着的时候必填没有意义，一并清掉 */
function normalizeSignature(node: ApprovalNode): void {
  const enabled = node.signature?.enabled === true;
  node.signature = { enabled, required: enabled && node.signature?.required === true };
}

function normalizeConditionBranches(node: ConditionNode): void {
  for (const branch of node.branches) {
    const b = branch as unknown as { condition?: { logic?: string; rules?: unknown[] } };
    if (!b.condition || !Array.isArray(b.condition.rules)) {
      b.condition = { logic: 'all', rules: [] };
    }
    normalizeFlowNodes(branch.children);
  }
}

/**
 * 兼容早期数据：条件分支 structure + 按钮 enabled；并清掉删条件后留下的空壳。
 *
 * 原地修改。设计器页面加载版本时用它，AI 工作台把蓝图里的流程画上画布前也用它 ——
 * 两边看到的必须是同一份归一化结果，否则同一条流程在两个地方长得不一样。
 */
export function normalizeFlowNodes(nodes: FlowNode[]): void {
  pruneBrokenFlowNodes(nodes);
  for (const node of nodes) {
    if (node.type === 'approval') {
      normalizeApprovalButtons(node);
      normalizeFieldPerms(node);
      normalizeAdvanced(node);
      normalizeSignature(node);
    } else if (node.type === 'condition') {
      normalizeConditionBranches(node);
    }
  }
}

/**
 * jdy2 overlay 新增文件（需求 4 流转设置，product/47）：审批应用这一侧认节点类型。
 *
 * 节点类型存在流程快照的节点上（kind: notify 告知确认 / handle 下发办理，缺省为审批），
 * 待办列表的每一行由 workflow-service 补 node_kind 和催办信息（Jdy2FlowKindTap）。
 */
import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '@/service/request/shared';

export type FlowNodeKind = 'approve' | 'notify' | 'handle';

interface SnapshotNode {
  id?: string;
  type?: string;
  kind?: string;
  notify?: { commentRequired?: boolean };
  branches?: Array<{ children?: SnapshotNode[] }>;
}

function findNode(nodes: unknown, nodeId: string): SnapshotNode | null {
  if (!Array.isArray(nodes) || !nodeId) return null;
  for (const raw of nodes as SnapshotNode[]) {
    if (!raw || typeof raw !== 'object') continue;
    if (raw.id === nodeId) return raw;
    for (const b of raw.branches ?? []) {
      const hit = findNode(b?.children, nodeId);
      if (hit) return hit;
    }
  }
  return null;
}

export function normalizeKind(raw: unknown): FlowNodeKind {
  return raw === 'notify' || raw === 'handle' ? raw : 'approve';
}

export function readNodeKind(snapshot: { nodes?: unknown[] } | null | undefined, nodeId: string): FlowNodeKind {
  return normalizeKind(findNode(snapshot?.nodes, nodeId)?.kind);
}

export function readCommentRequired(snapshot: { nodes?: unknown[] } | null | undefined, nodeId: string): boolean {
  const node = findNode(snapshot?.nodes, nodeId);
  return normalizeKind(node?.kind) !== 'approve' && node?.notify?.commentRequired === true;
}

export interface KindView {
  kind: FlowNodeKind;
  /** 主按钮 */
  approveLabel: string;
  /** 是否显示拒绝按钮 */
  canReject: boolean;
  /** 成功提示 */
  doneText: string;
  /** 意见框的标题和占位 */
  commentTitle: string;
  commentLabel: string;
  commentPlaceholder: string;
  /** 待办列表里节点名前的标记 */
  tag: string;
}

const VIEWS: Record<FlowNodeKind, KindView> = {
  approve: {
    kind: 'approve',
    approveLabel: '同意',
    canReject: true,
    doneText: '已同意',
    commentTitle: '同意',
    commentLabel: '同意意见（可选）',
    commentPlaceholder: '审批意见',
    tag: '',
  },
  notify: {
    kind: 'notify',
    approveLabel: '确认收到',
    canReject: false,
    doneText: '已确认收到',
    commentTitle: '确认收到',
    commentLabel: '意见',
    commentPlaceholder: '如：已阅，周五前整改',
    tag: '告知确认',
  },
  handle: {
    kind: 'handle',
    approveLabel: '办完提交',
    canReject: false,
    doneText: '已提交',
    commentTitle: '办完提交',
    commentLabel: '办理情况',
    commentPlaceholder: '写一下办了什么、结果如何',
    tag: '下发办理',
  },
};

/** $commentRequired 时把「（可选）」换成「（必填）」 */
export function kindView(kind: FlowNodeKind, commentRequired = false): KindView {
  const v = VIEWS[kind];
  if (kind === 'approve') return v;
  return { ...v, commentLabel: `${v.commentLabel}${commentRequired ? '（必填）' : '（可选）'}` };
}

/** 下发办理节点上，拒绝按钮按节点配置决定（默认关）；告知确认一律不出拒绝 */
export function rejectEnabled(snapshot: { nodes?: unknown[] } | null | undefined, nodeId: string): boolean {
  const node = findNode(snapshot?.nodes, nodeId) as (SnapshotNode & { buttons?: Array<{ key?: string; enabled?: boolean }> }) | null;
  const kind = normalizeKind(node?.kind);
  if (kind === 'approve') return true;
  if (kind === 'notify') return false;
  const btn = (node?.buttons ?? []).find((b) => b?.key === 'reject');
  return btn ? btn.enabled !== false : false;
}

/** 待办行：节点名前加「【告知确认】」，被催办过再加「（已催办 N 次）」 */
export function todoNodeLabel(
  task: { node_kind?: string; jdy2_remind_count?: number; source?: string | null },
  nodeName: string,
): string {
  const tag = VIEWS[normalizeKind(task.node_kind)].tag;
  const escalated = task.source === 'escalate' ? '（超时升级给你）' : '';
  const count = Number(task.jdy2_remind_count || 0);
  const reminded = count > 0 ? `（已催办${count > 1 ? ` ${count} 次` : ''}）` : '';
  return `${tag ? `【${tag}】` : ''}${nodeName}${escalated}${reminded}`;
}

/** 发起人提醒还没处理的人；10 分钟内只能一次，后端判断 */
export async function remindApprovalInstance(input: {
  instanceId: number;
  systemId: number;
}): Promise<{ reminded: number[]; node_id: string | null }> {
  const h: Record<string, string> = { 'Content-Type': 'application/json' };
  const auth = getAuthorization();
  if (auth) h.Authorization = auth;
  const res = await axios.post(
    `${getServiceBaseURL()}/api/v1/approval-runtime/instances/${input.instanceId}/remind`,
    { system_id: input.systemId },
    { headers: h },
  );
  return res.data;
}

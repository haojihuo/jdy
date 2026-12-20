/**
 * jdy2 overlay 新增文件（需求 4 流转设置，product/47）：流转节点的类型与向下发起的来源。
 *
 * 节点仍是 type: 'approval'，用可选的 kind 区分：
 *   approve（缺省）审批 / notify 告知确认 / handle 下发办理
 * 老流程没有 kind，按审批处理，后端同一口径（workflow-service App\Jdy2\FlowNodeKinds）。
 */
import type {
  ApprovalNode,
  ButtonItem,
  FlowNode,
  Jdy2NodeKind,
  Jdy2NotifyConfig,
  SourceConfig,
} from '../types';

export type { Jdy2NodeKind, Jdy2NotifyConfig };

/** 「+」菜单里能插的类型（approval / condition 之外的两种） */
export type Jdy2InsertKind = 'notify' | 'handle';

export function isJdy2InsertKind(type: string): type is Jdy2InsertKind {
  return type === 'notify' || type === 'handle';
}

export function kindOf(node: Pick<ApprovalNode, 'kind'> | null | undefined): Jdy2NodeKind {
  return node?.kind === 'notify' || node?.kind === 'handle' ? node.kind : 'approve';
}

export interface KindText {
  /** 节点类型名 */
  name: string;
  /** 处理人叫什么：审批人 / 确认人 / 办理人 */
  people: string;
  /** 多人策略的三个说法 */
  all: string;
  any: string;
  order: string;
  strategyLabel: string;
  /** 卡片上的小标签；审批不显示 */
  tag: string;
}

export const KIND_TEXT: Record<Jdy2NodeKind, KindText> = {
  approve: {
    name: '审批',
    people: '审批人',
    all: '会签（需全部同意）',
    any: '或签（任意一人同意）',
    order: '依次审批',
    strategyLabel: '多人审批策略',
    tag: '',
  },
  notify: {
    name: '告知确认',
    people: '确认人',
    all: '全部确认后继续',
    any: '任意一人确认即继续',
    order: '依次确认',
    strategyLabel: '多人确认方式',
    tag: '告知确认',
  },
  handle: {
    name: '下发办理',
    people: '办理人',
    all: '全部办完后继续',
    any: '任意一人办完即继续',
    order: '依次办理',
    strategyLabel: '多人办理方式',
    tag: '下发办理',
  },
};

export function kindText(node: Pick<ApprovalNode, 'kind'> | null | undefined): KindText {
  return KIND_TEXT[kindOf(node)];
}

export function createNotifyConfig(): Jdy2NotifyConfig {
  return { commentRequired: false, deadlineHours: 0, onTimeout: 'remind', escalateMembers: [] };
}

/** 老数据或 AI 生成的节点可能缺项，补齐后面板才绑得上 */
export function ensureKindDefaults(node: ApprovalNode): void {
  if (kindOf(node) === 'approve') return;
  const cfg = (node.notify ?? {}) as Partial<Jdy2NotifyConfig>;
  node.notify = {
    commentRequired: cfg.commentRequired === true,
    deadlineHours: Number(cfg.deadlineHours) > 0 ? Number(cfg.deadlineHours) : 0,
    onTimeout:
      cfg.onTimeout === 'autoPass' || cfg.onTimeout === 'escalate' ? cfg.onTimeout : 'remind',
    escalateMembers: Array.isArray(cfg.escalateMembers) ? cfg.escalateMembers : [],
  };
}

function button(key: ButtonItem['key'], name: string, label: string, enabled: boolean): ButtonItem {
  return { key, name, label, enabled };
}

/**
 * 把一个新建的审批节点改造成告知确认 / 下发办理。
 *
 * 默认「为空时流程暂停」：下属没解析出来（发起人不是负责人、部门没人）时静默跳过，
 * 等于通知没发出去还当发了。
 */
export function toKindNode(node: ApprovalNode, kind: Jdy2InsertKind): ApprovalNode {
  node.kind = kind;
  node.notify = createNotifyConfig();
  node.advanced.emptyPolicy = 'pause';
  if (kind === 'notify') {
    node.name = '告知确认';
    node.buttons = [
      button('approve', '确认', '确认收到', true),
      button('reject', '拒绝', '拒绝', false),
      { ...button('transfer', '转交', '转交', false), candidates: [] },
    ];
  } else {
    node.name = '下发办理';
    node.buttons = [
      button('approve', '办完提交', '办完提交', true),
      button('reject', '拒绝', '拒绝', false),
      { ...button('transfer', '转交', '转交', false), candidates: [] },
      {
        ...button('rollback', '退回', '退回给发起人', true),
        scope: 'all_before',
        resumeMode: 'current',
        commentRequired: true,
      },
    ];
  }
  return node;
}

/** 下发办理后面自动带的「发起人验收」：发起人本人、审批语义、不套自动审批 */
export function toBackToInitiatorNode(node: ApprovalNode): ApprovalNode {
  node.name = '发起人验收';
  node.approver.mode = 'initiator';
  node.advanced.autoApprove = [];
  node.advanced.emptyPolicy = 'pause';
  return node;
}

/** 按钮属性页签里显示哪些按钮：告知确认不能驳回、退回、加签；下发办理不能加签 */
export function visibleButtons(node: ApprovalNode): ButtonItem[] {
  const kind = kindOf(node);
  if (kind === 'notify') {
    return node.buttons.filter((b) => b.key === 'approve' || b.key === 'transfer');
  }
  if (kind === 'handle') {
    return node.buttons.filter((b) => b.key !== 'addSign');
  }
  return node.buttons;
}

/** 两种向下来源的卡片摘要；不是这两种返回空串 */
export function downwardSummary(cfg: SourceConfig): string {
  const sub = cfg.includeChildDepts ? '（含下级部门）' : '';
  if (cfg.mode === 'subordinates') {
    return cfg.subordinateScope === 'childLeaders'
      ? `发起人的下级部门负责人${cfg.includeChildDepts ? '（所有下级）' : ''}`
      : `发起人的下属${sub}`;
  }
  if (cfg.mode === 'deptMembers') {
    const names = (cfg.depts ?? []).map((d) => d.name).join('、');
    if (!names) return '请选择部门';
    return `${names}${cfg.deptPick === 'leaders' ? '的负责人' : '的成员'}${sub}`;
  }
  return '';
}

/** 流程里有没有用到新节点 / 新来源（保存前提示用） */
export function usesJdy2Kinds(nodes: FlowNode[]): boolean {
  for (const node of nodes) {
    if (node.type === 'condition') {
      if (node.branches.some((b) => usesJdy2Kinds(b.children))) return true;
    } else if (kindOf(node) !== 'approve') {
      return true;
    }
  }
  return false;
}

import {
  type ComputedRef,
  type InjectionKey,
  type Ref,
  computed,
  inject,
  reactive,
  ref,
} from 'vue';
import type {
  ApprovalNode,
  CcConfig,
  ConditionBranch,
  ConditionNode,
  ConditionRule,
  FlowModel,
  FlowNode,
  FlowNodeType,
  SelectedTarget,
} from './types';
import { pruneBrokenFlowNodes } from './utils/flow-nodes';
import { OTHERWISE_NAME, insertBeforeOtherwise } from './utils/otherwise'; // jdy2-p4: otherwise import
import { isJdy2InsertKind, toBackToInitiatorNode, toKindNode } from './utils/node-kind'; // jdy2-r4: node kinds import

/** 唯一 id 生成（应用运行时可用 Date.now，非 Workflow 沙箱） */
let seq = 0;
function uid(prefix: string): string {
  seq += 1;
  return `${prefix}_${Date.now().toString(36)}_${seq}`;
}

function defaultCcConfig(): CcConfig {
  return {
    mode: 'member',
    members: [],
    roles: [],
    memberFieldId: '',
    memberFieldLabel: '',
    memberFieldMulti: false,
    deptLeaderLevel: 1,
  };
}

export function createApprovalNode(): ApprovalNode {
  return {
    id: uid('appr'),
    type: 'approval',
    name: '审核节点',
    approver: {
      mode: 'member',
      members: [],
      roles: [],
      memberFieldId: '',
      memberFieldLabel: '',
      memberFieldMulti: false,
      deptLeaderLevel: 1,
      strategy: 'all',
    },
    cc: defaultCcConfig(),
    fields: [],
    buttons: [
      { key: 'approve', name: '同意', label: '同意', enabled: true },
      { key: 'reject', name: '拒绝', label: '拒绝', enabled: true },
      { key: 'transfer', name: '转交', label: '转交', enabled: false, candidates: [] },
      { key: 'addSign', name: '加签', label: '加签', enabled: false, candidates: [] },
      {
        key: 'rollback',
        name: '退回',
        label: '退回',
        enabled: false,
        scope: 'all_before',
        resumeMode: 'restart',
        commentRequired: true,
      },
    ],
    advanced: { autoApprove: [], emptyPolicy: 'skip', emptyPolicyMembers: [] },
    signature: { enabled: false, required: false },
  };
}

export function createConditionRule(): ConditionRule {
  return {
    id: uid('rule'),
    fieldId: '',
    fieldLabel: '',
    fieldType: '',
    isSubfield: false,
    operator: 'eq',
    value: '',
    value2: '',
    valueRefs: [],
    includeEmpty: false,
    includeSubDepts: false,
  };
}

function createBranch(index: number, isDefault = false): ConditionBranch {
  return {
    id: uid('branch'),
    name: isDefault ? OTHERWISE_NAME : `条件${index}`,
    priority: index,
    isDefault,
    condition: { logic: 'all', rules: [] },
    children: [],
  };
}

export function createConditionNode(): ConditionNode {
  return {
    id: uid('cond'),
    type: 'condition',
    name: '条件分支',
    branches: [createBranch(1), createBranch(2, true)],
  };
}

/**
 * jdy2-g1: new node pauses on empty —— 缺口 1（G1）：设计器里新加的审核节点「审批人为空时」默认「流程暂停」。
 * 默认审批人是「指定成员」，没选人 / 选的人离职时不能无声放行（自动跳过 = 没人审就通过）。
 * createApprovalNode 本身仍是 skip：查看器、老流程缺这一项时按 skip 补，和后端同一口径，老流程不动。
 */
export function createNewApprovalNode(): ApprovalNode {
  const node = createApprovalNode();
  node.advanced.emptyPolicy = 'pause';
  return node;
}

function createNode(type: FlowNodeType): FlowNode {
  if (isJdy2InsertKind(type)) return toKindNode(createApprovalNode(), type); // jdy2-r4: create kind node
  return type === 'approval' ? createNewApprovalNode() : createConditionNode(); // jdy2-g1: new node pauses on empty
}

export interface FlowDesignerContext {
  flow: FlowModel;
  /** 只读态（启用中的版本不可增删节点） */
  readonly: Ref<boolean>;
  selected: Ref<SelectedTarget | null>;
  selectedId: ComputedRef<string | null>;
  selectNode: (node: FlowNode) => void;
  selectBranch: (branch: ConditionBranch) => void;
  clearSelection: () => void;
  insertNode: (chain: FlowNode[], index: number, type: FlowNodeType) => void;
  removeNode: (chain: FlowNode[], node: FlowNode) => void;
  addBranch: (node: ConditionNode) => void;
  /** 给没有兜底的老流程补一条「其他情况」，由人点 */
  addDefaultBranch: (node: ConditionNode) => void;
  removeBranch: (node: ConditionNode, branch: ConditionBranch) => void;
}

export const flowDesignerKey: InjectionKey<FlowDesignerContext> = Symbol('flowDesigner');

export function createFlowDesigner(initial: FlowModel): FlowDesignerContext {
  const flow = reactive(initial) as FlowModel;
  const readonly = ref(false);
  const selected = ref<SelectedTarget | null>(null);

  const selectedId = computed<string | null>(() => selected.value?.data.id ?? null);

  function selectNode(node: FlowNode): void {
    selected.value = { kind: 'node', data: node };
  }

  function selectBranch(branch: ConditionBranch): void {
    selected.value = { kind: 'branch', data: branch };
  }

  function clearSelection(): void {
    selected.value = null;
  }

  function insertNode(chain: FlowNode[], index: number, type: FlowNodeType): void {
    if (readonly.value) return;
    const node = createNode(type);
    chain.splice(index, 0, node);
    // jdy2-r4: back to initiator —— 下发办理默认带一个「发起人验收」，下属办完回到发起人；不要可以删掉
    if (type === 'handle') chain.splice(index + 1, 0, toBackToInitiatorNode(createApprovalNode()));
    // 条件分支不自动选中（其分支头才是配置入口）；其余节点插入后选中
    if (node.type !== 'condition') selectNode(node);
  }

  function removeNode(chain: FlowNode[], node: FlowNode): void {
    if (readonly.value) return;
    const idx = chain.findIndex((n) => n.id === node.id);
    if (idx === -1) return;
    chain.splice(idx, 1);
    pruneBrokenFlowNodes(chain);
    if (selected.value && isDescendantSelected(node, selected.value)) clearSelection();
  }

  function addBranch(node: ConditionNode): void {
    if (readonly.value) return;
    insertBeforeOtherwise(node.branches, createBranch(node.branches.length + 1));
  }

  function addDefaultBranch(node: ConditionNode): void {
    if (readonly.value || node.branches.some((b) => b.isDefault)) return;
    const branch = createBranch(Math.max(0, ...node.branches.map((b) => b.priority ?? 0)) + 1, true);
    node.branches.push(branch);
    selectBranch(node.branches[node.branches.length - 1]);
  }

  function removeBranch(node: ConditionNode, branch: ConditionBranch): void {
    if (readonly.value) return;
    if (branch.isDefault || node.branches.length <= 2) return; // 「其他情况」不能删；条件分支至少保留 2 条
    const idx = node.branches.findIndex((b) => b.id === branch.id);
    if (idx === -1) return;
    node.branches.splice(idx, 1);
    if (selected.value?.data.id === branch.id) clearSelection();
  }

  return {
    readonly,
    flow,
    selected,
    selectedId,
    selectNode,
    selectBranch,
    clearSelection,
    insertNode,
    removeNode,
    addBranch,
    addDefaultBranch,
    removeBranch,
  };
}

/** 判断被删节点子树是否包含当前选中目标（删条件节点时连带清空选中） */
function isDescendantSelected(node: FlowNode, sel: SelectedTarget): boolean {
  if (node.id === sel.data.id) return true;
  if (node.type === 'condition') {
    return node.branches.some(
      (b) => b.id === sel.data.id || b.children.some((c) => isDescendantSelected(c, sel)),
    );
  }
  return false;
}

export function useFlowDesigner(): FlowDesignerContext {
  const ctx = inject(flowDesignerKey);
  if (!ctx) throw new Error('useFlowDesigner must be used within the approval flow designer');
  return ctx;
}

/** AI 鼠标搭审批流：动作、参数、回执。文字版在 product/37 第 6 节「D5」。 */
import type { FieldVisibility, FlowNode, FlowSettings } from '@/views/basic-settings/approval-flow-designer/types';

/** AI 能做的全部动作。没有「启用」「删除版本」「新建版本」——这些只能由人点。流程的连线是设计器按顺序自己画的，没有单独的动作 */
export type ApprovalActionName =
  | 'approval.open'
  | 'approval.add_node'
  | 'approval.set_approver'
  | 'approval.set_fields'
  | 'approval.add_condition'
  | 'approval.set_branch'
  | 'approval.save_draft'
  | 'approval.verify';

export type ApproverSource = 'member' | 'memberField' | 'initiator' | 'deptLeader';
export type ApproveStrategy = 'all' | 'any' | 'order';

export interface OpenParams {
  system_app_id: number;
  column_id: number;
  /** 只用来写说明，找栏目一律按编号 */
  column_name?: string;
}

/** 放在哪：in = 主线或某条分支；after = 排在谁后面，不填就是最前面 */
export interface PlaceParams {
  in?: string;
  after?: string;
}

export interface AddNodeParams extends PlaceParams {
  /** 这个节点在整份计划里的代号，后面的步骤靠它指认 */
  key: string;
  name: string;
}

export interface SetApproverParams {
  node: string;
  source: ApproverSource;
  /** source=member。id 是成员编号（iam_user_id），和选人弹窗、权限表同一口径 */
  members?: { id: number; name: string }[];
  /** source=memberField：本表单里成员类字段的编号 */
  field_id?: string;
  /** source=deptLeader：1 = 发起人所在部门 */
  level?: number;
  strategy?: ApproveStrategy;
}

/** 这个节点的审批人对表单字段能做什么。没提到的字段保持「只读」 */
export interface SetFieldsParams {
  node: string;
  /** editable 可以改；readonly 只能看；hidden 看不到。明细表整张设完，再设里面的列 */
  fields: { field_id: string; access: FieldVisibility }[];
}

export interface BranchSpec {
  key: string;
  name: string;
  /** 兜底分支：前面都不符合时走这条。必须有且只有一条，必须排最后 */
  fallback?: boolean;
}

export interface AddConditionParams {
  key: string;
  /** 第一版只支持主线上的一层条件 */
  after?: string;
  branches: BranchSpec[];
}

export interface RuleSpec {
  field_id: string;
  op: string;
  value?: string;
  value2?: string;
}

export interface SetBranchParams {
  branch: string;
  /** 兜底分支填 true，不用给条件：直接用设计器的「其他情况」 */
  fallback?: boolean;
  logic?: 'all' | 'any';
  rules?: RuleSpec[];
}

export interface ApprovalStep {
  id: string;
  action: ApprovalActionName;
  params: any;
}

export interface FlowContent {
  nodes: FlowNode[];
  settings: FlowSettings;
}

/** 设计器当前的样子，只读 */
export interface ApprovalState {
  systemAppId: number | null;
  columnId: number | null;
  columnName: string;
  /** 打开着的版本；还没保存过是 null */
  flowId: number | null;
  version: number;
  status: 'draft' | 'active' | 'history';
  loading: boolean;
  saving: boolean;
  dirty: boolean;
  selectedId: string | null;
  flow: FlowContent;
  /** 最近一次保存（或打开）时的内容 */
  saved: FlowContent;
}

export interface ApprovalReceipt {
  /** done 做了；skipped 本来就是这样；taken_over 人改过或删掉了，以人为准，没动 */
  status: 'done' | 'skipped' | 'taken_over';
  note: string;
  /** 这一步新增的：代号 → 设计器里的真实编号。要存下来，刷新后靠它认出自己建的东西 */
  refs: Record<string, string>;
  /** 这一步新写的值，用来分辨后来是不是人改的 */
  written: Record<string, string>;
  /** 撤销用：动手前、做完后的画布 */
  before: string;
  after: string;
  /** 动手前的代号和写入记录，撤销时一起退回去 */
  prior: { refs: Record<string, string | null>; written: Record<string, string> };
  data?: Record<string, unknown>;
}

/** 第 6.6 节的失败码 */
export type ReceiptCode =
  | 'TARGET_NOT_FOUND'
  | 'BLOCKED'
  | 'TIMEOUT'
  | 'NETWORK'
  | 'INVALID'
  | 'CONFLICT'
  | 'FORBIDDEN'
  | 'UNSUPPORTED'
  | 'PRECHECK';

const CODES = {
  target_missing: 'TARGET_NOT_FOUND',
  column_missing: 'TARGET_NOT_FOUND',
  member_not_found: 'TARGET_NOT_FOUND',
  field_missing: 'TARGET_NOT_FOUND',
  covered: 'BLOCKED',
  not_applied: 'TIMEOUT',
  save_unknown: 'TIMEOUT',
  save_network: 'NETWORK',
  save_failed: 'INVALID',
  member_frozen: 'INVALID',
  member_unusable: 'INVALID',
  coverage: 'INVALID',
  incomplete: 'INVALID',
  conflict: 'CONFLICT',
  save_mismatch: 'CONFLICT',
  denied: 'FORBIDDEN',
  human_only: 'FORBIDDEN',
  unsupported: 'UNSUPPORTED',
  bad_params: 'UNSUPPORTED',
  target_disabled: 'PRECHECK',
  option_disabled: 'PRECHECK',
  designer_closed: 'PRECHECK',
  readonly: 'PRECHECK',
  occupied: 'PRECHECK',
  ref_missing: 'PRECHECK',
  unsaved: 'PRECHECK',
} as const satisfies Record<string, ReceiptCode>;

export type ApprovalErrorReason = keyof typeof CODES;

/** message 是给用户看的大白话；retryable = 原样再试一次有没有意义；gateway = 网关给的 CUBE_* 码（有的话） */
export class ApprovalActionError extends Error {
  readonly code: ReceiptCode;

  constructor(
    public reason: ApprovalErrorReason,
    message: string,
    public retryable = false,
    public gateway = '',
  ) {
    super(message);
    this.name = 'ApprovalActionError';
    this.code = CODES[reason];
  }
}

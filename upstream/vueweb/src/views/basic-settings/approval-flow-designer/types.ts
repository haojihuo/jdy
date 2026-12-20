/**
 * 审批流设计器 · 流程数据模型
 *
 * 采用「嵌套链式」结构（而非原型的 nodes+nextIds 扁平图）：
 * - 一条流程 = 一条主链 FlowNode[]（开始/结束为固定端点，不入数组）
 * - 条件分支节点内含多个分支，每个分支的 children 又是一条链，天然支持递归嵌套。
 * 该结构直接对应递归画布渲染，前端内存/本地持久化即可，暂不涉及后端。
 */

/**
 * 可插入的节点类型：仅「审核节点」与「条件分支」。
 * 抄送不是独立节点，而是审核节点设置里的「抄送人」页签（见 ApprovalNode.cc）。
 * 已去掉告知确认、并行网关。
 */
export type FlowNodeType = 'approval' | 'condition' | 'notify' | 'handle'; // jdy2-r4: node kinds type（notify / handle 只是插入时的选项，节点本身仍是 approval + kind）

/** 审批人来源 */
export type ApproverMode = 'member' | 'role' | 'memberField' | 'initiator' | 'deptLeader' | 'subordinates' | 'deptMembers'; // jdy2-r4: downward mode
/** 多人审批策略 */
export type ApproveStrategy = 'all' | 'any' | 'order';

export interface MemberRef {
  /** 平台 user_id（审批运行时口径）；历史数据可能误存 iam_user_id */
  id: string;
  name: string;
  /** 平台 user_id（与 id 一致时冗余存储，供运行时优先读取） */
  user_id?: number;
  /** iam_user_id（权限表口径，可选） */
  iam_user_id?: number;
}

export interface RoleRef {
  id: string;
  name: string;
}

/** 人员来源配置（审批人 / 抄送人共用同一套来源选项） */
export interface SourceConfig {
  mode: ApproverMode;
  members: MemberRef[];
  roles: RoleRef[];
  /** mode=memberField 时，选中的成员字段 id */
  memberFieldId: string;
  /** mode=memberField 时，所选成员字段名（展示用） */
  memberFieldLabel: string;
  /** mode=memberField 时，所选字段是否为成员多选（决定是否可能多人） */
  memberFieldMulti: boolean;
  /** mode=deptLeader 时，取发起人的第 N 级部门负责人（1-10） */
  deptLeaderLevel: number;
  /** jdy2-r4: downward fields。mode=deptMembers 时选的部门（org_dept.id） */
  depts?: { id: string; name: string }[];
  /** mode=deptMembers：members 全部成员 / leaders 只要负责人 */
  deptPick?: 'members' | 'leaders';
  /** mode=subordinates：childLeaders 下级部门负责人 / members 所负责部门的成员 */
  subordinateScope?: 'childLeaders' | 'members';
  /** 含下级部门 */
  includeChildDepts?: boolean;
}

/** 审批人配置 = 来源 + 多人审批策略 */
export interface ApproverConfig extends SourceConfig {
  strategy: ApproveStrategy;
}

/** 抄送人配置 = 与审批人一致的来源选项（无多人策略） */
export type CcConfig = SourceConfig;

/**
 * 审批节点上的字段权限。
 *
 * editable 审批人可直接改值；readonly 能看不能改；hidden 连值都不下发。
 * 历史数据里的 'visible' 等价于 readonly，读取时统一归一。
 */
export type FieldVisibility = 'editable' | 'readonly' | 'hidden';

/** 早期只有可见/隐藏两档，可见即现在的只读 */
export const LEGACY_VISIBLE = 'visible';

export function normalizeFieldVisibility(raw: unknown): FieldVisibility {
  return raw === 'editable' || raw === 'hidden' ? raw : 'readonly';
}

export interface FieldPerm {
  fieldId: string;
  label: string;
  visibility: FieldVisibility;
}

/**
 * 按钮属性：每个操作按钮可自定义显示名称，并可单独启用/关闭。
 *
 * 这里只放审批人在自己节点上能点的动作。撤回的主体是发起人、对象是整条实例，
 * 不归任何节点管，配置在流程设置里（见 FlowSettings.revokeRule）。
 */
export type ButtonKey = 'approve' | 'reject' | 'transfer' | 'addSign' | 'rollback';

/** 可退回到的范围：之前所有已通过的节点 / 仅上一节点 */
export type RollbackScope = 'all_before' | 'prev';

/**
 * 退回给发起人后，发起人重新提交时怎么走。
 *
 * restart 重新依次审批；current 直接回到执行退回的那个节点；
 * actor 设计时不定，由运行时点退回的审批人当场选前两者之一。
 */
export type RollbackResumeMode = 'restart' | 'current' | 'actor';

export interface ButtonItem {
  key: ButtonKey;
  /** 固定操作名（操作按钮列） */
  name: string;
  /** 显示名称（可自定义，显示名称列） */
  label: string;
  /** 是否在审批端展示该操作按钮 */
  enabled: boolean;
  /** 退回专用：可退回到的节点范围 */
  scope?: RollbackScope;
  /** 退回专用：退回给发起人后重新提交的审批逻辑 */
  resumeMode?: RollbackResumeMode;
  /** 退回专用：退回意见是否必填 */
  commentRequired?: boolean;
  /**
   * 转交 / 加签专用：审批人可以把待办交给谁、可以把谁加进来。
   *
   * 设计时圈定而不是运行时全员选：受让人和加签人都完整继承本节点的字段权限，
   * 放开成全员等于给了每个审批人一条把敏感字段甩给任意同事的路。
   * 候选为空时该节点的对应按钮不可用。
   *
   * 加签方式（前加签 / 后加签 / 新增负责人）不在这里配，由节点的多人审批策略决定。
   */
  candidates?: MemberRef[];
}

export type ButtonConfig = ButtonItem[];

/** 高级设置 */
export type AutoApprove = 'initiator' | 'adjacent';

/**
 * 审批人为空时怎么办。
 *
 * 曾经还有一项「转交给应用主管理员」（toAdmin），界面上能选但运行时从未实现、一直按
 * 自动跳过处理——配的人想的是「找个人兜底」，实际却是「当批过了」。该项已下线。
 */
export type EmptyApproverPolicy = 'skip' | 'toMember' | 'pause';

export interface AdvancedConfig {
  autoApprove: AutoApprove[];
  emptyPolicy: EmptyApproverPolicy;
  emptyPolicyMembers: MemberRef[];
}

/**
 * 老流程里的 toAdmin、以及任何不认识的取值，一律归到「流程暂停」。
 *
 * 不归到自动跳过：这两个选项后果相反，猜错的代价是把本该有人管的单子无声放行。
 * 归一化后面板选中的那一项就是运行时真会执行的那一项，和后端同一口径。
 */
export function normalizeEmptyPolicy(raw: unknown): EmptyApproverPolicy {
  if (raw === undefined || raw === null || raw === '') return 'skip';
  return raw === 'skip' || raw === 'toMember' || raw === 'pause' ? raw : 'pause';
}

/**
 * 撤回规则：发起人把已发出的单子收回来，收到什么程度为止。
 *
 * 这是一条单调的进度阈值，不是位置——流程越往前走撤回的代价越大，
 * 所以只有三档，不做「指定某几个节点可撤」那种会配出不单调组合的形式。
 *
 * none 不允许；before_approve 还没有人处理过时可撤；any 未结束就都可撤。
 */
export type RevokeRule = 'none' | 'before_approve' | 'any';

/** 流程级设置：主体是发起人或整条实例、不归任何单个节点管的配置都放这儿 */
export interface FlowSettings {
  revokeRule: RevokeRule;
}

export function createFlowSettings(): FlowSettings {
  return { revokeRule: 'none' };
}

/** 老流程没有 settings，非法值一并回落到最保守的「不允许撤回」 */
export function normalizeFlowSettings(raw: unknown): FlowSettings {
  const src = (raw ?? {}) as Partial<FlowSettings>;
  const rule = src.revokeRule;

  return {
    revokeRule: rule === 'before_approve' || rule === 'any' ? rule : 'none',
  };
}

/** 条件运算符（随字段类型提供不同子集） */
export type ConditionOperator =
  | 'eq'
  | 'ne'
  | 'in'
  | 'notIn'
  | 'contains'
  | 'notContains'
  /** 复选框：勾选里有期望值中的任意一个 */
  | 'containsAny'
  /** 复选框：勾选里同时有期望值中的每一个 */
  | 'containsAll'
  | 'gt'
  | 'lt'
  | 'gte'
  | 'lte'
  | 'between'
  | 'empty'
  | 'notEmpty';
/** 多条条件的组合方式：符合以下 所有 / 任一 */
export type ConditionLogic = 'all' | 'any';

/** 条件里选中的成员 / 部门，id 与表单字段存的口径一致 */
export interface ConditionValueRef {
  id: string;
  name: string;
}

export interface ConditionRule {
  id: string;
  fieldId: string;
  fieldLabel: string;
  /** 字段类型，决定可用运算符 */
  fieldType: string;
  /** 是否子表字段（子表按「存在满足的行」隐式判断，无需逐条选行） */
  isSubfield: boolean;
  operator: ConditionOperator;
  value: string;
  /** 范围运算（between）的结束值 */
  value2: string;
  /** 成员 / 部门回显；value 仍是逗号分隔的 id */
  valueRefs?: ConditionValueRef[];
  /** 等于任意一个等列表里勾了「未填写」 */
  includeEmpty?: boolean;
  /** 部门：动态包含下级部门 */
  includeSubDepts?: boolean;
}

/** 一个分支的条件组：多条规则 + 组合方式 */
export interface ConditionGroup {
  logic: ConditionLogic;
  rules: ConditionRule[];
}

/** 手写签名：开启后该节点的每个操作都带签名区；必填时不签不能提交 */
export interface SignatureConfig {
  enabled: boolean;
  required: boolean;
}

/** jdy2-r4: node kind types。流转节点类型：审批 / 告知确认 / 下发办理（product/47） */
export type Jdy2NodeKind = 'approve' | 'notify' | 'handle';

/** 告知确认 / 下发办理的附加设置；后端 App\Jdy2\FlowNodeKinds 读同一份 */
export interface Jdy2NotifyConfig {
  /** 确认 / 提交时必须填意见 */
  commentRequired: boolean;
  /** 限时（小时），0 = 不限时 */
  deadlineHours: number;
  /** 超时：提醒 / 自动确认 / 升级给指定的人 */
  onTimeout: 'remind' | 'autoPass' | 'escalate';
  escalateMembers: MemberRef[];
}

export interface ApprovalNode {
  id: string;
  type: 'approval';
  name: string;
  approver: ApproverConfig;
  cc: CcConfig;
  fields: FieldPerm[];
  buttons: ButtonConfig;
  advanced: AdvancedConfig;
  signature: SignatureConfig;
  /** jdy2-r4: node kind field。缺省为审批 */
  kind?: Jdy2NodeKind;
  notify?: Jdy2NotifyConfig;
}

export interface ConditionBranch {
  id: string;
  name: string;
  /** 优先级，数字越小越先匹配 */
  priority: number;
  /** 默认分支（否则/其它情况），无需配置条件 */
  isDefault: boolean;
  condition: ConditionGroup;
  children: FlowNode[];
}

export interface ConditionNode {
  id: string;
  type: 'condition';
  name: string;
  branches: ConditionBranch[];
}

export type FlowNode = ApprovalNode | ConditionNode;

/** 整份流程模板 */
export interface FlowModel {
  version: number;
  systemAppId: number | null;
  columnId: number | null;
  columnName: string;
  /** 主链（开始与结束为固定端点，不入此数组） */
  nodes: FlowNode[];
  /** 流程级设置，入口在顶栏「流程设置」 */
  settings: FlowSettings;
}

/** 右侧设置面板的当前选中目标：节点 或 条件分支 */
export type SelectedTarget =
  | { kind: 'node'; data: FlowNode }
  | { kind: 'branch'; data: ConditionBranch };

/** 成员 ID */
export type MemberId = string;

/** 组织树节点 */
export interface PickerOrgNode {
  id: string;
  name: string;
  children?: PickerOrgNode[];
}

/** 成员候选项 */
export interface PickerMember {
  id: MemberId;
  name: string;
  jobNo: string;
  department: string;
  /** 成员所属组织节点 ID，用于组织树筛选 */
  orgId: string;
  permissionRole: 'superAdmin' | 'admin' | 'employee';
  status: 'normal' | 'frozen';
  phone?: string;
  email?: string;
  /** 平台 user_id（审批运行时 assignee/initiator 口径）；id 多为 iam_user_id */
  platformUserId?: number;
}

/** 各页面传给后端的查询参数（结构因场景而异） */
export type MemberPickerQueryParams = Record<string, unknown>;

/** 成员列表查询（组织 + 搜索 + 分页） */
export interface MemberListQuery {
  orgId?: string | null;
  keyword?: string;
  page?: number;
  pageSize?: number;
  /** 可选范围：null/undefined=不限制；[]=无可选；非空=仅这些 ID */
  allowedMemberIds?: MemberId[] | null;
}

/** 成员列表分页结果 */
export interface MemberListResult {
  list: PickerMember[];
  total: number;
}

/** 打开选人弹框入参 */
export interface OpenMemberPickerOptions {
  title?: string;
  /** 已选成员 ID（回显） */
  selectedIds?: MemberId[];
  /** 已选成员完整数据（可选，用于回显或补全不在候选列表中的已选项） */
  selectedMembers?: PickerMember[];
  /** 可选范围成员 ID；undefined=不限制，[]=无可选，非空=仅这些成员 */
  allowedMemberIds?: MemberId[];
  /** 自定义范围成员快照（配置阶段保存的 id/name，用于补全候选池） */
  scopeMembers?: PickerMember[];
  /** 部门联动等场景下裁剪后的组织树；未传则展示完整组织树 */
  scopeOrgTree?: PickerOrgNode[];
  /** 最大可选人数；成员单选传 1 */
  maxSelection?: number;
  /** 每页不同的接口查询参数，联调时原样传给后端 */
  params?: MemberPickerQueryParams;
  /** 只读查看：可浏览组织树与成员列表，不可变更已选 */
  readonly?: boolean;
  /** 为 true 时冻结成员仍展示，但不能新选；已选中的可以取消 */
  blockFrozenSelection?: boolean;
  /** 条件分支：搜索文案按单选/多选切换，多选出全选 */
  conditionMode?: boolean;
  showUnfilled?: boolean;
  includeEmpty?: boolean;
}

/** 选人确认结果 */
export interface MemberPickerResult {
  /** 选中成员 ID 列表 */
  ids: MemberId[];
  /** 选中成员完整数据（与 ids 顺序一致） */
  members: PickerMember[];
  includeEmpty?: boolean;
}

/** 成员数据源（初始化） */
export interface MemberPickerData {
  orgTree: PickerOrgNode[];
  members: PickerMember[];
}

/** UI 展示用成员行（中栏 / 右栏） */
export interface MemberPickerRow {
  id: MemberId;
  name: string;
  jobNo: string;
  department: string;
  role: string;
  status: PickerMember['status'];
}

/** 权限角色 → 展示文案 */
export const MEMBER_ROLE_LABEL: Record<PickerMember['permissionRole'], string> = {
  superAdmin: '超级管理员',
  admin: '管理员',
  employee: '员工',
};

/** PickerMember → UI 行 */
export function toMemberPickerRow(member: PickerMember): MemberPickerRow {
  return {
    id: member.id,
    name: member.name,
    jobNo: member.jobNo,
    department: member.department,
    role: MEMBER_ROLE_LABEL[member.permissionRole],
    status: member.status,
  };
}

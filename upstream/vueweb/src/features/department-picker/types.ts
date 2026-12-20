/** 部门 ID（字符串，便于与表单字段统一） */
export type DepartmentId = string;

/** 部门树节点 */
export interface PickerDepartmentNode {
  id: DepartmentId;
  name: string;
  parentId: DepartmentId | null;
  path?: string;
  children?: PickerDepartmentNode[];
  /** 是否有子部门 */
  hasChildren?: boolean;
  disabled?: boolean;
}

/** 已选 / 回显部门 */
export interface PickerDepartment {
  id: DepartmentId;
  name: string;
  path?: string;
}

/** 可选范围（与表单设计器 specialSettings.scope 对齐） */
export type DepartmentPickerScope = 'all' | 'current' | 'current_and_sub';

/** 业务场景查询参数 */
export type DepartmentPickerQueryParams = Record<string, unknown>;

/** 打开选部门弹框入参 */
export interface OpenDepartmentPickerOptions {
  title?: string;
  /** 是否多选，默认 false */
  multiple?: boolean;
  /** 多选上限；单选固定为 1 */
  maxSelection?: number;
  /** 已选部门 ID */
  selectedIds?: DepartmentId[];
  /** 已选部门完整数据（回显补全） */
  selectedDepartments?: PickerDepartment[];
  /** 可选范围 */
  scope?: DepartmentPickerScope;
  /** 当前登录账号所属部门 ID（scope=current / current_and_sub 时使用） */
  currentDepartmentId?: DepartmentId | null;
  /**
   * 是否允许选择当前用户主部门的上级部门，默认 true。
   * 关闭时仅禁选该主部门的祖先，当前部门、下级和其他分支仍可选。
   */
  allowSelectParent?: boolean;
  /** 业务场景参数 */
  params?: DepartmentPickerQueryParams;
  /** 条件分支：出「内部组织」、多选时出全选、搜索文案按单选/多选切换 */
  conditionMode?: boolean;
  showUnfilled?: boolean;
  showIncludeSubDepts?: boolean;
  includeEmpty?: boolean;
  includeSubDepts?: boolean;
}

/** 选部门确认结果 */
export interface DepartmentPickerResult {
  ids: DepartmentId[];
  departments: PickerDepartment[];
  includeEmpty?: boolean;
  includeSubDepts?: boolean;
}

/** 初始化数据 */
export interface DepartmentPickerData {
  tree: PickerDepartmentNode[];
  flat: PickerDepartment[];
}

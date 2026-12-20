/**
 * 租户差异的前端类型（= kit DiffBuilder 输出的 JSON 形状）。
 * 照 G 的 typings/partner-sandbox.d.ts 中 DiffNode / PropChange / DiffSummary 复制，去掉沙箱专属字段的强依赖，
 * 这样升级预览（MF1）、伙伴版本对比与平台审核（MF2）都能直接用，不必引入 partner-sandbox 的类型（MZ11）。
 */
export type ObjectType =
  | 'system'
  | 'column'
  | 'form'
  | 'field'
  | 'approval'
  | 'print'
  | 'page'
  | 'dataflow'
  | 'publish_scope'
  | (string & {});

export type DiffOp = 'added' | 'modified' | 'removed' | 'unchanged';

export interface PropChange {
  path: string;
  label?: string;
  before?: unknown;
  after?: unknown;
}

export interface DiffNode {
  /** 逻辑键，如 sys:5、col:42、form:42、field:42/fld_3、flow:42、print:17 */
  key: string;
  type: ObjectType;
  name: string;
  op: DiffOp;
  children?: DiffNode[];
  changes?: PropChange[];
  /** 删除字段：已有多少条数据（null = 未统计） */
  data_count?: number | null;
  removal_default?: 'hide' | 'remove';
  type_change?: { from: string; to: string; compatible: boolean } | null;
  is_new?: boolean;
  reference_only?: boolean;
  [k: string]: any;
}

export interface DiffSummary {
  added: number;
  modified: number;
  removed: number;
  by_type?: Partial<Record<string, { added: number; modified: number; removed: number }>>;
  [k: string]: any;
}

/** 组件输入：至少有 tree；summary 可选 */
export interface DiffData {
  tree: DiffNode[];
  summary?: DiffSummary | null;
  [k: string]: any;
}

/** loadDetail 回调的返回：可以是补全了 changes 的节点，也可以只给 changes */
export type NodeDetail = Partial<DiffNode> & { changes?: PropChange[] };

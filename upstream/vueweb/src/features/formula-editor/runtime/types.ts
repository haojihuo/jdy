/** 扁平化后的单字段（model 用 key 存值，公式占位符用 label） */
export interface RuntimeFormulaField {
  /** 写入 model 的键，如设计器预览用字段 id，Cube 弹框用字段 code */
  key: string;
  /** 与公式 `{名称}` 一致的展示名，trim 后参与匹配 */
  label: string;
  type?: string;
  specialSettings?: Record<string, unknown>;
}

export interface RuntimeFormulaContext {
  /** 当前表单/行数据（只读快照即可，计算时勿依赖写回中的中间态） */
  model: Record<string, unknown>;
  /** 参与依赖解析的字段列表 */
  fields: RuntimeFormulaField[];
}

export interface FormulaEvaluateResult {
  ok: boolean;
  /** 计算成功时为数字或字符串；依赖不全或失败时为 null */
  value: number | string | null;
  error?: string;
}

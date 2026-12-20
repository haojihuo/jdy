/**
 * 清洗公式「变量面板」中的上游字段描述（与预览列一致，用于插入 [列名] token）。
 * 数据来自画布侧对 {@link buildUpstreamPreviewShape} 的解析结果，不写死。
 */
export interface FieldSchema {
  /** 稳定键（slug），便于扩展；插入公式仍使用 name */
  field_code: string;
  /** 与上游预览行中的列名一致，用于 [name] */
  name: string;
  /** 检查器展示名；缺省与 name 相同。带子表时 name 为 field_1，label 为中文 */
  label?: string;
  /** 推断或声明的类型：string | integer | decimal | boolean | date | datetime 等 */
  type: string;
  /** 来源说明，如 upstream */
  source?: string;
  /** 是否为公式列（上游若含公式输出则为 true） */
  is_formula?: boolean;
}

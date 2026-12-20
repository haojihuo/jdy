/** 清洗节点：输出字段行（启用/重命名/类型/上游列键） */
export type CleanSelectedField = {
  field_code: string;
  name: string;
  type: string;
  enabled: boolean;
  /** 上游预览行中的列名（一般为 field_name） */
  source_column: string;
  /** 与公式列共用的输出顺序；缺省由数组下标补齐 */
  sort_order?: number;
};

/** 计算字段种类：公式 / 排名 / 累加汇总 */
export type CleanFormulaCalcKind = 'formula' | 'rank' | 'cumulative';

export type CleanFormulaField = {
  name: string;
  type: string;
  expression: string;
  /** 公式求值为空时的回退值（文本公式常用字面量） */
  default_value?: string;
  /** 可选备注，保存至 node.config.formula_fields */
  remark?: string;
  /** 列设置：排名 / 累加汇总时引用上游或输出列名 */
  calc_kind?: CleanFormulaCalcKind;
  source_field?: string;
  /** 与勾选列共用的输出顺序；缺省排在全部来源列之后 */
  sort_order?: number;
};

/** 单条叶子条件（嵌套树中的 condition 节点） */
export type FilterConditionNode = {
  type: 'condition';
  /** 用于 Vue 列表稳定 key，可选 */
  id?: string;
  field: string;
  operator: string;
  value: string;
};

/** 嵌套条件组 */
export type FilterGroupNode = {
  type: 'group';
  id?: string;
  logic: 'AND' | 'OR';
  children: FilterTreeChild[];
};

export type FilterTreeChild = FilterConditionNode | FilterGroupNode;

/**
 * 筛选树根（与画布 `node.config.filters`、后端归一化结构一致）。
 * 根节点无 `type` 字段；子级组为 `type: 'group'`。
 */
export type CleanFilters = {
  logic: 'AND' | 'OR';
  children: FilterTreeChild[];
};

/** @deprecated 旧版扁平条件，仅用于类型兼容说明；请使用 FilterConditionNode */
export type CleanFilterCondition = {
  field: string;
  operator: string;
  value: string;
};

/** 与后端 clean_rules_json / node.config 对齐 */
export type CleanNodeConfig = {
  selected_fields: CleanSelectedField[];
  formula_fields: CleanFormulaField[];
  filters: CleanFilters;
};

/** 列设置/清洗：字段类型下拉（value 为持久化类型，label 为界面中文） */
export const CLEAN_FIELD_TYPE_OPTIONS = [
  { value: 'string', label: '字符串' },
  { value: 'integer', label: '数字' },
  { value: 'decimal', label: '浮点数' },
  { value: 'boolean', label: '布尔值' },
  { value: 'date', label: '日期' },
  { value: 'datetime', label: '日期时间' },
  { value: 'array', label: '数组' },
  { value: 'json', label: 'JSON' },
] as const;

export const CLEAN_FIELD_TYPES = CLEAN_FIELD_TYPE_OPTIONS.map((o) => o.value);

export type CleanFieldType = (typeof CLEAN_FIELD_TYPE_OPTIONS)[number]['value'];

/** 将已保存的 type 转为下拉展示文案；未知类型原样返回 */
export function cleanFieldTypeLabel(type: string | undefined | null): string {
  const k = String(type ?? '')
    .trim()
    .toLowerCase();
  if (!k) return '';
  const hit = CLEAN_FIELD_TYPE_OPTIONS.find((o) => o.value === k);
  return hit?.label ?? String(type).trim();
}

/** 与后端 {@see CleanFilterEvaluator} / {@see FilterSqlBuilder} 支持的运算符一致 */
export const CLEAN_FILTER_OPERATORS = [
  '=',
  '!=',
  '>',
  '>=',
  '<',
  '<=',
  'LIKE',
  'LEFT_LIKE',
  'RIGHT_LIKE',
  'IN',
  'NOT IN',
  'IS NULL',
  'IS NOT NULL',
  /** 历史画布兼容 */
  'NOT LIKE',
] as const;

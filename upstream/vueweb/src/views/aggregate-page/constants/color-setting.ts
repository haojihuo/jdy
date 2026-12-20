import type {
  AggregateColorApplyScope,
  AggregateColorRuleMode,
  AggregateConditionOperator,
  AggregateFieldType,
  AggregateTableAlign,
  AggregateTableDensity,
} from '../types/schema';

export interface AggregateConditionOperatorOption {
  value: AggregateConditionOperator;
  label: string;
  /** 该运算符不需要填条件值 */
  noValue?: boolean;
}

/** 条件运算符全集。某个字段实际能选哪些，由 operatorOptionsForFieldType 按字段类型给出 */
const AGGREGATE_CONDITION_OPERATORS: AggregateConditionOperatorOption[] = [
  { value: 'equals', label: '等于' },
  { value: 'notEquals', label: '不等于' },
  { value: 'contains', label: '包含' },
  { value: 'notContains', label: '不包含' },
  { value: 'gt', label: '大于' },
  { value: 'gte', label: '大于等于' },
  { value: 'lt', label: '小于' },
  { value: 'lte', label: '小于等于' },
  { value: 'empty', label: '为空', noValue: true },
  { value: 'notEmpty', label: '不为空', noValue: true },
];

/**
 * 文本：标量文本，等于与包含都说得通。
 * 长文本沿用同一套——早期结果表把所有列都登记为 text，
 * 收窄成只剩包含类会把这些表上已存的「等于」条件改掉。
 */
const TEXT_OPERATORS: AggregateConditionOperator[] = [
  'equals',
  'notEquals',
  'contains',
  'notContains',
  'empty',
  'notEmpty',
];

/** 整数、数值：按数值比较，不做子串那套 */
const NUMBER_OPERATORS: AggregateConditionOperator[] = [
  'equals',
  'notEquals',
  'gt',
  'gte',
  'lt',
  'lte',
  'empty',
  'notEmpty',
];

/** 日期、时间、日期时间：按时间先后比，用闭区间而不是严格大小 */
const DATE_TIME_OPERATORS: AggregateConditionOperator[] = [
  'equals',
  'notEquals',
  'gte',
  'lte',
  'empty',
  'notEmpty',
];

/** 布尔：只有相等与填没填 */
const BOOLEAN_OPERATORS: AggregateConditionOperator[] = [
  'equals',
  'notEquals',
  'empty',
  'notEmpty',
];

/** JSON：整段结构只能看包不包含某段文本 */
const JSON_OPERATORS: AggregateConditionOperator[] = [
  'contains',
  'notContains',
  'empty',
  'notEmpty',
];

function operatorValuesForFieldType(type: AggregateFieldType): AggregateConditionOperator[] {
  switch (type) {
    case 'integer':
    case 'number':
      return NUMBER_OPERATORS;
    case 'date':
    case 'time':
    case 'datetime':
      return DATE_TIME_OPERATORS;
    case 'boolean':
      return BOOLEAN_OPERATORS;
    case 'json':
      return JSON_OPERATORS;
    default:
      return TEXT_OPERATORS;
  }
}

/** 条件运算符按字段类型给子集，与字段语义对齐 */
export function operatorOptionsForFieldType(
  type: AggregateFieldType,
): AggregateConditionOperatorOption[] {
  const values = operatorValuesForFieldType(type);
  return AGGREGATE_CONDITION_OPERATORS.filter((item) => values.includes(item.value));
}

function defaultOperatorForFieldType(type: AggregateFieldType): AggregateConditionOperator {
  return operatorValuesForFieldType(type)[0];
}

/** 换字段后沿用原运算符，不在新类型的子集里就退回该类型的第一项 */
export function normalizeOperatorForFieldType(
  type: AggregateFieldType,
  operator: unknown,
): AggregateConditionOperator {
  const values = operatorValuesForFieldType(type);
  return isSupportedOperator(operator) && values.includes(operator)
    ? operator
    : defaultOperatorForFieldType(type);
}

export function operatorNeedsValue(operator: AggregateConditionOperator): boolean {
  return !AGGREGATE_CONDITION_OPERATORS.find((item) => item.value === operator)?.noValue;
}

export function isSupportedOperator(value: unknown): value is AggregateConditionOperator {
  return AGGREGATE_CONDITION_OPERATORS.some((item) => item.value === value);
}

export const AGGREGATE_COLOR_RULE_MODE_OPTIONS: Array<{
  value: AggregateColorRuleMode;
  label: string;
}> = [
  { value: 'joint', label: '条件共同生效' },
  { value: 'independent', label: '条件各自生效' },
];

export const AGGREGATE_COLOR_APPLY_SCOPE_OPTIONS: Array<{
  value: AggregateColorApplyScope;
  label: string;
}> = [
  { value: 'row', label: '行应用' },
  { value: 'column', label: '列应用' },
];

/** 条件共同生效时整行判定，只能整行上色 */
export function applyScopeOptionsFor(
  mode: AggregateColorRuleMode,
): typeof AGGREGATE_COLOR_APPLY_SCOPE_OPTIONS {
  if (mode === 'joint') {
    return AGGREGATE_COLOR_APPLY_SCOPE_OPTIONS.filter((item) => item.value === 'row');
  }
  return AGGREGATE_COLOR_APPLY_SCOPE_OPTIONS;
}

/** 条件命中后的单元格背景色，10 列一行铺开 */
export const AGGREGATE_CELL_COLORS: string[] = [
  '#FFFFFF',
  '#000000',
  '#EEECE1',
  '#1F497D',
  '#4F81BD',
  '#C0504D',
  '#9BBB59',
  '#8064A2',
  '#4BACC6',
  '#F79646',
  '#F2F2F2',
  '#7F7F7F',
  '#DDD9C4',
  '#C6D9F1',
  '#DBE5F1',
  '#F2DCDB',
  '#EBF1DD',
  '#E5E0EC',
  '#DBEEF3',
  '#FDE9D9',
  '#D9D9D9',
  '#595959',
  '#C4BD97',
  '#8DB4E2',
  '#B8CCE4',
  '#E5B9B7',
  '#D7E4BD',
  '#CCC1D9',
  '#B7DDE8',
  '#FBD4B4',
  '#BFBFBF',
  '#3F3F3F',
  '#938953',
  '#548DD4',
  '#95B3D7',
  '#D99694',
  '#C3D69B',
  '#B2A2C7',
  '#92CDDC',
  '#FABF8F',
  '#A6A6A6',
  '#262626',
  '#494429',
  '#17365D',
  '#366092',
  '#953734',
  '#76923C',
  '#5F497A',
  '#31859B',
  '#E46C0A',
  '#C00000',
  '#FF0000',
  '#FFC000',
  '#FFFF00',
  '#92D050',
  '#00B050',
  '#00B0F0',
  '#0070C0',
  '#002060',
  '#7030A0',
];

export const AGGREGATE_TABLE_DENSITY_OPTIONS: Array<{
  value: AggregateTableDensity;
  label: string;
}> = [
  { value: 'standard', label: '标准' },
  { value: 'compact', label: '紧凑' },
  { value: 'loose', label: '宽松' },
];

export const AGGREGATE_TABLE_ALIGN_OPTIONS: Array<{ value: AggregateTableAlign; label: string }> = [
  { value: 'left', label: '居左' },
  { value: 'center', label: '居中' },
  { value: 'right', label: '居右' },
];

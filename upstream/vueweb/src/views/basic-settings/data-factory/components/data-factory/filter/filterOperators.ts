/**
 * 筛选节点支持的运算符（与后端 {@see FilterNodeExecutor} 对齐）。
 * valueType 用于前端控件：text / number / none（IS NULL 等无需值）。
 */

export type FilterOperatorValue =
  | '='
  | '!='
  | '>'
  | '>='
  | '<'
  | '<='
  | 'LIKE'
  | 'NOT LIKE'
  | 'IS NULL'
  | 'IS NOT NULL'
  | 'IN'
  | 'NOT IN';

export interface FilterOperatorMeta {
  value: FilterOperatorValue;
  label: string;
  valueType: 'text' | 'number' | 'none' | 'list';
}

export const FILTER_OPERATORS: FilterOperatorMeta[] = [
  { value: '=', label: '等于', valueType: 'text' },
  { value: '!=', label: '不等于', valueType: 'text' },
  { value: '>', label: '大于', valueType: 'number' },
  { value: '>=', label: '大于等于', valueType: 'number' },
  { value: '<', label: '小于', valueType: 'number' },
  { value: '<=', label: '小于等于', valueType: 'number' },
  { value: 'LIKE', label: '包含', valueType: 'text' },
  { value: 'NOT LIKE', label: '不包含', valueType: 'text' },
  { value: 'IS NULL', label: '为空', valueType: 'none' },
  { value: 'IS NOT NULL', label: '不为空', valueType: 'none' },
  { value: 'IN', label: '属于', valueType: 'list' },
  { value: 'NOT IN', label: '不属于', valueType: 'list' },
];

export function operatorNeedsValue(op: string): boolean {
  const m = FILTER_OPERATORS.find((x) => x.value === op);
  return m ? m.valueType !== 'none' : true;
}

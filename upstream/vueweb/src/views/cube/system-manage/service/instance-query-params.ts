import type { QueryFormInstancesBody, QueryFormInstancesFilter } from '@/service/api/form-designer';
import type { AdvancedSearchFieldMeta, DynamicTableColumn } from '../types';

/**
 * 数据管理列表的筛选条件 → 服务端查询入参。
 *
 * 列表原先在「当页已加载的行」上做关键词、高级搜索、视图页签与排序，于是这四样都只对当页成立，
 * 而「共 N 条」取的是服务端总数、不反映它们。这一层把四样都翻成服务端能表达的条件，
 * 交给 queryFormInstances 一次算完。
 *
 * 行 key 与 root_values 的键同源（都是 code || id，见 mapInstanceItemToRow），
 * 所以列 key 和高级搜索字段 key 可以直接当服务端 fieldId 用，不需要再映射一层。
 */

export type InstanceQueryViewKey = 'all' | 'submitted' | 'draft';

/** Element Plus 表格的排序方向 */
export type TableSortOrder = 'ascending' | 'descending' | null;

export interface BuildInstanceQueryParamsInput {
  columns: DynamicTableColumn[];
  advancedSearchFields: AdvancedSearchFieldMeta[];
  /** 已应用的高级搜索条件，键为字段 key */
  advancedSearchModel: Record<string, unknown>;
  keyword: string;
  view: InstanceQueryViewKey;
  sortField: string;
  sortOrder: TableSortOrder;
}

export type InstanceQueryParams = Pick<
  QueryFormInstancesBody,
  | 'status'
  | 'sort_field'
  | 'sort_order'
  | 'filters'
  | 'filter_match_mode'
  | 'keyword'
  | 'keyword_field_ids'
  | 'field_types'
>;

/** 子表列在服务端是另一个集合，排序与关键词都落不到 root_values 上 */
const SUBFORM_FIELD_TYPE = 'subform';

/**
 * 状态只写入 draft / submitted / deleted 三种（deleted 由服务端统一排除），
 * 所以「已提交」用等值即可，等价于原先的 status !== 'draft'。
 */
function resolveStatus(view: InstanceQueryViewKey): string | undefined {
  if (view === 'draft') return 'draft';
  if (view === 'submitted') return 'submitted';
  return undefined;
}

function isEmptyCondition(value: unknown): boolean {
  if (value === null || value === undefined) return true;
  if (Array.isArray(value)) {
    return value.every((item) => String(item ?? '').trim() === '');
  }
  return String(value).trim() === '';
}

function toValueList(value: unknown): string[] {
  const list = Array.isArray(value) ? value : [value];
  return list.map((item) => String(item ?? '').trim()).filter(Boolean);
}

/**
 * 高级搜索控件 → 算子。
 *
 * input / date / datetime / select 原先都是「单元格文本包含输入值」，沿用 contains 保持一致；
 * multiselect 原先是「任一选中值命中」，对应 contains_any。
 *
 * daterange 是唯一语义变化处：原先判定的是「单元格文本同时包含起止两个字符串」，
 * 对时间字段并不成立（选 1 日到 3 日搜不到 2 日的数据），这里改为服务端的区间比较。
 */
function resolveOperator(control: AdvancedSearchFieldMeta['control']): string {
  if (control === 'daterange') return 'range';
  if (control === 'multiselect') return 'contains_any';
  return 'contains';
}

function buildFilterValue(field: AdvancedSearchFieldMeta, condition: unknown): string[] {
  if (field.control === 'daterange') {
    const pair = Array.isArray(condition) ? condition : [];
    // 区间保留两个槽位：只填一端时另一端留空串，服务端据此只加单边约束
    return [String(pair[0] ?? '').trim(), String(pair[1] ?? '').trim()];
  }
  if (field.control === 'multiselect') {
    return toValueList(condition);
  }
  const single = String(condition ?? '').trim();
  if (single === '') return [];
  // 保留输入文本；百分比条件通过 match_target 显式要求服务端按显示文本匹配。
  return [single];
}

/**
 * 关键词搜索的字段范围：显示列去掉子表列。
 *
 * 子表列的单元格原先是行数占位的 JSON，关键词落在上面搜不出东西，因此排除它不损失原有能力。
 */
function collectKeywordFieldIds(columns: DynamicTableColumn[]): string[] {
  const ids: string[] = [];
  for (const column of columns) {
    if (column.type !== SUBFORM_FIELD_TYPE && column.key) {
      ids.push(column.key);
    }
  }
  return ids;
}

/**
 * 字段类型表，服务端据此决定数值 / 日期 / 文本比较。
 *
 * 列与高级搜索字段都登记：前者供排序用，后者供筛选用，两边键同源不会冲突。
 */
function collectFieldTypes(
  columns: DynamicTableColumn[],
  advancedSearchFields: AdvancedSearchFieldMeta[],
): Record<string, string> {
  const types: Record<string, string> = {};
  for (const column of columns) {
    if (column.key && column.type) {
      types[column.key] = column.type;
    }
  }
  for (const field of advancedSearchFields) {
    if (field.key && field.type) {
      types[field.key] = field.type;
    }
  }
  return types;
}

function buildFilters(
  advancedSearchFields: AdvancedSearchFieldMeta[],
  advancedSearchModel: Record<string, unknown>,
): QueryFormInstancesFilter[] {
  return (
    advancedSearchFields
      .filter((field) => !isEmptyCondition(advancedSearchModel[field.key]))
      .map((field) => ({
        fieldId: field.key,
        operator: resolveOperator(field.control),
        value: buildFilterValue(field, advancedSearchModel[field.key]),
        ...(field.type === 'number' && field.numberDisplay?.formatType === 'percent'
          ? { match_target: 'display' as const }
          : {}),
      }))
      // 归一化后没有内容的条件丢掉，避免变成「字段包含空串」这种恒真条件
      .filter((filter) => filter.value.some((item) => item !== ''))
  );
}

/**
 * 排序字段必须是 root_values 里的顶层列：子表列在另一个集合，服务端排不了，
 * 这类排序直接不下推（表格仍按默认顺序返回），不静默返回错误结果。
 */
function resolveSort(
  columns: DynamicTableColumn[],
  sortField: string,
  sortOrder: TableSortOrder,
): Pick<InstanceQueryParams, 'sort_field' | 'sort_order'> {
  if (!sortField || !sortOrder) return {};

  const column = columns.find((item) => item.key === sortField);
  if (!column || column.type === SUBFORM_FIELD_TYPE) return {};

  return {
    sort_field: sortField,
    sort_order: sortOrder === 'descending' ? 'desc' : 'asc',
  };
}

export function buildInstanceQueryParams(
  input: BuildInstanceQueryParamsInput,
): InstanceQueryParams {
  const filters = buildFilters(input.advancedSearchFields, input.advancedSearchModel);
  const keyword = input.keyword.trim();
  const status = resolveStatus(input.view);

  const params: InstanceQueryParams = {
    ...resolveSort(input.columns, input.sortField, input.sortOrder),
    field_types: collectFieldTypes(input.columns, input.advancedSearchFields),
  };

  if (status !== undefined) {
    params.status = status;
  }

  if (filters.length) {
    // 高级搜索各条件原先是 every()，即彼此为「且」
    params.filters = filters;
    params.filter_match_mode = 'all';
  }

  if (keyword) {
    params.keyword = keyword;
    params.keyword_field_ids = collectKeywordFieldIds(input.columns);
  }

  return params;
}

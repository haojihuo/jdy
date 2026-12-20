import type { DashboardFilterCond, DashboardWidget } from '../types/schema';

/** 筛选专用。只认十进制和科学计数法，不改汇总用的 parseDashboardNumber。 */
const FILTER_NUMBER_PATTERN = /^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/;

export function parseFilterNumber(value: unknown): number | null {
  if (typeof value === 'number') return Number.isFinite(value) ? value : null;
  if (typeof value !== 'string') return null;
  const trimmed = value.replace(/^[ \t\r\n]+|[ \t\r\n]+$/g, '');
  if (!FILTER_NUMBER_PATTERN.test(trimmed)) return null;
  const number = Number(trimmed);
  return Number.isFinite(number) ? number : null;
}

export type DashboardFilterKind = 'dropdown' | 'range' | 'time';
export interface DashboardFilterChange {
  widgetId: string;
  values: string[];
  operator: string;
}
export interface DashboardFilterRuntime extends DashboardFilterChange {
  configurationKey: string;
}
export type DashboardFilterState = Record<string, DashboardFilterRuntime>;

const OPERATOR_LABELS: Record<string, string> = {
  eq: '等于',
  neq: '不等于',
  in: '等于任意一个',
  not_in: '不等于任意一个',
  contains: '包含',
  not_contains: '不包含',
  gt: '大于',
  gte: '大于等于',
  lt: '小于',
  lte: '小于等于',
  between: '选择范围',
  today: '今天',
  yesterday: '昨天',
  this_week: '本周',
  this_month: '本月',
  this_quarter: '本季度',
  this_year: '本年',
  is_empty: '为空',
  is_not_empty: '不为空',
};
const FIXED_OPERATORS = new Set([
  'is_empty',
  'is_not_empty',
  'not_empty',
  'today',
  'yesterday',
  'this_week',
  'this_month',
  'this_quarter',
  'this_year',
]);
const NUMBER_TYPES = new Set(['number', 'currency', 'percent']);
const DATE_TYPES = new Set(['date', 'datetime']);
const TEXT_TYPES = new Set(['select', 'status', 'member', 'department', 'text', 'customer']);

export function filterKind(widget: DashboardWidget): DashboardFilterKind {
  const kind = widget.style?.filterKind;
  return kind === 'range' || kind === 'time' ? kind : 'dropdown';
}

export function filterFieldMatchesKind(fieldType: string, kind: string): boolean {
  if (kind === 'range') return NUMBER_TYPES.has(fieldType) || fieldType === 'text';
  if (kind === 'time') return DATE_TYPES.has(fieldType);
  // 下拉：文本类 + 数字类（子表分数等也可用等于/包含于）
  return TEXT_TYPES.has(fieldType) || NUMBER_TYPES.has(fieldType);
}

export function filterOperatorOptions(kind: string): { value: string; label: string }[] {
  let values = [
    'eq',
    'neq',
    'in',
    'not_in',
    'contains',
    'not_contains',
    'is_empty',
    'is_not_empty',
  ];
  if (kind === 'range')
    values = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between', 'is_empty', 'is_not_empty'];
  if (kind === 'time')
    values = [
      'eq',
      'neq',
      'gte',
      'lte',
      'between',
      'today',
      'yesterday',
      'this_week',
      'this_month',
      'this_quarter',
      'this_year',
      'is_empty',
      'is_not_empty',
    ];
  return values.map((value) => ({ value, label: OPERATOR_LABELS[value] }));
}

export function normalizeFilterOperator(operator: string, kind: string): string {
  const value = operator === 'not_empty' ? 'is_not_empty' : operator;
  if (filterOperatorOptions(kind).some((item) => item.value === value)) return value;
  return kind === 'dropdown' ? 'in' : 'between';
}

export function filterNeedsValue(operator: string): boolean {
  return !FIXED_OPERATORS.has(operator);
}

export function filterValues(value: unknown): string[] {
  const values = Array.isArray(value) ? value : [value];
  // 保留范围端点的位置，单边范围不能被压缩成另一端。
  return values.map((item) => (item === null || item === undefined ? '' : String(item)));
}

export function isFilterActive(filter: DashboardFilterCond): boolean {
  return (
    Boolean(filter.fieldId) &&
    (!filterNeedsValue(filter.operator) || filterValues(filter.value).some((value) => value !== ''))
  );
}

function sameFilterValueList(left: readonly string[], right: readonly string[]): boolean {
  return (
    left.length === right.length &&
    [...left].sort().join('\u0000') === [...right].sort().join('\u0000')
  );
}

/**
 * 决定是否把筛选条件写入实际查询。
 * 切到需要填值的条件但还没有值时，仍提交空值，避免旧的「为空 / 不为空」继续生效。
 */
export function resolveFilterSubmit(input: {
  currentOperator: string;
  nextOperator: string;
  currentValues: readonly string[];
  nextValues: readonly string[];
}): { operator: string; values: string[] } | null {
  const nextValues = input.nextValues.map((value) => String(value));
  if (
    input.nextOperator === input.currentOperator &&
    sameFilterValueList(input.currentValues, nextValues)
  ) {
    return null;
  }
  return { operator: input.nextOperator, values: nextValues };
}

/** 明细表与走聚合查询的图表共用同一套组件过滤。 */
const DETAILED_COMPONENT_FILTER_TYPES = new Set([
  'table',
  'metric',
  'bar',
  'line',
  'pie',
  'ranking',
  'progress',
]);

export interface DashboardComponentFilterGroup {
  filters: DashboardFilterCond[];
  filterMatchMode: 'all' | 'any';
}

export function widgetUsesDetailedComponentFilters(widgetType: string | undefined | null): boolean {
  return DETAILED_COMPONENT_FILTER_TYPES.has(widgetType ?? '');
}

function componentFilterScalar(value: unknown): string {
  if (typeof value === 'number' && !Number.isFinite(value)) return '';
  return ['string', 'number', 'boolean'].includes(typeof value) ? String(value).trim() : '';
}

function componentFilterValues(filter: DashboardFilterCond): string[] {
  const raw = Array.isArray(filter.value) ? filter.value : [filter.value];
  const values = raw.map(componentFilterScalar);
  if (filter.operator === 'between') return [values[0] ?? '', values[1] ?? ''];
  if (filter.operator === 'in' || filter.operator === 'not_in') {
    return [
      ...new Set(
        values
          .flatMap((value) => value.split(/[,，]/))
          .map((value) => value.trim())
          .filter(Boolean),
      ),
    ].sort();
  }
  if (filter.operator === 'recent_days') {
    const days = Number(values[0]);
    return Number.isSafeInteger(days) && days > 0 ? [String(days)] : [];
  }
  return values.filter(Boolean);
}

/** 只保留实际参与查询的条件。零值和单边范围的端点位置都要留下。 */
export function readComponentFilterGroup(widget: {
  widgetType?: string | null;
  dataBinding?: { filters?: DashboardFilterCond[]; filterMatchMode?: string } | null;
}): DashboardComponentFilterGroup {
  const filters: DashboardFilterCond[] = [];
  const source = widgetUsesDetailedComponentFilters(widget.widgetType)
    ? (widget.dataBinding?.filters ?? [])
    : [];
  for (const filter of source) {
    const fieldId = filter.fieldId?.trim();
    const operator = filter.operator === 'not_empty' ? 'is_not_empty' : filter.operator;
    if (fieldId && operator && !filterNeedsValue(operator)) {
      filters.push({ fieldId, operator });
    } else if (fieldId && operator) {
      const values = componentFilterValues(filter);
      if (values.some((value) => value !== '')) {
        filters.push({ fieldId, operator, value: values });
      }
    }
  }
  filters.sort((left, right) => JSON.stringify(left).localeCompare(JSON.stringify(right)));
  return {
    filters,
    filterMatchMode:
      filters.length && widget.dataBinding?.filterMatchMode === 'any' ? 'any' : 'all',
  };
}

/** 新出现、且需要填写的有效条件才防抖；清空、删除、固定条件和匹配方式立即查询。 */
export function componentFilterGroupNeedsDebounce(
  previous: DashboardComponentFilterGroup,
  next: DashboardComponentFilterGroup,
): boolean {
  const previousFilters = new Set(previous.filters.map((filter) => JSON.stringify(filter)));
  return next.filters.some(
    (filter) => filterNeedsValue(filter.operator) && !previousFilters.has(JSON.stringify(filter)),
  );
}

export function filterConfigurationKey(widget: DashboardWidget): string {
  return JSON.stringify([
    widget.dataBinding?.dimensions,
    widget.dataBinding?.filters?.[0]?.fieldId,
    widget.dataBinding?.filters?.[0]?.operator,
    widget.style?.filterKind,
    widget.style?.filterFieldType,
    widget.style?.targetWidgetIds,
    widget.style?.filterLinkMode,
    widget.style?.linkedFilterWidgetId,
  ]);
}

export function readFilterRuntime(
  widget: DashboardWidget,
  state: DashboardFilterState = {},
): DashboardFilterRuntime {
  const configurationKey = filterConfigurationKey(widget);
  const saved = state[widget.widgetId];
  if (saved?.configurationKey === configurationKey) return saved;
  return {
    widgetId: widget.widgetId,
    configurationKey,
    values: [],
    operator: normalizeFilterOperator(
      widget.dataBinding?.filters?.[0]?.operator || '',
      filterKind(widget),
    ),
  };
}

export function updateFilterRuntime(
  widgets: DashboardWidget[],
  state: DashboardFilterState,
  change: DashboardFilterChange,
): void {
  const widget = widgets.find(
    (item) => item.widgetId === change.widgetId && item.widgetType === 'filter',
  );
  if (!widget) return;
  state[change.widgetId] = {
    ...change,
    values: [...change.values],
    operator: normalizeFilterOperator(change.operator, filterKind(widget)),
    configurationKey: filterConfigurationKey(widget),
  };
  // 下级选择是否保留由级联校验决定。上级变化本身不能清空仍然有效的已选值。
}

/** 多个筛选器同时关联同一组件时的提示文案。 */
export const FILTER_AND_HINT = '多个筛选条件同时生效，可能无数据';

export function listLinkedFilterDescendantIds(
  widgets: DashboardWidget[],
  parentId: string,
): string[] {
  const ids: string[] = [];
  const walking = new Set<string>([parentId]);
  const visit = (id: string) => {
    for (const widget of widgets) {
      const isLinkedChild =
        widget.widgetType === 'filter' &&
        widget.widgetId !== id &&
        widget.style?.filterLinkMode === 'linked' &&
        String(widget.style?.linkedFilterWidgetId || '') === id &&
        !walking.has(widget.widgetId);
      if (isLinkedChild) {
        walking.add(widget.widgetId);
        ids.push(widget.widgetId);
        visit(widget.widgetId);
      }
    }
  };
  visit(parentId);
  return ids;
}

export function hasOverlappingFilterTargets(
  widgets: DashboardWidget[],
  widget: DashboardWidget | null | undefined,
): boolean {
  if (!widget) return false;
  if (widget.widgetType === 'filter') {
    const targets = Array.isArray(widget.style?.targetWidgetIds)
      ? widget.style.targetWidgetIds
      : [];
    return widgets.some(
      (other) =>
        other.widgetType === 'filter' &&
        other.widgetId !== widget.widgetId &&
        Array.isArray(other.style?.targetWidgetIds) &&
        other.style.targetWidgetIds.some((id) => targets.includes(id)),
    );
  }
  const count = widgets.filter(
    (other) =>
      other.widgetType === 'filter' &&
      Array.isArray(other.style?.targetWidgetIds) &&
      other.style.targetWidgetIds.includes(widget.widgetId),
  ).length;
  return count > 1;
}

function dateBoundary(value: string, endOfDay = false): number {
  if (!value) return Number.NaN;
  const date = new Date(/^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T00:00:00` : value);
  if (endOfDay && /^\d{4}-\d{2}-\d{2}$/.test(value)) date.setHours(23, 59, 59, 999);
  return date.getTime();
}

function dateWindow(operator: string, now: Date): [number, number] | null {
  const y = now.getFullYear();
  const m = now.getMonth();
  const d = now.getDate();
  const date = (month: number, day: number) => new Date(y, month, day).getTime();
  if (operator === 'today') return [date(m, d), date(m, d + 1)];
  if (operator === 'yesterday') return [date(m, d - 1), date(m, d)];
  if (operator === 'this_week') {
    const monday = d - ((now.getDay() + 6) % 7);
    return [date(m, monday), date(m, monday + 7)];
  }
  if (operator === 'this_month') return [date(m, 1), date(m + 1, 1)];
  if (operator === 'this_quarter') {
    const quarter = Math.floor(m / 3) * 3;
    return [date(quarter, 1), date(quarter + 3, 1)];
  }
  if (operator === 'this_year') return [date(0, 1), date(12, 1)];
  return null;
}

function matchesComparison(value: number, operator: string, bounds: [number, number]): boolean {
  const [start, end] = bounds;
  if (operator === 'between') {
    return (!Number.isFinite(start) || value >= start) && (!Number.isFinite(end) || value <= end);
  }
  if (!Number.isFinite(start)) return false;
  if (operator === 'neq') return value !== start;
  if (operator === 'gt') return value > start;
  if (operator === 'gte') return value >= start;
  if (operator === 'lt') return value < start;
  if (operator === 'lte') return value <= start;
  return value === start;
}

function betweenBoundsAreUsable(values: string[]): boolean {
  const startBound = (values[0] ?? '').trim();
  const endBound = (values[1] ?? '').trim();
  if (startBound !== '' && parseFilterNumber(startBound) === null) return false;
  if (endBound !== '' && parseFilterNumber(endBound) === null) return false;
  return true;
}

function matchesNumberFilter(raw: unknown, filter: DashboardFilterCond, empty: boolean): boolean {
  if (empty) return false;
  const current = parseFilterNumber(raw);
  if (current === null) return false;
  const values = filterValues(filter.value);
  const operator = filter.operator;
  if (operator === 'contains' || operator === 'not_contains') {
    const text = String(raw);
    const needles = values.filter((value) => value !== '');
    if (needles.length === 0) return operator === 'not_contains';
    const hit = needles.some((value) => text.includes(value));
    return operator === 'contains' ? hit : !hit;
  }
  const numbers = values
    .map((value) => parseFilterNumber(value))
    .filter((value): value is number => value !== null);
  if (operator === 'in') return numbers.includes(current);
  if (operator === 'not_in')
    return numbers.length > 0 && numbers.every((value) => current !== value);
  if (operator === 'between' && !betweenBoundsAreUsable(values)) return false;
  return matchesComparison(current, operator, [
    parseFilterNumber(values[0] ?? '') ?? Number.NaN,
    parseFilterNumber(values[1] ?? '') ?? Number.NaN,
  ]);
}

function matchesTextFilter(raw: unknown, filter: DashboardFilterCond): boolean {
  const values = filterValues(filter.value);
  const texts = (Array.isArray(raw) ? raw : [raw]).map((value) => String(value ?? ''));
  const activeValues = values.filter((value) => value !== '');
  if (filter.operator === 'contains' || filter.operator === 'not_contains') {
    // 与表单、数据工厂一致：首个值作为完整关键词，不区分大小写。
    const needle = activeValues[0]?.trim().toLowerCase() ?? '';
    const hit = needle !== '' && texts.join(', ').toLowerCase().includes(needle);
    return filter.operator === 'contains' ? hit : !hit;
  }
  const hit = texts.some((value) => activeValues.includes(value));
  return ['neq', 'not_in'].includes(filter.operator) ? !hit : hit;
}

function matchesDate(raw: unknown, filter: DashboardFilterCond, now: Date): boolean {
  const operator = filter.operator;
  const values = filterValues(filter.value);
  const time = dateBoundary(String(raw ?? ''));
  if (!Number.isFinite(time)) return false;
  const window = dateWindow(operator, now);
  if (window) return time >= window[0] && time < window[1];
  const start = dateBoundary(values[0]);
  if (operator === 'eq' || operator === 'neq') {
    const hit = time >= start && time <= dateBoundary(values[0], true);
    return operator === 'eq' ? hit : !hit;
  }
  if (operator === 'lte') {
    const bound = values[0] ?? '';
    if (/^\d{4}-\d{2}-\d{2}$/.test(bound)) {
      if (!Number.isFinite(start)) return false;
      const nextDay = new Date(start);
      nextDay.setDate(nextDay.getDate() + 1);
      return time < nextDay.getTime();
    }
    return Number.isFinite(start) && time <= start;
  }
  return matchesComparison(time, operator, [start, dateBoundary(values[1], true)]);
}

export function matchesDashboardFilter(input: {
  raw: unknown;
  fieldType: string;
  filter: DashboardFilterCond;
  now?: Date;
}): boolean {
  const { raw, fieldType, filter, now = new Date() } = input;
  if (!isFilterActive(filter)) return true;
  const empty =
    raw === null || raw === undefined || raw === '' || (Array.isArray(raw) && !raw.length);
  if (filter.operator === 'is_empty') return empty;
  if (filter.operator === 'is_not_empty' || filter.operator === 'not_empty') return !empty;
  if (DATE_TYPES.has(fieldType)) return matchesDate(raw, filter, now);
  const numericOperators = ['eq', 'neq', 'in', 'not_in', 'gt', 'gte', 'lt', 'lte', 'between'];
  // 区间筛选带 match=number。不能因为比较值碰巧是数字，就把普通文本「不等于」改成数值比较。
  const numericCompare =
    (filter.match === 'number' && numericOperators.includes(filter.operator)) ||
    NUMBER_TYPES.has(fieldType) ||
    (fieldType === 'text' && ['gt', 'gte', 'lt', 'lte', 'between'].includes(filter.operator));
  if (numericCompare) return matchesNumberFilter(raw, filter, empty);
  return matchesTextFilter(raw, filter);
}

/** 请求体只在区间数字比较时带上 match，普通文本条件保持原样。 */
export function serializeDashboardFilter(filter: DashboardFilterCond): {
  fieldId: string;
  operator: string;
  value?: unknown;
  match?: 'number';
} {
  const payload: {
    fieldId: string;
    operator: string;
    value?: unknown;
    match?: 'number';
  } = {
    fieldId: filter.fieldId,
    operator: filter.operator,
    value: filter.value,
  };
  if (filter.match === 'number') payload.match = 'number';
  return payload;
}

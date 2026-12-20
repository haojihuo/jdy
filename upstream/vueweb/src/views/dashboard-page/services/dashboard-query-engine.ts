/**
 * 仪表盘前端查询与聚合引擎。
 *
 * 行数据来自 draft-dataset / runtime-query 注入的缓存（setRuntimeQueryDataset），
 * 本模块负责筛选展开、图表汇总、占比等计算，不再内置演示数据集。
 * 表单图表走网关 aggregate，下面的 *FromAggregate 把后端结果转成现有图表结构。
 */
/* eslint-disable complexity, no-continue, no-underscore-dangle -- 聚合分支多；__subforms 为接口协议字段 */
import { shallowReactive } from 'vue';
import {
  coerceAggregation,
  isMetricFieldType,
  normalizeMetricCalculation,
  parseDashboardNumber,
} from '../utils/aggregation';
import {
  TABLE_ROW_LIMIT_DEFAULT,
  coerceTableRowLimit,
  takeLatestTableRows,
} from '../utils/table-row-limit';
import {
  type DashboardFilterState,
  filterKind,
  isFilterActive,
  matchesDashboardFilter,
  readFilterRuntime,
} from '../utils/filter';
import { formatDisplayDecimal, resolveDisplayDecimalPlaces } from '../utils/number-format';
import type {
  DashboardAggregation,
  DashboardDataset,
  DashboardDatasetField,
  DashboardFieldRef,
  DashboardFilterCond,
  DashboardMetricCalculation,
  DashboardMetricRef,
  DashboardWidget,
} from '../types/schema';

export interface DashboardQueryRow {
  [key: string]: unknown;
}

export interface DashboardQueryDataset extends DashboardDataset {
  rows: DashboardQueryRow[];
  fieldsFlat: DashboardDatasetField[];
  fieldMetaById: Map<string, DashboardDatasetField>;
  /** 数据工厂数据源：最近一次成功物化时间，供展示「数据最后更新」 */
  lastUpdateTime?: string;
}

export interface DashboardBarQueryResult {
  categories: string[];
  /** 首个指标值，兼容旧调用 */
  values: Array<number | null>;
  /** 多指标时每个系列一组值；单指标时通常只有一条 */
  series: Array<{
    name: string;
    values: Array<number | null>;
    calculation?: DashboardMetricCalculation;
  }>;
}

export interface DashboardLineQueryResult {
  x: string[];
  values: Array<number | null>;
  series: Array<{
    name: string;
    values: Array<number | null>;
    calculation?: DashboardMetricCalculation;
  }>;
}

export interface DashboardPieQueryResult {
  labels: string[];
  values: number[];
}

export interface DashboardDetailTableColumn {
  fieldId: string;
  fieldName: string;
  fieldType: string;
  dateFormat?: string;
  numberFormat?: DashboardFieldRef['numberFormat'];
  children?: DashboardDetailTableColumn[];
}

export interface DashboardDetailTableResult {
  columns: DashboardDetailTableColumn[];
  rows: Record<string, unknown>[];
}

export interface DashboardRankingItem {
  rank: number;
  label: string;
  value: number | null;
}

export interface DashboardProgressResult {
  current: number;
  target: number;
  percent: number | null;
  items: DashboardProgressItem[];
  totalCount: number;
}

export interface DashboardProgressItem {
  name: string;
  current: number | null;
  target: number | null;
  percent: number | null;
  currentFieldName: string;
  targetFieldName: string;
  currentCalculation?: DashboardMetricCalculation;
  targetCalculation?: DashboardMetricCalculation;
}

export interface DashboardQueryInput {
  datasetId: string;
  dimensions: DashboardFieldRef[];
  metrics: DashboardMetricRef[];
  filters?: DashboardFilterCond[];
  /** 柱状图等分类图排序：default / metric_desc / metric_asc / name_asc / name_desc */
  sort?: string;
  /** 分类数量上限，默认由调用方决定 */
  limit?: number;
}

export interface DashboardQueryFieldOption {
  fieldId: string;
  fieldName: string;
  fieldType: string;
}

/** 将成员、部门、客户等对象字段转换为供展示、分组和筛选使用的文本。 */
export function displayDashboardValue(value: unknown): string {
  if (value === null || value === undefined || value === '') return '';
  if (Array.isArray(value)) {
    return value
      .map((item) => displayDashboardValue(item))
      .filter(Boolean)
      .join('、');
  }
  if (typeof value === 'object') {
    const record = value as Record<string, unknown>;
    const candidateKeys = [
      'name',
      'label',
      'title',
      'displayName',
      'departmentName',
      'deptName',
      'userName',
      'nickName',
    ];
    for (const key of candidateKeys) {
      const candidate = record[key];
      if (typeof candidate === 'string' || typeof candidate === 'number') return String(candidate);
    }
    if (typeof record.path === 'string' && record.path) return record.path;
    return '';
  }
  return String(value);
}

type ExpandedRow = { parent: DashboardQueryRow; item: unknown };

const DATE_FIELD_TYPES = new Set(['date', 'datetime', 'dateRange']);

function isDateLikeFieldType(fieldType: string | undefined): boolean {
  return Boolean(fieldType && DATE_FIELD_TYPES.has(fieldType));
}

function metricCalculation(metric: DashboardMetricRef): DashboardMetricCalculation {
  return normalizeMetricCalculation(metric.calculation || metric.advancedCalculation);
}

/** 查询前按字段类型纠正非法汇总（含历史 earliest/latest）。 */
function resolveMetricAggregation(
  dataset: DashboardQueryDataset,
  metric: Pick<DashboardMetricRef, 'fieldId' | 'aggregation'>,
): DashboardAggregation {
  const fieldType = dataset.fieldMetaById.get(metric.fieldId)?.fieldType;
  return coerceAggregation(fieldType, metric.aggregation);
}

function formatDateByPattern(value: unknown, pattern = 'YYYY-MM-DD'): string {
  const ms = parseAsDate(value);
  if (ms === null) return displayDashboardValue(value) || '未分类';
  const date = new Date(ms);
  const pad = (n: number) => String(n).padStart(2, '0');
  const year = date.getFullYear();
  const month = date.getMonth() + 1;
  const day = date.getDate();
  const hour = date.getHours();
  const minute = date.getMinutes();
  const second = date.getSeconds();
  const weekdays = ['日', '一', '二', '三', '四', '五', '六'];
  const week = Math.ceil(((ms - new Date(year, 0, 1).getTime()) / 86400000 + 1) / 7);
  const quarter = Math.floor(date.getMonth() / 3) + 1;
  return String(pattern || 'YYYY-MM-DD')
    .replace('dddd', weekdays[date.getDay()] ?? '')
    .replace('WW', pad(week))
    .replace('Qq', `Q${quarter}`)
    .replace('YYYY', String(year))
    .replace('YY', String(year).slice(-2))
    .replace('MM', pad(month))
    .replace('DD', pad(day))
    .replace('HH', pad(hour))
    .replace('mm', pad(minute))
    .replace('ss', pad(second))
    .replace('M', String(month))
    .replace('D', String(day));
}

function dateDimensionFormatOptions(granularity = 'year_month'): Array<[string, string]> {
  const groups: Record<string, Array<[string, string]>> = {
    year: [
      ['YYYY年', '2015年'],
      ['YYYY', '2015'],
    ],
    year_quarter: [
      ['YYYY年Qq', '2015年Q1'],
      ['YYYY/Qq', '2015/Q1'],
    ],
    year_month: [
      ['YYYY年MM月', '2015年01月'],
      ['YYYY/MM月', '2015/01月'],
      ['YYYY/MM', '2015/01'],
      ['YY/MM', '15/01'],
    ],
    year_week: [
      ['YYYY年第WW周', '2015年第01周'],
      ['YYYY/WW周', '2015/01周'],
    ],
    year_month_day: [
      ['YYYY年MM月DD日', '2015年01月01日'],
      ['YYYY-MM-DD', '2015-01-01'],
      ['YYYY/MM/DD', '2015/01/01'],
    ],
  };
  return groups[granularity] || groups.year_month;
}

function dateFormatForGranularity(binding: DashboardFieldRef): string {
  const options = dateDimensionFormatOptions(binding.dateGranularity || 'year_month');
  if (binding.dateFormat && options.some(([value]) => value === binding.dateFormat)) {
    return binding.dateFormat;
  }
  return options[0]?.[0] || 'YYYY年MM月';
}

function chartDimensionPart(input: {
  row: ExpandedRow;
  dimension: DashboardFieldRef;
  dataset: DashboardQueryDataset;
  containerPrefix: string | null;
}): string {
  const field = input.dataset.fieldMetaById.get(input.dimension.fieldId);
  const raw = readExpandedValue(input.row, input.dimension.fieldId, input.containerPrefix);
  if (raw === undefined || raw === null || raw === '') return '未分类';
  if (isDateLikeFieldType(field?.fieldType)) {
    return formatDateByPattern(raw, dateFormatForGranularity(input.dimension));
  }
  return displayDashboardValue(raw) || '未分类';
}

function chartDimensionParts(input: {
  row: ExpandedRow;
  dimensions: DashboardFieldRef[];
  dataset: DashboardQueryDataset;
  containerPrefix: string | null;
}): string[] {
  return input.dimensions.map((dimension) =>
    chartDimensionPart({
      row: input.row,
      dimension,
      dataset: input.dataset,
      containerPrefix: input.containerPrefix,
    }),
  );
}

const runtimeQueryDatasets = shallowReactive(new Map<string, DashboardQueryDataset>());

export function setRuntimeQueryDataset(cacheKey: string, dataset: DashboardQueryDataset): void {
  const previous = runtimeQueryDatasets.get(cacheKey);
  // 相同数据集保留引用，避免响应式缓存通知其他组件重新计算。
  if (previous && JSON.stringify(previous) === JSON.stringify(dataset)) return;
  runtimeQueryDatasets.set(cacheKey, dataset);
}

export function clearRuntimeQueryDatasets(): void {
  runtimeQueryDatasets.clear();
}

export function getQueryDataset(datasetId: string): DashboardQueryDataset | null {
  if (!datasetId) return null;
  return runtimeQueryDatasets.get(datasetId) ?? null;
}

function getFlatFieldOptions(dataset: DashboardQueryDataset): DashboardQueryFieldOption[] {
  return dataset.fieldsFlat
    .filter((f) => f.fieldType !== 'subform')
    .map((f) => ({ fieldId: f.fieldId, fieldName: f.fieldName, fieldType: f.fieldType }));
}

function parseAsNumber(v: unknown): number | null {
  return parseDashboardNumber(v);
}

function parseAsDate(v: unknown): number | null {
  if (!v) return null;
  const s = String(v);
  const dt = new Date(s.replace(' ', 'T'));
  const t = dt.getTime();
  return Number.isFinite(t) ? t : null;
}

function formatDateLabel(ms: number): string {
  const dt = new Date(ms);
  const yyyy = dt.getFullYear();
  const mm = String(dt.getMonth() + 1).padStart(2, '0');
  const dd = String(dt.getDate()).padStart(2, '0');
  return `${yyyy}-${mm}-${dd}`;
}

function fieldIdsFromFilters(filters?: DashboardFilterCond[]): string[] {
  return (filters ?? []).map((cond) => cond.fieldId).filter(Boolean);
}

export function expandRowsForFieldAccess(
  dataset: DashboardQueryDataset,
  selectedFieldIds: string[],
): { containerPrefix: string | null; expandedRows: ExpandedRow[] } {
  const containerPrefix = selectedFieldIds.find((id) => id.includes('.'))?.split('.')[0] ?? null;
  if (!containerPrefix) {
    return {
      containerPrefix: null,
      expandedRows: dataset.rows.map((parent) => ({ parent, item: null })),
    };
  }

  const expandedRows: ExpandedRow[] = [];
  for (const parent of dataset.rows) {
    const nested = parent[containerPrefix];
    const fromBag =
      nested === undefined && parent.__subforms && typeof parent.__subforms === 'object'
        ? (parent.__subforms as Record<string, unknown>)[containerPrefix]
        : nested;
    if (Array.isArray(fromBag)) {
      for (const item of fromBag) expandedRows.push({ parent, item });
    }
  }

  return { containerPrefix, expandedRows };
}

function readExpandedValue(
  expanded: ExpandedRow,
  fieldId: string,
  containerPrefix: string | null,
): unknown {
  if (fieldId.includes('.')) {
    const [container, ...rest] = fieldId.split('.');
    const subField = rest.join('.');
    if (!containerPrefix || containerPrefix !== container) return undefined;
    if (!expanded.item || typeof expanded.item !== 'object') return undefined;
    return (expanded.item as Record<string, unknown>)[subField];
  }
  return expanded.parent?.[fieldId];
}

function normalizeFilterRowValue(value: unknown): unknown {
  if (Array.isArray(value)) return value.map(normalizeFilterRowValue);
  return value && typeof value === 'object' ? displayDashboardValue(value) : value;
}

function rowMatchesFilters(input: {
  row: ExpandedRow;
  containerPrefix: string | null;
  filters: DashboardFilterCond[];
  dataset: DashboardQueryDataset;
}): boolean {
  return input.filters.every((cond) =>
    matchesDashboardFilter({
      raw: normalizeFilterRowValue(
        readExpandedValue(input.row, cond.fieldId, input.containerPrefix),
      ),
      fieldType: input.dataset.fieldMetaById.get(cond.fieldId)?.fieldType || 'text',
      filter: cond,
    }),
  );
}

function prepareExpanded(input: {
  dataset: DashboardQueryDataset;
  fieldIds: string[];
  filters?: DashboardFilterCond[];
}): { containerPrefix: string | null; expandedRows: ExpandedRow[] } {
  const selectedFieldIds = [...input.fieldIds, ...fieldIdsFromFilters(input.filters)];
  const { containerPrefix, expandedRows } = expandRowsForFieldAccess(
    input.dataset,
    selectedFieldIds,
  );
  const activeFilters = (input.filters ?? []).filter(isFilterActive);
  if (!activeFilters.length) return { containerPrefix, expandedRows };

  return {
    containerPrefix,
    expandedRows: expandedRows.filter((row) =>
      rowMatchesFilters({ row, containerPrefix, filters: activeFilters, dataset: input.dataset }),
    ),
  };
}

function aggregateNumbers(values: number[], aggregation: DashboardAggregation): number {
  if (values.length === 0) return 0;
  switch (aggregation) {
    case 'sum':
      return values.reduce((a, b) => a + b, 0);
    case 'avg':
      return values.reduce((a, b) => a + b, 0) / values.length;
    case 'max':
      return Math.max(...values);
    case 'min':
      return Math.min(...values);
    case 'count':
      return values.length;
    case 'distinct_count':
      return new Set(values).size;
    case 'earliest':
    case 'latest': {
      return values[0];
    }
    default:
      return values.reduce((a, b) => a + b, 0);
  }
}

type AggregateValuesContext = {
  aggregation: DashboardAggregation;
  containerPrefix: string | null;
};

function aggregateValues(
  expanded: ExpandedRow[],
  fieldId: string,
  ctx: AggregateValuesContext,
): number {
  if (ctx.aggregation === 'earliest' || ctx.aggregation === 'latest') {
    const times: number[] = [];
    for (const r of expanded) {
      const v = readExpandedValue(r, fieldId, ctx.containerPrefix);
      const t = parseAsDate(v);
      if (t !== null) times.push(t);
    }
    if (!times.length) return 0;
    return ctx.aggregation === 'earliest' ? Math.min(...times) : Math.max(...times);
  }

  if (ctx.aggregation === 'count') {
    let c = 0;
    for (const r of expanded) {
      const v = readExpandedValue(r, fieldId, ctx.containerPrefix);
      const hasValue = !(v === null || v === undefined || v === '');
      if (hasValue) c += 1;
    }
    return c;
  }

  if (ctx.aggregation === 'distinct_count') {
    const set = new Set<string>();
    for (const r of expanded) {
      const v = readExpandedValue(r, fieldId, ctx.containerPrefix);
      const hasValue = !(v === null || v === undefined || v === '');
      if (hasValue) set.add(displayDashboardValue(v));
    }
    return set.size;
  }

  const numbers: number[] = [];
  for (const r of expanded) {
    const v = readExpandedValue(r, fieldId, ctx.containerPrefix);
    const n = parseAsNumber(v);
    if (n !== null) numbers.push(n);
  }
  return aggregateNumbers(numbers, ctx.aggregation);
}

function isBlankDashboardValue(value: unknown): boolean {
  return value === null || value === undefined || value === '';
}

/** 计数类汇总看非空即可；求和/平均等必须能解析出阿拉伯数字。 */
function metricHasUsableValues(input: {
  expanded: ExpandedRow[];
  fieldId: string;
  aggregation: DashboardAggregation;
  containerPrefix: string | null;
}): boolean {
  const { expanded, fieldId, aggregation, containerPrefix } = input;
  if (aggregation === 'count' || aggregation === 'distinct_count') {
    return expanded.some(
      (row) => !isBlankDashboardValue(readExpandedValue(row, fieldId, containerPrefix)),
    );
  }
  if (aggregation === 'earliest' || aggregation === 'latest') {
    return expanded.some(
      (row) => parseAsDate(readExpandedValue(row, fieldId, containerPrefix)) !== null,
    );
  }
  return expanded.some(
    (row) => parseAsNumber(readExpandedValue(row, fieldId, containerPrefix)) !== null,
  );
}

export type ChartBindingDiagnosis =
  | 'ok'
  | 'missing_fields'
  | 'no_rows'
  | 'dimension_unusable'
  | 'metric_unusable';

/**
 * 图表绑定诊断：字段都选了也不代表能出图。
 * 文本里填阿拉伯数字 → ok；填「一百」这类无法解析 → metric_unusable。
 */
export function diagnoseChartBinding(params: DashboardQueryInput): ChartBindingDiagnosis {
  const dimensions = params.dimensions.filter((item) => Boolean(item?.fieldId));
  const metrics = params.metrics.filter((item) => Boolean(item?.fieldId));
  if (!dimensions.length || !metrics.length) return 'missing_fields';

  const dataset = getQueryDataset(params.datasetId);
  if (!dataset) return 'no_rows';

  const fieldIds = [
    ...dimensions.map((item) => item.fieldId),
    ...metrics.map((item) => item.fieldId),
  ];
  const { containerPrefix, expandedRows } = prepareExpanded({
    dataset,
    fieldIds,
    filters: params.filters,
  });
  if (!expandedRows.length) return 'no_rows';

  const hasDimensionLabel = expandedRows.some((row) =>
    Boolean(
      chartDimensionParts({
        row,
        dimensions,
        dataset,
        containerPrefix,
      })
        .join(' / ')
        .trim(),
    ),
  );
  if (!hasDimensionLabel) return 'dimension_unusable';

  const metricsUsable = metrics.every((metric) =>
    metricHasUsableValues({
      expanded: expandedRows,
      fieldId: metric.fieldId,
      aggregation: resolveMetricAggregation(dataset, metric),
      containerPrefix,
    }),
  );
  if (!metricsUsable) return 'metric_unusable';

  return 'ok';
}

export function chartBindingEmptyMessage(
  diagnosis: ChartBindingDiagnosis,
  showConfigHints = false,
): string {
  if (diagnosis === 'missing_fields') {
    return showConfigHints ? '请先配置维度和指标' : '暂无图表数据';
  }
  if (diagnosis === 'dimension_unusable') return '当前字段不符合维度要求';
  if (diagnosis === 'metric_unusable') return '当前字段不符合指标要求';
  if (diagnosis === 'no_rows') return '暂无图表数据';
  return '暂无图表数据';
}

export function listFilterableQueryFields(datasetId: string): DashboardQueryFieldOption[] {
  const dataset = getQueryDataset(datasetId);
  if (!dataset) return [];
  return getFlatFieldOptions(dataset);
}

export function findMappedFilterField(
  source: { fieldId: string; fieldName?: string; fieldType?: string } | null | undefined,
  targetDatasetId: string,
): DashboardQueryFieldOption | null {
  if (!source?.fieldId || !source.fieldType) return null;
  const fields = listFilterableQueryFields(targetDatasetId);
  // 表单图表不再注入行缓存时，沿用筛选器自身字段（同表单 fieldId 一致）。
  if (!fields.length) {
    return {
      fieldId: source.fieldId,
      fieldName: source.fieldName || source.fieldId,
      fieldType: source.fieldType,
    };
  }
  return (
    fields.find(
      (field) => field.fieldId === source.fieldId && field.fieldType === source.fieldType,
    ) ??
    (source.fieldName
      ? (fields.find(
          (field) => field.fieldName === source.fieldName && field.fieldType === source.fieldType,
        ) ?? null)
      : null)
  );
}

export function listCommonFilterFields(widgets: DashboardWidget[]): DashboardQueryFieldOption[] {
  const targets = widgets.filter((widget) => Boolean(effectiveWidgetDatasetId(widget)));
  if (!targets.length) return [];
  const firstFields = listFilterableQueryFields(effectiveWidgetDatasetId(targets[0]));
  return firstFields.filter((field) =>
    targets.every((widget) => findMappedFilterField(field, effectiveWidgetDatasetId(widget))),
  );
}

export function readFilterSourceField(widget: DashboardWidget): DashboardQueryFieldOption | null {
  const fieldId =
    widget.dataBinding?.filters?.[0]?.fieldId || widget.dataBinding?.dimensions[0]?.fieldId || '';
  if (!fieldId) return null;
  const fieldType = widget.style?.filterFieldType;
  return {
    fieldId,
    fieldName: widget.dataBinding?.dimensions[0]?.fieldName || fieldId,
    fieldType: typeof fieldType === 'string' && fieldType ? fieldType : 'text',
  };
}

export function collectPageFilters(input: {
  widgets: DashboardWidget[];
  target: DashboardWidget;
  runtime?: DashboardFilterState;
  resolveDatasetId?: (sourceId: string) => string;
}): DashboardFilterCond[] {
  const sourceId = effectiveWidgetDatasetId(input.target);
  const datasetId = input.resolveDatasetId?.(sourceId) ?? sourceId;
  if (!datasetId || input.target.widgetType === 'filter') return [];
  return input.widgets.flatMap((widget) => {
    if (widget.widgetType !== 'filter') return [];
    const targets = widget.style?.targetWidgetIds;
    if (!Array.isArray(targets) || !targets.includes(input.target.widgetId)) return [];
    const condition = mappedRuntimeFilter(widget, datasetId, input.runtime);
    return condition ? [condition] : [];
  });
}

export function mappedRuntimeFilter(
  widget: DashboardWidget,
  datasetId: string,
  runtime: DashboardFilterState = {},
): DashboardFilterCond | null {
  const mapped = findMappedFilterField(readFilterSourceField(widget), datasetId);
  const { operator, values } = readFilterRuntime(widget, runtime);
  const condition = {
    fieldId: mapped?.fieldId || '',
    operator,
    value: values,
    ...(filterKind(widget) === 'range' ? { match: 'number' as const } : {}),
  };
  return isFilterActive(condition) ? condition : null;
}

export function listDashboardFilterOptions(input: {
  widget: DashboardWidget;
  widgets: DashboardWidget[];
  runtime: DashboardFilterState;
  resolveDatasetId?: (sourceId: string) => string;
}): string[] {
  const ids = input.widget.style?.targetWidgetIds;
  if (!Array.isArray(ids)) return [];
  const options = new Set<string>();
  for (const target of input.widgets.filter(
    (widget) => ids.includes(widget.widgetId) && isLinkableDashboardWidget(widget),
  )) {
    const sourceId = effectiveWidgetDatasetId(target);
    const datasetId = input.resolveDatasetId?.(sourceId) ?? sourceId;
    const field = findMappedFilterField(readFilterSourceField(input.widget), datasetId);
    if (field) {
      const conditions = collectCascadeFilterConds({
        widget: input.widget,
        widgets: input.widgets,
        runtime: input.runtime,
        datasetId,
      });
      listDashboardDistinctValues(datasetId, field.fieldId, conditions).forEach((value) =>
        options.add(value),
      );
    }
  }
  return [...options];
}

function findCascadeFilter(
  widgets: readonly DashboardWidget[],
  widgetId: string,
): DashboardWidget | undefined {
  return widgets.find((widget) => widget.widgetType === 'filter' && widget.widgetId === widgetId);
}

/**
 * 沿级联向上收集仍然有效的条件。
 * 中间级没有选值只表示该级不限制，祖先条件继续生效；遇到环则停止。
 */
export function collectCascadeFilterConds(input: {
  widget: DashboardWidget;
  widgets: DashboardWidget[];
  runtime: DashboardFilterState;
  datasetId: string;
}): DashboardFilterCond[] {
  if (input.widget.style?.filterLinkMode !== 'linked') return [];
  const conds: DashboardFilterCond[] = [];
  const seen = new Set<string>([input.widget.widgetId]);
  let parentId = String(input.widget.style.linkedFilterWidgetId || '');
  while (parentId && !seen.has(parentId)) {
    const parent = findCascadeFilter(input.widgets, parentId);
    if (!parent) break;
    seen.add(parent.widgetId);
    const condition = mappedRuntimeFilter(parent, input.datasetId, input.runtime);
    if (condition) conds.push(condition);
    if (parent.style?.filterLinkMode !== 'linked') break;
    parentId = String(parent.style.linkedFilterWidgetId || '');
  }
  return conds;
}

export function listDashboardDistinctValues(
  datasetId: string,
  fieldId: string,
  filters?: DashboardFilterCond[],
): string[] {
  const dataset = getQueryDataset(datasetId);
  if (!dataset || !fieldId) return [];
  const { containerPrefix, expandedRows } = prepareExpanded({
    dataset,
    fieldIds: [fieldId],
    filters,
  });
  const set = new Set<string>();
  for (const r of expandedRows) {
    const raw = readExpandedValue(r, fieldId, containerPrefix);
    if (raw !== null && raw !== undefined && raw !== '') {
      for (const value of Array.isArray(raw) ? raw : [raw]) {
        const text = displayDashboardValue(value);
        if (text) set.add(text);
      }
    }
  }
  // 明细表 table_paged：field-distinct 直接返回 { '容器.子字段': '值' }
  if (fieldId.includes('.')) {
    for (const row of dataset.rows) {
      if (!Object.hasOwn(row, fieldId)) continue;
      const raw = row[fieldId];
      if (raw === null || raw === undefined || raw === '') continue;
      for (const value of Array.isArray(raw) ? raw : [raw]) {
        const text = displayDashboardValue(value);
        if (text) set.add(text);
      }
    }
  }
  return [...set];
}

export function queryDashboardMetricCard(params: DashboardQueryInput): number | null {
  const dataset = getQueryDataset(params.datasetId);
  if (!dataset) return null;
  const metric = params.metrics[0];
  if (!metric) return null;

  const { containerPrefix, expandedRows } = prepareExpanded({
    dataset,
    fieldIds: [metric.fieldId, ...params.dimensions.map((d) => d.fieldId)],
    filters: params.filters,
  });
  return aggregateValues(expandedRows, metric.fieldId, {
    aggregation: resolveMetricAggregation(dataset, metric),
    containerPrefix,
  });
}

export function queryDashboardBarChart(
  params: DashboardQueryInput,
): DashboardBarQueryResult | null {
  const dataset = getQueryDataset(params.datasetId);
  if (!dataset) return null;
  const dimensions = params.dimensions.filter((item) => Boolean(item?.fieldId));
  const metricList = params.metrics.filter((item) => Boolean(item?.fieldId));
  if (!dimensions.length || !metricList.length) return null;

  // 无法有效分组/汇总时返回空结果，由展示层给出「不符合维度/指标要求」提示。
  if (diagnoseChartBinding(params) !== 'ok') {
    return { categories: [], values: [], series: [] };
  }

  const fieldIds = [
    ...dimensions.map((item) => item.fieldId),
    ...metricList.map((item) => item.fieldId),
  ];
  const { containerPrefix, expandedRows } = prepareExpanded({
    dataset,
    fieldIds,
    filters: params.filters,
  });

  // 分组保留独立维度值，显示名称仍用「 / 」拼接，避免字段内容包含连接符时合并。
  const grouped = new Map<string, { name: string; rows: ExpandedRow[] }>();
  for (const row of expandedRows) {
    const parts = chartDimensionParts({
      row,
      dimensions,
      dataset,
      containerPrefix,
    });
    const key = JSON.stringify(parts);
    const bucket = grouped.get(key);
    if (bucket) bucket.rows.push(row);
    else grouped.set(key, { name: parts.join(' / '), rows: [row] });
  }

  const totals = metricList.map((metric) =>
    aggregateValues(expandedRows, metric.fieldId, {
      aggregation: resolveMetricAggregation(dataset, metric),
      containerPrefix,
    }),
  );

  const pairs: { k: string; values: number[] }[] = [];
  for (const { name: k, rows } of grouped.values()) {
    const values = metricList.map((metric, metricIndex) => {
      const rawValue = aggregateValues(rows, metric.fieldId, {
        aggregation: resolveMetricAggregation(dataset, metric),
        containerPrefix,
      });
      if (metricCalculation(metric) === 'ratio') {
        const total = totals[metricIndex] ?? 0;
        return total ? (rawValue / total) * 100 : 0;
      }
      return rawValue;
    });
    pairs.push({ k, values });
  }

  const sort = params.sort || 'metric_desc';
  if (sort === 'metric_asc' || sort === 'asc') {
    pairs.sort((a, b) => (a.values[0] ?? 0) - (b.values[0] ?? 0));
  } else if (sort === 'name_asc') {
    pairs.sort((a, b) => a.k.localeCompare(b.k, 'zh-Hans-CN'));
  } else if (sort === 'name_desc') {
    pairs.sort((a, b) => b.k.localeCompare(a.k, 'zh-Hans-CN'));
  } else {
    // default / metric_desc / desc
    pairs.sort((a, b) => (b.values[0] ?? 0) - (a.values[0] ?? 0));
  }

  const limit =
    Number.isFinite(params.limit) && (params.limit as number) > 0
      ? Math.trunc(params.limit as number)
      : 0;
  const sliced = limit > 0 ? pairs.slice(0, limit) : pairs;
  const categories = sliced.map((p) => p.k);
  const series = metricList.map((metric, metricIndex) => ({
    name: metric.alias || metric.fieldName || `指标${metricIndex + 1}`,
    values: sliced.map((p) => p.values[metricIndex] ?? 0),
    calculation: metricCalculation(metric),
  }));

  return {
    categories,
    values: series[0]?.values ?? [],
    series,
  };
}

export function queryDashboardLineChart(
  params: DashboardQueryInput,
): DashboardLineQueryResult | null {
  // 与柱状图共用聚合：多维度拼接、日期粒度、占比计算（对齐原型 aggregateChartSeriesRows）
  const bar = queryDashboardBarChart(
    !params.sort || params.sort === 'default' ? { ...params, sort: 'metric_desc' } : params,
  );
  if (!bar) return null;
  return {
    x: bar.categories,
    values: bar.values,
    series: bar.series,
  };
}

export function queryDashboardPieChart(
  params: DashboardQueryInput,
): DashboardPieQueryResult | null {
  const bar = queryDashboardBarChart({
    ...params,
    // 饼图只支持一个指标，查询侧再兜底，避免旧 Schema 或外部数据传入多指标。
    metrics: params.metrics.slice(0, 1),
    sort: !params.sort || params.sort === 'default' ? 'metric_desc' : params.sort,
    // 不在查询阶段截断；扇形合并规则在展示层按最多 10 块处理
    limit: params.limit,
  });
  if (!bar) return null;
  return { labels: bar.categories, values: bar.values };
}

export function queryDashboardDetailTable(
  params: DashboardQueryInput & { limit?: number; sortField?: string; sortOrder?: 'asc' | 'desc' },
): DashboardDetailTableResult | null {
  const dataset = getQueryDataset(params.datasetId);
  if (!dataset) return null;
  const dimensions = params.dimensions;
  const metrics = params.metrics;

  const { containerPrefix, expandedRows } = prepareExpanded({
    dataset,
    fieldIds: [...dimensions.map((d) => d.fieldId), ...metrics.map((m) => m.fieldId)],
    filters: params.filters,
  });

  /**
   * 明细表取数窗口（与后端一致）：
   * 先筛选得到 expandedRows，再按主表 created_at/_id 取最新 N 条；
   * 子表行跟随这些主表全量带出（不做子表独立 Top N）。
   */
  const rowLimit = coerceTableRowLimit(params.limit ?? TABLE_ROW_LIMIT_DEFAULT);
  const parentOrder: Array<Record<string, unknown>> = [];
  const seenParents = new Set<Record<string, unknown>>();
  for (const row of expandedRows) {
    if (seenParents.has(row.parent)) continue;
    seenParents.add(row.parent);
    parentOrder.push(row.parent);
  }
  const keptParents = new Set(takeLatestTableRows(parentOrder, rowLimit));
  const windowedRows = expandedRows.filter((row) => keptParents.has(row.parent));

  const columns: DashboardDetailTableColumn[] = [
    ...dimensions.map((d) => ({
      fieldId: d.fieldId,
      fieldName: d.alias || d.fieldName,
      fieldType: dataset.fieldMetaById.get(d.fieldId)?.fieldType || 'text',
      dateFormat: d.dateFormat,
      numberFormat: d.numberFormat,
    })),
    ...metrics.map((m) => ({
      fieldId: m.fieldId,
      fieldName: m.alias || m.fieldName,
      fieldType: dataset.fieldMetaById.get(m.fieldId)?.fieldType || 'number',
      dateFormat: m.dateFormat,
      numberFormat: m.numberFormat,
    })),
  ];

  const records = windowedRows.map((r) => {
    const record: Record<string, unknown> = {};
    for (const c of columns) {
      record[c.fieldId] = readExpandedValue(r, c.fieldId, containerPrefix);
    }
    return record;
  });

  // 展示排序：只对窗口内数据排序，不改变取数窗口。
  const sortField = params.sortField?.trim() ?? '';
  const sortColumn = columns.find((col) => col.fieldId === sortField);
  if (sortColumn && (params.sortOrder === 'asc' || params.sortOrder === 'desc')) {
    const dir = params.sortOrder === 'asc' ? 1 : -1;
    records.sort((left, right) => {
      const compared = compareDetailValues(
        left[sortColumn.fieldId],
        right[sortColumn.fieldId],
        sortColumn.fieldType,
      );
      return compared * dir;
    });
  }

  return { columns, rows: records };
}

function compareDetailValues(left: unknown, right: unknown, fieldType: string): number {
  if (isMetricFieldType(fieldType)) {
    return (parseAsNumber(left) ?? 0) - (parseAsNumber(right) ?? 0);
  }
  if (DATE_FIELD_TYPES.has(fieldType) || fieldType === 'dateRange') {
    return (parseAsDate(left) ?? 0) - (parseAsDate(right) ?? 0);
  }
  return String(left ?? '').localeCompare(String(right ?? ''), 'zh-Hans-CN');
}

export function queryDashboardRanking(
  params: DashboardQueryInput & { sortOrder?: 'asc' | 'desc'; topN?: number },
): DashboardRankingItem[] | null {
  const bar = queryDashboardBarChart(params);
  if (!bar) return null;
  const pairs = bar.categories.map((label, idx) => ({
    label,
    value: bar.values[idx] ?? 0,
  }));
  const order = params.sortOrder === 'asc' ? 1 : -1;
  pairs.sort((a, b) => (a.value - b.value) * order);
  const rawTopN = Number(params.topN);
  const topN = Number.isFinite(rawTopN) && rawTopN > 0 ? Math.trunc(rawTopN) : 0;
  const sliced = topN > 0 ? pairs.slice(0, topN) : pairs;
  return sliced.map((item, idx) => ({
    rank: idx + 1,
    label: item.label,
    value: item.value,
  }));
}

export function queryDashboardProgress(
  params: DashboardQueryInput & {
    currentMetrics?: DashboardMetricRef[];
    targetMetrics?: DashboardMetricRef[];
    targetValue?: number;
  },
): DashboardProgressResult | null {
  const dataset = getQueryDataset(params.datasetId);
  if (!dataset) return null;
  const currentMetrics = (params.currentMetrics ?? params.metrics.slice(0, 1)).filter((metric) =>
    Boolean(metric?.fieldId),
  );
  const targetMetrics = (params.targetMetrics ?? params.metrics.slice(1, 2)).filter((metric) =>
    Boolean(metric?.fieldId),
  );
  if (!currentMetrics.length) return null;

  const fieldIds = [
    ...params.dimensions.map((dimension) => dimension.fieldId),
    ...currentMetrics.map((metric) => metric.fieldId),
    ...targetMetrics.map((metric) => metric.fieldId),
  ];
  const { containerPrefix, expandedRows } = prepareExpanded({
    dataset,
    fieldIds,
    filters: params.filters,
  });

  const groups = new Map<string, { name: string; rows: ExpandedRow[] }>();
  if (params.dimensions.length) {
    for (const row of expandedRows) {
      const values = params.dimensions.map((dimension) => {
        const raw = readExpandedValue(row, dimension.fieldId, containerPrefix);
        if (raw === null || raw === undefined || raw === '') return '未分类';
        const fieldType = dataset.fieldMetaById.get(dimension.fieldId)?.fieldType;
        if (fieldType === 'date') {
          const timestamp = parseAsDate(raw);
          if (timestamp !== null) return formatDateLabel(timestamp);
        }
        return displayDashboardValue(raw) || '未分类';
      });
      const key = JSON.stringify(values);
      const group = groups.get(key);
      if (group) group.rows.push(row);
      else groups.set(key, { name: values.join(' / '), rows: [row] });
    }
  } else {
    groups.set('__all__', { name: '', rows: expandedRows });
  }

  const currentTotals = currentMetrics.map((metric) =>
    aggregateValues(expandedRows, metric.fieldId, {
      aggregation: resolveMetricAggregation(dataset, metric),
      containerPrefix,
    }),
  );
  const targetTotals = targetMetrics.map((metric) =>
    aggregateValues(expandedRows, metric.fieldId, {
      aggregation: resolveMetricAggregation(dataset, metric),
      containerPrefix,
    }),
  );

  const allItems = [...groups.values()].flatMap((group) =>
    currentMetrics.map((currentMetric, index) => {
      const targetMetric = targetMetrics[index] ?? targetMetrics[0];
      let current = aggregateValues(group.rows, currentMetric.fieldId, {
        aggregation: resolveMetricAggregation(dataset, currentMetric),
        containerPrefix,
      });
      let target = 0;
      if (targetMetric) {
        target = aggregateValues(group.rows, targetMetric.fieldId, {
          aggregation: resolveMetricAggregation(dataset, targetMetric),
          containerPrefix,
        });
      } else if (typeof params.targetValue === 'number' && Number.isFinite(params.targetValue)) {
        target = params.targetValue;
      }
      // 完成率始终按原始当前/目标计算，再对展示值做占比转换，避免进度条语义被改写。
      const percent = target > 0 ? (current / target) * 100 : 0;
      if (metricCalculation(currentMetric) === 'ratio') {
        const currentTotal = currentTotals[index] ?? 0;
        current = currentTotal ? (current / currentTotal) * 100 : 0;
      }
      if (targetMetric && metricCalculation(targetMetric) === 'ratio') {
        const targetIndex = targetMetrics[index] ? index : 0;
        const targetTotal = targetTotals[targetIndex] ?? 0;
        target = targetTotal ? (target / targetTotal) * 100 : 0;
      }
      const currentFieldName =
        currentMetric.alias || currentMetric.fieldName || currentMetric.fieldId;
      const targetFieldName =
        targetMetric?.alias || targetMetric?.fieldName || targetMetric?.fieldId || '目标值';
      const hasMultipleMetrics = currentMetrics.length > 1 || targetMetrics.length > 1;
      const name = hasMultipleMetrics
        ? `${group.name ? `${group.name} · ` : ''}${currentFieldName}/${targetFieldName}`
        : group.name;
      return {
        name,
        current,
        target,
        percent,
        currentFieldName,
        targetFieldName,
        currentCalculation: metricCalculation(currentMetric),
        targetCalculation: targetMetric ? metricCalculation(targetMetric) : 'none',
      } satisfies DashboardProgressItem;
    }),
  );
  const rawLimit = Number(params.limit);
  const limit = Number.isFinite(rawLimit) && rawLimit > 0 ? Math.trunc(rawLimit) : 0;
  const items = limit > 0 ? allItems.slice(0, limit) : allItems;

  const first = items[0] ?? {
    name: '',
    current: 0,
    target: 0,
    percent: 0,
    currentFieldName: currentMetrics[0].fieldName || currentMetrics[0].fieldId,
    targetFieldName: targetMetrics[0]?.fieldName || targetMetrics[0]?.fieldId || '目标值',
  };
  return { ...first, items, totalCount: allItems.length };
}

export interface DashboardWidgetAggregatePeriod {
  key: string;
  label: string;
  periodStart: string;
}

export interface DashboardWidgetAggregateSeries {
  fieldId: string;
  name: string;
  aggregation: string;
  values: Array<number | null>;
  rawValues?: Array<number | null>;
  compareValues?: Array<number | null>;
  changePercents?: Array<number | null>;
}

export interface DashboardWidgetAggregateResult {
  notice?: string; // jdy2-xj: 有些分组没显示的说明
  widgetId?: string;
  datasetId?: string;
  categories: string[];
  periods: DashboardWidgetAggregatePeriod[];
  series: DashboardWidgetAggregateSeries[];
  totals: Record<string, number | null>;
  comparison?: { mode: string; timeField?: string; granularity?: string; display?: string };
  lastUpdateTime?: string;
}

function metricCalc(metric: DashboardMetricRef): DashboardMetricCalculation {
  return metricCalculation(metric);
}

function readNullableNumber(value: unknown): number | null {
  if (value === null || value === undefined || value === '') return null;
  const n = Number(value);
  return Number.isFinite(n) ? n : null;
}

/** 合计里的 JSON null 表示全空 SUM。其它无法识别的值仍按原来收成 0。 */
export function readDashboardAggregateTotal(value: unknown): number | null {
  if (value === null) return null;
  const n = Number(value);
  return Number.isFinite(n) ? n : 0;
}

function seriesDisplayValues(
  series: DashboardWidgetAggregateSeries | undefined,
  calculation: DashboardMetricCalculation,
  bounds: { total: number; fallbackLength: number },
): Array<number | null> {
  if (calculation === 'mom' || calculation === 'yoy') {
    const percents = series?.changePercents;
    if (Array.isArray(percents) && percents.length) {
      return percents.map((value) => readNullableNumber(value));
    }
  }
  const values = Array.isArray(series?.values)
    ? series.values.map((value) => readNullableNumber(value))
    : Array.from({ length: bounds.fallbackLength }, () => null);
  if (calculation === 'ratio') {
    return values.map((value) => {
      if (value === null) return null;
      if (!bounds.total) return 0;
      return (value / bounds.total) * 100;
    });
  }
  return values;
}

export function barResultFromAggregate(
  result: DashboardWidgetAggregateResult | null,
  metrics: DashboardMetricRef[],
): DashboardBarQueryResult | null {
  if (!result) return null;
  const metricList = metrics.filter((item) => Boolean(item?.fieldId));
  if (!metricList.length) return null;
  const series = metricList.map((metric, index) => {
    const raw =
      result.series[index] ?? result.series.find((item) => item.fieldId === metric.fieldId);
    const calculation = metricCalc(metric);
    const total = Number(result.totals[metric.fieldId] ?? 0);
    return {
      name: metric.alias || metric.fieldName || raw?.name || `指标${index + 1}`,
      values: seriesDisplayValues(raw, calculation, {
        total,
        fallbackLength: result.categories.length,
      }),
      calculation,
    };
  });
  return {
    categories: result.categories,
    values: series[0]?.values ?? [],
    series,
  };
}

export function lineResultFromAggregate(
  result: DashboardWidgetAggregateResult | null,
  metrics: DashboardMetricRef[],
): DashboardLineQueryResult | null {
  const bar = barResultFromAggregate(result, metrics);
  if (!bar) return null;
  return { x: bar.categories, values: bar.values, series: bar.series };
}

/** 有分类且有效数值全部为 0。负数不是零总额。 */
export function pieValuesAreAllZero(values: Array<number | null | undefined>): boolean {
  const numeric = values.filter(
    (value): value is number => typeof value === 'number' && Number.isFinite(value),
  );
  return numeric.length > 0 && numeric.every((value) => value === 0);
}

/** 正数态必须显式打开悬停，避免零态 tooltip.show:false 在合并后残留。 */
export function pieTooltipVisible(zeroTotal: boolean): boolean {
  return !zeroTotal;
}

/** 扇区占比：默认两位，手动 0～8 位。百分号只加一次，不先取整再补零。 */
export function formatPieSharePercent(
  value: number,
  total: number,
  decimalPlaces = 'auto',
): string {
  const safeTotal = Number.isFinite(total) ? total : 0;
  const safeValue = Number.isFinite(value) ? Math.max(0, value) : 0;
  const percent = safeTotal > 0 ? (safeValue / safeTotal) * 100 : 0;
  const places = resolveDisplayDecimalPlaces(decimalPlaces, [], true);
  return `${formatDisplayDecimal(percent, places, { locale: 'en-US', grouping: false })}%`;
}

export function pieResultFromAggregate(
  result: DashboardWidgetAggregateResult | null,
  metrics: DashboardMetricRef[],
): DashboardPieQueryResult | null {
  const forced = metrics.slice(0, 1).map((metric) => ({
    ...metric,
    calculation: metricCalc(metric) === 'ratio' ? ('ratio' as const) : ('none' as const),
  }));
  const bar = barResultFromAggregate(result, forced);
  if (!bar) return null;
  return {
    labels: bar.categories,
    values: bar.values.map((value) => (value === null || !Number.isFinite(value) ? 0 : value)),
  };
}

export function metricValueFromAggregate(
  result: DashboardWidgetAggregateResult | null,
  metric: DashboardMetricRef,
  index = 0,
): number | null {
  if (!result) return null;
  const raw = result.series[index] ?? result.series.find((item) => item.fieldId === metric.fieldId);
  const values =
    Array.isArray(raw?.rawValues) && raw.rawValues.length ? raw.rawValues : raw?.values;
  const rawLast = Array.isArray(values) && values.length ? values[values.length - 1] : undefined;
  const last = readNullableNumber(rawLast);
  if (metricCalc(metric) === 'ratio') {
    const total = readNullableNumber(result.totals[metric.fieldId]);
    return last === null || total === null || total === 0 ? null : 100;
  }
  // 有分类点且 SUM 明确为 null：字段全空。没有分类点仍按无记录显示 0。
  const aggregation = metric.aggregation || 'sum';
  if (aggregation === 'sum' && Array.isArray(values) && values.length > 0 && rawLast === null) {
    return null;
  }
  return last ?? 0;
}

export function metricChangeFromAggregate(
  result: DashboardWidgetAggregateResult | null,
  metric: DashboardMetricRef,
  index = 0,
): number | null {
  if (!result) return null;
  const calc = metricCalc(metric);
  if (calc !== 'mom' && calc !== 'yoy') return null;
  const raw = result.series[index] ?? result.series.find((item) => item.fieldId === metric.fieldId);
  const percents = raw?.changePercents;
  if (!Array.isArray(percents) || !percents.length) return null;
  return readNullableNumber(percents[percents.length - 1]);
}

export function rankingFromAggregate(
  result: DashboardWidgetAggregateResult | null,
  metrics: DashboardMetricRef[],
  sort: { order?: 'asc' | 'desc'; by?: 'value' | 'change' } = {},
): DashboardRankingItem[] | null {
  const sortOrder = sort.order === 'asc' ? 'asc' : 'desc';
  const sortBy = sort.by === 'change' ? 'change' : 'value';
  if (!result) return null;
  const metric = metrics.find((item) => Boolean(item?.fieldId));
  if (!metric) return null;
  const calculation = metricCalc(metric);
  const bar = barResultFromAggregate(result, [metric]);
  if (!bar) return null;
  const series = result.series[0] ?? result.series.find((item) => item.fieldId === metric.fieldId);
  const pairs = bar.categories.map((label, idx) => {
    const change = readNullableNumber(series?.changePercents?.[idx]);
    const raw = readNullableNumber(series?.rawValues?.[idx] ?? series?.values?.[idx]);
    let display: number | null = bar.values[idx] ?? 0;
    if (calculation === 'mom' || calculation === 'yoy') {
      display = sortBy === 'change' ? change : raw;
    }
    return { label, value: display, sortValue: sortBy === 'change' ? change : raw };
  });
  const order = sortOrder === 'asc' ? 1 : -1;
  pairs.sort((a, b) => {
    if (a.sortValue === null && b.sortValue === null) return 0;
    if (a.sortValue === null) return 1;
    if (b.sortValue === null) return -1;
    return (a.sortValue - b.sortValue) * order;
  });
  return pairs.map((item, idx) => ({ rank: idx + 1, label: item.label, value: item.value }));
}

export function progressFromAggregate(
  result: DashboardWidgetAggregateResult | null,
  input: {
    dimensions: DashboardFieldRef[];
    currentMetrics: DashboardMetricRef[];
    targetMetrics: DashboardMetricRef[];
    targetValue?: number;
    limit?: number;
    showGrowth?: boolean;
  },
): DashboardProgressResult | null {
  if (!result) return null;
  const currentMetrics = input.currentMetrics.filter((metric) => Boolean(metric?.fieldId));
  const targetMetrics = input.targetMetrics.filter((metric) => Boolean(metric?.fieldId));
  if (!currentMetrics.length) return null;
  const categories = result.categories.length ? result.categories : ['数据'];
  const allItems = categories.flatMap((category, categoryIndex) =>
    currentMetrics.map((currentMetric, index) => {
      const targetMetric = targetMetrics[index] ?? targetMetrics[0];
      const currentSeries = result.series[index];
      const targetSeries = targetMetric
        ? result.series[currentMetrics.length + (targetMetrics[index] ? index : 0)]
        : null;
      const currentCalc = metricCalc(currentMetric);
      const useGrowth =
        Boolean(input.showGrowth) && (currentCalc === 'mom' || currentCalc === 'yoy');
      let current =
        readNullableNumber(
          currentSeries?.rawValues?.[categoryIndex] ?? currentSeries?.values?.[categoryIndex],
        ) ?? 0;
      let target = 0;
      if (targetMetric) {
        target = readNullableNumber(targetSeries?.values?.[categoryIndex]) ?? 0;
      } else if (typeof input.targetValue === 'number' && Number.isFinite(input.targetValue)) {
        target = input.targetValue;
      }
      // 完成率按原始当前/目标计算；占比只转换展示数字，不改变进度条。
      let percent: number | null = target > 0 ? (current / target) * 100 : 0;
      if (currentCalc === 'ratio') {
        const total = Number(result.totals[currentMetric.fieldId] ?? 0);
        current = total ? (current / total) * 100 : 0;
      }
      if (targetMetric && metricCalc(targetMetric) === 'ratio') {
        const total = Number(result.totals[targetMetric.fieldId] ?? 0);
        target = total ? (target / total) * 100 : 0;
      }
      if (useGrowth) {
        current =
          readNullableNumber(
            currentSeries?.rawValues?.[categoryIndex] ?? currentSeries?.values?.[categoryIndex],
          ) ?? 0;
        target = readNullableNumber(currentSeries?.compareValues?.[categoryIndex]);
        percent = readNullableNumber(currentSeries?.changePercents?.[categoryIndex]);
      }
      const currentFieldName =
        currentMetric.alias || currentMetric.fieldName || currentMetric.fieldId;
      const targetFieldName =
        targetMetric?.alias || targetMetric?.fieldName || targetMetric?.fieldId || '目标值';
      const hasMultipleMetrics = currentMetrics.length > 1 || targetMetrics.length > 1;
      const groupName = input.dimensions.length ? category : '';
      const name = hasMultipleMetrics
        ? `${groupName ? `${groupName} · ` : ''}${currentFieldName}/${targetFieldName}`
        : groupName;
      return {
        name,
        current,
        target,
        percent,
        currentFieldName,
        targetFieldName,
        currentCalculation: useGrowth ? 'none' : currentCalc,
        targetCalculation: !useGrowth && targetMetric ? metricCalc(targetMetric) : 'none',
      } satisfies DashboardProgressItem;
    }),
  );
  const limit = input.limit && input.limit > 0 ? input.limit : 0;
  const items = limit > 0 ? allItems.slice(0, limit) : allItems;
  const first = items[0] ?? {
    name: '',
    current: 0,
    target: 0,
    percent: 0,
    currentFieldName: currentMetrics[0].fieldName || currentMetrics[0].fieldId,
    targetFieldName: targetMetrics[0]?.fieldName || targetMetrics[0]?.fieldId || '目标值',
  };
  return { ...first, items, totalCount: allItems.length };
}

export interface DashboardPreviewQuery {
  datasetId: string;
  dimensions: DashboardFieldRef[];
  metrics: DashboardMetricRef[];
  currentValueField?: DashboardMetricRef[];
  targetValueField?: DashboardMetricRef[];
  filters: DashboardFilterCond[];
}

/**
 * 未绑定或尚未写入查询缓存时的空查询；不再回退演示数据。
 */
export function resolveUnboundPreviewQuery(widget: DashboardWidget): DashboardPreviewQuery {
  const binding = widget.dataBinding;
  return {
    datasetId: '',
    dimensions: binding?.dimensions ?? [],
    metrics: binding?.metrics ?? [],
    currentValueField: binding?.currentValueField,
    targetValueField: binding?.targetValueField,
    filters: binding?.filters ?? [],
  };
}

/** 组件实际用于筛选/查询的数据集：仅显式绑定，不再回退演示数据。 */
export function effectiveWidgetDatasetId(widget: DashboardWidget): string {
  return widget.dataSource?.sourceId || widget.datasetId || '';
}

export function isLinkableDashboardWidget(widget: DashboardWidget, selfWidgetId?: string): boolean {
  if (selfWidgetId && widget.widgetId === selfWidgetId) return false;
  if (['text', 'filter', 'clock', 'counter'].includes(widget.widgetType)) return false;
  return Boolean(effectiveWidgetDatasetId(widget));
}

export function defaultWidgetStyle(widgetType: string): Record<string, unknown> | undefined {
  if (widgetType === 'clock') {
    return {
      clockFormat: 'datetime',
      hour12: false,
      showSeconds: true,
      fontSize: 22,
      fontWeight: '700',
      align: 'center',
      padding: 8,
      background: 'transparent',
      showBorder: false,
    };
  }
  if (widgetType === 'counter') {
    const today = new Date();
    const y = today.getFullYear();
    const m = String(today.getMonth() + 1).padStart(2, '0');
    const d = String(today.getDate()).padStart(2, '0');
    return {
      counterMode: 'day_up',
      counterStartMode: 'specified',
      counterStartPending: false,
      counterStartAt: `${y}-${m}-${d}`,
      counterTargetAt: '',
      counterInitialValue: 0,
      counterTargetValue: '',
      counterStepValue: 1,
      counterStepPeriod: 'day',
      counterOnReach: 'stop',
      counterExpiredMessage: '已到期',
      counterDisplayFormat: 'days',
      counterPrefix: '',
      counterSuffix: '',
      decimalPlaces: 'auto',
      useThousands: true,
      showRuleHint: true,
      fontSize: 28,
      fontWeight: '700',
      align: 'center',
      padding: 16,
    };
  }
  if (widgetType === 'ranking') return { rankStyle: 'podium', sortOrder: 'desc', topN: 10 };
  if (widgetType === 'pie') {
    return {
      pieLabelLayout: 'outer',
      pieLabelContent: 'value',
      pieLegendContent: 'name',
      pieCenterContent: 'none',
      showDataLabel: true,
      mergeOthers: true,
    };
  }
  if (widgetType === 'progress') {
    return {
      colorScheme: 'platform',
      trackColor: '#edf1f7',
      showPercent: true,
      showCurrentValue: true,
      showTargetValue: true,
      decimalPlaces: 'auto',
    };
  }
  if (widgetType === 'table') {
    return {
      align: 'left',
      showSummary: true,
      freezeFirst: true,
      autoScroll: false,
      autoScrollSpeed: 'normal',
      columnWidth: 'fit',
      /** 显示前 N 条主表数据（10/25/50/100/200），默认 50 */
      tableRowLimit: 50,
    };
  }
  return undefined;
}

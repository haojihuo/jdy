/** 与后端 aggregate_func / SQL 一致：方差、标准差为样本（VAR_SAMP / STDDEV_SAMP） */
export type AggregateFunc =
  | 'count'
  | 'sum'
  | 'avg'
  | 'max'
  | 'min'
  | 'count_distinct'
  | 'var_samp'
  | 'stddev_samp'
  | 'median';

export const AGGREGATE_FUNCS: readonly AggregateFunc[] = [
  'sum',
  'avg',
  'max',
  'min',
  'count',
  'count_distinct',
  'var_samp',
  'stddev_samp',
  'median',
] as const;

export function isAggregateFunc(v: string): v is AggregateFunc {
  return (AGGREGATE_FUNCS as readonly string[]).includes(v);
}

/** 日期/时间分组粒度（与后端 AggregateDateGroupMode::MODES 对齐） */
export type DateTimeGroupMode =
  | '年'
  | '年-月'
  | '年-月-日'
  | '年-月-日 时'
  | '年-月-日 时:分'
  | '年-月-日 时:分:秒';

export const DATETIME_GROUP_MODES: readonly DateTimeGroupMode[] = [
  '年',
  '年-月',
  '年-月-日',
  '年-月-日 时',
  '年-月-日 时:分',
  '年-月-日 时:分:秒',
] as const;

export function isDateTimeFieldType(fieldType: string | undefined | null): boolean {
  const t = String(fieldType ?? '').toLowerCase();
  return t.includes('date') || t.includes('time');
}

export function defaultDateTimeGroupMode(fieldType: string): DateTimeGroupMode {
  const t = fieldType.toLowerCase().trim();
  if (t === 'date' || (t.includes('date') && !t.includes('time'))) {
    return '年-月-日';
  }
  return '年-月-日 时:分';
}

export interface AggregateGroupField {
  fieldCode: string;
  fieldName: string;
  fieldType: string;
  originNodeId?: string;
  originFieldCode?: string;
  sortOrder: number;
  /** 日期/时间字段的分组粒度 */
  selectedGroupMode?: DateTimeGroupMode;
}

export interface AggregateMetricField {
  fieldCode: string;
  fieldName: string;
  fieldType: string;
  aggregateFunc: AggregateFunc;
  aliasCode: string;
  aliasName: string;
  originNodeId?: string;
  originFieldCode?: string;
  sortOrder: number;
}

export interface AggregateNodeConfigPayload {
  groupFields: AggregateGroupField[];
  metrics: AggregateMetricField[];
}

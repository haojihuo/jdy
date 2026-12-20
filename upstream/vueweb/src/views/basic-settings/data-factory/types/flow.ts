export const FLOW_NODE_TYPES = [
  'input',
  'join',
  'union',
  'aggregate',
  'filter',
  'field',
  'row_filter',
  'dedupe',
  'multi_join',
  'output',
] as const;

export type FlowNodeType = (typeof FLOW_NODE_TYPES)[number];

/** Canonical + legal alias `field`. Unknown strings must not be treated as filter. */
export function isSupportedFlowNodeType(type: string): type is FlowNodeType {
  return (FLOW_NODE_TYPES as readonly string[]).includes(type);
}

export function unsupportedFlowNodeMessage(name: string, type: string): string {
  const shown = type.trim() === '' ? '(空)' : type;
  return `「${name}」类型不受支持：${shown}`;
}

export type {
  AggregateFunc,
  AggregateGroupField,
  AggregateMetricField,
  AggregateNodeConfigPayload,
  DateTimeGroupMode,
} from './flowAggregate';
export {
  AGGREGATE_FUNCS,
  DATETIME_GROUP_MODES,
  defaultDateTimeGroupMode,
  isAggregateFunc,
  isDateTimeFieldType,
} from './flowAggregate';

export interface FlowNode {
  id: string;
  /** Canonical / alias, or raw unknown type from Load (never silently rewritten). */
  type: string;
  name: string;
  x: number;
  y: number;
  status?: 'normal' | 'warning' | 'error' | 'success';
  config: Record<string, unknown>;
}

export interface FlowEdge {
  id: string;
  from: string;
  to: string;
}

export interface FlowSummary {
  id: string | number;
  name: string;
  /** Business-visible output dataset name (empty -> '-'). */
  outputTable: string;
  /** Physical result table (df_rt_*); empty if not provisioned. */
  outputPhysicalTable: string;
  updatedAt: string;
  /** 0 未发布 1 已发布 */
  publishStatus: number;
  publishVersion: number;
  publishedAt: string | null;
}

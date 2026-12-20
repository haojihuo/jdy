export type FlowNodeType = 'input' | 'join' | 'union' | 'aggregate' | 'filter' | 'field' | 'row_filter' | 'dedupe' | 'output'

export type {
  AggregateFunc,
  AggregateGroupField,
  AggregateMetricField,
  AggregateNodeConfigPayload,
  DateTimeGroupMode,
} from './flowAggregate'
export {
  AGGREGATE_FUNCS,
  DATETIME_GROUP_MODES,
  defaultDateTimeGroupMode,
  isAggregateFunc,
  isDateTimeFieldType,
} from './flowAggregate'

export interface FlowNode {
  id: string
  type: FlowNodeType
  name: string
  x: number
  y: number
  status?: 'normal' | 'warning' | 'error' | 'success'
  config: Record<string, unknown>
}

export interface FlowEdge {
  id: string
  from: string
  to: string
}

export interface FlowSummary {
  id: string | number
  name: string
  outputTable: string
  updatedAt: string
}


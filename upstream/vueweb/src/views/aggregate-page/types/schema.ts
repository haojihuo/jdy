/**
 * 聚合页 Schema。
 *
 * 只描述「取哪张输出表、展示哪些字段、命中条件时怎么标色、表格怎么显示」，
 * 不存任何行数据快照——数据工厂更新数据后，页面应实时取到新数据。
 */

/** 数据源类型。当前仅数据工厂，数据中台入口后续再开放 */
export type AggregateSourceType = 'data_factory';

/** 选中的数据工厂输出表 */
export interface AggregateSourceRef {
  /** 数据流 ID，取数时作为 flowId 使用 */
  flowId: number;
  /** 输出表业务名称，卡片与页面副标题展示用 */
  datasetName: string;
  /** 物理结果表名（df_rt_*），仅作展示与排查用 */
  tableName: string;
}

/**
 * 输出表字段类型，取值与数据工厂结果表登记的标准类型一致。
 * 旧 schema 与旧结果表拿不到类型时按 string 处理。
 */
export type AggregateFieldType =
  | 'string'
  | 'text'
  | 'integer'
  | 'number'
  | 'date'
  | 'time'
  | 'datetime'
  | 'boolean'
  | 'json';

const AGGREGATE_FIELD_TYPES: AggregateFieldType[] = [
  'string',
  'text',
  'integer',
  'number',
  'date',
  'time',
  'datetime',
  'boolean',
  'json',
];

export function normalizeAggregateFieldType(raw: unknown): AggregateFieldType {
  const value = String(raw ?? '')
    .trim()
    .toLowerCase() as AggregateFieldType;
  return AGGREGATE_FIELD_TYPES.includes(value) ? value : 'string';
}

/** 输出表字段。code 为物理列名，name 为业务列名（行数据的 key） */
export interface AggregateColumnRef {
  code: string;
  name: string;
  type: AggregateFieldType;
}

/** 条件运算符全集。具体字段可选哪些，由其字段类型决定 */
export type AggregateConditionOperator =
  | 'equals'
  | 'notEquals'
  | 'contains'
  | 'notContains'
  | 'gt'
  | 'gte'
  | 'lt'
  | 'lte'
  | 'empty'
  | 'notEmpty';

/**
 * 一张数据范围卡内条件之间的生效方式。
 *
 * joint：条件共同生效，整行同时命中全部条件才上色，只能按行应用；
 * independent：条件各自生效，每条条件单独判定，可按行或按列应用。
 */
export type AggregateColorRuleMode = 'joint' | 'independent';

/** 命中后上色的范围：整行，或条件自身所在的那一列 */
export type AggregateColorApplyScope = 'row' | 'column';

/** 一条字段条件。颜色挂在所属的数据范围卡上，条件本身不带颜色 */
export interface AggregateColorCondition {
  id: string;
  /** 业务列名，与 AggregateColumnRef.name 一致 */
  field: string;
  /** 物理列名，为后续条件下推到后端预留 */
  fieldCode: string;
  operator: AggregateConditionOperator;
  value: string;
}

/**
 * 一张数据范围卡：一组条件 + 一种生效方式 + 一个应用范围 + 一种颜色。
 * 只做标色，不会隐藏任何行。
 */
export interface AggregateColorRule {
  id: string;
  mode: AggregateColorRuleMode;
  applyScope: AggregateColorApplyScope;
  color: string;
  colorEnabled: boolean;
  conditions: AggregateColorCondition[];
}

export type AggregateTableDensity = 'standard' | 'compact' | 'loose';
export type AggregateTableAlign = 'left' | 'center' | 'right';

export interface AggregateTableDisplay {
  density: AggregateTableDensity;
  align: AggregateTableAlign;
}

export interface AggregateSchema {
  pageType: 'aggregate';
  pageName: string;
  versionNo: number;
  sourceType: AggregateSourceType;
  source: AggregateSourceRef | null;
  /** 选源时记录的字段清单，用于字段面板即时回显；每次取数后会与最新结果对齐 */
  columns: AggregateColumnRef[];
  /** 勾选展示的业务列名，顺序以 columns 为准 */
  selectedFields: string[];
  /** 数据范围卡，命中即按卡片设定的范围与颜色填色；靠后的卡片优先 */
  colorRules: AggregateColorRule[];
  tableDisplay: AggregateTableDisplay;
}

export const AGGREGATE_DEFAULT_PAGE_NAME = '未命名聚合页';

export function createEmptyAggregateSchema(pageName?: string): AggregateSchema {
  return {
    pageType: 'aggregate',
    pageName: pageName?.trim() || AGGREGATE_DEFAULT_PAGE_NAME,
    versionNo: 1,
    sourceType: 'data_factory',
    source: null,
    columns: [],
    selectedFields: [],
    colorRules: [],
    tableDisplay: { density: 'standard', align: 'left' },
  };
}

export function cloneAggregateSchema(schema: AggregateSchema): AggregateSchema {
  return JSON.parse(JSON.stringify(schema)) as AggregateSchema;
}

export interface AggregateScope {
  systemAppId: number;
  columnId: number;
}

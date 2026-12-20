/**
 * 仪表盘数据源适配：把表单「选择数据」接口与数据工厂输出表收成 DashboardDataset。
 * 数据工厂数据源 ID 为 data_factory:{flowId}，app_id 取仪表盘 systemAppId；聚合页这轮不接。
 */
import {
  type FormDesignerDisplayFieldItem,
  getFormDesignerDataSources,
  getFormDesignerDisplayFields,
} from '@/service/api/form-designer';
import type {
  DashboardDataset,
  DashboardDatasetField,
  DashboardSourceType,
  DashboardWidget,
} from '../types/schema';
import { isMetricFieldType } from '../utils/aggregation';
import {
  listDataFactoryDashboardDatasets,
  loadDataFactoryDashboardFields,
  parseDataFactoryFlowId,
} from './dashboard-data-factory';
import { effectiveWidgetDatasetId } from './dashboard-query-engine';

export { effectiveWidgetDatasetId };
export {
  METRIC_FIELD_TYPES,
  aggregationOptionsForFieldType,
  coerceAggregation,
  coerceMetricRef,
  coerceMetricRefs,
  defaultAggregationForFieldType,
  isMetricFieldType,
} from '../utils/aggregation';

const DATE_FIELD_TYPES = new Set(['date']);

/** 表单控件 type → 仪表盘 fieldType。筛选项后续按这些类型出控件，不能一律收成 text。 */
const FORM_TYPE_MAP: Record<string, string> = {
  number: 'number',
  currency: 'currency',
  percent: 'percent',
  date_time: 'date',
  date: 'date',
  date_range: 'date',
  subform: 'subform',
  select: 'select',
  multi_select: 'select',
  radio: 'select',
  checkbox: 'select',
  status: 'status',
  member: 'member',
  member_picker: 'member',
  member_multi: 'member',
  department: 'department',
  department_picker: 'department',
  department_multi: 'department',
  customer: 'customer',
  select_data: 'customer',
};

export interface DashboardFieldOption {
  fieldId: string;
  fieldName: string;
  fieldType: string;
}

export function formDatasetId(columnId: number): string {
  return `form:${Math.trunc(columnId)}`;
}

export function parseFormColumnId(datasetId: string): number | null {
  if (!datasetId.startsWith('form:')) return null;
  const n = Number(datasetId.slice(5));
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : null;
}

export {
  DATA_FACTORY_DATASET_PREFIX,
  type DataFactoryFlowOption,
  dataFactoryDatasetId,
  dataFactoryLastUpdateTime,
  listDataFactoryDashboardDatasets,
  listDataFactoryFlowOptions,
  loadDataFactoryDashboardFields,
  parseDataFactoryFlowId,
} from './dashboard-data-factory';

export interface DashboardDatasetRef {
  sourceType: Extract<DashboardSourceType, 'form' | 'data_factory'>;
  /** 表单为栏目 ID，数据工厂为 flowId */
  refId: number;
}

/** 解析数据源 ID：form:{columnId} / data_factory:{flowId}；两者都由网关服务端取数。 */
export function parseDashboardDatasetRef(datasetId: string): DashboardDatasetRef | null {
  const columnId = parseFormColumnId(datasetId);
  if (columnId) return { sourceType: 'form', refId: columnId };
  const flowId = parseDataFactoryFlowId(datasetId);
  if (flowId) return { sourceType: 'data_factory', refId: flowId };
  return null;
}

/** 数据源是否由服务端取数（决定是否走 runtime-query / 明细表窗口接口）。 */
export function isServerBoundDatasetId(datasetId: string): boolean {
  return parseDashboardDatasetRef(datasetId) !== null;
}

/** 按数据源类型加载可选数据集列表。 */
export async function listDashboardDatasets(
  systemAppId: number,
  sourceType: DashboardSourceType,
): Promise<DashboardDataset[]> {
  if (sourceType === 'data_factory') return listDataFactoryDashboardDatasets(systemAppId);
  return listFormDashboardDatasets(systemAppId);
}

/** 按数据源 ID 加载字段目录（数据工厂字段的 fieldId 即 field_code）。 */
export async function loadDashboardDatasetFields(
  systemAppId: number,
  datasetId: string,
): Promise<DashboardDatasetField[]> {
  const ref = parseDashboardDatasetRef(datasetId);
  if (!ref) return [];
  if (ref.sourceType === 'data_factory') {
    return loadDataFactoryDashboardFields(systemAppId, datasetId);
  }
  return loadFormDashboardFields(systemAppId, datasetId);
}

export function mapFormFieldType(type: string): string {
  return FORM_TYPE_MAP[type.trim()] ?? 'text';
}

export function flattenDashboardFields(
  dataset: DashboardDataset | null | undefined,
): DashboardDatasetField[] {
  if (!dataset) return [];
  const out: DashboardDatasetField[] = [];
  for (const field of dataset.fields) {
    out.push(field);
    if (field.children?.length) out.push(...field.children);
  }
  return out.filter((field) => field.fieldType !== 'subform');
}

/** 子表字段展示为「容器名.字段名」，如 成绩.语文；已带点号的名称不重复拼接。 */
export function formatDashboardFieldLabel(
  field: Pick<DashboardDatasetField, 'fieldId' | 'fieldName'>,
  parentNameByCode?: Map<string, string> | Record<string, string> | null,
): string {
  const rawName = (field.fieldName || '').trim();
  const fieldId = (field.fieldId || '').trim();
  if (!fieldId.includes('.')) return rawName || fieldId;

  if (rawName.includes('.')) return rawName;

  const [containerCode, ...rest] = fieldId.split('.');
  const childCode = rest.join('.') || fieldId;
  let parentName = containerCode;
  if (parentNameByCode instanceof Map) {
    parentName = parentNameByCode.get(containerCode) || containerCode;
  } else if (parentNameByCode && typeof parentNameByCode === 'object') {
    parentName = parentNameByCode[containerCode] || containerCode;
  }
  const childName = rawName || childCode;
  return `${parentName}.${childName}`;
}

function subformParentNameByCode(
  dataset: DashboardDataset | null | undefined,
): Map<string, string> {
  const map = new Map<string, string>();
  if (!dataset) return map;
  for (const field of dataset.fields) {
    if (field.fieldType === 'subform' || field.children?.length) {
      map.set(field.fieldId, field.fieldName || field.fieldId);
    }
  }
  return map;
}

export function listDashboardFieldOptions(
  dataset: DashboardDataset | null | undefined,
  role: 'dimension' | 'metric' | 'date' | 'all' = 'all',
): DashboardFieldOption[] {
  const parentNames = subformParentNameByCode(dataset);
  const options = flattenDashboardFields(dataset).map((field) => ({
    fieldId: field.fieldId,
    fieldName: formatDashboardFieldLabel(field, parentNames),
    fieldType: field.fieldType,
  }));
  if (role === 'metric') return options.filter((f) => isMetricFieldType(f.fieldType));
  if (role === 'date') return options.filter((f) => DATE_FIELD_TYPES.has(f.fieldType));
  if (role === 'dimension') return options.filter((f) => !isMetricFieldType(f.fieldType));
  return options;
}

export function findCatalogField(
  dataset: DashboardDataset | null | undefined,
  fieldId: string,
): DashboardDatasetField | null {
  return flattenDashboardFields(dataset).find((field) => field.fieldId === fieldId) ?? null;
}

/** 按数据集解析字段展示名（子表 → 容器名.字段名）。 */
export function resolveDashboardFieldLabel(
  dataset: DashboardDataset | null | undefined,
  fieldId: string,
  fallbackName = '',
): string {
  const meta = findCatalogField(dataset, fieldId);
  return formatDashboardFieldLabel(
    {
      fieldId,
      fieldName: meta?.fieldName || fallbackName || fieldId,
    },
    subformParentNameByCode(dataset),
  );
}

function fieldCode(item: FormDesignerDisplayFieldItem): string {
  const code = item.code.trim();
  return code || item.field_id;
}

function buildFormFields(items: FormDesignerDisplayFieldItem[]): DashboardDatasetField[] {
  const byId = new Map(items.map((item) => [item.field_id, item]));
  const childrenByParent = new Map<string, DashboardDatasetField[]>();
  const roots: DashboardDatasetField[] = [];

  const sorted = [...items].sort((a, b) => a.order - b.order);
  for (const item of sorted) {
    if (item.is_subform_container) {
      roots.push({
        fieldId: fieldCode(item),
        fieldName: item.label || fieldCode(item),
        fieldType: 'subform',
        children: [],
      });
    } else if (item.selectable) {
      const parent = item.subform_field_id ? byId.get(item.subform_field_id) : null;
      const parentCode = parent ? fieldCode(parent) : '';
      const code = fieldCode(item);
      const field: DashboardDatasetField = {
        fieldId: parentCode ? `${parentCode}.${code}` : code,
        fieldName: item.label || code,
        fieldType: mapFormFieldType(item.type),
      };

      if (parentCode) {
        const list = childrenByParent.get(parentCode) ?? [];
        list.push(field);
        childrenByParent.set(parentCode, list);
      } else {
        roots.push(field);
      }
    }
  }

  return roots.map((field) => {
    if (field.fieldType !== 'subform') return field;
    return { ...field, children: childrenByParent.get(field.fieldId) ?? [] };
  });
}

function apiErrorMessage(error: unknown, fallback: string): string {
  if (error && typeof error === 'object' && 'response' in error) {
    const data = (error as { response?: { data?: { message?: unknown } } }).response?.data;
    if (typeof data?.message === 'string' && data.message.trim()) return data.message;
  }
  if (error instanceof Error && error.message.trim()) return error.message;
  return fallback;
}

export async function listFormDashboardDatasets(systemAppId: number): Promise<DashboardDataset[]> {
  if (!Number.isFinite(systemAppId) || systemAppId <= 0) return [];
  const res = await getFormDesignerDataSources({ system_id: systemAppId });
  return (res.items ?? [])
    .filter((item) => item.has_definition)
    .map((item) => ({
      datasetId: formDatasetId(item.column_id),
      datasetName: item.definition_title?.trim() || item.name || `表单 ${item.column_id}`,
      sourceType: 'form' as DashboardSourceType,
      fields: [],
    }));
}

export async function loadFormDashboardFields(
  systemAppId: number,
  datasetId: string,
): Promise<DashboardDatasetField[]> {
  const columnId = parseFormColumnId(datasetId);
  if (!columnId) return [];
  try {
    const res = await getFormDesignerDisplayFields({
      system_id: systemAppId,
      column_id: columnId,
    });
    return buildFormFields(res.items ?? []);
  } catch (error) {
    throw new Error(apiErrorMessage(error, '加载字段失败'));
  }
}

export function listCommonCatalogFields(
  widgets: DashboardWidget[],
  resolveDataset: (datasetId: string) => DashboardDataset | null,
): DashboardFieldOption[] {
  const targets = widgets.filter((widget) => Boolean(effectiveWidgetDatasetId(widget)));
  if (!targets.length) return [];
  const first = listDashboardFieldOptions(resolveDataset(effectiveWidgetDatasetId(targets[0])));
  return first.filter((field) =>
    targets.every((widget) => {
      const options = listDashboardFieldOptions(resolveDataset(effectiveWidgetDatasetId(widget)));
      return options.some(
        (item) =>
          (item.fieldId === field.fieldId && item.fieldType === field.fieldType) ||
          (item.fieldName === field.fieldName && item.fieldType === field.fieldType),
      );
    }),
  );
}

export function findMappedCatalogField(
  source: DashboardFieldOption | null | undefined,
  target: DashboardDataset | null,
): DashboardFieldOption | null {
  if (!source?.fieldId) return null;
  const fields = listDashboardFieldOptions(target);
  const byId = fields.find(
    (field) => field.fieldId === source.fieldId && field.fieldType === source.fieldType,
  );
  if (byId) return byId;
  if (!source.fieldName) return null;
  return (
    fields.find(
      (field) => field.fieldName === source.fieldName && field.fieldType === source.fieldType,
    ) ?? null
  );
}

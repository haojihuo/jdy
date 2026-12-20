/**
 * 仪表盘展示态运行时查询：按已发布 Schema 拉绑定数据源。
 * 表单数据源不带关联表单 data_scope；数据工厂数据源只读最近一次物化输出表。
 * 编辑器 / 系统设置预览走 dashboard-form-query.ts → draft-dataset（含子表嵌套行）。
 */
/* eslint-disable complexity, no-continue -- 运行态拉数与字段映射分支较多 */
import axios from 'axios';
import { getAuthorization } from '@/service/request/shared';
import { getServiceBaseURL } from '@/utils/service';
import { serializeDashboardFilter } from '../utils/filter';
import type {
  DashboardDatasetField,
  DashboardFilterCond,
  DashboardSourceType,
  DashboardWidget,
} from '../types/schema';
import {
  type DashboardDetailTableColumn,
  type DashboardQueryDataset,
  type DashboardQueryRow,
  clearRuntimeQueryDatasets,
  readDashboardAggregateTotal,
  setRuntimeQueryDataset,
} from './dashboard-query-engine';
import { flattenDashboardFields, parseDashboardDatasetRef } from './dashboard-datasets';
import { formQueryRuntimeKey } from './dashboard-form-query';

export const DASHBOARD_RUNTIME_QUERY_CACHE_TTL_MS = 60_000;
export const DASHBOARD_TABLE_PAGE_SIZE = 100;

export interface DashboardRuntimeQueryScope {
  companyId: number;
  systemAppId: number;
  dashboardColumnId: number;
  force?: boolean;
}

export interface DashboardTablePageInput {
  systemAppId: number;
  dashboardColumnId: number;
  widgetId: string;
  page: number;
  perPage?: number;
  sortField?: string;
  sortOrder?: 'asc' | 'desc';
  filters?: DashboardFilterCond[];
  /** design：草稿预览；published：CUBE 展示页 */
  mode?: 'design' | 'published';
  /** 编辑器本地 widget，避免未保存草稿时字段配置滞后 */
  widget?: DashboardWidget;
}

export interface DashboardTablePageResult {
  widgetId: string;
  datasetId: string;
  columns: DashboardDetailTableColumn[];
  items: DashboardQueryRow[];
  page: number;
  perPage: number;
  hasMore: boolean;
  total: number;
  summary: Record<string, number | string | null>;
  /** 数据工厂数据源：最近一次成功物化时间 */
  lastUpdateTime: string;
}

interface RuntimeDatasetDto {
  datasetId: string;
  datasetName: string;
  sourceType?: string;
  fields?: DashboardDatasetField[];
  rows?: DashboardQueryRow[];
  total?: number;
  table_paged?: boolean;
  /** 数据工厂数据源：最近一次成功物化时间 */
  last_update_time?: string | null;
  error?: string;
}

interface RuntimeQueryResponse {
  published: boolean;
  definition_id: number | null;
  datasets: Record<string, RuntimeDatasetDto>;
  widgets: Record<string, { widgetId?: string; datasetId?: string | null; error?: string }>;
}

type CacheEntry = {
  promise: Promise<RuntimeQueryResponse>;
  expiresAt: number;
};

const loadCache = new Map<string, CacheEntry>();
let lastCompanyId = 0;

function cacheKey(scope: DashboardRuntimeQueryScope): string {
  return `${Math.trunc(scope.companyId)}:${Math.trunc(scope.systemAppId)}:${Math.trunc(scope.dashboardColumnId)}`;
}

function authHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
  };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

function apiErrorMessage(error: unknown, fallback: string): string {
  if (axios.isAxiosError(error)) {
    const data = error.response?.data;
    if (data && typeof data === 'object' && 'message' in data) {
      const message = (data as { message?: unknown }).message;
      if (typeof message === 'string' && message.trim()) return message;
    }
  }
  if (error instanceof Error && error.message.trim()) return error.message;
  return fallback;
}

function toQueryDataset(dto: RuntimeDatasetDto): DashboardQueryDataset {
  const fields = Array.isArray(dto.fields) ? dto.fields : [];
  const rows = Array.isArray(dto.rows) ? dto.rows : [];
  const sourceType: DashboardSourceType =
    dto.sourceType === 'data_factory' ? 'data_factory' : 'form';
  const fieldsFlat = flattenDashboardFields({
    datasetId: dto.datasetId,
    datasetName: dto.datasetName,
    sourceType,
    fields,
  });
  return {
    datasetId: dto.datasetId,
    datasetName: dto.datasetName,
    sourceType,
    fields,
    rows,
    fieldsFlat,
    fieldMetaById: new Map(fieldsFlat.map((field) => [field.fieldId, field])),
    lastUpdateTime: (dto.last_update_time || '').trim(),
  };
}

async function fetchRuntimeQuery(scope: DashboardRuntimeQueryScope): Promise<RuntimeQueryResponse> {
  const url = `${getServiceBaseURL()}/api/v1/system-apps/${scope.systemAppId}/columns/${scope.dashboardColumnId}/dashboard/runtime-query`;
  try {
    const res = await axios.post<RuntimeQueryResponse>(url, {}, { headers: authHeaders() });
    const data = res.data;
    const datasets =
      data.datasets && typeof data.datasets === 'object' && !Array.isArray(data.datasets)
        ? data.datasets
        : {};
    const widgets =
      data.widgets && typeof data.widgets === 'object' && !Array.isArray(data.widgets)
        ? data.widgets
        : {};

    for (const [sourceId, dto] of Object.entries(datasets)) {
      if (!parseDashboardDatasetRef(sourceId) || !dto) continue;
      const dataset = toQueryDataset({
        ...dto,
        datasetId: dto.datasetId || sourceId,
      });
      setRuntimeQueryDataset(
        formQueryRuntimeKey(scope.companyId, scope.systemAppId, sourceId),
        dataset,
      );
    }

    return {
      published: Boolean(data.published),
      definition_id: data.definition_id ?? null,
      datasets,
      widgets,
    };
  } catch (error) {
    throw new Error(apiErrorMessage(error, '加载仪表盘运行时数据失败'));
  }
}

/** 展示页：一次拉齐已发布仪表盘绑定的表单数据集（无关联表单 data_scope）。 */
export async function loadDashboardRuntimeQuery(
  input: DashboardRuntimeQueryScope,
): Promise<RuntimeQueryResponse | null> {
  const companyId = Math.trunc(input.companyId);
  const systemAppId = Math.trunc(input.systemAppId);
  const dashboardColumnId = Math.trunc(input.dashboardColumnId);
  const force = Boolean(input.force);
  if (companyId <= 0 || systemAppId <= 0 || dashboardColumnId <= 0) {
    return null;
  }

  if (lastCompanyId !== companyId) {
    loadCache.clear();
    clearRuntimeQueryDatasets();
    lastCompanyId = companyId;
  }

  const key = cacheKey({ companyId, systemAppId, dashboardColumnId });
  const cached = loadCache.get(key);
  if (cached && cached.expiresAt === Number.POSITIVE_INFINITY) {
    return cached.promise;
  }
  if (!force && cached && Date.now() < cached.expiresAt) {
    return cached.promise;
  }

  const pending = fetchRuntimeQuery({ companyId, systemAppId, dashboardColumnId })
    .then((result) => {
      const entry = loadCache.get(key);
      if (entry) {
        entry.expiresAt = Date.now() + DASHBOARD_RUNTIME_QUERY_CACHE_TTL_MS;
      }
      return result;
    })
    .catch((error) => {
      loadCache.delete(key);
      throw error;
    });

  loadCache.set(key, {
    promise: pending,
    expiresAt: Number.POSITIVE_INFINITY,
  });
  return pending;
}

/** 明细表窗口查询：published 读已发布 Schema；design 读草稿/编辑器本地 widget。
 * perPage 表示「显示前 N 条」取数窗口（非无限分页页大小）。
 */
export async function loadDashboardTablePage(
  input: DashboardTablePageInput,
): Promise<DashboardTablePageResult> {
  const systemAppId = Math.trunc(input.systemAppId);
  const dashboardColumnId = Math.trunc(input.dashboardColumnId);
  const page = Math.max(1, Math.trunc(input.page));
  const perPage = Math.max(1, Math.trunc(input.perPage ?? DASHBOARD_TABLE_PAGE_SIZE));
  const mode = input.mode === 'design' ? 'design' : 'published';
  if (systemAppId <= 0 || dashboardColumnId <= 0 || !input.widgetId.trim()) {
    throw new Error('缺少明细表查询参数');
  }

  const path =
    mode === 'design'
      ? `/api/v1/system-apps/${systemAppId}/columns/${dashboardColumnId}/dashboard/runtime-query/draft-table`
      : `/api/v1/system-apps/${systemAppId}/columns/${dashboardColumnId}/dashboard/runtime-query/table`;
  const url = `${getServiceBaseURL()}${path}`;
  try {
    const res = await axios.post<{
      widget_id: string;
      dataset_id: string;
      columns: DashboardDetailTableColumn[];
      items: DashboardQueryRow[];
      page: number;
      per_page: number;
      has_more: boolean;
      total: number;
      summary: Record<string, number | string | null>;
      last_update_time?: string | null;
    }>(
      url,
      {
        widget_id: input.widgetId,
        page,
        per_page: perPage,
        sort_field: input.sortField || undefined,
        sort_order: input.sortOrder || undefined,
        filters: (input.filters ?? []).map((item) => serializeDashboardFilter(item)),
        ...(mode === 'design' && input.widget
          ? {
              widget: JSON.parse(
                JSON.stringify({
                  widgetId: input.widget.widgetId,
                  widgetType: input.widget.widgetType,
                  dataSource: input.widget.dataSource,
                  dataBinding: input.widget.dataBinding,
                  style: input.widget.style,
                  datasetId: input.widget.datasetId,
                }),
              ),
            }
          : {}),
      },
      { headers: authHeaders() },
    );

    const data = res.data;
    return {
      widgetId: data.widget_id || input.widgetId,
      datasetId: data.dataset_id || '',
      columns: Array.isArray(data.columns) ? data.columns : [],
      items: Array.isArray(data.items) ? data.items : [],
      page: Math.max(1, Number(data.page) || page),
      perPage: Math.max(1, Number(data.per_page) || perPage),
      hasMore: Boolean(data.has_more),
      total: Math.max(0, Number(data.total) || 0),
      summary: data.summary && typeof data.summary === 'object' ? data.summary : {},
      lastUpdateTime: (data.last_update_time || '').trim(),
    };
  } catch (error) {
    throw new Error(apiErrorMessage(error, '加载明细表失败'));
  }
}

function serializeDashboardWidget(widget: DashboardWidget): Record<string, unknown> {
  return JSON.parse(
    JSON.stringify({
      widgetId: widget.widgetId,
      widgetType: widget.widgetType,
      dataSource: widget.dataSource,
      dataBinding: widget.dataBinding,
      style: widget.style,
      datasetId: widget.datasetId,
    }),
  ) as Record<string, unknown>;
}

export interface DashboardWidgetAggregateInput {
  dataScope?: string; // jdy2-xj: 预览时还没保存的统计范围
  systemAppId: number;
  dashboardColumnId: number;
  widgetId: string;
  filters?: DashboardFilterCond[];
  sort?: string;
  limit?: number;
  mode?: 'design' | 'published';
  widget?: DashboardWidget;
}

export interface DashboardWidgetAggregatePayload {
  notice?: string; // jdy2-xj
  widget_id?: string;
  dataset_id?: string;
  categories?: string[];
  periods?: Array<{ key?: string; label?: string; period_start?: string; periodStart?: string }>;
  series?: Array<{
    fieldId?: string;
    name?: string;
    aggregation?: string;
    values?: unknown[];
    rawValues?: unknown[];
    compareValues?: unknown[];
    changePercents?: unknown[];
  }>;
  totals?: Record<string, unknown>;
  comparison?: {
    mode?: string;
    time_field?: string;
    timeField?: string;
    granularity?: string;
    display?: string;
  };
  last_update_time?: string | null;
}

function readAggregateNumber(value: unknown): number | null {
  if (value === null || value === undefined || value === '') return null;
  const n = Number(value);
  return Number.isFinite(n) ? n : null;
}

function readAggregateNumberList(
  values: unknown[] | undefined,
  fallbackToZero: boolean,
): Array<number | null> {
  if (!Array.isArray(values)) return [];
  return values.map((value) => {
    const n = readAggregateNumber(value);
    return n === null && fallbackToZero ? 0 : n;
  });
}

export async function loadDashboardWidgetAggregate(
  input: DashboardWidgetAggregateInput,
): Promise<import('./dashboard-query-engine').DashboardWidgetAggregateResult> {
  const systemAppId = Math.trunc(input.systemAppId);
  const dashboardColumnId = Math.trunc(input.dashboardColumnId);
  const mode = input.mode === 'design' ? 'design' : 'published';
  if (systemAppId <= 0 || dashboardColumnId <= 0 || !input.widgetId.trim()) {
    throw new Error('缺少图表聚合查询参数');
  }
  const path =
    mode === 'design'
      ? `/api/v1/system-apps/${systemAppId}/columns/${dashboardColumnId}/dashboard/runtime-query/draft-aggregate`
      : `/api/v1/system-apps/${systemAppId}/columns/${dashboardColumnId}/dashboard/runtime-query/aggregate`;
  const url = `${getServiceBaseURL()}${path}`;
  try {
    const res = await axios.post<DashboardWidgetAggregatePayload>(
      url,
      {
        widget_id: input.widgetId,
        filters: (input.filters ?? []).map((item) => serializeDashboardFilter(item)),
        data_scope: mode === 'design' ? input.dataScope : undefined, // jdy2-xj
        sort: input.sort || undefined,
        limit: input.limit ?? undefined,
        ...(mode === 'design' && input.widget
          ? { widget: serializeDashboardWidget(input.widget) }
          : {}),
      },
      { headers: authHeaders() },
    );
    const data = res.data;
    const series = Array.isArray(data.series)
      ? data.series.map((item) => ({
          fieldId: String(item.fieldId || ''),
          name: String(item.name || ''),
          aggregation: String(item.aggregation || 'sum'),
          values: readAggregateNumberList(item.values, false),
          rawValues: Array.isArray(item.rawValues)
            ? readAggregateNumberList(item.rawValues, false)
            : undefined,
          compareValues: Array.isArray(item.compareValues)
            ? readAggregateNumberList(item.compareValues, false)
            : undefined,
          changePercents: Array.isArray(item.changePercents)
            ? readAggregateNumberList(item.changePercents, false)
            : undefined,
        }))
      : [];
    const totals: Record<string, number | null> = {};
    if (data.totals && typeof data.totals === 'object') {
      for (const [key, value] of Object.entries(data.totals)) {
        totals[key] = readDashboardAggregateTotal(value);
      }
    }
    return {
      widgetId: data.widget_id || input.widgetId,
      datasetId: data.dataset_id || '',
      notice: typeof data.notice === 'string' ? data.notice : '', // jdy2-xj
      categories: Array.isArray(data.categories)
        ? data.categories.map((item) => String(item ?? ''))
        : [],
      periods: Array.isArray(data.periods)
        ? data.periods.map((item) => ({
            key: String(item?.key || ''),
            label: String(item?.label || ''),
            periodStart: String(item?.period_start || item?.periodStart || ''),
          }))
        : [],
      series,
      totals,
      comparison: {
        mode: String(data.comparison?.mode || 'none'),
        timeField: String(data.comparison?.time_field || data.comparison?.timeField || ''),
        granularity: String(data.comparison?.granularity || ''),
        display: String(data.comparison?.display || ''),
      },
      lastUpdateTime: typeof data.last_update_time === 'string' ? data.last_update_time.trim() : '',
    };
  } catch (error) {
    // jdy2-xj: refused = 服务端按规则不给看，不是查询出错
    const status = (error as { response?: { status?: number } })?.response?.status;
    throw Object.assign(new Error(apiErrorMessage(error, '加载图表数据失败')), {
      refused: status === 403 || status === 422 || status === 503,
    });
  }
}

export interface DashboardFieldDistinctInput {
  systemAppId: number;
  dashboardColumnId: number;
  datasetId: string;
  fieldId: string;
  filters?: DashboardFilterCond[];
  mode?: 'design' | 'published';
  page?: number;
  keyword?: string;
  perPage?: number;
}

export interface DashboardFieldDistinctPage {
  values: string[];
  page: number;
  hasMore: boolean;
}

const FIELD_DISTINCT_PAGE_SIZE = 100;
const fieldDistinctInflight = new Map<string, Promise<DashboardFieldDistinctPage>>();

export async function loadDashboardFieldDistinct(
  input: DashboardFieldDistinctInput,
): Promise<string[]> {
  const page = await loadDashboardFieldDistinctPage(input);
  return page.values;
}

export async function loadDashboardFieldDistinctPage(
  input: DashboardFieldDistinctInput,
): Promise<DashboardFieldDistinctPage> {
  const systemAppId = Math.trunc(input.systemAppId);
  const dashboardColumnId = Math.trunc(input.dashboardColumnId);
  const mode = input.mode === 'design' ? 'design' : 'published';
  const page = Math.max(1, Math.trunc(input.page ?? 1));
  const perPage = Math.max(1, Math.trunc(input.perPage ?? FIELD_DISTINCT_PAGE_SIZE));
  const keyword = (input.keyword ?? '').trim();
  const empty = { values: [], page, hasMore: false };
  if (
    systemAppId <= 0 ||
    dashboardColumnId <= 0 ||
    !input.datasetId.trim() ||
    !input.fieldId.trim()
  ) {
    return empty;
  }
  const filters = (input.filters ?? []).map((item) => serializeDashboardFilter(item));
  const distinctCacheKey = JSON.stringify([
    mode,
    systemAppId,
    dashboardColumnId,
    input.datasetId,
    input.fieldId,
    page,
    perPage,
    keyword,
    filters,
  ]);
  const pending = fieldDistinctInflight.get(distinctCacheKey);
  if (pending) return pending;
  const path =
    mode === 'design'
      ? `/api/v1/system-apps/${systemAppId}/columns/${dashboardColumnId}/dashboard/runtime-query/draft-field-distinct`
      : `/api/v1/system-apps/${systemAppId}/columns/${dashboardColumnId}/dashboard/runtime-query/field-distinct`;
  const url = `${getServiceBaseURL()}${path}`;
  const task = (async () => {
    try {
      const res = await axios.post<{
        rows?: Array<Record<string, unknown>>;
        has_more?: boolean;
        page?: number;
      }>(
        url,
        {
          dataset_id: input.datasetId,
          field_id: input.fieldId,
          filters,
          limit_per_field: perPage,
          page,
          keyword,
        },
        { headers: authHeaders() },
      );
      const rows = Array.isArray(res.data.rows) ? res.data.rows : [];
      const seen = new Set<string>();
      const values: string[] = [];
      for (const row of rows) {
        if (!row || typeof row !== 'object') continue;
        const raw = row[input.fieldId];
        const text = raw === null || raw === undefined ? '' : String(raw).trim();
        if (!text || seen.has(text)) continue;
        seen.add(text);
        values.push(text);
      }
      return {
        values,
        page: Math.max(1, Number(res.data.page) || page),
        hasMore: Boolean(res.data.has_more),
      };
    } catch (error) {
      throw new Error(apiErrorMessage(error, '加载筛选选项失败'));
    } finally {
      fieldDistinctInflight.delete(distinctCacheKey);
    }
  })();
  fieldDistinctInflight.set(distinctCacheKey, task);
  return task;
}

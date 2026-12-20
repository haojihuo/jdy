/**
 * 仪表盘设计态取数：走网关 draft-dataset。
 * 表单数据源拉主表 + 嵌套子表行（不套关联表单 data_scope）；
 * 数据工厂数据源拉最近一次物化输出表的行（扁平，key 为 field_code）。
 *
 * 仅编辑器 / 系统设置预览使用。CUBE 展示页请走 dashboard-runtime-query.ts。
 *
 * 缓存按 companyId + systemAppId + datasetId；写完 60 秒失效。
 */
import axios from 'axios';
import { getAuthorization } from '@/service/request/shared';
import { getServiceBaseURL } from '@/utils/service';
import type { DashboardDatasetField, DashboardSourceType } from '../types/schema';
import { flattenDashboardFields, parseDashboardDatasetRef } from './dashboard-datasets';
import {
  type DashboardQueryDataset,
  type DashboardQueryRow,
  clearRuntimeQueryDatasets,
  setRuntimeQueryDataset,
} from './dashboard-query-engine';

export const FORM_QUERY_PAGE_SIZE = 100;
export const FORM_QUERY_CACHE_TTL_MS = 60_000;

export interface FormQueryLoadResult {
  dataset: DashboardQueryDataset;
  total: number;
}

export interface FormQueryLoadInput {
  companyId: number;
  systemAppId: number;
  datasetId: string;
  /** 仪表盘栏目 id；设计态 draft-dataset 必填 */
  dashboardColumnId: number;
  force?: boolean;
}

type CacheEntry = {
  promise: Promise<FormQueryLoadResult>;
  expiresAt: number;
};

const loadCache = new Map<string, CacheEntry>();
let lastCompanyId = 0;

export function formQueryRuntimeKey(
  companyId: number,
  systemAppId: number,
  datasetId: string,
): string {
  return `${Math.trunc(companyId)}:${Math.trunc(systemAppId)}:${datasetId}`;
}

export function isSubformFieldId(fieldId: unknown): boolean {
  return typeof fieldId === 'string' && fieldId.includes('.');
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

function toQueryDataset(input: {
  datasetId: string;
  datasetName: string;
  sourceType: DashboardSourceType;
  fields: DashboardQueryDataset['fields'];
  rows: DashboardQueryRow[];
}): DashboardQueryDataset {
  const fieldsFlat = flattenDashboardFields({
    datasetId: input.datasetId,
    datasetName: input.datasetName,
    sourceType: input.sourceType,
    fields: input.fields,
  });
  const fieldMetaById = new Map(fieldsFlat.map((field) => [field.fieldId, field]));
  return {
    datasetId: input.datasetId,
    datasetName: input.datasetName,
    sourceType: input.sourceType,
    fields: input.fields,
    rows: input.rows,
    fieldsFlat,
    fieldMetaById,
  };
}

async function fetchFormQueryDataset(input: {
  companyId: number;
  systemAppId: number;
  dashboardColumnId: number;
  datasetId: string;
}): Promise<FormQueryLoadResult> {
  const { companyId, systemAppId, dashboardColumnId, datasetId } = input;
  const ref = parseDashboardDatasetRef(datasetId);
  if (!ref) {
    throw new Error('当前数据源不可用');
  }

  const url = `${getServiceBaseURL()}/api/v1/system-apps/${systemAppId}/columns/${dashboardColumnId}/dashboard/runtime-query/draft-dataset`;
  try {
    const res = await axios.post<{
      datasetId?: string;
      datasetName?: string;
      fields?: DashboardDatasetField[];
      rows?: DashboardQueryRow[];
      total?: number;
      error?: string;
    }>(url, { dataset_id: datasetId }, { headers: authHeaders() });
    const data = res.data;
    if (data.error && typeof data.error === 'string' && data.error.trim()) {
      throw new Error(data.error);
    }
    const fields = Array.isArray(data.fields) ? data.fields : [];
    const rows = Array.isArray(data.rows) ? data.rows : [];
    const fallbackName =
      ref.sourceType === 'data_factory' ? `数据流 ${ref.refId}` : `表单 ${ref.refId}`;
    const dataset = toQueryDataset({
      datasetId: data.datasetId || datasetId,
      datasetName: data.datasetName?.trim() || fallbackName,
      sourceType: ref.sourceType,
      fields,
      rows,
    });
    setRuntimeQueryDataset(formQueryRuntimeKey(companyId, systemAppId, datasetId), dataset);
    return {
      dataset,
      total: Math.max(0, Number(data.total) || rows.length),
    };
  } catch (error) {
    throw new Error(apiErrorMessage(error, '加载表单数据失败'));
  }
}

export async function loadFormQueryDataset(
  input: FormQueryLoadInput,
): Promise<FormQueryLoadResult | null> {
  const companyId = Math.trunc(input.companyId);
  const systemAppId = Math.trunc(input.systemAppId);
  const dashboardColumnId = Math.trunc(input.dashboardColumnId);
  const { datasetId, force = false } = input;
  if (
    companyId <= 0 ||
    systemAppId <= 0 ||
    dashboardColumnId <= 0 ||
    !parseDashboardDatasetRef(datasetId)
  ) {
    return null;
  }

  if (lastCompanyId !== companyId) {
    loadCache.clear();
    clearRuntimeQueryDatasets();
    lastCompanyId = companyId;
  }

  const key = formQueryRuntimeKey(companyId, systemAppId, datasetId);
  const cached = loadCache.get(key);
  // 同一轮自动刷新中，多个组件共用相同数据源时复用正在进行的请求，避免重复查询。
  if (cached && cached.expiresAt === Number.POSITIVE_INFINITY) {
    return cached.promise;
  }
  if (!force && cached && Date.now() < cached.expiresAt) {
    return cached.promise;
  }

  const pending = fetchFormQueryDataset({
    companyId,
    systemAppId,
    dashboardColumnId,
    datasetId,
  })
    .then((result) => {
      const entry = loadCache.get(key);
      if (entry) {
        entry.expiresAt = Date.now() + FORM_QUERY_CACHE_TTL_MS;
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

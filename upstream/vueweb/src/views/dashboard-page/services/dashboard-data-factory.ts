/**
 * 仪表盘数据工厂数据源：可用数据流列表 + 输出表字段 schema。
 *
 * 一期边界：只读数据流最近一次成功物化的扁平输出表，不触发数据流运行。
 * 物化表查询、筛选、字段去重全部在服务端完成，前端只传 flowId 与 field_code，
 * 永远不下发物理表名或 SQL。
 */
import axios from 'axios';
import { getAuthorization } from '@/service/request/shared';
import { getServiceBaseURL } from '@/utils/service';
import type { DashboardDataset, DashboardDatasetField } from '../types/schema';

export const DATA_FACTORY_DATASET_PREFIX = 'data_factory:';

export interface DataFactoryFlowOption {
  datasetId: string;
  flowId: number;
  flowName: string;
  datasetName: string;
  /** 最近一次成功物化时间；无输出时为空 */
  lastUpdateTime: string;
  status: string;
  fieldCount: number;
}

export function dataFactoryDatasetId(flowId: number): string {
  return `${DATA_FACTORY_DATASET_PREFIX}${Math.trunc(flowId)}`;
}

export function parseDataFactoryFlowId(datasetId: string): number | null {
  if (!datasetId.startsWith(DATA_FACTORY_DATASET_PREFIX)) return null;
  const n = Number(datasetId.slice(DATA_FACTORY_DATASET_PREFIX.length));
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : null;
}

/** 数据流最后一次物化时间，供「数据最后更新」展示；随列表/字段接口刷新。 */
const lastUpdateByDatasetId = new Map<string, string>();

export function dataFactoryLastUpdateTime(datasetId: string): string {
  return lastUpdateByDatasetId.get(datasetId) ?? '';
}

function rememberLastUpdate(datasetId: string, value: unknown): void {
  if (typeof value === 'string' && value.trim()) {
    lastUpdateByDatasetId.set(datasetId, value.trim());
  } else {
    lastUpdateByDatasetId.delete(datasetId);
  }
}

function authHeaders(): Record<string, string> {
  const headers: Record<string, string> = { 'Content-Type': 'application/json' };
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

interface FlowItemDto {
  datasetId?: string;
  flowId?: number;
  flowName?: string;
  datasetName?: string;
  lastUpdateTime?: string | null;
  status?: string;
  fieldCount?: number;
}

/** 可接入仪表盘的数据流：已发布且有最近一次成功物化输出。 */
export async function listDataFactoryFlowOptions(
  systemAppId: number,
  keyword = '',
): Promise<DataFactoryFlowOption[]> {
  if (!Number.isFinite(systemAppId) || systemAppId <= 0) return [];
  const url = `${getServiceBaseURL()}/api/v1/system-apps/${Math.trunc(systemAppId)}/dashboard/data-factory/flows`;
  try {
    const res = await axios.get<{ items?: FlowItemDto[] }>(url, {
      headers: authHeaders(),
      params: keyword.trim() ? { keyword: keyword.trim() } : undefined,
    });
    const items = Array.isArray(res.data?.items) ? res.data.items : [];
    return items
      .map((item) => {
        const flowId = Math.trunc(Number(item.flowId) || 0);
        const datasetId = item.datasetId || dataFactoryDatasetId(flowId);
        rememberLastUpdate(datasetId, item.lastUpdateTime);
        return {
          datasetId,
          flowId,
          flowName: (item.flowName || '').trim(),
          datasetName: (item.datasetName || '').trim() || `数据流 ${flowId}`,
          lastUpdateTime: (item.lastUpdateTime || '').trim(),
          status: item.status || 'ready',
          fieldCount: Math.max(0, Math.trunc(Number(item.fieldCount) || 0)),
        };
      })
      .filter((item) => item.flowId > 0);
  } catch (error) {
    throw new Error(apiErrorMessage(error, '加载数据工厂数据流失败'));
  }
}

export async function listDataFactoryDashboardDatasets(
  systemAppId: number,
): Promise<DashboardDataset[]> {
  const flows = await listDataFactoryFlowOptions(systemAppId);
  return flows.map((flow) => ({
    datasetId: flow.datasetId,
    datasetName: flow.datasetName,
    sourceType: 'data_factory' as const,
    fields: [],
  }));
}

/** 输出表字段：fieldId 就是 field_code（仪表盘保存/查询唯一 key），fieldName 仅展示。 */
export async function loadDataFactoryDashboardFields(
  systemAppId: number,
  datasetId: string,
): Promise<DashboardDatasetField[]> {
  const flowId = parseDataFactoryFlowId(datasetId);
  if (!flowId || !Number.isFinite(systemAppId) || systemAppId <= 0) return [];
  const url = `${getServiceBaseURL()}/api/v1/system-apps/${Math.trunc(systemAppId)}/dashboard/data-factory/flows/${flowId}/fields`;
  try {
    const res = await axios.get<{
      datasetId?: string;
      datasetName?: string;
      lastUpdateTime?: string | null;
      fields?: DashboardDatasetField[];
    }>(url, { headers: authHeaders() });
    rememberLastUpdate(datasetId, res.data?.lastUpdateTime);
    return Array.isArray(res.data?.fields) ? res.data.fields : [];
  } catch (error) {
    throw new Error(apiErrorMessage(error, '加载数据流字段失败'));
  }
}

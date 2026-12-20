/**
 * 仪表盘 Schema 存取。
 * 草稿走 definition；发布复用 form_publish，definition_id 钉住版本；运行态读 /dashboard/published。
 * 页面只调 getDraftSchema / saveDraftSchema / getPublishedSchema / fetchLatestDefinitionId，不要直接打 HTTP。
 */
import axios from 'axios';
import { getAuthorization } from '@/service/request/shared';
import { getServiceBaseURL } from '@/utils/service';
import {
  DASHBOARD_GRID_COLUMNS,
  DASHBOARD_GRID_GAP,
  DASHBOARD_GRID_ROW_HEIGHT,
  type DashboardSchema,
  type DashboardSchemaView,
  type DashboardScope,
  cloneDashboardSchema,
  createEmptyDashboardSchema,
} from '../types/schema';
import { reconcileWidgetComparisonMetrics } from '../utils/aggregation';

export const DASHBOARD_SCHEMA_UPDATED_EVENT = 'jdy-dashboard-schema-updated';

export interface DashboardSchemaUpdatedDetail {
  systemAppId: number;
  columnId: number;
  view: DashboardSchemaView;
}

interface DashboardDefinitionDto {
  id: number | null;
  system_app_id: number;
  column_id: number;
  version: number;
  schema: DashboardSchema | null;
  created_by: number | null;
  created_at: string | null;
  updated_at: string | null;
}

function assertValidScope(scope: DashboardScope): DashboardScope {
  const systemAppId = Math.trunc(scope.systemAppId);
  const columnId = Math.trunc(scope.columnId);
  if (!Number.isFinite(systemAppId) || systemAppId <= 0) {
    throw new Error('缺少有效的 systemAppId');
  }
  if (!Number.isFinite(columnId) || columnId <= 0) {
    throw new Error('缺少有效的 columnId');
  }
  return { systemAppId, columnId };
}

function authHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
  };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

function definitionUrl(scope: DashboardScope): string {
  return `${getServiceBaseURL()}/api/v1/system-apps/${scope.systemAppId}/columns/${scope.columnId}/dashboard/definition`;
}

function publishedUrl(scope: DashboardScope): string {
  return `${getServiceBaseURL()}/api/v1/system-apps/${scope.systemAppId}/columns/${scope.columnId}/dashboard/published`;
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

function normalizeSchema(raw: DashboardSchema, fallbackName: string): DashboardSchema {
  const schema = cloneDashboardSchema(raw);
  schema.pageType = 'dashboard';
  schema.pageName = schema.pageName?.trim() || fallbackName;
  schema.versionNo =
    Number.isFinite(schema.versionNo) && schema.versionNo > 0 ? Math.trunc(schema.versionNo) : 1;
  const refreshInterval = Math.trunc(Number(schema.globalSettings?.refreshInterval));
  if (schema.globalSettings?.autoRefresh) {
    schema.globalSettings.refreshInterval = [60, 300, 600].includes(refreshInterval)
      ? refreshInterval
      : 60;
  } else if (schema.globalSettings) {
    schema.globalSettings.autoRefresh = false;
    schema.globalSettings.refreshInterval = 0;
  }
  schema.widgets = Array.isArray(schema.widgets) ? schema.widgets : [];
  schema.widgets.forEach((widget) => {
    reconcileWidgetComparisonMetrics(widget);
    if (widget.widgetType !== 'pie' || !widget.dataBinding?.metrics?.length) return;
    // 饼图只表达一个指标在不同分类中的占比；兼容并纠正历史多指标配置。
    widget.dataBinding.metrics = widget.dataBinding.metrics.slice(0, 1);
  });
  schema.layout = {
    type: 'grid',
    columns: DASHBOARD_GRID_COLUMNS,
    rowHeight: DASHBOARD_GRID_ROW_HEIGHT,
    gap: DASHBOARD_GRID_GAP,
  };
  return schema;
}

function emitUpdated(scope: DashboardScope, view: DashboardSchemaView): void {
  if (typeof window === 'undefined') return;
  const detail: DashboardSchemaUpdatedDetail = {
    systemAppId: scope.systemAppId,
    columnId: scope.columnId,
    view,
  };
  window.dispatchEvent(new CustomEvent(DASHBOARD_SCHEMA_UPDATED_EVENT, { detail }));
}

/** 获取草稿 Schema。从未保存时返回空 Schema。 */
export async function getDraftSchema(
  scope: DashboardScope,
  fallbackName = '未命名仪表盘',
): Promise<DashboardSchema> {
  const valid = assertValidScope(scope);
  try {
    const res = await axios.get<DashboardDefinitionDto>(definitionUrl(valid), {
      headers: authHeaders(),
    });
    if (!res.data?.schema) {
      return createEmptyDashboardSchema({ columnId: valid.columnId, pageName: fallbackName });
    }
    return normalizeSchema(res.data.schema, fallbackName);
  } catch (error) {
    throw new Error(apiErrorMessage(error, '加载草稿失败'));
  }
}

/** 最新草稿 definition 主键；从未保存返回 null。发布时写入 form_publish.definition_id。 */
export async function fetchLatestDefinitionId(scope: DashboardScope): Promise<number | null> {
  const valid = assertValidScope(scope);
  try {
    const res = await axios.get<DashboardDefinitionDto>(definitionUrl(valid), {
      headers: authHeaders(),
    });
    const id = res.data?.id;
    return typeof id === 'number' && id > 0 ? id : null;
  } catch (error) {
    throw new Error(apiErrorMessage(error, '加载仪表盘版本失败'));
  }
}

/** 保存草稿 Schema。后端 insert 新版本，不写入已发布副本。 */
export async function saveDraftSchema(
  scope: DashboardScope,
  schema: DashboardSchema,
): Promise<DashboardSchema> {
  const valid = assertValidScope(scope);
  const next = normalizeSchema(schema, schema.pageName);
  next.versionNo = (Number.isFinite(next.versionNo) ? Math.trunc(next.versionNo) : 0) + 1;
  try {
    const res = await axios.post<DashboardDefinitionDto>(
      definitionUrl(valid),
      { schema: next },
      { headers: authHeaders() },
    );
    const saved = res.data?.schema ? normalizeSchema(res.data.schema, next.pageName) : next;
    emitUpdated(valid, 'draft');
    return cloneDashboardSchema(saved);
  } catch (error) {
    throw new Error(apiErrorMessage(error, '保存草稿失败'));
  }
}

/**
 * 获取已发布 Schema（form_publish 钉住的 definition）。
 * 未发布返回 null，运行态不得回退到草稿。
 */
export async function getPublishedSchema(scope: DashboardScope): Promise<DashboardSchema | null> {
  const valid = assertValidScope(scope);
  try {
    const res = await axios.get<DashboardDefinitionDto>(publishedUrl(valid), {
      headers: authHeaders(),
    });
    if (!res.data?.schema) return null;
    return normalizeSchema(res.data.schema, res.data.schema.pageName || '未命名仪表盘');
  } catch (error) {
    if (axios.isAxiosError(error) && error.response?.status === 403) {
      return null;
    }
    throw new Error(apiErrorMessage(error, '加载已发布仪表盘失败'));
  }
}

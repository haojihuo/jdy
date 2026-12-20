/**
 * 聚合页 Schema 存取。
 * 草稿走租户库 definition 接口；已发布版走 aggregate/published（jdy2-g5，照仪表盘 dashboard/published）。
 * 页面只调 getDraftSchema / saveDraftSchema / getPublishedSchema，不要直接打 HTTP。
 */
import axios from 'axios';
import { getAuthorization } from '@/service/request/shared';
import { getServiceBaseURL } from '@/utils/service';
import {
  type AggregateSchema,
  type AggregateScope,
  cloneAggregateSchema,
  createEmptyAggregateSchema,
  normalizeAggregateFieldType,
} from '../types/schema';
import { normalizeColorRules } from '../utils/color-rules';

/** 编辑器保存后广播，运行态/栏目预览监听后重新拉取 */
export const AGGREGATE_SCHEMA_UPDATED_EVENT = 'jdy-aggregate-schema-updated';

/** 系统设置预览读草稿，CUBE 运行态读已发布版本 */
export type AggregateSchemaView = 'draft' | 'published';

export interface AggregateSchemaUpdatedDetail {
  systemAppId: number;
  columnId: number;
  view: AggregateSchemaView;
}

interface AggregateDefinitionDto {
  id: number | null;
  system_app_id: number;
  column_id: number;
  version: number;
  schema: AggregateSchema | null;
  created_by: number | null;
  created_at: string | null;
  updated_at: string | null;
}

function assertValidScope(scope: AggregateScope): AggregateScope {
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

function definitionUrl(scope: AggregateScope): string {
  return `${getServiceBaseURL()}/api/v1/system-apps/${scope.systemAppId}/columns/${scope.columnId}/aggregate/definition`;
}

/** jdy2-g5: aggregate published */
function publishedUrl(scope: AggregateScope): string {
  return `${getServiceBaseURL()}/api/v1/system-apps/${scope.systemAppId}/columns/${scope.columnId}/aggregate/published`;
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

/** 补齐历史版本可能缺失的字段，保证页面拿到的结构完整 */
function normalizeSchema(raw: AggregateSchema, fallbackName: string): AggregateSchema {
  const empty = createEmptyAggregateSchema(fallbackName);
  const schema = cloneAggregateSchema({ ...empty, ...raw });

  schema.pageType = 'aggregate';
  schema.pageName = schema.pageName?.trim() || fallbackName;
  schema.versionNo =
    Number.isFinite(schema.versionNo) && schema.versionNo > 0 ? Math.trunc(schema.versionNo) : 1;
  schema.sourceType = 'data_factory';
  // 旧 schema 的字段快照没有类型，补成 string；取数后会被最新结果覆盖
  schema.columns = Array.isArray(schema.columns)
    ? schema.columns.map((column) => ({
        code: typeof column?.code === 'string' ? column.code : '',
        name: typeof column?.name === 'string' ? column.name : '',
        type: normalizeAggregateFieldType(column?.type),
      }))
    : [];
  schema.selectedFields = Array.isArray(schema.selectedFields) ? schema.selectedFields : [];
  // 兼容更早的两种存储：filterMatchMode / filterRules，以及 colorMatchMode / colorConditions
  const legacy = raw as unknown as {
    filterMatchMode?: unknown;
    filterRules?: unknown;
    colorMatchMode?: unknown;
    colorConditions?: unknown;
  };
  const rawRules = Array.isArray(schema.colorRules)
    ? schema.colorRules
    : (legacy.colorConditions ?? legacy.filterRules);
  schema.colorRules = normalizeColorRules(rawRules, {
    legacyMatchMode: legacy.colorMatchMode ?? legacy.filterMatchMode,
  });
  schema.tableDisplay = {
    density: schema.tableDisplay?.density ?? 'standard',
    align: schema.tableDisplay?.align ?? 'left',
  };

  return schema;
}

function emitUpdated(scope: AggregateScope, view: AggregateSchemaView): void {
  if (typeof window === 'undefined') return;
  const detail: AggregateSchemaUpdatedDetail = {
    systemAppId: scope.systemAppId,
    columnId: scope.columnId,
    view,
  };
  window.dispatchEvent(new CustomEvent(AGGREGATE_SCHEMA_UPDATED_EVENT, { detail }));
}

/** 获取草稿 Schema。从未保存时返回空 Schema。 */
export async function getDraftSchema(
  scope: AggregateScope,
  fallbackName = '未命名聚合页',
): Promise<AggregateSchema> {
  const valid = assertValidScope(scope);
  try {
    const res = await axios.get<AggregateDefinitionDto>(definitionUrl(valid), {
      headers: authHeaders(),
    });
    if (!res.data?.schema) {
      return createEmptyAggregateSchema(fallbackName);
    }
    return normalizeSchema(res.data.schema, fallbackName);
  } catch (error) {
    throw new Error(apiErrorMessage(error, '加载草稿失败'));
  }
}

/** 保存草稿 Schema。后端 insert 新版本，不写入已发布副本。 */
export async function saveDraftSchema(
  scope: AggregateScope,
  schema: AggregateSchema,
): Promise<AggregateSchema> {
  const valid = assertValidScope(scope);
  const next = normalizeSchema(schema, schema.pageName);
  next.versionNo = (Number.isFinite(next.versionNo) ? Math.trunc(next.versionNo) : 0) + 1;
  try {
    const res = await axios.post<AggregateDefinitionDto>(
      definitionUrl(valid),
      { schema: next },
      { headers: authHeaders() },
    );
    const saved = res.data?.schema ? normalizeSchema(res.data.schema, next.pageName) : next;
    emitUpdated(valid, 'draft');
    return cloneAggregateSchema(saved);
  } catch (error) {
    throw new Error(apiErrorMessage(error, '保存草稿失败'));
  }
}

/**
 * 获取已发布 Schema（form_publish 钉住的那一版）。未发布返回 null，运行态不得回退到草稿。
 * 后端已核对系统访问成员 + 栏目可见性，无权时抛出后端的提示。
 */
export async function getPublishedSchema(scope: AggregateScope): Promise<AggregateSchema | null> {
  const valid = assertValidScope(scope);
  try {
    const res = await axios.get<AggregateDefinitionDto>(publishedUrl(valid), { headers: authHeaders() });
    if (!res.data?.schema) return null;
    return normalizeSchema(res.data.schema, res.data.schema.pageName || '聚合页');
  } catch (error) {
    throw new Error(apiErrorMessage(error, '加载聚合页失败'));
  }
}

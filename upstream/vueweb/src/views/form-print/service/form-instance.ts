/**
 * 表单实例：打印预览用真实 root_values / subform_values / meta。
 * 与 Cube/批量打印一致，走 @/service/api/form-designer（不要自建另一套 forms 请求）。
 */
import {
  getFormInstanceDetail as getFormInstanceDetailApi,
  getFormInstancePage,
} from '@/service/api/form-designer';
import type { FormInstanceData } from '../types/instance';
import { mapPool } from './batch-utils';

export interface FormInstanceListItem {
  index_id: number;
  mongo_instance_id: string;
  definition_id: number;
  status?: string;
  created_by?: number;
  created_at?: string | null;
  updated_at?: string | null;
  root_values?: Record<string, unknown>;
}

export interface FormInstanceDetail {
  index_id?: number;
  mongo_instance_id: string;
  definition_id: number;
  status?: string;
  created_by?: number | null;
  created_at?: string | null;
  updated_at?: string | null;
  root_values: Record<string, unknown>;
  subform_values: Record<string, Array<Record<string, unknown>>>;
}

export function normalizeSubformValues(
  raw: unknown,
): Record<string, Array<Record<string, unknown>>> {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return {};
  const out: Record<string, Array<Record<string, unknown>>> = {};
  for (const [key, value] of Object.entries(raw as Record<string, unknown>)) {
    out[key] = Array.isArray(value) ? (value as Array<Record<string, unknown>>) : [];
  }
  return out;
}

export function detailToInstanceData(detail: {
  index_id?: number;
  mongo_instance_id?: string;
  created_by?: number | null;
  created_at?: string | null;
  updated_at?: string | null;
  root_values?: Record<string, unknown>;
  subform_values?: unknown;
}): FormInstanceData {
  return {
    root_values: detail.root_values ?? {},
    subform_values: normalizeSubformValues(detail.subform_values),
    meta: {
      // 表单实例 created_by = 平台 user_id（网关 X-User-Id），非 iam_user.id
      created_by: detail.created_by ?? null,
      created_at: detail.created_at ?? null,
      updated_at: detail.updated_at ?? null,
      index_id: detail.index_id ?? null,
      mongo_instance_id: detail.mongo_instance_id ?? null,
    },
  };
}

export async function listFormInstances(params: {
  system_id: number;
  column_id: number;
  definition_id: number;
  page?: number;
  per_page?: number;
}): Promise<{ items: FormInstanceListItem[] }> {
  const res = await getFormInstancePage({
    system_id: params.system_id,
    column_id: params.column_id,
    definition_id: params.definition_id,
    page: params.page ?? 1,
    per_page: params.per_page ?? 1,
  });
  return { items: (res.items ?? []) as FormInstanceListItem[] };
}

export async function getFormInstanceDetail(params: {
  system_id: number;
  column_id: number;
  definition_id: number;
  mongo_instance_id: string;
}): Promise<FormInstanceDetail> {
  const detail = await getFormInstanceDetailApi({
    system_id: params.system_id,
    column_id: params.column_id,
    definition_id: params.definition_id,
    mongo_instance_id: params.mongo_instance_id,
  });
  return {
    ...detail,
    root_values: detail.root_values ?? {},
    subform_values: normalizeSubformValues(detail.subform_values),
  };
}

/** 模板预览：单份样例 */
export async function loadPreviewInstanceData(params: {
  system_id: number;
  column_id: number;
  definition_id: number;
  mongo_instance_id?: string;
}): Promise<FormInstanceData | null> {
  const batch = await loadPreviewInstanceBatch({
    ...params,
    limit: 1,
  });
  return batch[0] ?? null;
}

/** 多份实例（批量打印 / 配置页近期预览） */
export async function loadPreviewInstanceBatch(params: {
  system_id: number;
  column_id: number;
  definition_id: number;
  mongo_instance_id?: string;
  limit?: number;
}): Promise<FormInstanceData[]> {
  const limit = Math.min(20, Math.max(1, params.limit ?? 5));
  const preferred = params.mongo_instance_id?.trim() || '';

  const page = await listFormInstances({
    system_id: params.system_id,
    column_id: params.column_id,
    definition_id: params.definition_id,
    page: 1,
    // 多取一些再按更新时间排序，保证「近期」
    per_page: Math.max(20, limit * 3, preferred ? limit + 1 : limit),
  });

  const sorted = [...(page.items ?? [])].sort((a, b) => {
    const ta = String(b.updated_at || b.created_at || '');
    const tb = String(a.updated_at || a.created_at || '');
    return ta.localeCompare(tb);
  });

  const byListId = new Map(
    sorted
      .filter((item) => item.mongo_instance_id?.trim())
      .map((item) => [item.mongo_instance_id!.trim(), item] as const),
  );

  const mongoIds: string[] = [];
  if (preferred) mongoIds.push(preferred);
  for (const item of sorted) {
    const id = item.mongo_instance_id?.trim();
    if (!id || mongoIds.includes(id)) continue;
    mongoIds.push(id);
    if (mongoIds.length >= limit) break;
  }

  if (!mongoIds.length) return [];

  const details = await mapPool(mongoIds, 5, async (mongoId) => {
    try {
      return await getFormInstanceDetail({
        system_id: params.system_id,
        column_id: params.column_id,
        definition_id: params.definition_id,
        mongo_instance_id: mongoId,
      });
    } catch {
      return null;
    }
  });

  // 详情成功优先；详情 500 时回退列表里的 root_values（至少主字段能预览）
  const out: FormInstanceData[] = [];
  for (let i = 0; i < mongoIds.length; i += 1) {
    const id = mongoIds[i]!;
    const detail = details[i];
    if (detail) {
      out.push(detailToInstanceData(detail));
      continue;
    }
    const listed = byListId.get(id);
    if (!listed) continue;
    const root = listed.root_values;
    if (!root || typeof root !== 'object' || !Object.keys(root).length) continue;
    out.push(
      detailToInstanceData({
        index_id: listed.index_id,
        mongo_instance_id: listed.mongo_instance_id,
        created_by: listed.created_by ?? null,
        created_at: listed.created_at ?? null,
        updated_at: listed.updated_at ?? null,
        root_values: root,
        subform_values: {},
      }),
    );
  }
  return out;
}

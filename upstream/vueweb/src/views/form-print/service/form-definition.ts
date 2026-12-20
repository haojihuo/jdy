/**
 * 表单设计器定义：拉取 fieldSchema 供打印侧栏使用。
 * GET /api/v1/forms/designer/definitions
 *
 * 仅前端加速：成功结果短缓存 + 进行中请求去重。
 * - 绝不缓存 404 / 网络失败（避免再出现「有表单却显示没有」）
 * - 打开打印页可先 peek 立刻画侧栏，再 force 静默刷新
 */
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { getHttpClient } from './http';

export interface FormDefinitionMeta {
  id: number;
  mongo_object_id?: string;
  title?: string | null;
  system_id?: number;
  column_id?: number;
}

export interface GetFormDefinitionSchemaRes {
  definition: FormDefinitionMeta;
  schema:
    | {
        fieldSchema?: PersistedFieldSchema[];
        formSchema?: unknown;
      }
    | unknown;
}

export interface FormDefinitionSchemaPayload {
  definition: FormDefinitionMeta;
  fields: PersistedFieldSchema[];
  title: string;
}

const CACHE_TTL_MS = 5 * 60 * 1000;
const SS_PREFIX = 'form-print:def-schema:v1:';

type CacheEntry = { at: number; payload: FormDefinitionSchemaPayload };

const memoryCache = new Map<string, CacheEntry>();
const inflight = new Map<string, Promise<FormDefinitionSchemaPayload>>();

function cacheKey(systemId: number, columnId: number): string {
  return `${systemId}:${columnId}`;
}

function isFresh(entry: CacheEntry): boolean {
  return Date.now() - entry.at < CACHE_TTL_MS;
}

function isUsablePayload(payload: FormDefinitionSchemaPayload): boolean {
  const id = Number(payload.definition?.id);
  return Number.isFinite(id) && id > 0;
}

function readSession(key: string): CacheEntry | null {
  try {
    const raw = sessionStorage.getItem(SS_PREFIX + key);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as CacheEntry;
    if (!parsed?.payload || !isUsablePayload(parsed.payload) || typeof parsed.at !== 'number') {
      return null;
    }
    return parsed;
  } catch {
    return null;
  }
}

function writeSession(key: string, entry: CacheEntry): void {
  try {
    sessionStorage.setItem(SS_PREFIX + key, JSON.stringify(entry));
  } catch {
    // quota / private mode：忽略，内存缓存仍可用
  }
}

function removeSession(key: string): void {
  try {
    sessionStorage.removeItem(SS_PREFIX + key);
  } catch {
    // ignore
  }
}

function extractFieldSchema(schema: unknown): PersistedFieldSchema[] {
  if (!schema || typeof schema !== 'object') return [];
  const s = schema as { fieldSchema?: unknown };
  return Array.isArray(s.fieldSchema) ? (s.fieldSchema as PersistedFieldSchema[]) : [];
}

/** 同步读缓存（内存 → session）。供打开页立刻画侧栏。 */
export function peekFormDefinitionSchemaCache(
  systemId: number,
  columnId: number,
  opts?: { allowStale?: boolean },
): FormDefinitionSchemaPayload | null {
  const key = cacheKey(systemId, columnId);
  const allowStale = Boolean(opts?.allowStale);

  const mem = memoryCache.get(key);
  if (mem && isUsablePayload(mem.payload) && (allowStale || isFresh(mem))) {
    return mem.payload;
  }
  if (mem && !allowStale) memoryCache.delete(key);

  const ss = readSession(key);
  if (ss && isUsablePayload(ss.payload) && (allowStale || isFresh(ss))) {
    memoryCache.set(key, ss);
    return ss.payload;
  }
  if (ss && !allowStale) removeSession(key);
  return null;
}

export function invalidateFormDefinitionSchemaCache(systemId?: number, columnId?: number): void {
  if (systemId !== undefined && columnId !== undefined) {
    const key = cacheKey(systemId, columnId);
    memoryCache.delete(key);
    removeSession(key);
    return;
  }
  memoryCache.clear();
  try {
    const keys: string[] = [];
    for (let i = 0; i < sessionStorage.length; i += 1) {
      const k = sessionStorage.key(i);
      if (k?.startsWith(SS_PREFIX)) keys.push(k);
    }
    keys.forEach((k) => sessionStorage.removeItem(k));
  } catch {
    // ignore
  }
}

function putCache(systemId: number, columnId: number, payload: FormDefinitionSchemaPayload): void {
  if (!isUsablePayload(payload)) return;
  const key = cacheKey(systemId, columnId);
  const entry: CacheEntry = { at: Date.now(), payload };
  memoryCache.set(key, entry);
  writeSession(key, entry);
}

export async function getFormDefinitionSchema(params: {
  system_id: number;
  column_id: number;
  /** true：跳过缓存，必须打网关（打开页后台刷新 / 手动重载） */
  force?: boolean;
}): Promise<FormDefinitionSchemaPayload> {
  const key = cacheKey(params.system_id, params.column_id);

  if (!params.force) {
    const hit = peekFormDefinitionSchemaCache(params.system_id, params.column_id);
    if (hit) return hit;
  }

  const existing = inflight.get(key);
  if (existing) return existing;

  const request = (async (): Promise<FormDefinitionSchemaPayload> => {
    const http = getHttpClient();
    try {
      const res = await http.get<GetFormDefinitionSchemaRes>('/api/v1/forms/designer/definitions', {
        params: {
          system_id: params.system_id,
          column_id: params.column_id,
        },
        headers: { 'X-System-Id': String(params.system_id) },
        // 本地网关/forms 卡住时别拖到默认超长；尽快让侧栏走缓存或提示重试
        timeout: 15_000,
      });
      const body = res.data;
      const payload: FormDefinitionSchemaPayload = {
        definition: body.definition,
        fields: extractFieldSchema(body.schema),
        title: body.definition?.title || '未命名表单',
      };
      if (isUsablePayload(payload)) {
        putCache(params.system_id, params.column_id, payload);
      } else {
        invalidateFormDefinitionSchemaCache(params.system_id, params.column_id);
      }
      return payload;
    } catch (e: unknown) {
      const status = (e as { response?: { status?: number } })?.response?.status;
      if (status === 404) {
        invalidateFormDefinitionSchemaCache(params.system_id, params.column_id);
      }
      throw e;
    } finally {
      inflight.delete(key);
    }
  })();

  inflight.set(key, request);
  return request;
}

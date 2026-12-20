import {
  type FormDesignerDisplayFieldItem,
  getFormDefinitionSchema,
  getFormDesignerDisplayFields,
} from '@/service/api/form-designer';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';

function cacheKey(systemId: number, columnId: number) {
  return `${systemId}:${columnId}`;
}

const displayFieldsCache = new Map<string, FormDesignerDisplayFieldItem[]>();
const displayFieldsInflight = new Map<string, Promise<FormDesignerDisplayFieldItem[]>>();
const enrichTaskCache = new Map<string, Promise<FormDesignerDisplayFieldItem[]>>();
const cacheRevision = new Map<string, number>();

function cloneFieldItems(items: FormDesignerDisplayFieldItem[]) {
  return items.map((item) => ({ ...item }));
}

function mergeSpecialSettingsIntoFields(items: FormDesignerDisplayFieldItem[], schema: unknown) {
  const persisted = (schema as { fieldSchema?: PersistedFieldSchema[] }).fieldSchema;
  if (!Array.isArray(persisted)) return;

  const settingsMap = new Map<string, Record<string, unknown>>();
  for (const fieldSchema of persisted) {
    if (fieldSchema.specialSettings) {
      settingsMap.set(fieldSchema.id, fieldSchema.specialSettings);
    }
  }

  for (const item of items) {
    const specialSettings = settingsMap.get(item.field_id);
    if (specialSettings) {
      item.specialSettings = specialSettings;
    }
  }
}

export function getCachedScenarioFormFields(systemId: number, columnId: number) {
  const cached = displayFieldsCache.get(cacheKey(systemId, columnId));
  return cached ? cloneFieldItems(cached) : null;
}

/** 仅拉 display-fields，供业务场景弹窗第三列快速展示；并发同 key 合并为一次请求 */
export async function loadScenarioFormDisplayFields(
  systemId: number,
  columnId: number,
  options?: { force?: boolean },
) {
  const key = cacheKey(systemId, columnId);
  if (options?.force) {
    cacheRevision.set(key, (cacheRevision.get(key) ?? 0) + 1);
    displayFieldsCache.delete(key);
    enrichTaskCache.delete(key);
  }
  const revision = cacheRevision.get(key) ?? 0;
  if (!options?.force && displayFieldsCache.has(key)) {
    return cloneFieldItems(displayFieldsCache.get(key)!);
  }

  const inflight = displayFieldsInflight.get(key);
  if (inflight && !options?.force) {
    return cloneFieldItems(await inflight);
  }

  const task = (async () => {
    const fieldsRes = await getFormDesignerDisplayFields({
      system_id: systemId,
      column_id: columnId,
      require_active_column: true,
    });
    if (
      !Array.isArray(fieldsRes.items) ||
      fieldsRes.items.some((item) => !item || typeof item.field_id !== 'string')
    ) {
      throw new Error('表单字段接口未返回有效列表');
    }
    const items = fieldsRes.items;
    if ((cacheRevision.get(key) ?? 0) === revision) {
      displayFieldsCache.set(key, cloneFieldItems(items));
    }
    return items;
  })();

  displayFieldsInflight.set(key, task);
  try {
    const items = await task;
    if ((cacheRevision.get(key) ?? 0) !== revision) {
      return loadScenarioFormDisplayFields(systemId, columnId);
    }
    return cloneFieldItems(items);
  } catch (error) {
    if ((cacheRevision.get(key) ?? 0) !== revision) {
      return loadScenarioFormDisplayFields(systemId, columnId);
    }
    displayFieldsCache.delete(key);
    throw error;
  } finally {
    if (displayFieldsInflight.get(key) === task) {
      displayFieldsInflight.delete(key);
    }
  }
}

/** 后台补齐 specialSettings（筛选条件日期/数字格式等），不阻塞字段列表首屏 */
export function enrichScenarioFormFields(systemId: number, columnId: number) {
  const key = cacheKey(systemId, columnId);
  const existing = enrichTaskCache.get(key);
  if (existing) {
    return existing;
  }

  const task = (async () => {
    let items = displayFieldsCache.get(key);
    if (!items) {
      items = await loadScenarioFormDisplayFields(systemId, columnId);
    } else {
      items = cloneFieldItems(items);
    }
    const revision = cacheRevision.get(key) ?? 0;

    try {
      const schemaRes = await getFormDefinitionSchema({
        system_id: systemId,
        column_id: columnId,
      });
      if (schemaRes?.schema) {
        mergeSpecialSettingsIntoFields(items, schemaRes.schema);
      }
    } catch {
      // schema 缺失时仍可使用 display-fields
    }

    if ((cacheRevision.get(key) ?? 0) !== revision) {
      return enrichScenarioFormFields(systemId, columnId);
    }
    displayFieldsCache.set(key, items);
    return cloneFieldItems(items);
  })();

  enrichTaskCache.set(key, task);
  task.catch(() => {
    if (enrichTaskCache.get(key) === task) enrichTaskCache.delete(key);
  });
  return task;
}

/** 复用回显等场景：先展示字段，再异步补齐 specialSettings */
export async function loadScenarioFormFieldsForForm(
  systemId: number,
  columnId: number,
  options?: { enrichSchema?: boolean },
) {
  const items = await loadScenarioFormDisplayFields(systemId, columnId);
  if (options?.enrichSchema === false) {
    return items;
  }

  enrichScenarioFormFields(systemId, columnId).catch(() => undefined);
  return items;
}

export async function loadScenarioFormFieldsWithSchema(systemId: number, columnId: number) {
  await loadScenarioFormDisplayFields(systemId, columnId);
  return enrichScenarioFormFields(systemId, columnId);
}

export function prefetchScenarioFormFields(systemId: number, columnId: number) {
  if (displayFieldsCache.has(cacheKey(systemId, columnId))) {
    return;
  }

  loadScenarioFormDisplayFields(systemId, columnId).catch(() => undefined);
}

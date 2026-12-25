import type { FieldType, PersistedFieldSchema } from '@/views/form-designer/types/schema';

export interface RuntimeKeyMapItem {
  cubeKey: string;
  runtimeKey: string;
  type: string;
}

type FieldSchemaLike = Pick<PersistedFieldSchema, 'id' | 'code' | 'type' | 'parentId'> & {
  name?: string;
};

const NON_DATA_FIELD_TYPES = new Set<FieldType>(['divider', 'query']);

/** Cube 侧 model 键：code || name || id */
export function resolveCubeFieldKey(field: FieldSchemaLike): string {
  const code = String(field.code ?? '').trim();
  if (code) return code;

  const name = String(field.name ?? '').trim();
  if (name) return name;

  return String(field.id).trim();
}

function isBlankParentId(parentId: string | null | undefined): boolean {
  return parentId === null || parentId === undefined || String(parentId).trim() === '';
}

function shouldIncludeInKeyMap(type: FieldType): boolean {
  if (NON_DATA_FIELD_TYPES.has(type)) return false;
  if (type === 'tabs') return false;
  return true;
}

function getRootFields(fieldSchema: PersistedFieldSchema[]): PersistedFieldSchema[] {
  return fieldSchema.filter((field) => isBlankParentId(field.parentId));
}

function getChildFields(
  fieldSchema: PersistedFieldSchema[],
  parentId: string,
): PersistedFieldSchema[] {
  return fieldSchema.filter((field) => field.parentId === parentId);
}

/** 子表行内可映射的叶子字段（含 tabs 内的子字段） */
function collectSubformRowColumnFields(
  fieldSchema: PersistedFieldSchema[],
  subformId: string,
): PersistedFieldSchema[] {
  const out: PersistedFieldSchema[] = [];

  for (const field of getChildFields(fieldSchema, subformId)) {
    if (field.type === 'tabs') {
      out.push(...collectTabLeafFields(fieldSchema, field.id));
    } else if (field.type !== 'subform' && !NON_DATA_FIELD_TYPES.has(field.type)) {
      out.push(field);
    }
  }

  return out;
}

function collectTabLeafFields(
  fieldSchema: PersistedFieldSchema[],
  tabsId: string,
): PersistedFieldSchema[] {
  const out: PersistedFieldSchema[] = [];

  for (const field of getChildFields(fieldSchema, tabsId)) {
    if (field.type === 'tabs') {
      out.push(...collectTabLeafFields(fieldSchema, field.id));
    } else if (field.type !== 'subform' && !NON_DATA_FIELD_TYPES.has(field.type)) {
      out.push(field);
    }
  }

  return out;
}

function copyCubeValueIfPresent(input: {
  source: Record<string, unknown>;
  cubeKey: string;
  target: Record<string, unknown>;
  runtimeKey: string;
}): void {
  const { source, cubeKey, target, runtimeKey } = input;
  if (!cubeKey || !runtimeKey) return;
  if (!Object.hasOwn(source, cubeKey)) return;
  target[runtimeKey] = source[cubeKey];
}

function convertSubformRows(
  cubeRows: unknown,
  subformField: PersistedFieldSchema,
  fieldSchema: PersistedFieldSchema[],
): Record<string, unknown>[] {
  if (!Array.isArray(cubeRows)) return [];

  const columns = collectSubformRowColumnFields(fieldSchema, subformField.id);

  return cubeRows
    .filter(
      (row): row is Record<string, unknown> =>
        Boolean(row) && typeof row === 'object' && !Array.isArray(row),
    )
    .map((row) => {
      const runtimeRow: Record<string, unknown> = {};
      for (const col of columns) {
        if (col.type === 'subform') {
          const nestedCubeKey = resolveCubeFieldKey(col);
          runtimeRow[col.id] = convertSubformRows(row[nestedCubeKey], col, fieldSchema);
        } else {
          copyCubeValueIfPresent({
            source: row,
            cubeKey: resolveCubeFieldKey(col),
            target: runtimeRow,
            runtimeKey: col.id,
          });
        }
      }
      return runtimeRow;
    });
}

function assignRootFieldValue(input: {
  field: PersistedFieldSchema;
  cubeModel: Record<string, unknown>;
  runtimeModel: Record<string, unknown>;
  fieldSchema: PersistedFieldSchema[];
}): void {
  const { field, cubeModel, runtimeModel, fieldSchema } = input;

  if (NON_DATA_FIELD_TYPES.has(field.type)) return;

  if (field.type === 'tabs') {
    for (const child of getChildFields(fieldSchema, field.id)) {
      assignRootFieldValue({ field: child, cubeModel, runtimeModel, fieldSchema });
    }
    return;
  }

  if (field.type === 'subform') {
    const cubeKey = resolveCubeFieldKey(field);
    runtimeModel[field.id] = convertSubformRows(cubeModel[cubeKey], field, fieldSchema);
    return;
  }

  copyCubeValueIfPresent({
    source: cubeModel,
    cubeKey: resolveCubeFieldKey(field),
    target: runtimeModel,
    runtimeKey: field.id,
  });
}

/** 从 fieldSchema 构建 Cube key ↔ Runtime key 映射表 */
export function buildCubeRuntimeKeyMap(fieldSchema: PersistedFieldSchema[]): RuntimeKeyMapItem[] {
  const list = Array.isArray(fieldSchema) ? fieldSchema : [];
  const items: RuntimeKeyMapItem[] = [];

  for (const field of list) {
    if (shouldIncludeInKeyMap(field.type)) {
      items.push({
        cubeKey: resolveCubeFieldKey(field),
        runtimeKey: field.id,
        type: field.type,
      });
    }
  }

  return items;
}

/**
 * Cube dialog model → FormRuntime model。
 * 仅转换键名，不修改 value 结构与类型。
 */
export function cubeModelToRuntimeModel(
  cubeModel: Record<string, unknown>,
  fieldSchema: PersistedFieldSchema[],
): Record<string, unknown> {
  const runtimeModel: Record<string, unknown> = {};
  const cube = cubeModel && typeof cubeModel === 'object' ? cubeModel : {};
  const schema = Array.isArray(fieldSchema) ? fieldSchema : [];

  for (const field of getRootFields(schema)) {
    assignRootFieldValue({ field, cubeModel: cube, runtimeModel, fieldSchema: schema });
  }

  return runtimeModel;
}

function copyRuntimeValueIfPresent(input: {
  source: Record<string, unknown>;
  runtimeKey: string;
  target: Record<string, unknown>;
  cubeKey: string;
}): void {
  const { source, runtimeKey, target, cubeKey } = input;
  if (!cubeKey || !runtimeKey) return;
  if (!Object.hasOwn(source, runtimeKey)) return;
  target[cubeKey] = source[runtimeKey];
}

function convertRuntimeSubformRows(
  runtimeRows: unknown,
  subformField: PersistedFieldSchema,
  fieldSchema: PersistedFieldSchema[],
): Record<string, unknown>[] {
  if (!Array.isArray(runtimeRows)) return [];

  const columns = collectSubformRowColumnFields(fieldSchema, subformField.id);

  return runtimeRows
    .filter(
      (row): row is Record<string, unknown> =>
        Boolean(row) && typeof row === 'object' && !Array.isArray(row),
    )
    .map((row) => {
      const cubeRow: Record<string, unknown> = {};
      for (const col of columns) {
        if (col.type === 'subform') {
          cubeRow[resolveCubeFieldKey(col)] = convertRuntimeSubformRows(
            row[col.id],
            col,
            fieldSchema,
          );
        } else {
          copyRuntimeValueIfPresent({
            source: row,
            runtimeKey: col.id,
            target: cubeRow,
            cubeKey: resolveCubeFieldKey(col),
          });
        }
      }
      return cubeRow;
    });
}

function assignRuntimeFieldToCube(input: {
  field: PersistedFieldSchema;
  runtimeModel: Record<string, unknown>;
  cubeModel: Record<string, unknown>;
  fieldSchema: PersistedFieldSchema[];
}): void {
  const { field, runtimeModel, cubeModel, fieldSchema } = input;

  if (NON_DATA_FIELD_TYPES.has(field.type)) return;

  if (field.type === 'tabs') {
    for (const child of getChildFields(fieldSchema, field.id)) {
      assignRuntimeFieldToCube({ field: child, runtimeModel, cubeModel, fieldSchema });
    }
    return;
  }

  if (field.type === 'subform') {
    const cubeKey = resolveCubeFieldKey(field);
    cubeModel[cubeKey] = convertRuntimeSubformRows(runtimeModel[field.id], field, fieldSchema);
    return;
  }

  copyRuntimeValueIfPresent({
    source: runtimeModel,
    runtimeKey: field.id,
    target: cubeModel,
    cubeKey: resolveCubeFieldKey(field),
  });
}

/**
 * FormRuntime model → Cube dialog model。
 * 仅转换键名，不修改 value 结构与类型。
 */
export function runtimeModelToCubeModel(
  runtimeModel: Record<string, unknown>,
  fieldSchema: PersistedFieldSchema[],
): Record<string, unknown> {
  const cubeModel: Record<string, unknown> = {};
  const runtime = runtimeModel && typeof runtimeModel === 'object' ? runtimeModel : {};
  const schema = Array.isArray(fieldSchema) ? fieldSchema : [];

  for (const field of getRootFields(schema)) {
    assignRuntimeFieldToCube({ field, runtimeModel: runtime, cubeModel, fieldSchema: schema });
  }

  return cubeModel;
}

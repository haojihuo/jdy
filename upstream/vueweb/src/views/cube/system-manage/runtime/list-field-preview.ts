import {
  type RuntimeDialogFieldContext,
  buildRuntimeDialogFields,
  flattenRuntimeDialogFields,
} from '@/views/form-designer/modules/runtime/utils/dialog-fields';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { inflateFields } from '@/views/form-designer/utils/schema-state';
import type { CubePersistedFileItem } from '../types';
import { buildRowDialogModelFromTableRowSchema } from './dialog-values';
import { cubeModelToRuntimeModel } from './form-runtime-adapter';

export {
  buildTabsPreviewFormSchema,
  collectFieldSubtreeSchema,
  getTabsFieldHintText,
} from './list-field-preview-utils';

function normalizePersistedUploadItems(raw: unknown[]): CubePersistedFileItem[] {
  return raw
    .map((item) => {
      if (!item || typeof item !== 'object') return null;
      const o = item as Record<string, unknown>;
      const name = String(o.name ?? '').trim();
      if (!name) return null;
      const base: CubePersistedFileItem = {
        name,
        uid: String(o.uid ?? name),
        size: Number(o.size) || 0,
        type: String(o.type ?? ''),
      };
      if (typeof o.url === 'string' && o.url.trim()) {
        return { ...base, url: o.url.trim() };
      }
      return base;
    })
    .filter((item): item is CubePersistedFileItem => item !== null);
}

export function parseUploadValueForListPreview(raw: unknown): CubePersistedFileItem[] {
  if (Array.isArray(raw)) return normalizePersistedUploadItems(raw);
  if (typeof raw === 'string' && raw.trim()) {
    try {
      const parsed = JSON.parse(raw) as unknown;
      if (Array.isArray(parsed)) return normalizePersistedUploadItems(parsed);
    } catch {
      return [];
    }
  }
  return [];
}

export function buildRuntimeDialogFieldsFlat(
  fieldSchema: PersistedFieldSchema[],
): RuntimeDialogFieldContext[] {
  return flattenRuntimeDialogFields(buildRuntimeDialogFields(inflateFields(fieldSchema)));
}

export function buildRuntimeDialogFieldsForQuery(
  fieldSchema: PersistedFieldSchema[],
): Array<Record<string, unknown>> {
  return buildRuntimeDialogFieldsFlat(fieldSchema).map((field) => ({
    ...field,
    schemaFieldId: field.id,
    key: field.id,
  }));
}

export function buildTableRowRuntimeModel(
  fieldSchema: PersistedFieldSchema[],
  row: Record<string, unknown>,
): Record<string, unknown> {
  const cubeModel = buildRowDialogModelFromTableRowSchema(fieldSchema, row, {
    parseUpload: parseUploadValueForListPreview,
  });
  return cubeModelToRuntimeModel(cubeModel, fieldSchema);
}

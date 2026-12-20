import type { FormSchemaPayload } from '../types/ai-schema';

function isRecord(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object';
}

function ensureRequiredKey(record: Record<string, unknown>, key: string): void {
  if (!(key in record)) throw new Error(`缺少必要字段: ${key}`);
}

export function validateAndNormalizeAiSchema(payload: unknown): FormSchemaPayload {
  if (!isRecord(payload)) throw new Error('payload 必须是对象');

  ensureRequiredKey(payload, 'formId');
  ensureRequiredKey(payload, 'parentId');
  ensureRequiredKey(payload, 'title');
  ensureRequiredKey(payload, 'schema');

  const schemaRaw = payload.schema;
  if (!isRecord(schemaRaw)) throw new Error('schema 必须是对象');

  ensureRequiredKey(schemaRaw, 'formSchema');
  ensureRequiredKey(schemaRaw, 'fieldSchema');
  ensureRequiredKey(schemaRaw, 'runtimeState');

  if (!Array.isArray(schemaRaw.fieldSchema)) throw new Error('schema.fieldSchema 必须是数组');

  const runtimeStateRaw = isRecord(schemaRaw.runtimeState) ? schemaRaw.runtimeState : {};

  return {
    formId: typeof payload.formId === 'string' ? payload.formId : '',
    parentId: typeof payload.parentId === 'string' ? payload.parentId : '',
    title: typeof payload.title === 'string' ? payload.title : '',
    schema: {
      formSchema: isRecord(schemaRaw.formSchema)
        ? (schemaRaw.formSchema as unknown as FormSchemaPayload['schema']['formSchema'])
        : ({} as FormSchemaPayload['schema']['formSchema']),
      fieldSchema: schemaRaw.fieldSchema as FormSchemaPayload['schema']['fieldSchema'],
      runtimeState: {
        selectedFieldId:
          typeof runtimeStateRaw.selectedFieldId === 'string'
            ? runtimeStateRaw.selectedFieldId
            : null,
        visibleFieldCount:
          typeof runtimeStateRaw.visibleFieldCount === 'number'
            ? runtimeStateRaw.visibleFieldCount
            : 0,
      },
    },
  };
}

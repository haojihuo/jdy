import type { FieldType, FormSchema, PersistedFieldSchema } from '../types/schema';

/** 设计器导出的 JSON Schema（Draft-07 子集） */
export interface FormDesignerJsonSchema {
  $schema: 'http://json-schema.org/draft-07/schema#';
  type: 'object';
  title: string;
  properties: Record<string, JsonSchemaPropertySpec>;
  required?: string[];
}

export interface JsonSchemaPropertySpec {
  title: string;
  type: 'string' | 'number' | 'boolean';
  format?: 'date';
  enum?: string[];
}

function propertyTypeByFieldType(type: FieldType): JsonSchemaPropertySpec['type'] {
  if (type === 'number') return 'number';
  if (type === 'checkbox') return 'boolean';
  return 'string';
}

function specForField(field: PersistedFieldSchema): JsonSchemaPropertySpec {
  const title = field.label || field.code || field.id;
  const schemaType = propertyTypeByFieldType(field.type);
  const base: JsonSchemaPropertySpec = { title, type: schemaType };
  if (field.type === 'date_time' || field.type === 'date_range') base.format = 'date';

  const options = field.specialSettings?.options;
  if (Array.isArray(options) && options.length && schemaType === 'string') {
    const enums = options
      .map((option) => String((option as { value?: string; label?: string }).value || ''))
      .filter(Boolean);
    if (enums.length) base.enum = enums;
  }
  return base;
}

export function buildFormJsonSchema(s: FormSchema): FormDesignerJsonSchema {
  const properties: Record<string, JsonSchemaPropertySpec> = {};
  const required: string[] = [];

  for (const field of s.fieldSchema) {
    if (field.type !== 'divider') {
      const name = field.code || field.id;
      properties[name] = specForField(field);
      if (field.required) required.push(name);
    }
  }

  return {
    $schema: 'http://json-schema.org/draft-07/schema#',
    type: 'object',
    title: s.formSchema.title || 'Form',
    properties,
    ...(required.length ? { required } : {}),
  };
}

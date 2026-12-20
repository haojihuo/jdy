import type { LayoutMode } from '../types/schema';
import type { AiFieldItem, AiFieldsResult } from './ai-fields-to-schema';

/** dslToSchema 返回值，供 buildImportPayloadFromAiSchema 使用 */
export interface AiDslDesignerSchema {
  title: string;
  layoutMode: LayoutMode;
  fieldSchema: Array<{
    id: string;
    key: string;
    field: string;
    type: string;
    component: string;
    label: string;
    title: string;
    required: boolean;
    visible: boolean;
    parentId: string;
    layoutSpan: string;
    placeholder: string;
    specialSettings: Record<string, unknown>;
  }>;
}

const TYPE_ALIAS: Record<string, string> = {
  text: 'input_text',
  input: 'input_text',
  string: 'input_text',
  input_text: 'input_text',
  textarea: 'textarea',
  number: 'number',
  radio: 'radio',
  checkbox: 'checkbox',
  select: 'select',
  subform: 'subform',
  relation_subtable: 'subform',
  sub_table: 'subform',
  subtable: 'subform',
  divider: 'divider',
  serial_number: 'serial_number',
  image_upload: 'image_upload',
  image: 'image_upload',
};

export function mapLlmFieldType(raw: unknown): string {
  const normalized = String(raw || 'input_text')
    .trim()
    .toLowerCase();
  return TYPE_ALIAS[normalized] || normalized || 'input_text';
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object';
}

/** 由 id 推导 field/key/schemaFieldCode，兼容 fld_xxx 简写 */
export function inferFieldCodeFromId(id: string, index: number): string {
  const trimmed = String(id || '').trim();
  if (!trimmed) return `field_${index + 1}`;
  if (/^fld_/i.test(trimmed)) return `field_${trimmed.slice(4)}`;
  if (/^field_/i.test(trimmed)) return trimmed;
  return `field_${trimmed}`;
}

const LAYOUT_FIELD_TYPES = new Set(['subform', 'divider', 'tabs']);

export function hasMinimalLlmFieldShape(item: Record<string, unknown>): boolean {
  const label = String(item.label || item.title || item.name || '').trim();
  const type = String(item.type || item.component || '').trim();
  const id = String(item.id || item.key || item.field || '').trim();
  const parentId = String(item.parentId || item.parent_id || '').trim();
  const mappedType = mapLlmFieldType(type);

  if (LAYOUT_FIELD_TYPES.has(mappedType)) {
    return Boolean(label || id || type);
  }
  // 扁平结构：{ label, parentId } 无 id/type 的子表列
  if (parentId) {
    return Boolean(label || id);
  }
  if (id && type) {
    return true;
  }
  return Boolean(label && (id || type));
}

function readTrimmedString(value: unknown, fallback = ''): string {
  const text = String(value ?? '').trim();
  return text || fallback;
}

function readLlmSpecialSettings(item: Record<string, unknown>): Record<string, unknown> {
  let base: Record<string, unknown> = {};
  if (isRecord(item.specialSettings)) {
    base = item.specialSettings;
  } else if (isRecord(item.special_settings)) {
    base = item.special_settings;
  }
  if (Array.isArray(item.options) && item.options.length > 0 && !Array.isArray(base.options)) {
    return { ...base, options: item.options };
  }
  return base;
}

function inferLlmFieldTypeFromLabel(label: string): string {
  const text = label.toLowerCase();
  if (/序列号|序号|编号/.test(text)) return 'number';
  if (/时间|日期/.test(text)) return 'date_time';
  if (/数量|金额|天数|数字/.test(text)) return 'number';
  if (/名称|姓名/.test(text)) return 'input_text';
  return 'input_text';
}

function defaultLabelForFieldType(type: string, index: number): string {
  if (type === 'divider') return '分割线';
  if (type === 'tabs') return '多标签页';
  return `字段${index + 1}`;
}

function resolveLlmFieldType(item: Record<string, unknown>, index: number): string {
  const parentId = readTrimmedString(item.parentId || item.parent_id);
  const rawType = readTrimmedString(item.type ?? item.component);
  if (rawType) return mapLlmFieldType(rawType);
  if (parentId) {
    return inferLlmFieldTypeFromLabel(
      readTrimmedString(item.label || item.title || item.name) || `字段${index + 1}`,
    );
  }
  return 'input_text';
}

function resolveLlmFieldLabel(item: Record<string, unknown>, type: string, index: number): string {
  return (
    readTrimmedString(item.label || item.title || item.name) ||
    defaultLabelForFieldType(type, index)
  );
}

function resolveLlmFieldIdentifiers(item: Record<string, unknown>, index: number, id: string) {
  const defaultCode = inferFieldCodeFromId(id, index);
  const key = readTrimmedString(item.key || item.field, defaultCode) || defaultCode;
  const field = readTrimmedString(item.field, key) || key;
  const schemaFieldId = readTrimmedString(item.schemaFieldId || item.schema_field_id, id) || id;
  const schemaFieldCode =
    readTrimmedString(item.schemaFieldCode || item.schema_field_code || item.code, defaultCode) ||
    defaultCode;
  return { key, field, schemaFieldId, schemaFieldCode };
}

export function readLlmFieldMeta(item: Record<string, unknown>, index: number) {
  const type = resolveLlmFieldType(item, index);
  const label = resolveLlmFieldLabel(item, type, index);
  const id = readTrimmedString(item.id || item.key || item.field) || `ai_field_${index + 1}`;
  const { key, field, schemaFieldId, schemaFieldCode } = resolveLlmFieldIdentifiers(
    item,
    index,
    id,
  );
  return { label, type, id, key, field, schemaFieldId, schemaFieldCode };
}

export function mapLlmFieldItem(
  item: Record<string, unknown>,
  index: number,
  parentId = '',
): {
  aiFieldItem: AiFieldItem;
  fieldSchemaItem: AiDslDesignerSchema['fieldSchema'][number] & {
    schemaFieldId: string;
    schemaFieldCode: string;
  };
} {
  const { label, type, id, key, field, schemaFieldId, schemaFieldCode } = readLlmFieldMeta(
    item,
    index,
  );
  const lockedFullWidth = LAYOUT_FIELD_TYPES.has(type);
  const layoutSpan = lockedFullWidth
    ? 'full'
    : String(item.layoutSpan || item.layout_span || '1/3');

  return {
    aiFieldItem: {
      label,
      type,
      required: Boolean(item.required),
    },
    fieldSchemaItem: {
      id,
      key,
      field,
      type,
      component: type,
      label,
      title: label,
      required: Boolean(item.required),
      visible: item.visible !== false,
      parentId: String(item.parentId || item.parent_id || parentId || ''),
      layoutSpan,
      placeholder: String(item.placeholder || `请输入${label}`),
      specialSettings: readLlmSpecialSettings(item),
      schemaFieldId,
      schemaFieldCode,
      ...((item.subformWidth || item.subform_width) &&
      ['half', 'standard', 'double'].includes(String(item.subformWidth || item.subform_width))
        ? { subformWidth: String(item.subformWidth || item.subform_width) }
        : {}),
    },
  };
}

function collectLlmFieldItems(
  fieldsRaw: unknown[],
  parentId = '',
  indexRef = { value: 0 },
): {
  aiFieldItems: AiFieldItem[];
  fieldSchema: AiDslDesignerSchema['fieldSchema'];
} {
  const aiFieldItems: AiFieldItem[] = [];
  const fieldSchema: AiDslDesignerSchema['fieldSchema'] = [];

  fieldsRaw.forEach((rawItem) => {
    if (!isRecord(rawItem) || !hasMinimalLlmFieldShape(rawItem)) return;

    const mapped = mapLlmFieldItem(rawItem, indexRef.value, parentId);
    indexRef.value += 1;
    aiFieldItems.push(mapped.aiFieldItem);
    fieldSchema.push(mapped.fieldSchemaItem);

    const childrenRaw =
      rawItem.children ?? rawItem.childFields ?? rawItem.fields ?? rawItem.columns;
    if (Array.isArray(childrenRaw) && childrenRaw.length > 0) {
      const nested = collectLlmFieldItems(childrenRaw, mapped.fieldSchemaItem.id, indexRef);
      aiFieldItems.push(...nested.aiFieldItems);
      fieldSchema.push(...nested.fieldSchema);
    }
  });

  return { aiFieldItems, fieldSchema };
}

export function adaptLlmUpdatedSchema(updatedSchema: unknown): {
  dslSchema: AiDslDesignerSchema | null;
  aiFields: (AiFieldsResult & { formName?: string }) | null;
  hasUpdatedSchema: boolean;
} {
  if (!isRecord(updatedSchema)) {
    return { dslSchema: null, aiFields: null, hasUpdatedSchema: false };
  }

  if (!('fields' in updatedSchema)) {
    return { dslSchema: null, aiFields: null, hasUpdatedSchema: false };
  }

  const title =
    typeof updatedSchema.title === 'string' && updatedSchema.title.trim()
      ? updatedSchema.title.trim()
      : 'AI 生成表单';
  const layoutMode: LayoutMode = 'triple';
  const fieldsRaw = updatedSchema.fields;

  if (!Array.isArray(fieldsRaw)) {
    return { dslSchema: null, aiFields: null, hasUpdatedSchema: false };
  }

  if (fieldsRaw.length === 0) {
    return {
      dslSchema: { title, layoutMode, fieldSchema: [] },
      aiFields: { formName: title, fields: [] },
      hasUpdatedSchema: true,
    };
  }

  const { aiFieldItems, fieldSchema } = collectLlmFieldItems(fieldsRaw);

  if (!aiFieldItems.length) {
    return { dslSchema: null, aiFields: null, hasUpdatedSchema: false };
  }

  return {
    dslSchema: { title, layoutMode, fieldSchema },
    aiFields: { formName: title, fields: aiFieldItems },
    hasUpdatedSchema: true,
  };
}

/** 从 LLM updated_schema 中仅提取子表及其 children，忽略其它主表字段。 */
export function extractSubformFieldsFromUpdatedSchema(updatedSchema: unknown): Array<
  AiDslDesignerSchema['fieldSchema'][number] & {
    schemaFieldId: string;
    schemaFieldCode: string;
  }
> {
  const adapted = adaptLlmUpdatedSchema(updatedSchema);
  if (!adapted.dslSchema?.fieldSchema.length) return [];

  const all = adapted.dslSchema.fieldSchema;
  const rootSubforms = all.filter(
    (field) => field.type === 'subform' && !String(field.parentId || '').trim(),
  );
  const subformRoots = rootSubforms.length
    ? rootSubforms
    : all.filter((field) => field.type === 'subform');
  if (!subformRoots.length) return [];

  const subformIds = new Set(subformRoots.map((field) => field.id));
  return all.filter(
    (field) =>
      (field.type === 'subform' && subformIds.has(field.id)) ||
      subformIds.has(String(field.parentId || '')),
  ) as Array<
    AiDslDesignerSchema['fieldSchema'][number] & {
      schemaFieldId: string;
      schemaFieldCode: string;
    }
  >;
}

/** 仅判断 updated_schema.fields 是否为非空数组，不做二次适配否决。 */
export function hasNonEmptyUpdatedSchemaFields(updatedSchema: unknown): boolean {
  if (!updatedSchema || typeof updatedSchema !== 'object') {
    return false;
  }
  if (!('fields' in updatedSchema)) {
    return false;
  }
  const fieldsRaw = (updatedSchema as Record<string, unknown>).fields;
  return Array.isArray(fieldsRaw) && fieldsRaw.length > 0;
}

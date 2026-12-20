/**
 * 向当前栏目表单定义追加简单字段（调用设计器已有保存 API）。
 * 不改已有字段配置；仅 append。写入后必须回读确认。
 */
import { getFormDefinitionSchema, saveFormDefinition } from '@/service/api/form-designer';
import type { FieldType, PersistedFieldSchema } from '@/views/form-designer/types/schema';
import {
  FIELD_TYPE_LABEL_MAP,
  defaultFormSchema,
  newFieldId,
} from '@/views/form-designer/types/schema';
import { getDefaultSpecialSettings } from '@/views/form-designer/utils/schema-state';
import type { AddableFieldItem } from '@/views/form-print/editor/utils/classify-addable-fields';

export interface FormDefinitionFull {
  definition: {
    id: number;
    mongo_object_id?: string;
    title?: string | null;
    form_key?: string | null;
    system_id?: number;
    column_id?: number;
  };
  schema: {
    formSchema?: Record<string, unknown>;
    fieldSchema?: PersistedFieldSchema[];
    runtimeState?: Record<string, unknown>;
    [key: string]: unknown;
  };
  fields: PersistedFieldSchema[];
  title: string;
}

function extractFieldSchema(schema: unknown): PersistedFieldSchema[] {
  if (!schema || typeof schema !== 'object') return [];
  const s = schema as { fieldSchema?: unknown };
  return Array.isArray(s.fieldSchema) ? (s.fieldSchema as PersistedFieldSchema[]) : [];
}

function defaultSpan(type: FieldType): PersistedFieldSchema['layoutSpan'] {
  if (type === 'subform' || type === 'textarea' || type === 'date_range') return 'full';
  return '1/3';
}

function buildField(opts: {
  code: string;
  label: string;
  type: FieldType;
  parentId: string | null;
  order: number;
}): PersistedFieldSchema {
  const span = defaultSpan(opts.type);
  return {
    id: newFieldId(),
    parentId: opts.parentId,
    order: opts.order,
    code: opts.code,
    label: opts.label,
    type: opts.type,
    typeLabel: FIELD_TYPE_LABEL_MAP[opts.type] || opts.type,
    layoutSpan: span,
    effectiveSpan: span,
    layoutSpanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: getDefaultSpecialSettings(opts.type),
  };
}

export async function getFormDefinitionFull(params: {
  system_id: number;
  column_id: number;
}): Promise<FormDefinitionFull> {
  const body = await getFormDefinitionSchema({
    system_id: params.system_id,
    column_id: params.column_id,
  });
  const schemaObj =
    body.schema && typeof body.schema === 'object'
      ? (body.schema as FormDefinitionFull['schema'])
      : {};
  const fields = extractFieldSchema(schemaObj);
  const title = body.definition?.title || '未命名表单';
  return {
    definition: {
      id: body.definition?.id,
      mongo_object_id: body.definition?.mongo_object_id,
      title: body.definition?.title,
      form_key: body.definition?.form_key,
      system_id: body.definition?.system_id,
      column_id: body.definition?.column_id,
    },
    schema: schemaObj,
    fields,
    title,
  };
}

function fieldPresent(fields: PersistedFieldSchema[], item: AddableFieldItem): boolean {
  if (item.kind === 'subform' || item.kind === 'main') {
    return fields.some(
      (f) => !f.parentId && (f.code === item.fieldCode || f.id === item.fieldCode),
    );
  }
  if (item.kind === 'child' && item.subformFieldId) {
    const parent = fields.find(
      (f) =>
        !f.parentId &&
        f.type === 'subform' &&
        (f.id === item.subformFieldId || f.code === item.subformFieldId),
    );
    if (!parent) return false;
    return fields.some(
      (f) => f.parentId === parent.id && (f.code === item.fieldCode || f.id === item.fieldCode),
    );
  }
  return false;
}

/** 相对写入前，本次勾选里有多少项在回读结果中新出现 */
function countNewlyPresent(
  selected: AddableFieldItem[],
  before: PersistedFieldSchema[],
  after: PersistedFieldSchema[],
): number {
  let n = 0;
  for (const item of selected) {
    if (!fieldPresent(before, item) && fieldPresent(after, item)) n += 1;
  }
  return n;
}

/**
 * 按勾选项追加字段并保存定义。返回**回读后**的 fieldSchema。
 */
export async function appendSimpleFieldsToDefinition(params: {
  system_id: number;
  column_id: number;
  items: AddableFieldItem[];
}): Promise<{ fields: PersistedFieldSchema[]; addedCount: number }> {
  const selected = params.items.filter((i) => i.checked);
  if (!selected.length) {
    const cur = await getFormDefinitionFull(params);
    return { fields: cur.fields, addedCount: 0 };
  }

  const full = await getFormDefinitionFull(params);
  const nextFields = [...full.fields];
  let order = nextFields.reduce((m, f) => Math.max(m, Number(f.order) || 0), 0) + 1;

  const codeExistsMain = (code: string) =>
    nextFields.some((f) => !f.parentId && (f.code === code || f.id === code));

  const findSf = (sfKey: string) =>
    nextFields.find(
      (f) => !f.parentId && f.type === 'subform' && (f.id === sfKey || f.code === sfKey),
    );

  for (const item of selected.filter((i) => i.kind === 'subform')) {
    if (codeExistsMain(item.fieldCode)) continue;
    nextFields.push(
      buildField({
        code: item.fieldCode,
        label: item.fieldLabel,
        type: 'subform',
        parentId: null,
        order: order++,
      }),
    );
  }

  for (const item of selected.filter((i) => i.kind === 'main')) {
    if (codeExistsMain(item.fieldCode)) continue;
    nextFields.push(
      buildField({
        code: item.fieldCode,
        label: item.fieldLabel,
        type: item.fieldType,
        parentId: null,
        order: order++,
      }),
    );
  }

  for (const item of selected.filter((i) => i.kind === 'child')) {
    const sfKey = item.subformFieldId;
    if (!sfKey) continue;
    const parent = findSf(sfKey);
    if (!parent) continue;
    const exists = nextFields.some(
      (f) => f.parentId === parent.id && (f.code === item.fieldCode || f.id === item.fieldCode),
    );
    if (exists) continue;
    nextFields.push(
      buildField({
        code: item.fieldCode,
        label: item.fieldLabel,
        type: item.fieldType,
        parentId: parent.id,
        order: order++,
      }),
    );
  }

  const plannedAdd = nextFields.length - full.fields.length;
  if (plannedAdd <= 0) {
    return { fields: full.fields, addedCount: 0 };
  }

  const formSchema = {
    ...defaultFormSchema.formSchema,
    ...(full.schema.formSchema && typeof full.schema.formSchema === 'object'
      ? full.schema.formSchema
      : {}),
    title: full.title || defaultFormSchema.formSchema.title,
  };

  const schema = {
    ...full.schema,
    formSchema,
    fieldSchema: nextFields,
    runtimeState: {
      ...(full.schema.runtimeState && typeof full.schema.runtimeState === 'object'
        ? full.schema.runtimeState
        : {}),
      selectedFieldId: null,
      visibleFieldCount: nextFields.filter((f) => f.visible !== false).length,
    },
  };

  await saveFormDefinition({
    schema,
    form_key: full.definition?.form_key ?? null,
    system_id: params.system_id,
    column_id: params.column_id,
  });

  const verified = await getFormDefinitionFull(params);
  const verifiedAdded = countNewlyPresent(selected, full.fields, verified.fields);
  if (verifiedAdded <= 0) {
    throw new Error('字段未能写入表单定义，请打开表单设计器确认后重试');
  }

  return { fields: verified.fields, addedCount: verifiedAdded };
}

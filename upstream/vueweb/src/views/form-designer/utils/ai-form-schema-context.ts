import type { FormSchema, LayoutMode } from '../types/schema';
import type { AiDslDesignerSchema } from './llm-updated-schema-adapter';

export type WorkspaceField = AiDslDesignerSchema['fieldSchema'][number];

export function mapPersistedFieldToWorkspaceField(
  field: FormSchema['fieldSchema'][number],
): WorkspaceField & { schemaFieldId: string; schemaFieldCode: string } {
  const layoutSpan = field.layoutSpan || field.effectiveSpan || '1/3';
  const code = field.code || field.id;
  return {
    id: field.id,
    key: code,
    field: code,
    type: field.type,
    component: field.type,
    label: field.label,
    title: field.label,
    required: Boolean(field.required),
    visible: field.visible !== false,
    parentId: field.parentId || '',
    layoutSpan,
    placeholder: field.placeholder || '',
    specialSettings: field.specialSettings || {},
    schemaFieldId: field.id,
    schemaFieldCode: code,
    ...(field.subformWidth ? { subformWidth: field.subformWidth } : {}),
  } as WorkspaceField & { schemaFieldId: string; schemaFieldCode: string };
}

export function buildAiDslSchemaFromCanvasSchema(canvasSchema: FormSchema): AiDslDesignerSchema {
  const fieldSchema = (canvasSchema.fieldSchema || []).map(mapPersistedFieldToWorkspaceField);
  const layoutMode = (canvasSchema.formSchema?.layoutMode || 'triple') as LayoutMode;
  return {
    title: canvasSchema.formSchema?.title || '',
    layoutMode,
    fieldSchema,
  };
}

export function mapWorkspaceFieldToLlmField(field: WorkspaceField): Record<string, unknown> {
  const record = field as Record<string, unknown>;
  return {
    id: field.id,
    key: field.key || field.id,
    field: field.field || field.id,
    label: field.label,
    title: field.title || field.label,
    type: field.type,
    component: field.component || field.type,
    required: Boolean(field.required),
    visible: field.visible !== false,
    layoutSpan: field.layoutSpan,
    placeholder: field.placeholder,
    parentId: field.parentId || '',
    specialSettings: field.specialSettings || {},
    schemaFieldId: record.schemaFieldId ?? field.id,
    schemaFieldCode: record.schemaFieldCode ?? field.key ?? field.id,
    ...((field as { subformWidth?: string }).subformWidth
      ? { subformWidth: (field as { subformWidth?: string }).subformWidth }
      : {}),
  };
}

export function mapCanvasFieldToLlmField(
  field: FormSchema['fieldSchema'][number],
): Record<string, unknown> {
  return mapWorkspaceFieldToLlmField(mapPersistedFieldToWorkspaceField(field));
}

/** 构建发给 form_designer chat 的 form_schema（始终以当前画布为准） */
export function buildLlmFormSchemaPayload(canvasSchema: FormSchema): Record<string, unknown> {
  const canvasFields = canvasSchema.fieldSchema || [];
  return {
    title: canvasSchema.formSchema?.title || '',
    description: '',
    version: 1,
    fields: canvasFields.map(mapCanvasFieldToLlmField),
  };
}

export function dslSchemaToAiFields(schema: AiDslDesignerSchema) {
  return schema.fieldSchema.map((field) => ({
    label: field.label,
    type: field.type,
    required: Boolean(field.required),
  }));
}

export function createWorkspaceField(options: {
  label: string;
  type?: string;
  required?: boolean;
}): WorkspaceField {
  const id = `ai_field_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
  const type = options.type || 'input_text';
  const label = options.label.trim() || '新字段';

  return {
    id,
    key: id,
    field: id,
    type,
    component: type,
    label,
    title: label,
    required: Boolean(options.required),
    visible: true,
    parentId: '',
    layoutSpan: '1/3',
    placeholder: `请输入${label}`,
    specialSettings: {},
    schemaFieldId: id,
    schemaFieldCode: id,
  } as WorkspaceField;
}

import axios from 'axios';
import { getFormDefinitionSchema, tryNormalizeFormsScopePair } from '@/service/api/form-designer';
import { extractSystemAppErrorMessage, isSystemAppAuthError } from '@/service/api/system-app';
import type { FieldType, FormSchema, PersistedFieldSchema } from '../types/schema';
import { FIELD_CATALOG, FIELD_TYPE_LABEL_MAP, defaultFormSchema } from '../types/schema';
import {
  buildSchemaFromState,
  getDefaultSpecialSettings,
  inflateFields,
} from '../utils/schema-state';

export interface LoadDesignerSchemaOptions {
  /** 系统应用 id（system_apps.id） */
  systemId?: number;
  /** 栏目 id（system_columns.id） */
  columnId?: number;
  /** 已知 definition_id 时可直接传入 */
  definitionId?: number;
  mongoObjectId?: string;
}

interface LegacyWidget {
  id: string;
  type: string;
  label?: string;
  name?: string;
  required?: boolean;
  placeholder?: string;
  options?: Array<{ label: string; value: string }>;
}

interface LegacySchema {
  widgetList: LegacyWidget[];
  formConfig?: {
    title?: string;
    layoutType?: string;
    labelPosition?: string;
    labelWidth?: number;
  };
}

const legacyTypeMap: Record<string, FieldType> = {
  input: 'input_text',
  textarea: 'textarea',
  number: 'number',
  select: 'select',
  date: 'date_time',
  switch: 'checkbox',
};

function asFormSchema(schema: FormSchema | LegacySchema | unknown): FormSchema {
  if (!schema || typeof schema !== 'object') return structuredClone(defaultFormSchema);
  if ('fieldSchema' in schema && 'formSchema' in schema) {
    const raw = schema as Partial<FormSchema>;
    const fieldSchema = Array.isArray(raw.fieldSchema) ? raw.fieldSchema : [];
    // 白盒/外部造数可能只写 formSchema+fieldSchema，缺 runtimeState；缺省补齐避免设计器读 selectedFieldId 崩
    return structuredClone({
      formSchema: {
        ...defaultFormSchema.formSchema,
        ...(raw.formSchema || {}),
      },
      fieldSchema,
      runtimeState: {
        selectedFieldId: raw.runtimeState?.selectedFieldId ?? null,
        visibleFieldCount:
          typeof raw.runtimeState?.visibleFieldCount === 'number'
            ? raw.runtimeState.visibleFieldCount
            : fieldSchema.filter((item) => item.visible !== false).length,
      },
    } satisfies FormSchema);
  }

  const legacy = schema as LegacySchema;
  const fields: PersistedFieldSchema[] = (legacy.widgetList || []).map((widget, index) => {
    const mappedType = legacyTypeMap[widget.type] || 'input_text';
    const defaultLabel = FIELD_TYPE_LABEL_MAP[mappedType] || FIELD_CATALOG[0]?.label || '字段';
    const specialSettings = getDefaultSpecialSettings(mappedType);

    if (widget.placeholder) specialSettings.placeholder = widget.placeholder;
    if (mappedType === 'select' && widget.options?.length) {
      specialSettings.options = widget.options.map((option) => ({
        label: option.label,
        color: '#3b82f6',
        value: option.value,
      }));
    }

    return {
      id: widget.id || `legacy_${Date.now()}_${index}`,
      parentId: null,
      order: index + 1,
      code: `field_${index + 1}`,
      label: widget.label || defaultLabel,
      type: mappedType,
      typeLabel: FIELD_TYPE_LABEL_MAP[mappedType],
      layoutSpan: FIELD_CATALOG.find((item) => item.type === mappedType)?.span || '1/3',
      effectiveSpan: FIELD_CATALOG.find((item) => item.type === mappedType)?.span || '1/3',
      required: widget.required === true,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings,
      placeholder: String(specialSettings.placeholder ?? ''),
      maxLength: mappedType === 'input_text' ? Number(specialSettings.maxLength ?? 50) : undefined,
    };
  });

  return buildSchemaFromState({
    formSchema: {
      ...defaultFormSchema.formSchema,
      title: legacy.formConfig?.title || defaultFormSchema.formSchema.title,
    },
    fields: inflateFields(fields),
    selectedFieldId: null,
  });
}

function resolveDefinitionQuery(options?: LoadDesignerSchemaOptions) {
  if (options?.definitionId && options.definitionId > 0) {
    return { definition_id: options.definitionId };
  }
  if (options?.mongoObjectId?.trim()) {
    return { mongo_object_id: options.mongoObjectId.trim() };
  }
  const scope = tryNormalizeFormsScopePair(options?.systemId, options?.columnId);
  if (scope) return scope;
  return null;
}

async function fetchSchemaFromServer(
  options?: LoadDesignerSchemaOptions,
): Promise<FormSchema | null> {
  const query = resolveDefinitionQuery(options);
  if (!query) return null;

  try {
    const res = await getFormDefinitionSchema(query);
    return asFormSchema(res.schema);
  } catch (error) {
    const err = error as { response?: { status?: number } };
    if (err?.response?.status === 404 || err?.response?.status === 422) return null;
    if (isSystemAppAuthError(error)) throw error;
    throw new Error(extractSystemAppErrorMessage(error));
  }
}

/** 加载设计器 Schema：服务端接口 → 空白模板 */
export async function loadDesignerSchema(
  formId: string,
  options?: LoadDesignerSchemaOptions,
): Promise<FormSchema> {
  if (!formId && !options?.columnId) return structuredClone(defaultFormSchema);

  const remote = await fetchSchemaFromServer(options);
  if (remote) return remote;

  return structuredClone(defaultFormSchema);
}

export function extractDesignerApiErrorMessage(error: unknown): string {
  if (axios.isAxiosError(error)) {
    const data = error.response?.data as { message?: string; errors?: Record<string, string[]> };
    if (data?.errors) {
      const first = Object.values(data.errors).flat()[0];
      if (first) return first;
    }
    if (data?.message) return data.message;
    if (error.response?.status === 404) return '表单定义不存在，请先保存设计';
  }
  if (error instanceof Error) return error.message;
  return '表单接口请求失败';
}

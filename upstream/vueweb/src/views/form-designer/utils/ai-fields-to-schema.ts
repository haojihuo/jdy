import type { FieldSchemaItem, FormSchemaPayload } from '../types/ai-schema';
import { newFieldId } from '../types/schema';

export interface AiFieldItem {
  label: string;
  type: string;
  required?: boolean;
  options?: Array<{
    label: string;
    value?: string;
  }>;
}

export interface AiFieldsResult {
  fields: AiFieldItem[];
}

const TYPE_LABEL_MAP: Record<string, string> = {
  input_text: '单行文本',
  textarea: '多行文本',
  number: '数字',
  radio: '单选',
  checkbox: '多选',
  select: '下拉框',
};

function normalizeAiFieldType(type: string): FieldSchemaItem['type'] | null {
  const normalized = String(type || '')
    .trim()
    .toLowerCase();
  const aliasMap: Record<string, FieldSchemaItem['type']> = {
    text: 'input_text',
    input: 'input_text',
    string: 'input_text',
    tel: 'input_text',
    phone: 'input_text',
    mobile: 'input_text',
    email: 'input_text',
    int: 'number',
    float: 'number',
    double: 'number',
  };

  const mapped = aliasMap[normalized] || (normalized as FieldSchemaItem['type']);
  if (
    mapped === 'input_text' ||
    mapped === 'textarea' ||
    mapped === 'number' ||
    mapped === 'radio' ||
    mapped === 'checkbox' ||
    mapped === 'select'
  ) {
    return mapped;
  }
  return null;
}

function normalizeOptions(
  options: AiFieldItem['options'],
): Array<{ label: string; value: string }> {
  const safeOptions = Array.isArray(options) ? options : [];
  const cleaned = safeOptions
    .map((item) => {
      const label = String(item?.label || '').trim();
      const value = String(item?.value || label).trim();
      if (!label) return null;
      return { label, value: value || label };
    })
    .filter((item): item is { label: string; value: string } => Boolean(item));

  if (cleaned.length > 0) return cleaned;

  return [
    { label: '选项1', value: '选项1' },
    { label: '选项2', value: '选项2' },
  ];
}

function buildSpecialSettings(
  type: FieldSchemaItem['type'],
  label: string,
  options?: AiFieldItem['options'],
): Record<string, unknown> {
  if (type === 'textarea') {
    return {
      placeholder: `请输入${label}`,
      maxLength: 200,
    };
  }
  if (type === 'input_text') {
    return {
      placeholder: `请输入${label}`,
      maxLength: 50,
      formulaText: '',
      formulaMode: 'auto',
    };
  }
  if (type === 'radio' || type === 'checkbox') {
    return {
      direction: 'vertical',
      enableOptionColor: false,
      options: normalizeOptions(options),
    };
  }
  if (type === 'select') {
    return {
      placeholder: `请选择${label}`,
      sourceMode: 'custom',
      enableOptionColor: true,
      options: normalizeOptions(options),
    };
  }
  return {};
}

function buildFieldItem(field: AiFieldItem, index: number): FieldSchemaItem {
  const order = index + 1;
  const id = newFieldId();
  const type = normalizeAiFieldType(field.type);
  if (!type) {
    throw new Error(`不支持的字段类型: ${String(field.type || '')}`);
  }
  const label = String(field.label || '').trim() || `字段${order}`;
  const specialSettings = buildSpecialSettings(type, label, field.options);

  const item: FieldSchemaItem = {
    id,
    parentId: null,
    order,
    code: `field_${order}`,
    label,
    type,
    typeLabel: TYPE_LABEL_MAP[type] || TYPE_LABEL_MAP.input_text,
    layoutSpan: '1/3',
    effectiveSpan: '1/3',
    required: field.required ?? false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings,
  };

  if (type === 'input_text') {
    item.placeholder = `请输入${label}`;
    item.maxLength = 50;
  }
  if (type === 'textarea') {
    item.placeholder = `请输入${label}`;
    item.maxLength = 200;
  }

  return item;
}

export function buildFormSchemaFromAiFields(aiResult: AiFieldsResult): FormSchemaPayload {
  const fields = Array.isArray(aiResult?.fields) ? aiResult.fields : [];
  const fieldSchema = fields.map((field, index) => buildFieldItem(field, index));
  const title = 'AI 生成表单';

  return {
    formId: `ai_form_${Date.now()}`,
    parentId: '',
    title,
    schema: {
      formSchema: {
        title,
        layoutMode: 'triple',
        hiddenFieldPolicy: 'recompute_on_hidden',
        frontendCache: false,
        buttonConfig: {
          submit: true,
          draft: true,
        },
        externalStyle: 'default',
        frontendEvents: 'default',
      },
      fieldSchema,
      runtimeState: {
        selectedFieldId: null,
        visibleFieldCount: fields.length,
      },
    },
  };
}

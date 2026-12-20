import type { AiFormDsl, AiFormDslField, AiFormDslOption } from './types';

interface DesignerFieldSchema {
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
}

interface DesignerFormSchema {
  title: string;
  layoutMode: AiFormDsl['layout'];
  fieldSchema: DesignerFieldSchema[];
}

const COMPONENT_MAP: Record<string, string> = {
  input: 'input_text',
  input_text: 'input_text',
  textarea: 'textarea',
  number: 'number',
  select: 'select',
  radio: 'radio',
  checkbox: 'checkbox',
  date: 'date_time',
  date_time: 'date_time',
  date_range: 'date_range',
  attachment: 'attachment',
  image: 'image_upload',
  image_upload: 'image_upload',
  member_picker: 'member_picker',
  member_multi: 'member_multi',
  department_picker: 'department_picker',
  department_multi: 'department_multi',
  divider: 'divider',
};

function createId(prefix = 'ai_field'): string {
  return `${prefix}_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
}

const DEFAULT_OPTION_COLORS = ['#ef4444', '#f59e0b', '#22c55e', '#3b82f6', '#8b5cf6', '#64748b'];

const DEFAULT_DSL_OPTIONS: Array<{ label: string; color: string }> = [
  { label: '选项1', color: '#ef4444' },
  { label: '选项2', color: '#f59e0b' },
  { label: '选项3', color: '#22c55e' },
];

function normalizeDslOptions(
  options?: Array<string | AiFormDslOption>,
): Array<{ label: string; color: string }> {
  if (!options?.length) return DEFAULT_DSL_OPTIONS;

  return options.map((item, index) => {
    if (typeof item === 'string') {
      return {
        label: item,
        color: DEFAULT_OPTION_COLORS[index % DEFAULT_OPTION_COLORS.length],
      };
    }

    return {
      label: item.label,
      color: item.color || DEFAULT_OPTION_COLORS[index % DEFAULT_OPTION_COLORS.length],
    };
  });
}

function resolveLayoutSpan(field: AiFormDslField, layout: AiFormDsl['layout']): string {
  if (
    field.component === 'divider' ||
    field.component === 'textarea' ||
    field.component === 'attachment'
  ) {
    return '1/1';
  }
  if (layout === 'single') return '1/1';
  if (layout === 'triple') return '1/3';
  if (layout === 'quad') return '1/4';
  return '1/2';
}

function resolvePlaceholder(field: AiFormDslField): string {
  if (field.placeholder) return field.placeholder;

  const type = COMPONENT_MAP[field.component] || 'input_text';
  if (['select', 'radio', 'checkbox', 'date_time', 'date_range'].includes(type)) {
    return `请选择${field.label}`;
  }
  if (type === 'attachment' || type === 'image_upload') {
    return `请上传${field.label}`;
  }
  return `请输入${field.label}`;
}

function createSpecialSettings(field: AiFormDslField): Record<string, unknown> {
  const type = COMPONENT_MAP[field.component] || 'input_text';

  if (type === 'date_time') {
    return {
      format: 'YYYY-MM-DD',
      valueFormat: 'YYYY-MM-DD',
    };
  }
  if (type === 'date_range') {
    return {
      format: 'YYYY-MM-DD',
      valueFormat: 'YYYY-MM-DD',
      startPlaceholder: '开始日期',
      endPlaceholder: '结束日期',
    };
  }
  if (type === 'divider') {
    return { styleType: 'jd-line-01' };
  }
  if (type === 'select') {
    return {
      placeholder: field.placeholder || `请选择${field.label}`,
      sourceMode: 'custom',
      enableOptionColor: true,
      options: normalizeDslOptions(field.options),
    };
  }
  if (type === 'radio') {
    return {
      direction: 'vertical',
      enableOptionColor: false,
      options: normalizeDslOptions(field.options),
    };
  }
  return {};
}

function createField(
  field: AiFormDslField,
  index: number,
  layout: AiFormDsl['layout'],
): DesignerFieldSchema {
  const type = COMPONENT_MAP[field.component] || 'input_text';
  const id = createId(`ai_${index + 1}`);

  return {
    id,
    key: id,
    field: id,
    type,
    component: type,
    label: field.label,
    title: field.label,
    required: Boolean(field.required),
    visible: true,
    parentId: '',
    layoutSpan: resolveLayoutSpan(field, layout),
    placeholder: resolvePlaceholder(field),
    specialSettings: createSpecialSettings(field),
  };
}

export function dslToSchema(dsl: AiFormDsl): DesignerFormSchema {
  const layout = dsl.layout || 'double';
  return {
    title: dsl.formName,
    layoutMode: layout,
    fieldSchema: dsl.fields.map((field, index) => createField(field, index, layout)),
  };
}

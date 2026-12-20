import type { FieldType } from '../../types/schema';

export type PropertyEditorType =
  | 'text'
  | 'textarea'
  | 'number'
  | 'switch'
  | 'segment'
  | 'formula'
  | 'number-format'
  | 'date-time-special'
  | 'date-range-special'
  | 'choice-special'
  | 'member-special'
  | 'department-special'
  | 'subform-special'
  | 'selectdata-special'
  | 'query-special'
  | 'attachment-special'
  | 'image-special'
  | 'divider-special'
  | 'serial-special'
  | 'tabs-special'
  | 'options'
  | 'tabs'
  | 'multiline-tags';

export interface FieldPropertyItem {
  key: string;
  label: string;
  path: string;
  editor: PropertyEditorType;
  placeholder?: string;
  min?: number;
  max?: number;
  step?: number;
  defaultValue?: unknown;
  options?: Array<{ label: string; value: string }>;
}

export interface FieldPropertyConfig {
  base: FieldPropertyItem[];
  custom: FieldPropertyItem[];
  /** 未指定时交互设置默认展示必填/可见/只读；指定则仅展示列出的 base 交互项（如 query 仅需可见） */
  interactionKeys?: readonly string[];
}

const BASE_PROPERTIES: FieldPropertyItem[] = [
  { key: 'label', label: '字段标题', path: 'label', editor: 'text', placeholder: '请输入字段标题' },
  {
    key: 'description',
    label: '描述信息',
    path: 'description',
    editor: 'textarea',
    placeholder: '请输入字段描述信息',
    defaultValue: '',
  },
  {
    key: 'span',
    label: '布局宽度',
    path: 'span',
    editor: 'segment',
    options: [
      { label: '1/4', value: '1/4' },
      { label: '1/3', value: '1/3' },
      { label: '1/2', value: '1/2' },
      { label: '2/3', value: '2/3' },
      { label: '3/4', value: '3/4' },
      { label: '整行', value: 'full' },
    ],
  },
  { key: 'required', label: '必填', path: 'required', editor: 'switch' },
  { key: 'visible', label: '可见', path: 'visible', editor: 'switch' },
  { key: 'readonly', label: '只读', path: 'readonly', editor: 'switch' },
];

function withBase(custom: FieldPropertyItem[]): FieldPropertyConfig {
  return {
    base: BASE_PROPERTIES,
    custom,
  };
}

/** 支持公式的字段类型；公式统一在「默认值 - 公式编辑」中配置 */
const FORMULA_CAPABLE_TYPES = new Set<string>([
  'input_text',
  'textarea',
  'number',
  'radio',
  'checkbox',
  'date_time',
  'select',
]);

/** 含 radio_group / checkbox_group 别名 */
export function fieldTypeSupportsFormula(type: string): boolean {
  const aliasMap: Record<string, string> = {
    radio_group: 'radio',
    checkbox_group: 'checkbox',
  };
  const normalized = aliasMap[type] ?? type;
  return FORMULA_CAPABLE_TYPES.has(normalized);
}

export const fieldPropertyRegistry: Record<string, FieldPropertyConfig> = {
  input_text: withBase([
    {
      key: 'placeholder',
      label: '占位提示',
      path: 'specialSettings.placeholder',
      editor: 'text',
      placeholder: '请输入占位提示',
    },
    {
      key: 'maxLength',
      label: '最大长度',
      path: 'specialSettings.maxLength',
      editor: 'number',
      min: 1,
      max: 500,
      defaultValue: 50,
    },
  ]),
  textarea: withBase([
    {
      key: 'placeholder',
      label: '占位提示',
      path: 'specialSettings.placeholder',
      editor: 'text',
      placeholder: '请输入占位提示',
    },
    {
      key: 'rows',
      label: '行数',
      path: 'specialSettings.rows',
      editor: 'number',
      min: 2,
      max: 20,
      defaultValue: 4,
    },
  ]),
  number: withBase([
    {
      key: 'numberDisplay',
      label: '格式',
      path: 'specialSettings.numberFormat',
      editor: 'number-format',
      defaultValue: 'number',
    },
    {
      key: 'placeholder',
      label: '占位提示',
      path: 'specialSettings.placeholder',
      editor: 'text',
      placeholder: '请输入数字',
    },
  ]),
  date_time: withBase([
    { key: 'dateTimeSpecial', label: '', path: '', editor: 'date-time-special' },
  ]),
  date_range: withBase([
    { key: 'dateRangeSpecial', label: '', path: '', editor: 'date-range-special' },
  ]),
  select: withBase([{ key: 'choiceSpecial', label: '', path: '', editor: 'choice-special' }]),
  multi_select: withBase([{ key: 'choiceSpecial', label: '', path: '', editor: 'choice-special' }]),
  radio: withBase([{ key: 'choiceSpecial', label: '', path: '', editor: 'choice-special' }]),
  checkbox: withBase([{ key: 'choiceSpecial', label: '', path: '', editor: 'choice-special' }]),
  member_picker: withBase([
    { key: 'memberSpecial', label: '', path: '', editor: 'member-special' },
  ]),
  member_multi: withBase([{ key: 'memberSpecial', label: '', path: '', editor: 'member-special' }]),
  department_picker: withBase([
    { key: 'departmentSpecial', label: '', path: '', editor: 'department-special' },
  ]),
  department_multi: withBase([
    { key: 'departmentSpecial', label: '', path: '', editor: 'department-special' },
  ]),
  subform: withBase([{ key: 'subformSpecial', label: '', path: '', editor: 'subform-special' }]),
  select_data: withBase([
    { key: 'selectDataSpecial', label: '', path: '', editor: 'selectdata-special' },
  ]),
  query: {
    ...withBase([
      {
        key: 'showTitle',
        label: '显示标题',
        path: 'specialSettings.showTitle',
        editor: 'switch',
        defaultValue: true,
      },
      { key: 'querySpecial', label: '', path: '', editor: 'query-special' },
    ]),
    interactionKeys: ['visible'],
  },
  attachment: withBase([
    { key: 'attachmentSpecial', label: '', path: '', editor: 'attachment-special' },
  ]),
  image_upload: withBase([{ key: 'imageSpecial', label: '', path: '', editor: 'image-special' }]),
  rich_text: withBase([
    {
      key: 'minHeight',
      label: '最小高度',
      path: 'specialSettings.minHeight',
      editor: 'number',
      min: 160,
      max: 1200,
      step: 20,
      defaultValue: 240,
    },
  ]),
  divider: {
    ...withBase([{ key: 'dividerSpecial', label: '', path: '', editor: 'divider-special' }]),
    interactionKeys: ['visible'],
  },
  serial_number: withBase([
    { key: 'serialSpecial', label: '', path: '', editor: 'serial-special' },
  ]),
  tabs: withBase([{ key: 'tabsSpecial', label: '', path: '', editor: 'tabs-special' }]),

  // aliases for names used in product docs / API discussions
  radio_group: withBase([]),
  checkbox_group: withBase([]),
  image: withBase([]),
  richtext: withBase([]),
  serial: withBase([]),
};

export function resolveFieldPropertyConfig(type: FieldType | string): FieldPropertyConfig {
  const aliasMap: Record<string, string> = {
    radio_group: 'radio',
    checkbox_group: 'checkbox',
    image: 'image_upload',
    richtext: 'rich_text',
    serial: 'serial_number',
  };
  const normalized = aliasMap[type] || type;
  return fieldPropertyRegistry[normalized] || withBase([]);
}

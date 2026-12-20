export type DesignerMode = 'create' | 'edit';

export type FieldType =
  | 'input_text'
  | 'textarea'
  | 'number'
  | 'date_time'
  | 'date_range'
  | 'radio'
  | 'checkbox'
  | 'select'
  | 'multi_select'
  | 'member_picker'
  | 'member_multi'
  | 'department_picker'
  | 'department_multi'
  | 'subform'
  | 'select_data'
  | 'query'
  | 'attachment'
  | 'image_upload'
  | 'rich_text'
  | 'divider'
  | 'serial_number'
  | 'tabs';

export type FieldSpan = '1/4' | '1/3' | '1/2' | '2/3' | '3/4' | 'full';

export const FIELD_SPAN_OPTIONS: FieldSpan[] = ['1/4', '1/3', '1/2', '2/3', '3/4', 'full'];
export type SubformWidth = 'half' | 'standard' | 'double';
export type LayoutMode = 'single' | 'double' | 'triple' | 'quad';

export interface FormButtonConfig {
  submit: boolean;
  draft: boolean;
}

export interface FormSchemaConfig {
  title: string;
  layoutMode: LayoutMode;
  hiddenFieldPolicy: string;
  frontendCache: boolean;
  buttonConfig: FormButtonConfig;
  externalStyle: string;
  frontendEvents: string;
  /**
   * 已发放到的字段 code 序号，只增不减。
   *
   * 记住这个水位线，删掉字段后新增的字段才不会捡起旧号、接管旧号下的历史数据。
   */
  fieldCodeSeq?: number;
}

export interface FieldSpecialSettings {
  [key: string]: unknown;
}

/** 关联属性（Phase1：仅存配置与设计器提示，不做运行时显隐） */
export interface FieldRelationConfig {
  enabled: boolean;
  /** 关联的单选字段 id */
  sourceFieldId: string;
  /** 运行时取值 key（本阶段与设计器对齐为所选 radio 字段的 id） */
  sourceFieldKey: string;
  /** 所选 radio option 的 value */
  value: string;
}

/** 默认值模式 */
export type FieldDefaultValueMode = 'none' | 'custom' | 'linkage';

export interface FieldSchema {
  id: string;
  /**
   * 数据存储键，落到实例数据里就是它。
   *
   * 保存时沿用已有值、只给新字段发号，改了也不能动——历史数据都按它取值。
   * 新拖入的字段在保存前为空。
   */
  code?: string;
  label: string;
  type: FieldType;
  span: FieldSpan;
  spanCustomized: boolean;
  required: boolean;
  readonly: boolean;
  visible: boolean;
  description: string;
  subformWidth: SubformWidth;
  tabId: string | null;
  specialSettings: FieldSpecialSettings;
  children: FieldSchema[];
  relationConfig?: FieldRelationConfig;
}

export interface PersistedFieldSchema {
  id: string;
  parentId: string | null;
  order: number;
  code: string;
  label: string;
  type: FieldType;
  typeLabel: string;
  layoutSpan: FieldSpan;
  effectiveSpan: FieldSpan;
  /** 用户是否在属性面板手动设置过布局宽度；缺省视为 false（跟随表单布局） */
  layoutSpanCustomized?: boolean;
  required: boolean;
  readonly: boolean;
  visible: boolean;
  description: string;
  subformWidth: SubformWidth;
  tabId: string | null;
  specialSettings: FieldSpecialSettings;
  placeholder?: string;
  maxLength?: number;
  relationConfig?: FieldRelationConfig;
}

export interface RuntimeState {
  selectedFieldId: string | null;
  visibleFieldCount: number;
}

export interface FormSchema {
  formSchema: FormSchemaConfig;
  fieldSchema: PersistedFieldSchema[];
  runtimeState: RuntimeState;
}

export interface DesignerState {
  formSchema: FormSchemaConfig;
  fields: FieldSchema[];
  selectedFieldId: string | null;
}

export interface FieldCatalogItem {
  label: string;
  type: FieldType;
  span: FieldSpan;
}

export const FIELD_CATALOG: FieldCatalogItem[] = [
  { label: '单行文本', type: 'input_text', span: '1/3' },
  { label: '多行文本', type: 'textarea', span: 'full' },
  { label: '数字', type: 'number', span: '1/3' },
  { label: '日期时间', type: 'date_time', span: '1/3' },
  { label: '日期范围', type: 'date_range', span: '1/2' },
  { label: '单选按钮组', type: 'radio', span: '1/3' },
  { label: '复选框组', type: 'checkbox', span: '1/3' },
  { label: '下拉框', type: 'select', span: '1/3' },
  { label: '下拉复选框', type: 'multi_select', span: '1/3' },
  { label: '成员单选', type: 'member_picker', span: '1/3' },
  { label: '成员多选', type: 'member_multi', span: '1/3' },
  { label: '部门单选', type: 'department_picker', span: '1/3' },
  { label: '部门多选', type: 'department_multi', span: '1/3' },
  { label: '子表单', type: 'subform', span: 'full' },
  { label: '选择数据', type: 'select_data', span: '1/3' },
  { label: '查询', type: 'query', span: 'full' },
  { label: '附件', type: 'attachment', span: '1/3' },
  { label: '图片', type: 'image_upload', span: '1/3' },
  { label: '富文本', type: 'rich_text', span: 'full' },
  { label: '分割线', type: 'divider', span: 'full' },
  { label: '流水号', type: 'serial_number', span: '1/3' },
  { label: '多标签页', type: 'tabs', span: 'full' },
];

export const FIELD_TYPE_LABEL_MAP = Object.fromEntries(
  FIELD_CATALOG.map((item) => [item.type, item.label]),
) as Record<FieldType, string>;

export const defaultFormSchema: FormSchema = {
  formSchema: {
    title: '未命名表单',
    layoutMode: 'triple',
    hiddenFieldPolicy: 'recompute_on_hidden',
    frontendCache: false,
    buttonConfig: { submit: true, draft: true },
    externalStyle: 'default',
    frontendEvents: 'default',
  },
  fieldSchema: [],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 0,
  },
};

export function newFieldId(): string {
  return `field_${Date.now()}_${Math.random().toString(16).slice(2, 7)}`;
}

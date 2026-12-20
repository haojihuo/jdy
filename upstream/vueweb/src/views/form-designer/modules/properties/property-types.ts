import type { FieldSchema, FieldSpan, FieldType, FormSchema } from '../../types/schema';

/** 在参照字段所在容器内、其后新建一个字段；返回新字段，容器不存在时返回 null */
export type CreateFieldAfterFn = (
  afterFieldId: string,
  init: { type: FieldType; label: string },
) => FieldSchema | null;

export interface PropertyOption<T = string> {
  label: string;
  value: T;
}

export interface ComponentPropertyPanelProps {
  selectedField: FieldSchema | null;
  isInsideSubform: boolean;
  spanOptions: FieldSpan[];
  allFields: FieldSchema[];
  updateField: (fieldId: string, path: string, value: unknown) => void;
  /** 属性面板内新建字段（选择数据「填充到新字段」），未传时该能力不可用 */
  createFieldAfter?: CreateFieldAfterFn;
  /** Cube 当前系统应用 id，供选择数据组件拉取数据源 */
  designerSystemId?: number;
  /** 当前正在编辑的表单栏目 id，拉取数据源时可排除自身 */
  designerColumnId?: number;
}

export interface FormPropertyPanelProps {
  formSchema: FormSchema['formSchema'];
}

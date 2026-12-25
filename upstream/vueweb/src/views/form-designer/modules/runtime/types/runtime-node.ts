import type { FieldSchema } from '@/views/form-designer/types/schema';

/** 运行态节点类型：普通字段 / 容器 / 无 model 展示组件 */
export type RuntimeNodeType = 'field' | 'tabs' | 'subform' | 'widget';

/** 运行态 widget 子类型 */
export type RuntimeWidgetType = 'query';

/** 运行态容器子类型 */
export type RuntimeContainerType = 'tabs' | 'subform';

/** 运行态渲染节点 */
export interface RuntimeNode {
  type: RuntimeNodeType;
  field: FieldSchema;
  /** widget 节点专用：具体 widget 类型 */
  widgetType?: RuntimeWidgetType;
  /** 容器节点专用：具体容器类型 */
  containerType?: RuntimeContainerType;
}

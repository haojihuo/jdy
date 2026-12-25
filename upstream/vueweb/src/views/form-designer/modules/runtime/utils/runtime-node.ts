import type { FieldSchema } from '@/views/form-designer/types/schema';
import type {
  RuntimeContainerType,
  RuntimeNode,
  RuntimeNodeType,
  RuntimeWidgetType,
} from '../types/runtime-node';

/** 根据字段类型解析运行态节点类型 */
export function resolveRuntimeNodeType(field: FieldSchema): RuntimeNodeType {
  if (field.type === 'tabs') return 'tabs';
  if (field.type === 'subform') return 'subform';
  if (field.type === 'query') return 'widget';
  return 'field';
}

/** 根据字段类型解析 widget 子类型 */
export function resolveRuntimeWidgetType(field: FieldSchema): RuntimeWidgetType | undefined {
  if (field.type === 'query') return 'query';
  return undefined;
}

/** 根据字段类型解析容器子类型 */
export function resolveRuntimeContainerType(field: FieldSchema): RuntimeContainerType | undefined {
  if (field.type === 'tabs') return 'tabs';
  if (field.type === 'subform') return 'subform';
  return undefined;
}

/** 运行态表单项标题；分割线与关闭「显示标题」的查询控件不渲染标题 */
export function resolveRuntimeFieldLabel(field: FieldSchema): string {
  if (field.type === 'divider') return '';
  if (field.type === 'query' && field.specialSettings?.showTitle === false) return '';
  return field.label;
}

/** 运行态表单项是否展示必填星号 */
export function resolveRuntimeFieldRequired(field: FieldSchema, mode: string): boolean {
  if (field.type === 'divider') return false;
  return Boolean(field.required) && mode !== 'view';
}

/** 不接受用户输入的字段：展示类控件与系统自动生成的流水号 */
const NON_INPUT_FIELD_TYPES = new Set<FieldSchema['type']>(['divider', 'query', 'serial_number']);

/**
 * 表单是否存在用户可填写的字段（隐藏、只读与不接受输入的字段除外）。
 * 只读字段不进入提交数据，全部不可填写时提交只会产生空记录，应隐藏提交与草稿按钮。
 */
export function hasRuntimeWritableField(fields: FieldSchema[]): boolean {
  return fields.some((field) => {
    if (field.visible === false || field.readonly || NON_INPUT_FIELD_TYPES.has(field.type)) {
      return false;
    }
    if (field.type === 'tabs' || field.type === 'subform') {
      return hasRuntimeWritableField(field.children ?? []);
    }
    return true;
  });
}

/** 将字段转换为运行态节点 */
export function buildRuntimeNode(field: FieldSchema): RuntimeNode {
  const type = resolveRuntimeNodeType(field);
  const node: RuntimeNode = { type, field };
  if (type === 'widget') {
    node.widgetType = resolveRuntimeWidgetType(field);
  }
  const containerType = resolveRuntimeContainerType(field);
  if (containerType) {
    node.containerType = containerType;
  }
  return node;
}

/** 批量将字段列表转换为运行态节点列表 */
export function buildRuntimeNodes(fields: FieldSchema[]): RuntimeNode[] {
  return fields.map(buildRuntimeNode);
}

/** 读取子表行数据 */
export function readSubformRows(
  model: Record<string, unknown>,
  subformFieldId: string,
): Record<string, unknown>[] {
  const raw = model[subformFieldId];
  if (!Array.isArray(raw)) return [];
  return raw.filter(
    (row): row is Record<string, unknown> =>
      Boolean(row) && typeof row === 'object' && !Array.isArray(row),
  );
}

/** 获取子表可见子字段 */
export function getVisibleSubformChildren(field: FieldSchema): FieldSchema[] {
  return field.children.filter((child) => child.visible !== false);
}

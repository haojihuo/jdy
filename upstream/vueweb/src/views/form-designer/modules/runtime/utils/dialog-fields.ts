import type { ComputedRef } from 'vue';
import { computed } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';

export type RuntimeFieldContainerType = 'root' | 'tabs' | 'subform';

/** Runtime 弹层/选择器共用的字段上下文节点 */
export type RuntimeDialogFieldContext = {
  id: string;
  type: string;
  label: string;
  parentId: string | null;
  containerType: RuntimeFieldContainerType;
  tabId?: string | null;
  children?: RuntimeDialogFieldContext[];
};

export type RuntimeDialogFieldsContext = {
  tree: ComputedRef<RuntimeDialogFieldContext[]>;
  flat: ComputedRef<RuntimeDialogFieldContext[]>;
  find: (schemaFieldId: string) => RuntimeDialogFieldContext | undefined;
};

export type FlattenRuntimeDialogFieldsOptions = {
  /** 是否包含 tabs/subform 容器节点，默认 false（仅值字段叶子） */
  includeContainers?: boolean;
};

const DIALOG_FIELD_SKIP_TYPES = new Set(['divider', 'query']);
const CONTAINER_FIELD_TYPES = new Set(['tabs', 'subform']);

function buildRuntimeDialogFieldsFromList(
  fields: FieldSchema[],
  parentId: string | null,
  containerType: RuntimeFieldContainerType,
): RuntimeDialogFieldContext[] {
  const out: RuntimeDialogFieldContext[] = [];
  for (const field of fields) {
    const ctx = mapFieldSchemaToContext(field, parentId, containerType);
    if (ctx) out.push(ctx);
  }
  return out;
}

function mapFieldSchemaToContext(
  field: FieldSchema,
  parentId: string | null,
  containerType: RuntimeFieldContainerType,
): RuntimeDialogFieldContext | null {
  if (DIALOG_FIELD_SKIP_TYPES.has(field.type)) return null;

  const label = String(field.label || '').trim();

  if (field.type === 'tabs') {
    return {
      id: field.id,
      type: 'tabs',
      label,
      parentId,
      containerType,
      children: buildRuntimeDialogFieldsFromList(field.children ?? [], field.id, 'tabs'),
    };
  }

  if (field.type === 'subform') {
    return {
      id: field.id,
      type: 'subform',
      label,
      parentId,
      containerType,
      children: buildRuntimeDialogFieldsFromList(field.children ?? [], field.id, 'subform'),
    };
  }

  return {
    id: field.id,
    type: field.type,
    label,
    parentId,
    containerType,
    ...(containerType === 'tabs' && field.tabId ? { tabId: field.tabId } : {}),
  };
}

/** 自 FieldSchema 树递归构建 Runtime 字段上下文树 */
export function buildRuntimeDialogFields(fields: FieldSchema[]): RuntimeDialogFieldContext[] {
  return buildRuntimeDialogFieldsFromList(fields, null, 'root');
}

/** 将 Runtime 字段上下文树扁平化，供 picker/filter 索引 */
export function flattenRuntimeDialogFields(
  tree: RuntimeDialogFieldContext[],
  options: FlattenRuntimeDialogFieldsOptions = {},
): RuntimeDialogFieldContext[] {
  const includeContainers = options.includeContainers ?? false;
  const out: RuntimeDialogFieldContext[] = [];

  function walk(nodes: RuntimeDialogFieldContext[]): void {
    for (const node of nodes) {
      const isContainer = CONTAINER_FIELD_TYPES.has(node.type);
      if (includeContainers || !isContainer) {
        const { children: _children, ...rest } = node;
        out.push(rest);
      }
      if (node.children?.length) walk(node.children);
    }
  }

  walk(tree);
  return out;
}

/** 在 Runtime 字段上下文树中按 schemaFieldId（field.id）查找 */
export function findRuntimeDialogField(
  tree: RuntimeDialogFieldContext[],
  schemaFieldId: string,
): RuntimeDialogFieldContext | undefined {
  const id = String(schemaFieldId || '').trim();
  if (!id) return undefined;

  for (const node of tree) {
    if (node.id === id) return node;
    if (node.children?.length) {
      const found = findRuntimeDialogField(node.children, id);
      if (found) return found;
    }
  }
  return undefined;
}

/** 供 FormRuntime provide 与测试 harness 使用 */
export function createRuntimeDialogFieldsContext(
  fieldsSource: ComputedRef<FieldSchema[]>,
): RuntimeDialogFieldsContext {
  const tree = computed(() => buildRuntimeDialogFields(fieldsSource.value));
  const flat = computed(() => flattenRuntimeDialogFields(tree.value));

  return {
    tree,
    flat,
    find: (schemaFieldId: string) => findRuntimeDialogField(tree.value, schemaFieldId),
  };
}

import type { FieldSchema, FieldType } from '../types/schema';
import { flattenFieldsPreorder } from './relation-attribute-utils';

/** 全表单只允许存在一个的字段类型，值为超限时给用户的提示语 */
const SINGLETON_FIELD_TYPES: Partial<Record<FieldType, string>> = {
  serial_number: '每个表单最多只能添加一个流水号',
};

export function isSingletonFieldType(type: FieldType): boolean {
  return Boolean(SINGLETON_FIELD_TYPES[type]);
}

/**
 * 新增单个字段时的限制校验，超限返回提示语，否则返回 null。
 *
 * @param fields 表单根字段列表（内部会遍历子表、标签页等嵌套层）
 * @param type 待新增字段的类型
 * @param ignoreFieldId 字段已经落位到字段树里时传它的 id，按 id 排除自身，避免把自己算成重复；
 *   拖拽会先落位再回调校验，移动过程中同一字段可能被短暂计入两个容器，按 id 排除同样能挡住误判
 */
export function resolveSingletonFieldLimitMessage(
  fields: FieldSchema[],
  type: FieldType,
  ignoreFieldId?: string,
): string | null {
  const message = SINGLETON_FIELD_TYPES[type];
  if (!message) return null;
  const duplicated = flattenFieldsPreorder(fields).some(
    (item) => item.type === type && item.id !== ignoreFieldId,
  );
  return duplicated ? message : null;
}

/** 拖拽落位后取出刚加入的那个字段：Sortable 的 newIndex 偶尔缺失，退化为取末位 */
export function resolveDroppedField(fields: FieldSchema[], newIndex?: number): FieldSchema | null {
  if (!fields.length) return null;
  const index = typeof newIndex === 'number' ? newIndex : fields.length - 1;
  return fields[index] ?? fields[fields.length - 1] ?? null;
}

/**
 * 拖拽落位后的单例校验，超限返回「该撤回哪个字段 + 提示语」，否则返回 null。
 * 拖拽是先落位再回调，故这里的 fields 已包含新字段，按 id 排除自身后再判重。
 */
export function resolveDroppedSingletonRejection(
  fields: FieldSchema[],
  newIndex?: number,
): { fieldId: string; message: string } | null {
  const dropped = resolveDroppedField(fields, newIndex);
  if (!dropped) return null;
  const message = resolveSingletonFieldLimitMessage(fields, dropped.type, dropped.id);
  return message ? { fieldId: dropped.id, message } : null;
}

/**
 * 复制整棵子树前的限制校验，超限返回提示语，否则返回 null。
 * 复制容器（如多标签页）时其内部字段会一起翻倍，故按「复制后总数」判断，
 * 而不是只看被复制的节点本身是什么类型。
 */
export function resolveSingletonFieldCopyLimitMessage(
  fields: FieldSchema[],
  source: FieldSchema,
): string | null {
  const all = flattenFieldsPreorder(fields);
  const subtree = flattenFieldsPreorder([source]);
  const conflictType = subtree
    .map((item) => item.type)
    .find((type) => {
      if (!SINGLETON_FIELD_TYPES[type]) return false;
      const countOf = (list: FieldSchema[]) => list.filter((item) => item.type === type).length;
      return countOf(all) + countOf(subtree) > 1;
    });
  return conflictType ? (SINGLETON_FIELD_TYPES[conflictType] ?? null) : null;
}

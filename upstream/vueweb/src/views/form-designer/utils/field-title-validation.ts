import type { FieldSchema, FieldType } from '../types/schema';

export const FIELD_TITLE_MAX_LENGTH = 50;

/** 不展示标题的布局控件，不参与标题非空与重名校验 */
const TITLE_EXEMPT_TYPES = new Set<FieldType>(['divider', 'tabs']);

export function findOverlongFieldTitle(fields: FieldSchema[]): FieldSchema | undefined {
  for (const field of fields) {
    if (Array.from(field.label || '').length > FIELD_TITLE_MAX_LENGTH) return field;
    const nested = findOverlongFieldTitle(field.children || []);
    if (nested) return nested;
  }
  return undefined;
}

function normalizedTitle(field: FieldSchema): string {
  return String(field.label ?? '').trim();
}

function titleMayBeEmpty(field: FieldSchema): boolean {
  if (TITLE_EXEMPT_TYPES.has(field.type)) return true;
  return field.type === 'query' && field.specialSettings?.showTitle === false;
}

export function findEmptyFieldTitle(
  fields: FieldSchema[],
): { fieldId: string; message: string } | undefined {
  for (const field of fields) {
    if (!titleMayBeEmpty(field) && !normalizedTitle(field)) {
      return { fieldId: field.id, message: '字段标题不能为空，请填写后再保存。' };
    }
    const nested = findEmptyFieldTitle(field.children || []);
    if (nested) return nested;
  }
  return undefined;
}

/**
 * 同层字段标题不允许重复。主表是一层（标签页等布局容器内的字段也算主表），
 * 每个子表内部各算一层；子表与主表、不同子表之间允许同名。
 */
export function findDuplicateFieldTitle(
  fields: FieldSchema[],
): { fieldId: string; message: string } | undefined {
  const seen = new Set<string>();
  const subforms: FieldSchema[] = [];

  const walk = (list: FieldSchema[]): { fieldId: string; message: string } | undefined => {
    for (const field of list) {
      if (!TITLE_EXEMPT_TYPES.has(field.type)) {
        const title = normalizedTitle(field);
        if (title) {
          if (seen.has(title)) {
            return {
              fieldId: field.id,
              message: `字段标题「${title}」与同层其他字段重复，请修改后再保存。`,
            };
          }
          seen.add(title);
        }
      }
      if (field.type === 'subform') {
        subforms.push(field);
      } else if (field.children?.length) {
        const invalid = walk(field.children);
        if (invalid) return invalid;
      }
    }
    return undefined;
  };

  const invalid = walk(fields);
  if (invalid) return invalid;
  for (const subform of subforms) {
    const nested = findDuplicateFieldTitle(subform.children || []);
    if (nested) return nested;
  }
  return undefined;
}

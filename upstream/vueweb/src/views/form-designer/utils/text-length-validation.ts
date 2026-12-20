import type { FieldSchema } from '../types/schema';

/** 与单行文本输入框 maxlength 保持一致，使用 UTF-16 长度。 */
export function getTextMaxLength(field: FieldSchema): number | undefined {
  const raw = Number(field.specialSettings?.maxLength ?? 50);
  return Number.isFinite(raw) && raw > 0 ? Math.floor(raw) : undefined;
}

export function isTextOverMaxLength(field: FieldSchema, value: unknown): boolean {
  if (field.type !== 'input_text' || value === null || value === undefined) return false;
  const max = getTextMaxLength(field);
  return max !== undefined && String(value).length > max;
}

export function findOverlongTextDefault(
  fields: FieldSchema[],
): { fieldId: string; message: string } | undefined {
  for (const field of fields) {
    if (
      field.specialSettings?.defaultMode === 'custom' &&
      isTextOverMaxLength(field, field.specialSettings.defaultValue)
    ) {
      return {
        fieldId: field.id,
        message: `「${field.label || '单行文本'}」默认值不能超过 ${getTextMaxLength(field)} 个字符，请修改后再保存。`,
      };
    }
    const invalid = field.children?.length ? findOverlongTextDefault(field.children) : undefined;
    if (invalid) return invalid;
  }
  return undefined;
}

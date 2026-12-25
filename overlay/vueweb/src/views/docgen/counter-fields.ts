/** 由「自动加减」管着的数：填单时只读、不带默认值，保存时也就不会交上去。后端在表单定义旁边给 counter_fields，没有就原样返回 */

interface AnyField {
  id: string;
  readonly?: boolean;
  required?: boolean;
  description?: string;
  specialSettings?: Record<string, unknown>;
}

const NOTE = '由系统计算';
const DEFAULT_KEYS = ['defaultMode', 'defaultValue', 'defaultFormulaText', 'defaultLinkage'];

export function lockCounterFields<T>(fieldSchema: T[], ids: unknown): T[] {
  if (!Array.isArray(ids) || !ids.length) return fieldSchema;
  const locked = new Set(ids.map(String));
  return fieldSchema.map((raw) => {
    const field = raw as unknown as AnyField;
    if (!locked.has(String(field.id))) return raw;
    const settings = Object.fromEntries(Object.entries(field.specialSettings ?? {}).filter(([key]) => !DEFAULT_KEYS.includes(key)));
    const description = [field.description?.trim(), NOTE].filter(Boolean).join('；');
    return { ...field, readonly: true, required: false, description, specialSettings: { ...settings, placeholder: '—' } } as unknown as T;
  });
}

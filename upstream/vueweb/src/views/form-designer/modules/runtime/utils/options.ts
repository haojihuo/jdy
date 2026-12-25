import type { FieldSchema } from '@/views/form-designer/types/schema';
import { normalizeRadioOption } from '../../../utils/relation-attribute-utils';

export interface RuntimeOption {
  label: string;
  value: string;
}

export const RUNTIME_OPTION_DEFAULT_COLORS = ['#f56c6c', '#e6a23c', '#67c23a'] as const;

/** 从 field.specialSettings.options 读取运行态选项（radio / select / checkbox / multi_select 共用） */
export function getRuntimeOptions(field: FieldSchema): RuntimeOption[] {
  const raw = field.specialSettings?.options;
  if (!Array.isArray(raw) || !raw.length) return [];
  return raw.map((item, index) => normalizeRadioOption(item, index));
}

export function isRuntimeOptionColorEnabled(field: FieldSchema): boolean {
  return Boolean(field.specialSettings?.enableOptionColor);
}

export function resolveRuntimeOptionLabelStyle(
  field: FieldSchema,
  index: number,
): Record<string, string> | undefined {
  if (!isRuntimeOptionColorEnabled(field)) return undefined;

  const raw = field.specialSettings?.options;
  const fromSchema =
    Array.isArray(raw) && raw[index] && typeof raw[index] === 'object'
      ? String((raw[index] as { color?: unknown }).color ?? '').trim()
      : '';

  const color =
    fromSchema || RUNTIME_OPTION_DEFAULT_COLORS[index % RUNTIME_OPTION_DEFAULT_COLORS.length];
  return color ? { color } : undefined;
}

export function resolveRuntimeOptionLabelStyleByValue(
  field: FieldSchema,
  value: unknown,
): Record<string, string> | undefined {
  const options = getRuntimeOptions(field);
  const valueKey = String(value ?? '');
  const index = options.findIndex((option) => option.value === valueKey);
  if (index < 0) return undefined;
  return resolveRuntimeOptionLabelStyle(field, index);
}

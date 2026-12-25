import type { FieldSchema } from '@/views/form-designer/types/schema';

/** 填写态无真实编号时的占位文案（编号由服务端按规则生成） */
export const SERIAL_NUMBER_PENDING_TEXT = '按规则自动生成';

export function resolveSerialNumberDisplayText(modelValue: unknown, _field?: FieldSchema): string {
  if (modelValue !== null && modelValue !== undefined) {
    const text = String(modelValue).trim();
    if (text) return text;
  }
  return SERIAL_NUMBER_PENDING_TEXT;
}

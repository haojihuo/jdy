import type { FieldSchema } from '@/views/form-designer/types/schema';

/**
 * 语音输入（语音转文字）：设计器里给单行文本 / 多行文本开一个开关，填表时字段下方出现「语音输入」。
 * 开关存在字段的 specialSettings.voiceInput（forms-service 原样保存，不需要改后端）。
 */

export const VOICE_INPUT_KEY = 'voiceInput';

/** 能开语音输入的控件：单行文本、多行文本 */
const VOICE_INPUT_TYPES = new Set<string>(['input_text', 'textarea']);

export function fieldSupportsVoiceInput(field: FieldSchema | null | undefined): boolean {
  return Boolean(field) && VOICE_INPUT_TYPES.has(String(field?.type));
}

export function voiceInputEnabled(field: FieldSchema | null | undefined): boolean {
  if (!fieldSupportsVoiceInput(field)) return false;
  return field?.specialSettings?.[VOICE_INPUT_KEY] === true;
}

/** 单行文本只有一行：识别结果里的换行去掉，句末的句号去掉（「张三。」这种不是填表人想要的） */
export function tidyForSingleLine(text: string): string {
  return text
    .replace(/\s*[\r\n]+\s*/g, '')
    .replace(/[。.]$/, '')
    .trim();
}

/** 时长显示成 m:ss */
export function clock(seconds: number): string {
  const s = Math.max(0, Math.floor(seconds));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

/** 分钟数：整数原样，小数留一位（用量是整数分钟，可用量也是；这里只是防御） */
export function minutesText(value: number): string {
  if (!Number.isFinite(value)) return '0';
  return Number.isInteger(value) ? String(value) : value.toFixed(1);
}

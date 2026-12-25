import type { AiToolCheck, AiToolRunResult } from '@/service/api/ai-tools';

/** 识别结果每一项的检查结论怎么用（契约 product/76 第 5 节）。没有结论就返回 null，照旧看把握度 */
export function checkOf(
  result: Pick<AiToolRunResult, 'checks'> | null | undefined,
  key: string,
): AiToolCheck | null {
  return result?.checks?.[key] ?? null;
}

const TEXT = {
  ok: '校验通过',
  unknown: '请核对',
  review: '请核对',
  missing: '没认出，请手填',
} as const;
const TONE = { ok: 'success', unknown: 'info', review: 'warning', missing: 'danger' } as const;

/** 有疑点的把疑点写出来，其余用统一说法 */
export function checkText(c: AiToolCheck): string {
  return c.level === 'review' && c.text ? c.text : TEXT[c.level];
}

export function checkTone(c: AiToolCheck): (typeof TONE)[keyof typeof TONE] {
  return TONE[c.level];
}

/** 先勾上 / 可以直接写：没疑点、认出来了。没有结论的看把握度 */
export function looksRight(c: AiToolCheck | null | undefined, confidence: number): boolean {
  return c ? c.level === 'ok' || c.level === 'unknown' : confidence >= 0.6;
}

/** 「谁认的」给填表的人看的说法，不写模型代号 */
export function engineName(mode: string | null | undefined): string {
  if (mode === 'ocr') return '平台证照识别';
  if (mode === 'hazard') return '平台隐患识别';
  return mode === 'workflow' ? '工作流' : '平台 AI';
}

/** 有没认出来的，就不能叫「都对」：没认出的那几项填表时手工填 */
export const RIGHT_TEXT = '都对';
export const RIGHT_PART_TEXT = '认出来的都对';
export const MISSING_NOTE = '没认出的，填表时手工填';

/** 说过「都对」又说有不对的，原来那次就不算数了 */
export const WRONG_WHY = '您说有不对的，改好再试一次';

/** 列表列上的选项。只用来把库存取值显示成当前标题，不改取值本身。 */
export interface ChoiceOptionLike {
  label?: unknown;
  value?: unknown;
}

interface NormalizedChoiceOption {
  label: string;
  value: string;
}

function normalizeChoiceOption(option: ChoiceOptionLike): NormalizedChoiceOption | undefined {
  const label = String(option.label ?? '').trim();
  const explicit = String(option.value ?? '').trim();
  const value = explicit || label;
  if (!label && !value) return undefined;
  return { label: label || value, value };
}

function normalizeChoiceOptions(options: ChoiceOptionLike[] | undefined): NormalizedChoiceOption[] {
  if (!Array.isArray(options) || !options.length) return [];
  return options
    .map((option) => normalizeChoiceOption(option))
    .filter((option): option is NormalizedChoiceOption => option !== undefined);
}

function storedToken(stored: unknown): string {
  if (stored === null || stored === undefined) return '';
  return String(stored).trim();
}

/** 先按取值匹配，匹配不上再按当前标题。改名后旧数据仍能对上那一项。 */
export function matchChoiceOption(
  options: ChoiceOptionLike[] | undefined,
  stored: unknown,
): NormalizedChoiceOption | undefined {
  const token = storedToken(stored);
  if (!token) return undefined;
  const normalized = normalizeChoiceOptions(options);
  return (
    normalized.find((option) => option.value === token) ??
    normalized.find((option) => option.label === token)
  );
}

/** 展示用当前标题。对不上任何选项时保留原文，避免历史答案被显示成空。 */
export function choiceDisplayLabel(
  options: ChoiceOptionLike[] | undefined,
  stored: unknown,
): string {
  const token = storedToken(stored);
  if (!token) return '';
  return matchChoiceOption(options, token)?.label ?? token;
}

function splitStoredChoiceTokens(text: string): string[] {
  return text
    .split(/[,、]/)
    .map((part) => part.trim())
    .filter((part) => part !== '');
}

/** 单选返回标题；多选（数组或逗号拼接）逐项换成当前标题后再拼回去。 */
export function formatChoiceDisplayText(
  options: ChoiceOptionLike[] | undefined,
  stored: unknown,
): string {
  if (stored === null || stored === undefined) return '';
  if (Array.isArray(stored)) {
    return stored
      .map((item) => choiceDisplayLabel(options, item))
      .filter((item) => item !== '')
      .join(', ');
  }
  const trimmed = storedToken(stored);
  if (!trimmed) return '';
  const whole = matchChoiceOption(options, trimmed);
  if (whole) return whole.label;
  if (trimmed.includes(',') || trimmed.includes('、')) {
    return splitStoredChoiceTokens(trimmed)
      .map((part) => choiceDisplayLabel(options, part))
      .join(', ');
  }
  return trimmed;
}

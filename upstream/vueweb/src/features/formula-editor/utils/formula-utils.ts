import { scanFormulaAtoms, scanFormulaReferences } from './formula-atoms';

export type FormulaTokenSpan = { start: number; end: number; kind: 'field' | 'function_name' };

function escapeHtmlText(str: string): string {
  return str
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function escapeRegExpStr(s: string): string {
  return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

/** Syntax highlight for formula editor mirror layer (HTML string). */
export function buildFormulaHighlightHtml(raw: string, functionNames: string[]): string {
  let html = '';
  let offset = 0;
  for (const token of collectCaretProtectedTokens(raw, functionNames)) {
    const style = token.kind === 'field' ? 'field' : 'fn';
    html += escapeHtmlText(raw.slice(offset, token.start));
    html += `<span class="formula-token formula-token--${style}">${escapeHtmlText(raw.slice(token.start, token.end))}</span>`;
    offset = token.end;
  }
  return html + escapeHtmlText(raw.slice(offset));
}

export function collectFieldRefTokens(text: string): FormulaTokenSpan[] {
  return scanFormulaReferences(text).map(({ start, end }) => ({ start, end, kind: 'field' }));
}

export function collectFunctionNameTokens(
  text: string,
  functionNames: string[],
): FormulaTokenSpan[] {
  const spans: FormulaTokenSpan[] = [];
  const atoms = scanFormulaAtoms(text);
  for (const name of functionNames) {
    const re = new RegExp(`\\b${escapeRegExpStr(name)}(?=\\s*\\()`, 'g');
    let m: RegExpExecArray | null;
    while ((m = re.exec(text)) !== null) {
      const index = m.index;
      const insideAtom = atoms.some(({ start, end }) => index >= start && index < end);
      if (!insideAtom) {
        spans.push({ start: index, end: index + name.length, kind: 'function_name' });
      }
    }
  }
  spans.sort((a, b) => a.start - b.start);
  return spans;
}

export function collectCaretProtectedTokens(
  text: string,
  functionNames: string[],
): FormulaTokenSpan[] {
  return [...collectFieldRefTokens(text), ...collectFunctionNameTokens(text, functionNames)].sort(
    (a, b) => a.start - b.start,
  );
}

/** Index is a character index (0..length-1) inside the string. */
export function findFieldRefTokenAt(text: string, index: number): FormulaTokenSpan | null {
  if (index < 0 || index >= text.length) return null;
  for (const t of collectFieldRefTokens(text)) {
    if (index >= t.start && index < t.end) return t;
  }
  return null;
}

export function findCaretProtectedTokenAt(
  text: string,
  index: number,
  functionNames: string[],
): FormulaTokenSpan | null {
  if (index < 0 || index >= text.length) return null;
  for (const t of collectCaretProtectedTokens(text, functionNames)) {
    if (index >= t.start && index < t.end) return t;
  }
  return null;
}

export function functionInnerCaretPos(text: string, token: FormulaTokenSpan): number {
  if (token.kind !== 'function_name') return token.end;
  if (token.end < text.length && text[token.end] === '(') return token.end + 1;
  return token.end;
}

export function snapCaretOutsideToken(text: string, pos: number, functionNames: string[]): number {
  if (pos <= 0 || pos >= text.length) return pos;
  const token = findCaretProtectedTokenAt(text, pos, functionNames);
  if (!token) return pos;
  // 函数名左边界（与左侧 `}` 等共用一个 index）允许停留，便于在「字段引用」与函数之间输入
  if (token.kind === 'function_name') {
    if (pos === token.start) return pos;
    return functionInnerCaretPos(text, token);
  }
  const toLeft = pos - token.start;
  const toRight = token.end - pos;
  return toLeft <= toRight ? token.start : token.end;
}

export function expandRangeToWholeFieldRefTokens(
  text: string,
  start: number,
  end: number,
): [number, number] {
  let s = start;
  let e = end;
  for (const t of collectFieldRefTokens(text)) {
    if (e > t.start && s < t.end) {
      s = Math.min(s, t.start);
      e = Math.max(e, t.end);
    }
  }
  return [s, e];
}

export function clampFormulaIndex(n: number, len: number): number {
  return Math.max(0, Math.min(n, len));
}

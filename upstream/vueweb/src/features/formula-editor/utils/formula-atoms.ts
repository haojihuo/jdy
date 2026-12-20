type FormulaAtom = {
  kind: 'bracket' | 'brace' | 'string';
  start: number;
  end: number;
  closed: boolean;
  quotedLabel?: string;
};

function hasUnbalancedBrackets(label: string): boolean {
  let depth = 0;
  for (const char of label) {
    if (char === '[') depth += 1;
    if (char === ']') {
      depth -= 1;
      if (depth < 0) return true;
    }
  }
  return depth !== 0;
}

export function formatBracketFormulaRef(label: string): string {
  return `[${hasUnbalancedBrackets(label) ? JSON.stringify(label) : label}]`;
}

function atomKind(open: string): FormulaAtom['kind'] | undefined {
  if (open === '[') return 'bracket';
  if (open === '{') return 'brace';
  if (open === '"' || open === "'") return 'string';
  return undefined;
}

function closeChar(kind: FormulaAtom['kind'], open: string): string {
  if (kind === 'bracket') return ']';
  if (kind === 'brace') return '}';
  return open;
}

function readQuotedBracketLabel(input: {
  text: string;
  index: number;
  quotedRef: RegExp;
}): string | undefined {
  const { text, index, quotedRef } = input;
  quotedRef.lastIndex = index;
  const match = quotedRef.exec(text);
  if (!match || !hasUnbalancedBrackets(match[1] ?? '')) return undefined;
  try {
    const label: string = JSON.parse(match[1] ?? '');
    if (formatBracketFormulaRef(label) !== match[0]) return undefined;
    return label;
  } catch {
    return undefined;
  }
}

function scanPlainAtom(input: {
  text: string;
  start: number;
  kind: FormulaAtom['kind'];
  open: string;
}): FormulaAtom {
  const { text, start, kind, open } = input;
  const close = closeChar(kind, open);
  let depth = 1;
  let end = start + 1;
  while (end < text.length && depth > 0) {
    const ch = text[end];
    const hitsLineBreak = kind !== 'string' && (ch === '\n' || ch === '\r');
    if (hitsLineBreak) break;
    if (kind === 'string' && ch === '\\') {
      end += 1;
    } else if (ch === close) {
      depth -= 1;
    } else if (kind === 'bracket' && ch === '[') {
      depth += 1;
    }
    end += 1;
  }
  return { kind, start, end: Math.min(end, text.length), closed: depth === 0 };
}

/** 引用内的括号属于标题，引号内的括号属于文本。 */
export function scanFormulaAtoms(text: string): FormulaAtom[] {
  const atoms: FormulaAtom[] = [];
  const quotedRef = /\[("(?:[^"\\\r\n]|\\.)*")\]/gy;
  for (let i = 0; i < text.length; i += 1) {
    const open = text[i] ?? '';
    const kind = atomKind(open);
    if (kind === 'bracket' && text[i + 1] === '"') {
      const label = readQuotedBracketLabel({ text, index: i, quotedRef });
      const atom = label
        ? {
            kind,
            start: i,
            end: quotedRef.lastIndex,
            closed: true,
            quotedLabel: label,
          }
        : scanPlainAtom({ text, start: i, kind, open });
      atoms.push(atom);
      i = atom.end - 1;
    } else if (kind) {
      const atom = scanPlainAtom({ text, start: i, kind, open });
      atoms.push(atom);
      i = atom.end - 1;
    }
  }
  return atoms;
}

export function scanFormulaReferences(text: string) {
  return scanFormulaAtoms(text)
    .filter((atom) => atom.kind !== 'string' && atom.closed && atom.end > atom.start + 2)
    .map((atom) => ({
      ...atom,
      label: (atom.quotedLabel ?? text.slice(atom.start + 1, atom.end - 1)).trim(),
    }));
}

export function rewriteFormulaReferences(
  text: string,
  replace: (ref: ReturnType<typeof scanFormulaReferences>[number], raw: string) => string,
): string {
  let result = '';
  let offset = 0;
  for (const ref of scanFormulaReferences(text)) {
    result += text.slice(offset, ref.start) + replace(ref, text.slice(ref.start, ref.end));
    offset = ref.end;
  }
  return result + text.slice(offset);
}

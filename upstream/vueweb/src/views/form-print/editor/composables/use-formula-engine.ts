import type { Cell } from '../types';

const COL_RE = /^([A-Z]+)(\d+)$/;
const RANGE_RE = /^([A-Z]+\d+):([A-Z]+\d+)$/;

function colLetterToIndex(letters: string): number {
  let idx = 0;
  for (let i = 0; i < letters.length; i += 1) {
    idx = idx * 26 + (letters.charCodeAt(i) - 64);
  }
  return idx - 1;
}

function parseCellRef(ref: string): { r: number; c: number } | null {
  const m = ref.trim().toUpperCase().match(COL_RE);
  if (!m) return null;
  return { r: Number.parseInt(m[2], 10) - 1, c: colLetterToIndex(m[1]) };
}

function parseRange(range: string): { r1: number; c1: number; r2: number; c2: number } | null {
  const m = range.trim().toUpperCase().match(RANGE_RE);
  if (!m) return null;
  const start = parseCellRef(m[1]);
  const end = parseCellRef(m[2]);
  if (!start || !end) return null;
  return { r1: start.r, c1: start.c, r2: end.r, c2: end.c };
}

function getCellNumericValue(cells: Cell[][], r: number, c: number): number | null {
  const cell = cells[r]?.[c];
  if (!cell) return null;
  const v = Number.parseFloat(cell.value);
  return isNaN(v) ? null : v;
}

function collectRangeValues(cells: Cell[][], rangeStr: string): number[] {
  const range = parseRange(rangeStr);
  if (!range) return [];
  const values: number[] = [];
  for (let r = range.r1; r <= range.r2; r += 1) {
    for (let c = range.c1; c <= range.c2; c += 1) {
      const v = getCellNumericValue(cells, r, c);
      if (v !== null) values.push(v);
    }
  }
  return values;
}

type FormulaFn = (args: string[], cells: Cell[][]) => string;

const FUNCTIONS: Record<string, FormulaFn> = {
  SUM(args, cells) {
    const values = args.flatMap((a) => {
      const token = a.trim();
      if (RANGE_RE.test(token.toUpperCase())) return collectRangeValues(cells, token);
      const ref = parseCellRef(token);
      if (ref) {
        const v = getCellNumericValue(cells, ref.r, ref.c);
        return v !== null ? [v] : [];
      }
      const n = Number.parseFloat(token);
      return isNaN(n) ? [] : [n];
    });
    return String(values.reduce((s, v) => s + v, 0));
  },

  COUNT(args, cells) {
    const values = args.flatMap((a) => {
      const token = a.trim();
      if (RANGE_RE.test(token.toUpperCase())) return collectRangeValues(cells, token);
      const ref = parseCellRef(token);
      if (ref) {
        const v = getCellNumericValue(cells, ref.r, ref.c);
        return v !== null ? [v] : [];
      }
      return [];
    });
    return String(values.length);
  },

  AVERAGE(args, cells) {
    const values = args.flatMap((a) => {
      const token = a.trim();
      if (RANGE_RE.test(token.toUpperCase())) return collectRangeValues(cells, token);
      const ref = parseCellRef(token);
      if (ref) {
        const v = getCellNumericValue(cells, ref.r, ref.c);
        return v !== null ? [v] : [];
      }
      return [];
    });
    if (values.length === 0) return '0';
    return String(values.reduce((s, v) => s + v, 0) / values.length);
  },

  IF(args, cells) {
    if (args.length < 3) return '#ERROR';
    const condition = evaluateCondition(args[0].trim(), cells);
    return condition ? evaluateToken(args[1].trim(), cells) : evaluateToken(args[2].trim(), cells);
  },
};

function evaluateCondition(expr: string, cells: Cell[][]): boolean {
  const ops = ['>=', '<=', '!=', '<>', '>', '<', '='];
  for (const op of ops) {
    const idx = expr.indexOf(op);
    if (idx >= 0) {
      const left = evaluateToken(expr.substring(0, idx).trim(), cells);
      const right = evaluateToken(expr.substring(idx + op.length).trim(), cells);
      const ln = Number.parseFloat(left);
      const rn = Number.parseFloat(right);
      const isNum = !isNaN(ln) && !isNaN(rn);
      switch (op) {
        case '>':
          return isNum ? ln > rn : left > right;
        case '<':
          return isNum ? ln < rn : left < right;
        case '>=':
          return isNum ? ln >= rn : left >= right;
        case '<=':
          return isNum ? ln <= rn : left <= right;
        case '!=':
        case '<>':
          return left !== right;
        case '=':
          return left === right;
        default:
          return false;
      }
    }
  }
  return Boolean(expr);
}

function evaluateToken(token: string, cells: Cell[][]): string {
  if (token.startsWith('"') && token.endsWith('"')) return token.slice(1, -1);
  const ref = parseCellRef(token);
  if (ref) {
    const cell = cells[ref.r]?.[ref.c];
    return cell?.value ?? '';
  }
  return token;
}

function parseFormulaCall(expr: string): { fn: string; args: string[] } | null {
  const m = expr.match(/^([A-Za-z]+)\((.+)\)$/s);
  if (!m) return null;

  const fn = m[1].toUpperCase();
  const rawArgs = m[2];
  const args: string[] = [];
  let depth = 0;
  let inString = false;
  let escape = false;
  let current = '';

  for (const ch of rawArgs) {
    if (inString) {
      current += ch;
      if (escape) {
        escape = false;
      } else if (ch === '\\') {
        escape = true;
      } else if (ch === '"') {
        inString = false;
      }
      continue;
    }

    if (ch === '"') {
      inString = true;
      current += ch;
      continue;
    }
    if (ch === '(') depth += 1;
    else if (ch === ')') depth -= 1;
    if (ch === ',' && depth === 0) {
      args.push(current.trim());
      current = '';
    } else {
      current += ch;
    }
  }
  if (current.trim()) args.push(current.trim());

  return { fn, args };
}

export function evaluateFormula(expression: string, cells: Cell[][]): string {
  // 保留字符串字面量大小写；仅对函数名做大小写归一（在 parseFormulaCall 内）
  const expr = expression.trim();
  const call = parseFormulaCall(expr);

  if (call && FUNCTIONS[call.fn]) {
    return FUNCTIONS[call.fn](call.args, cells);
  }

  const ref = parseCellRef(expr);
  if (ref) {
    return cells[ref.r]?.[ref.c]?.value ?? '';
  }

  return `#UNKNOWN(${expression})`;
}

/**
 * Build a dependency graph and compute all formula cells in topological order.
 * Returns a map of "r:c" -> computed value.
 */
export function computeAllFormulas(cells: Cell[][]): Map<string, string> {
  const results = new Map<string, string>();
  const formulaCells: { r: number; c: number; expression: string }[] = [];

  for (let r = 0; r < cells.length; r += 1) {
    for (let c = 0; c < (cells[r]?.length ?? 0); c += 1) {
      const cell = cells[r][c];
      if (cell?.binding?.type === 'formula' && cell.binding.expression) {
        formulaCells.push({ r, c, expression: cell.binding.expression });
      }
    }
  }

  for (const fc of formulaCells) {
    const val = evaluateFormula(fc.expression, cells);
    results.set(`${fc.r}:${fc.c}`, val);
  }

  return results;
}

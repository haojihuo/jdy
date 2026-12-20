/**
 * 列设置：排名、累加汇总等需全表扫描的派生列（与 PHP CleanDerivedColumnApplier 对齐）。
 */
import type { CleanFormulaField } from '../types/cleanNode';

function cellVal(row: Record<string, unknown>, key: string): unknown {
  const k = key.trim();
  if (!k) return null;
  if (Object.hasOwn(row, k)) return row[k];
  for (const rk of Object.keys(row)) {
    if (String(rk) === k) return row[rk];
  }
  return null;
}

function compareForRank(a: unknown, b: unknown): number {
  const na = Number(a);
  const nb = Number(b);
  if (Number.isFinite(na) && Number.isFinite(nb)) return na - nb;
  return String(a ?? '').localeCompare(String(b ?? ''), 'zh-CN');
}

function toNumber(v: unknown): number {
  if (typeof v === 'number' && Number.isFinite(v)) return v;
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
}

export function applyDerivedFormulaColumns(
  rows: Array<Record<string, unknown>>,
  formulaFields: CleanFormulaField[],
): void {
  for (const ff of formulaFields) {
    const kind = ff.calc_kind ?? 'formula';
    if (kind === 'formula') continue;
    const src = String(ff.source_field ?? ff.expression ?? '').trim();
    const outCol = ff.name.trim();
    if (!src || !outCol) continue;

    if (kind === 'rank') {
      const indexed = rows.map((r, i) => ({ i, v: cellVal(r, src) }));
      indexed.sort((a, b) => compareForRank(a.v, b.v));
      let rank = 0;
      let pos = 0;
      let prev: unknown = Symbol.for('__none__');
      for (const item of indexed) {
        pos += 1;
        if (item.v !== prev) {
          rank = pos;
          prev = item.v;
        }
        rows[item.i]![outCol] = rank;
      }
      continue;
    }

    if (kind === 'cumulative') {
      let sum = 0;
      for (const r of rows) {
        sum += toNumber(cellVal(r, src));
        r[outCol] = sum;
      }
    }
  }
}

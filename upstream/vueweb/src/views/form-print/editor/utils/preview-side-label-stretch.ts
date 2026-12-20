import type { Cell, MergeRegion } from '../types';
import { keyOf } from '../types';

export type StretchSideLabelBesideSubformOpts = {
  anchorR: number;
  tplSpanRows: number;
  anchorC: number;
  spanCols: number;
  expandedRowCount: number;
};

/**
 * 子表扩行后：把子表左侧、落在模板带内的格子（含同排文字）拉高到扩行全高。
 * 侧栏竖排标签与普通单格都适用。
 */
export function stretchSideLabelMergesBesideSubform(
  merges: MergeRegion[],
  cells: Cell[][],
  opts: StretchSideLabelBesideSubformOpts,
): MergeRegion[] {
  const { anchorR, tplSpanRows, anchorC, expandedRowCount } = opts;
  const tplR2 = anchorR + Math.max(1, tplSpanRows) - 1;
  const newR2 = anchorR + Math.max(1, expandedRowCount) - 1;
  if (newR2 <= tplR2) return merges;

  const applyMarkers = (m: MergeRegion) => {
    const rows = m.r2 - m.r1 + 1;
    const cols = m.c2 - m.c1 + 1;
    const parent = keyOf(m.r1, m.c1);
    for (let r = m.r1; r <= m.r2; r += 1) {
      const row = cells[r];
      if (!row) continue;
      for (let c = m.c1; c <= m.c2; c += 1) {
        const cell = row[c];
        if (!cell) continue;
        if (r === m.r1 && c === m.c1) {
          cell.merge = { rows, cols };
        } else {
          cell.merge = { parent };
          if (c === m.c1) {
            cell.value = '';
            cell.binding = null;
          }
        }
      }
    }
  };

  const shouldStretchLeft = (r1: number, r2: number, c1: number, c2: number): boolean => {
    if (c2 >= anchorC) return false;
    if (r1 < anchorR || r2 > tplR2) return false;
    if (r1 > tplR2) return false;
    return true;
  };

  const out: MergeRegion[] = [];
  const coveredAnchors = new Set<string>();

  for (const m of merges) {
    if (!shouldStretchLeft(m.r1, m.r2, m.c1, m.c2)) {
      out.push(m);
      continue;
    }
    const stretched = { ...m, r2: newR2 };
    applyMarkers(stretched);
    out.push(stretched);
    coveredAnchors.add(keyOf(m.r1, m.c1));
  }

  for (let r = anchorR; r <= tplR2; r += 1) {
    const row = cells[r];
    if (!row) continue;
    for (let c = 0; c < anchorC; c += 1) {
      const cell = row[c];
      if (!cell) continue;
      if (cell.merge && 'parent' in cell.merge) continue;
      if (cell.merge && 'cols' in cell.merge) continue;
      if (!(cell.value || cell.binding)) continue;
      if (coveredAnchors.has(keyOf(r, c))) continue;
      let blocked = false;
      for (let rr = r + 1; rr <= newR2; rr += 1) {
        const below = cells[rr]?.[c];
        if (!below) continue;
        if (below.merge && 'parent' in below.merge) continue;
        if (below.value || below.binding || (below.merge && 'cols' in below.merge)) {
          if (rr <= tplR2) {
            blocked = true;
            break;
          }
        }
      }
      if (blocked) continue;
      const stretched: MergeRegion = { r1: r, c1: c, r2: newR2, c2: c };
      applyMarkers(stretched);
      out.push(stretched);
      coveredAnchors.add(keyOf(r, c));
    }
  }

  return out;
}

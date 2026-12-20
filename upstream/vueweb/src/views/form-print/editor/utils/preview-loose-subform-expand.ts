import type { FormInstanceData } from '@/views/form-print/types/instance';
import type { Cell, MergeRegion, SubformRegionV2 } from '../types';
import { isMergeAnchor, isMergeChild, keyOf, makeCell } from '../types';
import { isCellInSubformRegion } from './loose-subform-region';
import {
  lookupRecordValue,
  lookupSubformRows,
  mirrorSubformValueKeys,
} from './print-instance-lookup';
import type { PreviewHeaderBand } from './preview-expand-types';
import { stretchSideLabelMergesBesideSubform } from './preview-side-label-stretch';

export type LooseSubformExpandCtx = {
  fields: Array<{ id?: string; code?: string; type?: string }>;
  fieldKeyAliases: Map<string, string[]>;
  emptySfText: () => string;
  formatSubformCellValue: (
    fieldCode: string,
    val: unknown,
    fieldLabel?: string,
    fieldType?: string,
  ) => {
    text: string;
    imageUrl?: string;
    imageUrls?: string[];
    isHtml?: boolean;
  };
};

export type LooseSubformExpandResult = {
  cells: Cell[][];
  rowHeights: number[];
  colWidths: number[];
  merges: MergeRegion[];
  headerBands: PreviewHeaderBand[];
};

/** 只有子表容器才按明细行展开。标签页容器 id 不是子表。 */
function isRepeatingSubformId(
  fields: Array<{ id?: string; code?: string; type?: string }>,
  sfId: string,
): boolean {
  const field = fields.find((item) => item.id === sfId || item.code === sfId);
  if (!field) return true;
  return field.type === 'subform';
}

function applyMergeMarkers(cells: Cell[][], m: MergeRegion): void {
  const rows = m.r2 - m.r1 + 1;
  const cols = m.c2 - m.c1 + 1;
  const parent = keyOf(m.r1, m.c1);
  for (let r = m.r1; r <= m.r2; r += 1) {
    const row = cells[r];
    if (!row) continue;
    for (let c = m.c1; c <= m.c2; c += 1) {
      if (!row[c]) row[c] = makeCell();
      const cell = row[c]!;
      if (r === m.r1 && c === m.c1) {
        cell.merge = { rows, cols };
      } else {
        cell.merge = { parent };
        cell.value = '';
        cell.binding = null;
      }
    }
  }
}

/**
 * 散落子表字段：同一子表命中行按连续段整块扩行（仅处理明细表区域外的遗留绑定）
 */
export function expandLooseSubformRows(
  srcCells: Cell[][],
  srcRowHeights: number[],
  srcColWidths: number[],
  srcMerges: MergeRegion[],
  instanceData: FormInstanceData | null | undefined,
  ctx: LooseSubformExpandCtx,
  headerBands: PreviewHeaderBand[] = [],
  subformRegions?: SubformRegionV2[] | null,
): LooseSubformExpandResult {
  const sfValues = mirrorSubformValueKeys(instanceData?.subform_values, ctx.fields);
  const hasSubformRows = Boolean(
    Object.values(sfValues).some((rows) => Array.isArray(rows) && rows.length > 0),
  );
  if (!hasSubformRows || !srcCells.length) {
    return {
      cells: srcCells,
      rowHeights: srcRowHeights,
      colWidths: srcColWidths,
      merges: srcMerges,
      headerBands,
    };
  }

  type Hit = { r: number; c: number; fieldCode: string };
  const bySf = new Map<string, Hit[]>();
  for (let r = 0; r < srcCells.length; r += 1) {
    const row = srcCells[r];
    if (!row) continue;
    for (let c = 0; c < row.length; c += 1) {
      const b = row[c]?.binding;
      if (!b || b.type !== 'field' || !b.subformFieldId) continue;
      if (!isRepeatingSubformId(ctx.fields, b.subformFieldId)) continue;
      if (isCellInSubformRegion(r, c, subformRegions)) continue;
      const list = bySf.get(b.subformFieldId) ?? [];
      list.push({ r, c, fieldCode: b.fieldCode });
      bySf.set(b.subformFieldId, list);
    }
  }
  if (!bySf.size) {
    return {
      cells: srcCells,
      rowHeights: srcRowHeights,
      colWidths: srcColWidths,
      merges: srcMerges,
      headerBands,
    };
  }

  const cells = srcCells.map((row) => (row ? row.map((c) => ({ ...c })) : []));
  const rowHeights = [...srcRowHeights];
  const colWidths = [...srcColWidths];
  let merges = [...srcMerges];
  let nextBands = headerBands.map((b) => ({
    ...b,
    headerRows: [...b.headerRows],
    regionColWidths: b.regionColWidths ? [...b.regionColWidths] : undefined,
  }));
  const totalCols = cells[0]?.length ?? 0;

  type Seg = { sfId: string; minR: number; maxR: number };
  const segments: Seg[] = [];
  for (const [sfId, hits] of bySf) {
    const rows = [...new Set(hits.map((h) => h.r))].sort((a, b) => a - b);
    let start = rows[0]!;
    let prev = rows[0]!;
    for (let i = 1; i < rows.length; i += 1) {
      const cur = rows[i]!;
      if (cur === prev + 1) {
        prev = cur;
        continue;
      }
      segments.push({ sfId, minR: start, maxR: prev });
      start = cur;
      prev = cur;
    }
    segments.push({ sfId, minR: start, maxR: prev });
  }
  segments.sort((a, b) => b.minR - a.minR);

  for (const g of segments) {
    const records = lookupSubformRows(sfValues, g.sfId, undefined, ctx.fields) as Record<
      string,
      unknown
    >[];
    const tplRowCount = g.maxR - g.minR + 1;
    const tplRows = cells.slice(g.minR, g.maxR + 1).map((row) => row.map((c) => ({ ...c })));
    const tplHeights = rowHeights.slice(g.minR, g.maxR + 1);
    // 扩行前：段内合并（相对段首行），用于每条明细复制横向合并
    const tplMerges = merges
      .filter((m) => m.r1 >= g.minR && m.r2 <= g.maxR)
      .map((m) => ({
        r1: m.r1 - g.minR,
        c1: m.c1,
        r2: m.r2 - g.minR,
        c2: m.c2,
      }));

    const expandedRows: Cell[][] = [];
    const expandedHeights: number[] = [];
    const expandedMergesLocal: MergeRegion[] = [];
    const n = Math.max(records.length, 1);

    for (let i = 0; i < n; i += 1) {
      const record = records[i] ?? null;
      const rowBase = expandedRows.length;
      for (let tr = 0; tr < tplRowCount; tr += 1) {
        const srcRow = tplRows[tr] ?? [];
        const fullRow: Cell[] = [];
        for (let c = 0; c < totalCols; c += 1) {
          const tplCell = srcRow[c] ?? makeCell();
          const b = tplCell.binding;
          if (b?.type === 'field' && b.subformFieldId === g.sfId) {
            const val = record
              ? lookupRecordValue(record, b.fieldCode, ctx.fieldKeyAliases).value
              : undefined;
            const formatted = record
              ? ctx.formatSubformCellValue(b.fieldCode, val, b.fieldLabel, b.fieldType)
              : { text: records.length ? '' : ctx.emptySfText() };
            const style = {
              ...tplCell.style,
              align: tplCell.style.align ?? 'center',
              vAlign: tplCell.style.vAlign ?? 'middle',
            };
            // Expanded child values no longer carry a field binding, so the preview cannot infer
            // its normal field-wrap default later. Keep an explicit template choice, otherwise
            // wrap real subform values just like fields in a structured subform region.
            if (record) style.wrap = tplCell.style.wrap ?? true;
            // 保留样板横向合并尺寸；区段由 expandedMergesLocal 写入
            const keepMerge =
              tplCell.merge && isMergeAnchor(tplCell.merge)
                ? { rows: 1, cols: Math.max(1, tplCell.merge.cols || 1) }
                : tplCell.merge && isMergeChild(tplCell.merge)
                  ? { parent: tplCell.merge.parent || '' }
                  : null;
            if (formatted.imageUrls?.length || formatted.imageUrl) {
              fullRow.push({
                value: '',
                style,
                binding: null,
                merge: keepMerge,
                previewMedia: {
                  imageUrl: formatted.imageUrl || formatted.imageUrls?.[0],
                  imageUrls:
                    formatted.imageUrls && formatted.imageUrls.length > 1
                      ? formatted.imageUrls
                      : undefined,
                  layout: b.imageConfig?.layout,
                },
              });
            } else {
              fullRow.push({
                value: formatted.text,
                style,
                binding: null,
                merge: keepMerge,
                ...(formatted.isHtml ? { previewAsHtml: true } : {}),
              });
            }
          } else if (i === 0) {
            fullRow.push({
              ...tplCell,
              binding: tplCell.binding ? ({ ...tplCell.binding } as Cell['binding']) : null,
              merge: tplCell.merge ? ({ ...tplCell.merge } as Cell['merge']) : null,
            });
          } else if (tplCell.merge && isMergeChild(tplCell.merge)) {
            // 续行仍占合并子格，避免右侧空列把正文挤到最左
            fullRow.push({
              value: '',
              style: { ...tplCell.style },
              binding: null,
              merge: { parent: tplCell.merge.parent || '' },
            });
          } else if (tplCell.merge && isMergeAnchor(tplCell.merge)) {
            fullRow.push({
              value: '',
              style: { ...tplCell.style },
              binding: null,
              merge: { rows: 1, cols: Math.max(1, tplCell.merge.cols || 1) },
            });
          } else {
            fullRow.push(makeCell());
          }
        }
        expandedRows.push(fullRow);
        expandedHeights.push(tplHeights[tr] ?? 24);
      }

      // 每条明细复制样板段内合并：单行横向合并逐条复制；跨样板多行的竖向合并只留在首条
      for (const m of tplMerges) {
        if (m.r1 !== m.r2) {
          if (i !== 0) continue;
          expandedMergesLocal.push({
            r1: rowBase + m.r1,
            c1: m.c1,
            r2: rowBase + m.r2,
            c2: m.c2,
          });
        } else {
          expandedMergesLocal.push({
            r1: rowBase + m.r1,
            c1: m.c1,
            r2: rowBase + m.r2,
            c2: m.c2,
          });
        }
      }
    }

    const removeCount = tplRowCount;
    cells.splice(g.minR, removeCount, ...expandedRows);
    rowHeights.splice(g.minR, removeCount, ...expandedHeights);
    const delta = expandedRows.length - removeCount;
    if (delta !== 0 || expandedMergesLocal.length) {
      merges = merges
        .filter((m) => !(m.r1 >= g.minR && m.r2 <= g.maxR))
        .map((m) => {
          if (m.r2 < g.minR) return m;
          if (m.r1 > g.maxR) return { ...m, r1: m.r1 + delta, r2: m.r2 + delta };
          return m;
        });
      nextBands = nextBands.map((b) => {
        if (b.to < g.minR) return b;
        if (b.from > g.maxR) {
          return {
            ...b,
            headerRows: b.headerRows.map((h) => h + delta),
            from: b.from + delta,
            to: b.to + delta,
          };
        }
        return {
          ...b,
          headerRows: b.headerRows.map((h) => (h >= g.minR ? h + (h > g.maxR ? delta : 0) : h)),
          from: b.from >= g.minR ? (b.from > g.maxR ? b.from + delta : b.from) : b.from,
          to: b.to >= g.minR ? b.to + delta : b.to,
        };
      });
      for (const m of expandedMergesLocal) {
        const abs: MergeRegion = {
          r1: g.minR + m.r1,
          c1: m.c1,
          r2: g.minR + m.r2,
          c2: m.c2,
        };
        merges.push(abs);
        applyMergeMarkers(cells, abs);
      }
      const segHits = (bySf.get(g.sfId) ?? []).filter((h) => h.r >= g.minR && h.r <= g.maxR);
      const minHitC =
        segHits.length > 0 ? Math.min(...segHits.map((h) => h.c)) : Number.POSITIVE_INFINITY;
      if (Number.isFinite(minHitC) && minHitC > 0) {
        merges = stretchSideLabelMergesBesideSubform(merges, cells, {
          anchorR: g.minR,
          tplSpanRows: tplRowCount,
          anchorC: minHitC,
          spanCols: 1,
          expandedRowCount: expandedRows.length,
        });
      }
    }
  }

  return { cells, rowHeights, colWidths, merges, headerBands: nextBands };
}

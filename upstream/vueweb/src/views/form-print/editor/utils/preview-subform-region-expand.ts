import type { FormInstanceData } from '@/views/form-print/types/instance';
import type { Cell, FillWidthBand, MergeRegion, SubformRegionV2 } from '../types';
import { isMergeAnchor, isMergeChild, makeCell } from '../types';
import type { PreviewHeaderBand } from './preview-expand-types';
import {
  lookupRecordValue,
  lookupSubformRows,
  mirrorSubformValueKeys,
} from './print-instance-lookup';
import { stretchSideLabelMergesBesideSubform } from './preview-side-label-stretch';
import { splitFillWidthBandAroundImageRows } from './image-fill-slot';

export type SubformRegionExpandCtx = {
  fields: Array<{ id?: string; code?: string; type?: string }>;
  fieldKeyAliases: Map<string, string[]>;
  usingBuiltInDemo: boolean;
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
  demoFallbackValue: (fieldCode: string, fieldLabel?: string) => string;
  shouldFillEmptyPlaceholder: () => boolean;
  isBlankPrintValue: (value: unknown) => boolean;
  fieldSlotPlaceholder: (fieldCode: string, fieldLabel?: string) => string;
  systemFieldValue: (key: string) => string;
};

export type SubformRegionExpandResult = {
  cells: Cell[][];
  rowHeights: number[];
  colWidths: number[];
  merges: MergeRegion[];
  headerBands: PreviewHeaderBand[];
};

/**
 * 手动调宽的行带可能只覆盖被拖动的那一列，右侧仍有内容或跨列合并格。
 * 预览必须补齐该行后续列的原始宽度，否则会把末格截在行带边界并误铺满整页。
 */
export function toSheetFillPreviewBands(
  cells: Cell[][],
  colWidths: number[],
  merges: MergeRegion[],
  bands: FillWidthBand[] | null | undefined,
): PreviewHeaderBand[] {
  return (bands ?? [])
    .flatMap((band) => splitFillWidthBandAroundImageRows(cells, band))
    .map((band) => {
      let lastCol = band.c2;
      // 真正的铺满带只渲染用户选定的跨度；仅局部手调宽度才需要补齐尾部内容。
      if (band.fillPaperWidth !== true) {
        for (let r = band.r1; r <= band.r2; r += 1) {
          const row = cells[r] ?? [];
          for (let c = band.c1; c < row.length; c += 1) {
            const cell = row[c];
            if (
              cell &&
              (cell.value?.trim() || cell.binding || (cell.merge && isMergeAnchor(cell.merge)))
            ) {
              lastCol = Math.max(lastCol, c);
            }
          }
        }
        for (const merge of merges) {
          if (merge.r1 <= band.r2 && merge.r2 >= band.r1 && merge.c2 >= band.c1) {
            lastCol = Math.max(lastCol, merge.c2);
          }
        }
      }
      // 局部调宽行按完整行绘制，避免合并格锚点落在行带左侧时被拆成两格。
      const fillPaperWidth = band.fillPaperWidth ?? lastCol === band.c2;
      const anchorCol = fillPaperWidth ? band.c1 : 0;
      const regionColWidths = Array.from({ length: lastCol - anchorCol + 1 }, (_, i) => {
        const c = anchorCol + i;
        return c < band.c1
          ? (colWidths[c] ?? 80)
          : (band.colWidths[c - band.c1] ?? colWidths[c] ?? 80);
      });
      return {
        headerRows: [],
        from: band.r1,
        to: band.r2,
        // 旧模板中仅覆盖部分内容列的行带来自局部调宽，不应推断为铺满纸宽。
        fillPaperWidth,
        regionColWidths,
        anchorCol,
        spanCols: regionColWidths.length,
      };
    });
}

export function joinSubformRecords(
  region: SubformRegionV2,
  sfValues: Record<string, Record<string, unknown>[]>,
  ctx: SubformRegionExpandCtx,
): Record<string, unknown>[] {
  const primary = region.tables.find((t) => t.isPrimary);
  if (!primary) return [];
  const fieldList = ctx.fields;
  const primaryData = lookupSubformRows(
    sfValues,
    primary.subformFieldId,
    primary.subformFieldCode,
    fieldList,
  );
  if (!primaryData.length) return [];
  if (region.mode === 'single') return primaryData;

  const foreignTables = region.tables.filter((t) => !t.isPrimary);
  if (!foreignTables.length) return primaryData;

  const result: Record<string, unknown>[] = [];
  for (const pRec of primaryData) {
    let combinations: Record<string, unknown>[][] = [[]];
    for (const ft of foreignTables) {
      const fData = lookupSubformRows(sfValues, ft.subformFieldId, ft.subformFieldCode, fieldList);
      let matched: Record<string, unknown>[];
      if (!ft.joinCondition) {
        matched = fData;
      } else {
        const pVal = lookupRecordValue(
          pRec,
          ft.joinCondition.primaryFieldCode,
          ctx.fieldKeyAliases,
        ).value;
        matched = fData.filter(
          (fRec) =>
            lookupRecordValue(fRec, ft.joinCondition!.foreignFieldCode, ctx.fieldKeyAliases)
              .value === pVal,
        );
        if (!matched.length) matched = [{}];
      }
      const next: Record<string, unknown>[][] = [];
      for (const combo of combinations) {
        for (const row of matched) next.push([...combo, row]);
      }
      combinations = next;
    }
    for (const combo of combinations) {
      const merged: Record<string, unknown> = { ...pRec };
      for (const fRec of combo) Object.assign(merged, fRec);
      result.push(merged);
    }
  }
  return result;
}

export function expandSubformRowsV2(
  srcCells: Cell[][],
  srcRowHeights: number[],
  srcColWidths: number[],
  srcMerges: MergeRegion[],
  subformRegions: SubformRegionV2[] | undefined,
  instanceData: FormInstanceData | null | undefined,
  ctx: SubformRegionExpandCtx,
  fillWidthBands?: FillWidthBand[] | null,
): SubformRegionExpandResult {
  // 无子表区域：不扩行。有区域时即使当前单据无明细行也要走扩行（显示空态占位）
  if (!subformRegions?.length) {
    const passthroughFill = toSheetFillPreviewBands(
      srcCells,
      srcColWidths,
      srcMerges,
      fillWidthBands,
    );
    return {
      cells: srcCells,
      rowHeights: srcRowHeights,
      colWidths: srcColWidths,
      merges: srcMerges,
      headerBands: passthroughFill,
    };
  }

  // 兼容：模板绑 code（如 purchase_items），实例只存 field_id
  const sfValues = mirrorSubformValueKeys(instanceData?.subform_values, ctx.fields);
  // 用镜像后的 map 继续后面逻辑（原变量 sf 作废）
  const instanceForJoin: FormInstanceData = {
    ...(instanceData || {}),
    subform_values: sfValues,
  };
  const cells = srcCells.map((row) => (row ? [...row] : []));
  const rowHeights = [...srcRowHeights];
  const colWidths = [...srcColWidths];
  let merges = [...srcMerges];
  let headerBands: PreviewHeaderBand[] = [];
  let sheetFillBands = toSheetFillPreviewBands(srcCells, srcColWidths, srcMerges, fillWidthBands);

  const sorted = [...subformRegions].sort((a, b) => b.anchorRow - a.anchorRow);
  for (const region of sorted) {
    if (!region.cells?.length || !region.tables?.length) continue;

    let records = joinSubformRecords(region, instanceForJoin.subform_values ?? {}, ctx);
    if (region.dataRangeMode === 'limit' && (region.dataRangeLimit ?? 0) > 0) {
      records = records.slice(0, region.dataRangeLimit);
    }

    const anchorR = region.anchorRow;
    const anchorC = region.anchorCol;
    const tplRows = region.cells;
    const tplRowHeights = region.rowHeights ?? [];
    const tplColWidths = region.colWidths ?? [];
    const tplRowCount = tplRows.length;
    const tplColCount = tplRows[0]?.length ?? 0;
    if (tplColCount === 0 || tplRowCount === 0) continue;

    const totalCols = cells[0]?.length ?? 0;

    if (region.displayDirection === 'row') {
      const dataStartRow = region.showHeaders ? 1 : 0;
      const tplDataRow = Math.min(dataStartRow, tplRowCount - 1);
      const chunkSize =
        region.pageBreakMode === 'maxPerPage' && (region.maxPerPage ?? 0) > 0
          ? region.maxPerPage!
          : Math.max(records.length, 1);

      const expandedRows: Cell[][] = [];
      const expandedHeights: number[] = [];
      const localBands: PreviewHeaderBand[] = [];
      /** 扩行后的合并区（相对 expandedRows 行号，稍后 +anchorR） */
      const expandedMergesLocal: MergeRegion[] = [];

      const tplMerges = (region.merges ?? []).filter(
        (m) => m.c1 >= 0 && m.c2 < tplColCount && m.r1 >= 0 && m.r2 < tplRowCount,
      );

      /** 把样板行里的 cell.merge / region.merges 映到扩出行 */
      const addMergesForLocalRow = (localExpandedRow: number, tplRowIndex: number) => {
        const used = new Set<string>();
        for (const m of tplMerges) {
          if (m.r1 !== tplRowIndex) continue;
          const key = `${localExpandedRow}:${m.c1}`;
          if (used.has(key)) continue;
          used.add(key);
          expandedMergesLocal.push({
            r1: localExpandedRow,
            c1: anchorC + m.c1,
            r2: localExpandedRow + (m.r2 - m.r1),
            c2: anchorC + m.c2,
          });
        }
        const tplRow = tplRows[tplRowIndex] ?? [];
        for (let localC = 0; localC < tplColCount; localC += 1) {
          const cell = tplRow[localC];
          if (!cell?.merge || !isMergeAnchor(cell.merge)) continue;
          const key = `${localExpandedRow}:${localC}`;
          if (used.has(key)) continue;
          used.add(key);
          const rows = Math.max(1, cell.merge.rows || 1);
          const cols = Math.max(1, cell.merge.cols || 1);
          expandedMergesLocal.push({
            r1: localExpandedRow,
            c1: anchorC + localC,
            r2: localExpandedRow + rows - 1,
            c2: anchorC + localC + cols - 1,
          });
        }
      };

      const buildBandCell = (
        tplCell: Cell,
        opts: { labelMode?: boolean; record?: Record<string, unknown> | null },
      ): Cell => {
        if (tplCell.merge && isMergeChild(tplCell.merge)) {
          return {
            value: '',
            style: {},
            merge: { parent: tplCell.merge.parent || '' },
            binding: null,
          };
        }
        const keepMerge =
          tplCell.merge && isMergeAnchor(tplCell.merge)
            ? { rows: tplCell.merge.rows, cols: tplCell.merge.cols }
            : null;

        if (opts.labelMode) {
          const label =
            tplCell.value ||
            (tplCell.binding?.type === 'field' ? tplCell.binding.fieldLabel || '' : '');
          return {
            value: label,
            style: {
              ...tplCell.style,
              bold: tplCell.style.bold ?? true,
              border: tplCell.style.border ?? { top: true, right: true, bottom: true, left: true },
            },
            merge: keepMerge,
            binding: null,
          };
        }

        if (tplCell.binding?.type === 'field') {
          let val: unknown;
          if (opts.record) {
            const hit = lookupRecordValue(
              opts.record,
              tplCell.binding.fieldCode,
              ctx.fieldKeyAliases,
            );
            val = hit.found
              ? hit.value
              : ctx.usingBuiltInDemo
                ? ctx.demoFallbackValue(tplCell.binding.fieldCode, tplCell.binding.fieldLabel)
                : undefined;
            if (ctx.shouldFillEmptyPlaceholder() && ctx.isBlankPrintValue(val)) {
              val = ctx.fieldSlotPlaceholder(tplCell.binding.fieldCode, tplCell.binding.fieldLabel);
            }
          }
          const formatted = ctx.formatSubformCellValue(
            tplCell.binding.fieldCode,
            val,
            tplCell.binding.fieldLabel,
            tplCell.binding.fieldType,
          );
          const style: Cell['style'] = {
            ...tplCell.style,
            // 扩行必须带上样板对齐；缺省时与编辑器占位观感一致用居中
            align: tplCell.style.align ?? 'center',
            vAlign: tplCell.style.vAlign ?? 'middle',
          };
          if (formatted.imageUrls?.length || formatted.imageUrl) {
            // 图片字段：烘焙 previewMedia，避免清掉 binding 后预览丢图
            if (opts.record) {
              // 有真实/演示数据时图片不必强制 wrap
            } else {
              style.wrap = tplCell.style.wrap;
            }
            return {
              value: '',
              style,
              merge: keepMerge,
              binding: null,
              previewMedia: {
                imageUrl: formatted.imageUrl || formatted.imageUrls?.[0],
                imageUrls:
                  formatted.imageUrls && formatted.imageUrls.length > 1
                    ? formatted.imageUrls
                    : undefined,
                layout: tplCell.binding.imageConfig?.layout,
              },
            };
          }
          if (opts.record) style.wrap = tplCell.style.wrap ?? true;
          return {
            value: formatted.text,
            style,
            binding: null,
            merge: keepMerge,
            ...(formatted.isHtml ? { previewAsHtml: true } : {}),
          };
        }
        if (tplCell.binding?.type === 'system') {
          return {
            ...tplCell,
            value: ctx.systemFieldValue(tplCell.binding.systemKey),
            binding: null,
            merge: keepMerge,
            style: { ...tplCell.style },
          };
        }
        if (tplCell.binding?.type === 'qrcode') {
          const b = tplCell.binding;
          const studio =
            b.qrMode === 'entry' || b.qrMode === 'config' || (b.qrMode as string) === 'studio';
          if (studio) {
            return { ...tplCell, merge: keepMerge, style: { ...tplCell.style } };
          }
          let qrText = '';
          if (b.qrMode === 'field' && b.fieldCode) {
            const raw = opts.record
              ? lookupRecordValue(opts.record, b.fieldCode, ctx.fieldKeyAliases).value
              : undefined;
            qrText =
              raw !== null && raw !== undefined && raw !== ''
                ? String(raw)
                : `{{${b.fieldLabel || b.fieldCode}}}`;
          }
          return {
            ...tplCell,
            value: '',
            binding: { type: 'qrcode', qrMode: 'field', label: qrText, size: b.size },
            merge: keepMerge,
            style: { ...tplCell.style },
          };
        }
        return { ...tplCell, merge: keepMerge, style: { ...tplCell.style } };
      };

      const pushBandRow = (
        tplRowIndex: number,
        height: number,
        opts: {
          labelMode?: boolean;
          record?: Record<string, unknown> | null;
          placeholder?: string;
        },
      ) => {
        const localRow = expandedRows.length;
        const fullRow: Cell[] = [];
        // 扩行前原样板行：保留子表带外侧的主表格子（同一行不因扩行被清空）
        const srcSheetRow = cells[anchorR + Math.min(tplRowIndex, region.spanRows - 1)] ?? [];
        for (let c = 0; c < totalCols; c += 1) {
          if (c < anchorC || c >= anchorC + tplColCount) {
            const orig = srcSheetRow[c];
            if (orig) {
              // 扩行时左侧侧栏文字只留在首行，其余行清空（合并会在扩行后整体拉高）
              const dropSideLabelDup =
                localRow > 0 &&
                c < anchorC &&
                (orig.style?.writingMode === 'vertical-rl' ||
                  Boolean(orig.merge && isMergeChild(orig.merge)));
              fullRow.push({
                value: dropSideLabelDup ? '' : orig.value,
                style: { ...orig.style },
                merge: orig.merge ? ({ ...orig.merge } as Cell['merge']) : null,
                binding: orig.binding ? ({ ...orig.binding } as Cell['binding']) : null,
              });
            } else {
              fullRow.push(makeCell());
            }
            continue;
          }
          const tplCell = tplRows[tplRowIndex]?.[c - anchorC];
          if (!tplCell) {
            fullRow.push(makeCell());
            continue;
          }
          if (opts.placeholder) {
            if (tplCell.merge && isMergeChild(tplCell.merge)) {
              fullRow.push({
                value: '',
                style: {},
                merge: { parent: tplCell.merge.parent || '' },
                binding: null,
              });
            } else {
              fullRow.push({
                value: opts.placeholder,
                style: {
                  color: '#999',
                  align: 'center',
                  border: { top: true, right: true, bottom: true, left: true },
                },
                merge:
                  tplCell.merge && isMergeAnchor(tplCell.merge)
                    ? { rows: tplCell.merge.rows, cols: tplCell.merge.cols }
                    : null,
                binding: null,
              });
            }
            continue;
          }
          fullRow.push(buildBandCell(tplCell, opts));
        }
        expandedRows.push(fullRow);
        expandedHeights.push(height);
        addMergesForLocalRow(localRow, tplRowIndex);
        return localRow;
      };

      const pushHeader = (): number => {
        if (!(region.showHeaders && tplRowCount > 0)) return -1;
        return pushBandRow(0, tplRowHeights[0] ?? 24, { labelMode: true });
      };

      const finishLocalBand = (headerLocal: number, fromLocal: number, toLocal: number) => {
        if (toLocal < fromLocal) return;
        const hasOwnWidths =
          Array.isArray(region.colWidths) && region.colWidths.length === tplColCount;
        if (
          !hasOwnWidths &&
          !region.fillPaperWidth &&
          (headerLocal < 0 || region.repeatHeaderOnNewPage === false)
        ) {
          return;
        }
        const band: PreviewHeaderBand = {
          headerRows:
            headerLocal >= 0 && region.repeatHeaderOnNewPage !== false ? [headerLocal] : [],
          from: fromLocal,
          to: toLocal,
        };
        // 只要建了子表带，就挂上独立列宽：预览才能把这些行排除出共用表，避免拖垮主表
        band.anchorCol = anchorC;
        const widths = hasOwnWidths
          ? [...region.colWidths]
          : Array.from(
              { length: tplColCount },
              (_, i) => colWidths[anchorC + i] ?? tplColWidths[i] ?? 80,
            );
        let span = tplColCount;
        while (span > 1 && (widths[span - 1] ?? 0) <= 0) span -= 1;
        band.spanCols = span;
        band.regionColWidths = widths.slice(0, span);
        band.fillPaperWidth = Boolean(region.fillPaperWidth);
        localBands.push(band);
      };

      if (!records.length) {
        const startLocal = expandedRows.length;
        const h = pushHeader();
        pushBandRow(tplDataRow, tplRowHeights[tplDataRow] ?? 24, {
          placeholder: ctx.emptySfText(),
        });
        finishLocalBand(h, startLocal, expandedRows.length - 1);
      } else {
        for (let start = 0; start < records.length; start += chunkSize) {
          const chunk = records.slice(start, start + chunkSize);
          const startLocal = expandedRows.length;
          const h = pushHeader();
          for (const record of chunk) {
            pushBandRow(tplDataRow, tplRowHeights[tplDataRow] ?? 24, { record });
          }
          finishLocalBand(h, startLocal, expandedRows.length - 1);
        }
      }

      // 先平移已记录的下方表头带，再 splice
      const rowDelta = expandedRows.length - region.spanRows;
      if (rowDelta) {
        headerBands = headerBands.map((b) => {
          if (b.from < anchorR + region.spanRows) return b;
          return {
            ...b,
            headerRows: b.headerRows.map((h) => h + rowDelta),
            from: b.from + rowDelta,
            to: b.to + rowDelta,
          };
        });
        sheetFillBands = sheetFillBands
          .map((b) => {
            if (b.to < anchorR) return b;
            if (b.from >= anchorR + region.spanRows) {
              return { ...b, from: b.from + rowDelta, to: b.to + rowDelta };
            }
            // 与被扩行的子表样板行重叠：丢掉（这些行会被子表扩行替换）
            if (b.from >= anchorR && b.to < anchorR + region.spanRows) return null;
            // 跨段：收缩到扩行区外
            if (b.from < anchorR && b.to >= anchorR) {
              return { ...b, to: Math.min(b.to, anchorR - 1) };
            }
            if (b.from < anchorR + region.spanRows && b.to >= anchorR + region.spanRows) {
              return { ...b, from: anchorR + region.spanRows + rowDelta, to: b.to + rowDelta };
            }
            return b;
          })
          .filter((b): b is PreviewHeaderBand => b != null && b.to >= b.from);
      }
      cells.splice(anchorR, region.spanRows, ...expandedRows);
      rowHeights.splice(anchorR, region.spanRows, ...expandedHeights);
      merges = merges
        .filter(
          (m) =>
            !(
              m.r1 >= anchorR &&
              m.r2 < anchorR + region.spanRows &&
              m.c1 >= anchorC &&
              m.c2 < anchorC + region.spanCols
            ),
        )
        .map((m) =>
          m.r1 >= anchorR + region.spanRows
            ? { ...m, r1: m.r1 + rowDelta, r2: m.r2 + rowDelta }
            : m,
        );
      // 子表左侧侧栏合并：模板高度 → 扩行后全高（如「安全措施」）
      if (rowDelta !== 0) {
        merges = stretchSideLabelMergesBesideSubform(merges, cells, {
          anchorR,
          tplSpanRows: region.spanRows,
          anchorC,
          spanCols: region.spanCols,
          expandedRowCount: expandedRows.length,
        });
      }
      for (const m of expandedMergesLocal) {
        merges.push({
          r1: anchorR + m.r1,
          c1: m.c1,
          r2: anchorR + m.r2,
          c2: m.c2,
        });
      }
      // 同步 cell.merge，避免仅 merges 数组有区段而格子标记仍指向样板行
      for (const m of expandedMergesLocal) {
        const abs = {
          r1: anchorR + m.r1,
          c1: m.c1,
          r2: anchorR + m.r2,
          c2: m.c2,
        };
        const rows = abs.r2 - abs.r1 + 1;
        const cols = abs.c2 - abs.c1 + 1;
        const parent = `${abs.r1}:${abs.c1}`;
        for (let r = abs.r1; r <= abs.r2; r += 1) {
          const row = cells[r];
          if (!row) continue;
          for (let c = abs.c1; c <= abs.c2; c += 1) {
            if (!row[c]) row[c] = makeCell();
            const cell = row[c]!;
            if (r === abs.r1 && c === abs.c1) {
              cell.merge = { rows, cols };
            } else {
              cell.merge = { parent };
              cell.value = '';
              cell.binding = null;
            }
          }
        }
      }
      for (const b of localBands) {
        headerBands.push({
          headerRows: b.headerRows.map((h) => anchorR + h),
          from: anchorR + b.from,
          to: anchorR + b.to,
          fillPaperWidth: b.fillPaperWidth,
          regionColWidths: b.regionColWidths,
          anchorCol: b.anchorCol,
          spanCols: b.spanCols,
        });
      }
    } else {
      const dataStartCol = region.showHeaders ? 1 : 0;
      const tplDataCol = Math.min(dataStartCol, tplColCount - 1);
      let useRecords = records;
      if (region.pageBreakMode === 'maxPerPage' && (region.maxPerPage ?? 0) > 0) {
        useRecords = records.slice(0, region.maxPerPage);
      }
      const recordCount = useRecords.length;
      const effectiveRecordCount = Math.max(recordCount, 1);
      const totalNewCols = effectiveRecordCount + (region.showHeaders ? 1 : 0);
      const colDelta = totalNewCols - region.spanCols;

      const expandedColWidths: number[] = [];
      if (region.showHeaders) {
        expandedColWidths.push(colWidths[anchorC] ?? tplColWidths[0] ?? 108);
      }
      for (let recIdx = 0; recIdx < effectiveRecordCount; recIdx += 1) {
        expandedColWidths.push(colWidths[anchorC + tplDataCol] ?? tplColWidths[tplDataCol] ?? 108);
      }
      colWidths.splice(anchorC, region.spanCols, ...expandedColWidths);

      for (let r = 0; r < cells.length; r += 1) {
        if (r >= anchorR && r < anchorR + tplRowCount) {
          const tplRi = r - anchorR;
          const newCols: Cell[] = [];

          if (region.showHeaders) {
            const tplCell = tplRows[tplRi]?.[0];
            const label =
              tplCell?.value ||
              (tplCell?.binding?.type === 'field' ? tplCell.binding.fieldLabel || '' : '');
            newCols.push({
              value: label,
              style: {
                ...(tplCell?.style ?? {}),
                bold: tplCell?.style?.bold ?? true,
                border: tplCell?.style?.border ?? {
                  top: true,
                  right: true,
                  bottom: true,
                  left: true,
                },
              },
              merge: null,
              binding: null,
            });
          }

          if (recordCount === 0) {
            const isHeaderRow = region.showHeaders && tplRi === 0;
            newCols.push({
              value: ctx.emptySfText(),
              style: {
                color: '#999',
                align: 'center',
                border: { top: true, right: true, bottom: true, left: true },
                ...(isHeaderRow ? { bold: true } : {}),
              },
              merge: null,
              binding: null,
            });
          } else {
            for (let recIdx = 0; recIdx < recordCount; recIdx += 1) {
              const record = useRecords[recIdx];
              const tplCell = tplRows[tplRi]?.[tplDataCol];
              if (!tplCell) {
                newCols.push(makeCell());
                continue;
              }
              if (tplCell.binding?.type === 'field') {
                const val = record ? record[tplCell.binding.fieldCode] : undefined;
                const formatted = ctx.formatSubformCellValue(
                  tplCell.binding.fieldCode,
                  val,
                  tplCell.binding.fieldLabel,
                  tplCell.binding.fieldType,
                );
                const style = {
                  ...tplCell.style,
                  align: tplCell.style.align ?? 'center',
                  vAlign: tplCell.style.vAlign ?? 'middle',
                };
                if (formatted.imageUrls?.length || formatted.imageUrl) {
                  newCols.push({
                    value: '',
                    style,
                    merge: null,
                    binding: null,
                    previewMedia: {
                      imageUrl: formatted.imageUrl || formatted.imageUrls?.[0],
                      imageUrls:
                        formatted.imageUrls && formatted.imageUrls.length > 1
                          ? formatted.imageUrls
                          : undefined,
                      layout: tplCell.binding.imageConfig?.layout,
                    },
                  });
                } else {
                  newCols.push({
                    value: formatted.text,
                    style,
                    binding: null,
                    merge: null,
                    ...(formatted.isHtml ? { previewAsHtml: true } : {}),
                  });
                }
              } else if (tplCell.binding?.type === 'qrcode') {
                const b = tplCell.binding;
                const studio =
                  b.qrMode === 'entry' ||
                  b.qrMode === 'config' ||
                  (b.qrMode as string) === 'studio';
                if (studio) {
                  newCols.push({ ...tplCell, merge: null, style: { ...tplCell.style } });
                } else {
                  let qrText = '';
                  if (b.qrMode === 'field' && b.fieldCode) {
                    const raw = record ? record[b.fieldCode] : undefined;
                    qrText =
                      raw !== null && raw !== undefined && raw !== ''
                        ? String(raw)
                        : `{{${b.fieldLabel || b.fieldCode}}}`;
                  }
                  newCols.push({
                    ...tplCell,
                    value: '',
                    binding: { type: 'qrcode', qrMode: 'field', label: qrText, size: b.size },
                    merge: null,
                    style: { ...tplCell.style },
                  });
                }
              } else {
                newCols.push({ ...tplCell, merge: null, style: { ...tplCell.style } });
              }
            }
          }

          cells[r].splice(anchorC, region.spanCols, ...newCols);
        } else if (colDelta > 0) {
          const fillers = Array.from({ length: colDelta }, () => makeCell());
          cells[r].splice(anchorC + region.spanCols, 0, ...fillers);
        } else if (colDelta < 0) {
          cells[r].splice(anchorC + totalNewCols, -colDelta);
        }
      }

      merges = merges
        .filter(
          (m) =>
            !(
              m.c1 >= anchorC &&
              m.c2 < anchorC + region.spanCols &&
              m.r1 >= anchorR &&
              m.r2 < anchorR + tplRowCount
            ),
        )
        .map((m) =>
          m.c1 >= anchorC + region.spanCols
            ? { ...m, c1: m.c1 + colDelta, c2: m.c2 + colDelta }
            : m,
        );
    }
  }
  return {
    cells,
    rowHeights,
    colWidths,
    merges,
    headerBands: [...headerBands, ...sheetFillBands],
  };
}

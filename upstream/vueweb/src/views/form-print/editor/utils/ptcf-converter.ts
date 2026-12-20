/**
 * PTCF (Print Template Compact Format) → TemplateData 转换器
 *
 * 将紧凑的模板描述 JSON 转换为系统可用的完整 TemplateData。
 * 设计目标：AI 只需输出 30-50 行 PTCF，转换器自动补全 200+ 行完整结构。
 */

import type {
  Cell,
  CellBinding,
  CellStyle,
  FieldBinding,
  MergeRegion,
  PaperMargins,
  PaperSettings,
  PrintOptions,
  SubformJoinCondition,
  SubformRegionV2,
  SubformTableConfig,
  SystemBinding,
  TemplateData,
} from '../types';
import { SHEET_DEFAULTS, makeCell, makeDefaultPaper, makeDefaultPrintOptions } from '../types';

// ---------------------------------------------------------------------------
// PTCF Input Types
// ---------------------------------------------------------------------------

export interface PtcfCellDef {
  text?: string;
  field?: string; // "fieldCode:fieldLabel"
  system?: string; // systemKey
  formula?: string; // formula expression
  merge?: number | [number, number]; // cols or [cols, rows]
  style?: string; // named style reference
  bold?: boolean;
  italic?: boolean;
  underline?: boolean;
  fontSize?: number;
  fontFamily?: string;
  align?: 'left' | 'center' | 'right';
  vAlign?: 'top' | 'middle' | 'bottom';
  fill?: string;
  color?: string;
  wrap?: boolean;
  fieldType?: string;
  imageConfig?: {
    maxWidthPercent?: number;
    maxHeightPx?: number;
    objectFit?: 'contain' | 'cover' | 'fill';
    objectPosition?: string;
    layout?: 'row' | 'column' | 'thumb';
  };
}

export interface PtcfSubformFieldDef {
  code: string;
  label: string;
  align?: 'left' | 'center' | 'right';
  fieldType?: string;
}

export interface PtcfSubformJoin {
  subformFieldId: string;
  subformFieldCode: string;
  subformLabel: string;
  isPrimary: boolean;
  joinCondition?: { primaryFieldCode: string; foreignFieldCode: string };
}

export interface PtcfSubformDef {
  fieldId: string;
  fieldCode: string;
  label: string;
  anchorRow: number;
  headers: Array<string | { text: string }>;
  fields: Array<string | PtcfSubformFieldDef>;
  dataRows?: number;
  headerStyle?: string;
  tables?: PtcfSubformJoin[];
  mergePattern?: Array<{ col: number; span: number }>;
}

export interface PtcfRowDef {
  h?: number;
  cells?: PtcfCellDef[];
  pairs?: Array<[string, string] | [string, string, Record<string, unknown>]>;
}

export interface PtcfInput {
  $format?: string;
  meta?: { name?: string; systemId?: number; columnId?: number };
  paper?: string;
  margins?: [number, number, number, number];
  colWidths: number[];
  styles?: Record<string, Partial<PtcfCellDef>>;
  body: PtcfRowDef[];
  subforms?: PtcfSubformDef[];
  footer?: PtcfRowDef[];
  repeatRows?: number[];
  printOptions?: Partial<PrintOptions>;
}

export interface ConvertResult {
  data: TemplateData;
  errors: string[];
  warnings: string[];
}

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

// Collapsed border: only right+bottom on inner cells to avoid 2px double lines
// between adjacent absolutely-positioned cells. Edge borders (top on row 0,
// left on col 0) are added in a post-processing pass (collapseBorders).
const BORDER_RB: CellStyle['border'] = { top: false, right: true, bottom: true, left: false };

const DEFAULT_LABEL_STYLE: Partial<CellStyle> = {
  bold: true,
  align: 'right',
  vAlign: 'middle',
  border: BORDER_RB,
};

const DEFAULT_VALUE_STYLE: Partial<CellStyle> = {
  align: 'left',
  vAlign: 'middle',
  border: BORDER_RB,
};

const DEFAULT_HEADER_STYLE: Partial<CellStyle> = {
  bold: true,
  align: 'center',
  vAlign: 'middle',
  border: BORDER_RB,
};

const SYSTEM_KEYS = new Set([
  'created_by',
  'created_at',
  'updated_at',
  'serial_number',
  'print_date',
  'page_number',
  'total_pages',
]);

// ---------------------------------------------------------------------------
// Main Entry
// ---------------------------------------------------------------------------

export function convertPtcf(ptcf: PtcfInput): ConvertResult {
  const errors: string[] = [];
  const warnings: string[] = [];
  const totalCols = ptcf.colWidths.length;

  if (totalCols <= 0) {
    errors.push('colWidths 不能为空');
    return { data: buildEmptyTemplate(), errors, warnings };
  }

  ptcf.body = (ptcf.body ?? []).map(normalizeRow);
  if (ptcf.footer) ptcf.footer = ptcf.footer.map(normalizeRow);
  if (ptcf.subforms) ptcf.subforms = ptcf.subforms.map(normalizeSubform);

  const paper = parsePaper(ptcf.paper, ptcf.margins);
  const printOptions = { ...makeDefaultPrintOptions(), ...(ptcf.printOptions ?? {}) };
  const namedStyles = ptcf.styles ?? {};

  const allRows: { cells: Cell[]; height: number; sourceLabel: string }[] = [];
  const merges: MergeRegion[] = [];

  const processRow = (rowDef: PtcfRowDef, section: string, idx: number) => {
    const h = rowDef.h ?? 28;
    const label = `${section}[${idx}]`;
    let rowCells: Cell[];

    if (rowDef.pairs) {
      rowCells = expandPairs(rowDef.pairs, totalCols, namedStyles, label, errors);
    } else if (rowDef.cells) {
      rowCells = expandCells(rowDef.cells, totalCols, namedStyles, label, errors);
    } else {
      rowCells = fillEmptyRow(totalCols);
    }

    const rowIdx = allRows.length;
    collectMerges(rowCells, rowIdx, totalCols, merges, label, errors);
    padRow(rowCells, totalCols);
    allRows.push({ cells: rowCells, height: h, sourceLabel: label });
  };

  for (let i = 0; i < ptcf.body.length; i += 1) {
    processRow(ptcf.body[i], 'body', i);
  }

  const subformRegions: SubformRegionV2[] = [];
  if (ptcf.subforms?.length) {
    // anchorRow 相对「插入前的 body」；升序处理并用累计偏移换算到当前 allRows。
    // 仅降序 splice 不够：后插的较小锚点会把先插的高锚点占位整体下移，必须同步改 region.anchorRow，
    // 同时把 body 阶段收集的 merges 行坐标一并下移。
    const bodyRowCount = allRows.length;
    const indexed = ptcf.subforms.map((sf, si) => ({ sf, si }));
    indexed.sort((a, b) => a.sf.anchorRow - b.sf.anchorRow || a.si - b.si);

    let insertOffset = 0;
    for (const { sf, si } of indexed) {
      const originalAnchor = sf.anchorRow;
      if (originalAnchor < 0 || originalAnchor > bodyRowCount) {
        errors.push(
          `subforms[${si}]: anchorRow=${originalAnchor} 超出 body 范围 (0-${bodyRowCount})`,
        );
        continue;
      }

      const anchor = originalAnchor + insertOffset;
      const dataRows = sf.dataRows ?? 5;
      const spanRows = 1 + dataRows;
      const placeholderRows = buildSubformPlaceholders(spanRows, totalCols);

      allRows.splice(anchor, 0, ...placeholderRows);

      for (const m of merges) {
        if (m.r1 >= anchor) m.r1 += spanRows;
        if (m.r2 >= anchor) m.r2 += spanRows;
      }

      const region = buildSubformRegion(sf, totalCols, namedStyles, si, errors);
      if (region) {
        region.anchorRow = anchor;
        subformRegions.push(region);
      }
      insertOffset += spanRows;
    }
  }

  if (ptcf.footer?.length) {
    for (let i = 0; i < ptcf.footer.length; i += 1) {
      processRow(ptcf.footer[i], 'footer', i);
    }
  }

  const cells: Cell[][] = [];
  const rowHeights: number[] = [];
  for (const row of allRows) {
    cells.push(row.cells);
    rowHeights.push(row.height);
  }

  collapseBorders(cells, allRows.length, totalCols);
  padGrid(cells, rowHeights, ptcf.colWidths);

  const repeatRows = ptcf.repeatRows ?? [];

  const data: TemplateData = {
    cells,
    rowHeights,
    colWidths: [
      ...ptcf.colWidths,
      ...Array(Math.max(0, SHEET_DEFAULTS.cols - ptcf.colWidths.length)).fill(
        SHEET_DEFAULTS.defaultColWidth,
      ),
    ],
    merges,
    printOptions,
    paper,
    repeatRows,
    pageHeader: null as unknown as undefined,
    pageFooter: null as unknown as undefined,
    subformRegions: subformRegions.length > 0 ? subformRegions : undefined,
  };

  validate(data, totalCols, errors, warnings);

  return { data, errors, warnings };
}

// ---------------------------------------------------------------------------
// Coze Output Normalization
// ---------------------------------------------------------------------------

/**
 * Coze outputs body/footer rows as raw arrays:
 *   pairs:  [["标签","field_1:xxx"], ["标签2","field_2:xxx"]]
 *   cells:  [{"text":"标题","merge":4}]
 * Our converter expects { h, cells } or { h, pairs } objects.
 */
function normalizeRow(row: unknown): PtcfRowDef {
  if (row && typeof row === 'object' && !Array.isArray(row)) {
    const obj = row as Record<string, unknown>;
    if (obj.height !== undefined && obj.h === undefined) {
      obj.h = obj.height;
      delete obj.height;
    }
    return obj as unknown as PtcfRowDef;
  }

  if (!Array.isArray(row)) return { cells: [] };

  if (row.length === 0) return { cells: [] };

  const first = row[0];
  if (Array.isArray(first) && first.length >= 2 && typeof first[0] === 'string') {
    return { pairs: row as Array<[string, string]> };
  }

  if (first && typeof first === 'object' && !Array.isArray(first)) {
    return { cells: row as PtcfCellDef[] };
  }

  return { cells: [] };
}

function normalizeSubform(sf: PtcfSubformDef): PtcfSubformDef {
  if (!Array.isArray(sf.headers)) {
    sf.headers = [];
  } else {
    sf.headers = sf.headers.map((h) => {
      if (typeof h === 'string') return h;
      if (h && typeof h === 'object' && 'text' in h) return (h as { text: string }).text;
      return String(h);
    });
  }

  if (!Array.isArray(sf.fields)) {
    sf.fields = [];
  } else {
    sf.fields = sf.fields.map((f) => {
      if (typeof f === 'string') return f;
      if (f && typeof f === 'object') {
        if ('code' in f && 'label' in f) return f as PtcfSubformFieldDef;
        if ('text' in f && 'type' in f && (f as Record<string, unknown>).type === 'serial') {
          return {
            code: '__serial__',
            label: (f as Record<string, string>).text ?? '序号',
          } as PtcfSubformFieldDef;
        }
        if ('field' in f) {
          const spec = (f as Record<string, string>).field;
          const idx = spec.indexOf(':');
          if (idx > 0)
            return {
              code: spec.substring(0, idx),
              label: spec.substring(idx + 1),
              align: (f as Record<string, string>).align as 'left' | 'center' | 'right' | undefined,
              fieldType: (f as Record<string, string>).fieldType,
            } as PtcfSubformFieldDef;
        }
      }
      return f;
    });
  }

  return sf;
}

// ---------------------------------------------------------------------------
// Paper Parsing
// ---------------------------------------------------------------------------

function parsePaper(paperStr?: string, margins?: [number, number, number, number]): PaperSettings {
  const base = makeDefaultPaper();
  if (paperStr) {
    const parts = paperStr.trim().toLowerCase().split(/\s+/);
    if (parts[0] === 'a3') base.type = 'A3';
    if (parts[1] === 'landscape') base.orientation = 'landscape';
  }
  if (margins && margins.length === 4) {
    base.margins = { top: margins[0], bottom: margins[1], left: margins[2], right: margins[3] };
  }
  return base;
}

// ---------------------------------------------------------------------------
// Pairs Expansion
// ---------------------------------------------------------------------------

function expandPairs(
  pairs: Array<[string, string] | [string, string, Record<string, unknown>]>,
  totalCols: number,
  namedStyles: Record<string, Partial<PtcfCellDef>>,
  label: string,
  errors: string[],
): Cell[] {
  const cells: Cell[] = [];
  const colsPerPair = Math.floor(totalCols / pairs.length);
  const remainder = totalCols - colsPerPair * pairs.length;

  for (let pi = 0; pi < pairs.length; pi += 1) {
    const [labelText, fieldSpec, extraOpts] = pairs[pi];
    const isLast = pi === pairs.length - 1;
    const valueCols = isLast ? colsPerPair - 1 + remainder : colsPerPair - 1;

    const labelCell: Cell = {
      value: labelText,
      style: { ...DEFAULT_LABEL_STYLE },
      merge: null,
      binding: null,
    };
    cells.push(labelCell);

    const binding = parseFieldSpec(fieldSpec, label, errors);
    if (extraOpts) {
      if (binding && binding.type === 'field' && extraOpts.fieldType) {
        (binding as FieldBinding).fieldType = extraOpts.fieldType as string;
      }
    }

    const valueStyle: CellStyle = { ...DEFAULT_VALUE_STYLE };
    if (extraOpts) {
      // Resolve named style references (e.g. {"style": "number"} or {"style": "total number"})
      if (typeof extraOpts.style === 'string') {
        const styleNames = (extraOpts.style as string).split(/\s+/).filter(Boolean);
        for (const sn of styleNames) {
          const ns = namedStyles[sn];
          if (ns) {
            if (ns.bold) valueStyle.bold = true;
            if (ns.italic) valueStyle.italic = true;
            if (ns.underline) valueStyle.underline = true;
            if (ns.fontSize) valueStyle.fontSize = ns.fontSize;
            if (ns.fontFamily) valueStyle.fontFamily = ns.fontFamily;
            if (ns.align) valueStyle.align = ns.align;
            if (ns.vAlign) valueStyle.vAlign = ns.vAlign;
            if (ns.fill) valueStyle.fill = ns.fill;
            if (ns.color) valueStyle.color = ns.color;
          }
        }
      }
      if (extraOpts.bold) valueStyle.bold = true;
      if (extraOpts.align) valueStyle.align = extraOpts.align as CellStyle['align'];
      if (extraOpts.fill) valueStyle.fill = extraOpts.fill as string;
      if (extraOpts.fontSize) valueStyle.fontSize = extraOpts.fontSize as number;
      if (extraOpts.fontFamily) valueStyle.fontFamily = extraOpts.fontFamily as string;
      if (extraOpts.color) valueStyle.color = extraOpts.color as string;
    }

    const valueCell: Cell = {
      value: binding ? `{{${getBindingLabel(binding)}}}` : fieldSpec,
      style: valueStyle,
      merge: valueCols > 1 ? { rows: 1, cols: valueCols } : null,
      binding,
    };
    cells.push(valueCell);

    if (valueCols > 1) {
      for (let ec = 0; ec < valueCols - 1; ec += 1) {
        cells.push(makeCell());
      }
    }
  }

  return cells;
}

// ---------------------------------------------------------------------------
// Cell Merge Auto-Fix
// ---------------------------------------------------------------------------

/**
 * AI often outputs cells whose total span (1 per unmerged cell + merge per merged cell)
 * doesn't equal totalCols. This function detects label-value pair patterns and
 * redistributes merge values evenly.
 */
function fixCellMerges(cellDefs: PtcfCellDef[], totalCols: number): PtcfCellDef[] {
  const isLabelValuePairs =
    cellDefs.length >= 4 &&
    cellDefs.length % 2 === 0 &&
    cellDefs.every((d, i) =>
      i % 2 === 0 ? Boolean(d.text) && !d.field : Boolean(d.field || d.system),
    );

  if (isLabelValuePairs) {
    const pairCount = cellDefs.length / 2;
    const colsPerPair = Math.floor(totalCols / pairCount);
    const remainder = totalCols - colsPerPair * pairCount;

    const valueSpans = cellDefs.filter((_, i) => i % 2 === 1).map((d) => getMergeCols(d.merge));
    const maxSpan = Math.max(...valueSpans);
    const minSpan = Math.min(...valueSpans);
    const isUnbalanced = maxSpan > minSpan * 2;

    if (isUnbalanced || valueSpans.reduce((a, b) => a + b, 0) + pairCount !== totalCols) {
      return cellDefs.map((def, i) => {
        if (i % 2 === 0) return { ...def, merge: undefined };
        const pairIdx = Math.floor(i / 2);
        const isLast = pairIdx === pairCount - 1;
        const valueCols = isLast ? colsPerPair - 1 + remainder : colsPerPair - 1;
        return valueCols > 1 ? { ...def, merge: valueCols } : { ...def, merge: undefined };
      });
    }

    return cellDefs;
  }

  let totalSpan = 0;
  for (const def of cellDefs) {
    totalSpan += getMergeCols(def.merge);
  }

  if (totalSpan > totalCols) {
    const fixed = [...cellDefs];
    let span = 0;
    for (let i = 0; i < fixed.length; i += 1) {
      const mc = getMergeCols(fixed[i].merge);
      if (span + mc > totalCols) {
        const clamp = totalCols - span;
        fixed[i] = { ...fixed[i], merge: clamp > 1 ? clamp : undefined };
        span += clamp > 1 ? clamp : 1;
      } else {
        span += mc;
      }
    }
    return fixed;
  }

  return cellDefs;
}

// ---------------------------------------------------------------------------
// Cells Expansion
// ---------------------------------------------------------------------------

function expandCells(
  cellDefs: PtcfCellDef[],
  totalCols: number,
  namedStyles: Record<string, Partial<PtcfCellDef>>,
  label: string,
  errors: string[],
): Cell[] {
  const defs = fixCellMerges(cellDefs, totalCols);
  const cells: Cell[] = [];

  for (let ci = 0; ci < defs.length; ci += 1) {
    let def = defs[ci];

    if (def.style) {
      const styleNames = def.style.split(/\s+/).filter(Boolean);
      let merged: Partial<PtcfCellDef> = {};
      for (const sn of styleNames) {
        if (namedStyles[sn]) merged = { ...merged, ...namedStyles[sn] };
      }
      if (Object.keys(merged).length > 0) {
        def = { ...merged, ...def };
      }
    }

    const style = buildCellStyle(def as Partial<PtcfCellDef> & Record<string, unknown>);
    const binding = resolveCellBinding(def, label, errors);
    let value = '';

    if (def.text !== undefined) {
      value = def.text;
    } else if (binding) {
      value = `{{${getBindingLabel(binding)}}}`;
    }

    const mergeCols = getMergeCols(def.merge);
    const mergeRows = getMergeRows(def.merge);

    const cell: Cell = {
      value,
      style,
      merge: mergeCols > 1 || mergeRows > 1 ? { rows: mergeRows, cols: mergeCols } : null,
      binding,
    };
    cells.push(cell);

    if (mergeCols > 1) {
      for (let ec = 0; ec < mergeCols - 1; ec += 1) {
        cells.push(makeCell());
      }
    }
  }

  return cells;
}

// ---------------------------------------------------------------------------
// Subform Building
// ---------------------------------------------------------------------------

function buildSubformRegion(
  sf: PtcfSubformDef,
  totalCols: number,
  namedStyles: Record<string, Partial<PtcfCellDef>>,
  index: number,
  errors: string[],
): SubformRegionV2 | null {
  const headers = Array.isArray(sf.headers) ? sf.headers : [];
  const fields = Array.isArray(sf.fields) ? sf.fields : [];
  if (!headers.length && !fields.length) {
    errors.push(`subforms[${index}]: 缺少 headers/fields，无法构建子表区域`);
    return null;
  }

  const dataRows = sf.dataRows ?? 5;
  const headerCount = headers.length;

  if (headerCount !== totalCols && !sf.mergePattern) {
    if (fields.length === totalCols) {
      if (headerCount !== totalCols) {
        errors.push(`subforms[${index}]: headers(${headerCount}) 与列数(${totalCols})不一致`);
      }
    } else {
      errors.push(
        `subforms[${index}]: fields(${fields.length})和headers(${headerCount})与总列数(${totalCols})不匹配`,
      );
    }
  }

  const hStyle =
    sf.headerStyle && namedStyles[sf.headerStyle]
      ? buildCellStyle(namedStyles[sf.headerStyle])
      : { ...DEFAULT_HEADER_STYLE };

  const headerCells: Cell[] = [];
  for (let i = 0; i < totalCols; i += 1) {
    const raw = i < headers.length ? headers[i] : '';
    const hText =
      typeof raw === 'string'
        ? raw
        : raw && typeof raw === 'object' && 'text' in raw
          ? (raw as { text: string }).text
          : '';
    headerCells.push({ value: hText, style: { ...hStyle }, merge: null, binding: null });
  }

  const dataCells: Cell[] = [];
  for (let i = 0; i < totalCols; i += 1) {
    const fieldDef = i < fields.length ? fields[i] : null;
    if (!fieldDef) {
      dataCells.push({ value: '', style: { ...DEFAULT_VALUE_STYLE }, merge: null, binding: null });
      continue;
    }

    const parsed = parseSubformField(fieldDef);
    const binding: FieldBinding = {
      type: 'field',
      fieldCode: parsed.code,
      fieldLabel: parsed.label,
    };
    if (parsed.fieldType) binding.fieldType = parsed.fieldType;

    const cellStyle: CellStyle = { ...DEFAULT_VALUE_STYLE };
    if (parsed.align) cellStyle.align = parsed.align;

    dataCells.push({
      value: '',
      style: cellStyle,
      merge: null,
      binding,
    });
  }

  if (sf.mergePattern) {
    for (const mp of sf.mergePattern) {
      if (mp.col < headerCells.length) {
        headerCells[mp.col].merge = { rows: 1, cols: mp.span };
      }
      if (mp.col < dataCells.length) {
        dataCells[mp.col].merge = { rows: 1, cols: mp.span };
      }
    }
  }

  const sfCells: Cell[][] = [headerCells, dataCells];
  const sfRowHeights = [28, 24];
  const sfColWidths = Array(totalCols).fill(Math.floor(560 / totalCols));

  const sfMerges: MergeRegion[] = [];
  if (sf.mergePattern) {
    for (const mp of sf.mergePattern) {
      sfMerges.push({ r1: 0, c1: mp.col, r2: 0, c2: mp.col + mp.span - 1 });
      sfMerges.push({ r1: 1, c1: mp.col, r2: 1, c2: mp.col + mp.span - 1 });
    }
  }

  let tables: SubformTableConfig[];
  if (sf.tables && sf.tables.length > 0) {
    tables = sf.tables.map((t) => {
      const cfg: SubformTableConfig = {
        subformFieldId: t.subformFieldId,
        subformFieldCode: t.subformFieldCode,
        subformLabel: t.subformLabel,
        isPrimary: t.isPrimary,
      };
      if (t.joinCondition) {
        cfg.joinCondition = t.joinCondition;
      }
      return cfg;
    });
  } else {
    tables = [
      {
        subformFieldId: sf.fieldId,
        subformFieldCode: sf.fieldCode,
        subformLabel: sf.label,
        isPrimary: true,
      },
    ];
  }

  const mode = sf.tables?.some((t) => !t.isPrimary) ? ('multi' as const) : ('single' as const);

  return {
    id: `sfr_${index}_${Date.now().toString(36)}`,
    mode,
    displayDirection: 'row',
    showHeaders: true,
    tables,
    cells: sfCells,
    rowHeights: sfRowHeights,
    colWidths: sfColWidths,
    merges: sfMerges,
    anchorRow: sf.anchorRow,
    anchorCol: 0,
    spanRows: 1 + dataRows,
    spanCols: totalCols,
  };
}

function buildSubformPlaceholders(
  spanRows: number,
  totalCols: number,
): Array<{ cells: Cell[]; height: number; sourceLabel: string }> {
  const rows: Array<{ cells: Cell[]; height: number; sourceLabel: string }> = [];
  for (let i = 0; i < spanRows; i += 1) {
    rows.push({
      cells: fillEmptyRow(totalCols),
      height: 24,
      sourceLabel: `subform-placeholder[${i}]`,
    });
  }
  return rows;
}

// ---------------------------------------------------------------------------
// Merge Collection
// ---------------------------------------------------------------------------

function collectMerges(
  rowCells: Cell[],
  rowIdx: number,
  totalCols: number,
  merges: MergeRegion[],
  label: string,
  errors: string[],
): void {
  let col = 0;
  for (const cell of rowCells) {
    if (cell.merge && 'cols' in cell.merge) {
      const mc = Number(cell.merge.cols);
      const mr = Number(cell.merge.rows);
      if (!Number.isFinite(mc) || !Number.isFinite(mr) || mc < 1 || mr < 1) {
        errors.push(
          `${label}: 列${col}处 merge 无效 (cols=${cell.merge.cols}, rows=${cell.merge.rows})`,
        );
      } else if (mc > 1 || mr > 1) {
        const c2 = col + mc - 1;
        const r2 = rowIdx + mr - 1;
        if (c2 >= totalCols) {
          errors.push(`${label}: 列${col}处 merge=${mc} 超出总列数${totalCols}`);
        }
        if (!Number.isFinite(r2) || r2 < rowIdx) {
          errors.push(`${label}: 列${col}处 merge 行跨度无效`);
        } else {
          merges.push({
            r1: rowIdx,
            c1: col,
            r2,
            c2: Math.min(c2, totalCols - 1),
          });
        }
      }
    }
    col += 1;
  }
}

// ---------------------------------------------------------------------------
// Style Building
// ---------------------------------------------------------------------------

function buildCellStyle(def: Partial<PtcfCellDef> & Record<string, unknown>): CellStyle {
  const style: CellStyle = { vAlign: 'middle', border: { ...BORDER_RB } };
  if (def.bold) style.bold = true;
  if (def.italic) style.italic = true;
  if (def.underline) style.underline = true;
  if (def.fontSize) style.fontSize = def.fontSize as number;
  if (def.fontFamily) style.fontFamily = def.fontFamily as string;
  if (def.align) style.align = def.align as CellStyle['align'];
  if (def.vAlign) style.vAlign = def.vAlign as CellStyle['vAlign'];
  if (def.fill) style.fill = def.fill as string;
  if (def.backgroundColor) style.fill = def.backgroundColor as string;
  if (def.color) style.color = def.color as string;
  if (def.fontColor) style.color = def.fontColor as string;
  if (def.wrap) style.wrap = true;
  return style;
}

// ---------------------------------------------------------------------------
// Binding Parsing
// ---------------------------------------------------------------------------

function parseFieldSpec(spec: string, label: string, errors: string[]): CellBinding | null {
  if (!spec) return null;

  if (spec.startsWith('sys:') || spec.startsWith('system:')) {
    const key = spec.replace(/^(sys|system):/, '').trim();
    if (!SYSTEM_KEYS.has(key)) {
      errors.push(`${label}: 未知系统字段 "${key}"`);
    }
    return { type: 'system', systemKey: key, label: key } as SystemBinding;
  }

  const colonIdx = spec.indexOf(':');
  if (colonIdx > 0) {
    const code = spec.substring(0, colonIdx).trim();
    const fieldLabel = spec.substring(colonIdx + 1).trim();
    return { type: 'field', fieldCode: code, fieldLabel } as FieldBinding;
  }

  errors.push(`${label}: 无法解析字段规格 "${spec}"，应为 "fieldCode:fieldLabel" 格式`);
  return null;
}

function resolveCellBinding(def: PtcfCellDef, label: string, errors: string[]): CellBinding | null {
  if (def.field) {
    const binding = parseFieldSpec(def.field, label, errors) as FieldBinding | null;
    if (binding && def.fieldType) {
      binding.fieldType = def.fieldType;
    }
    if (binding && def.imageConfig) {
      binding.imageConfig = {
        maxWidthPercent: def.imageConfig.maxWidthPercent ?? 100,
        maxHeightPx: def.imageConfig.maxHeightPx ?? 9999,
        objectFit: def.imageConfig.objectFit ?? 'cover',
        ...(def.imageConfig.layout ? { layout: def.imageConfig.layout } : {}),
        objectPosition: def.imageConfig.objectPosition ?? '50% 50%',
      };
    }
    return binding;
  }
  if (def.system) {
    if (!SYSTEM_KEYS.has(def.system)) {
      errors.push(`${label}: 未知系统字段 "${def.system}"`);
    }
    return { type: 'system', systemKey: def.system, label: def.system } as SystemBinding;
  }
  if (def.formula) {
    return { type: 'formula', expression: def.formula };
  }
  return null;
}

function parseSubformField(f: string | PtcfSubformFieldDef): {
  code: string;
  label: string;
  align?: 'left' | 'center' | 'right';
  fieldType?: string;
} {
  if (typeof f === 'string') {
    const idx = f.indexOf(':');
    if (idx > 0) return { code: f.substring(0, idx), label: f.substring(idx + 1) };
    return { code: f, label: f };
  }
  return { code: f.code, label: f.label, align: f.align, fieldType: f.fieldType };
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function getBindingLabel(binding: CellBinding): string {
  if (binding.type === 'field') return (binding as FieldBinding).fieldLabel;
  if (binding.type === 'system') return (binding as SystemBinding).label;
  return (binding as { expression: string }).expression;
}

function getMergeCols(merge?: number | [number, number]): number {
  if (merge === undefined) return 1;
  if (typeof merge === 'number') {
    return Number.isFinite(merge) && merge >= 1 ? Math.floor(merge) : 1;
  }
  const cols = Number(merge[0]);
  return Number.isFinite(cols) && cols >= 1 ? Math.floor(cols) : 1;
}

function getMergeRows(merge?: number | [number, number]): number {
  if (merge === undefined) return 1;
  if (typeof merge === 'number') return 1;
  // 单元素数组 [n] 视为仅列合并，行跨度默认 1
  if (!Array.isArray(merge) || merge.length < 2) return 1;
  const rows = Number(merge[1]);
  return Number.isFinite(rows) && rows >= 1 ? Math.floor(rows) : 1;
}

function fillEmptyRow(cols: number): Cell[] {
  return Array.from({ length: cols }, () => makeCell());
}

function padRow(cells: Cell[], totalCols: number): void {
  while (cells.length < totalCols) cells.push(makeCell());
  if (cells.length > totalCols) cells.length = totalCols;
}

/**
 * Add top/left edge borders to content cells so the table has a complete
 * outer frame while inner boundaries remain 1px (no doubling).
 *
 * Rules:
 *  - Row 0 cells: add border-top
 *  - Col 0 cells: add border-left
 *  - Last content row cells: border-bottom already set by BORDER_RB
 *  - Last content col cells: border-right already set by BORDER_RB
 */
function collapseBorders(cells: Cell[][], contentRows: number, contentCols: number): void {
  for (let r = 0; r < contentRows && r < cells.length; r += 1) {
    for (let c = 0; c < contentCols && c < cells[r].length; c += 1) {
      const cell = cells[r][c];
      if (!cell.style.border) continue;

      if (r === 0) cell.style.border.top = true;
      if (c === 0) cell.style.border.left = true;
    }
  }
}

function padGrid(cells: Cell[][], rowHeights: number[], colWidths: number[]): void {
  const targetRows = Math.max(cells.length, SHEET_DEFAULTS.rows);
  const targetCols = Math.max(colWidths.length, SHEET_DEFAULTS.cols);

  for (let r = 0; r < targetRows; r += 1) {
    if (!cells[r]) cells[r] = [];
    while (cells[r].length < targetCols) cells[r].push(makeCell());
    if (r >= rowHeights.length) rowHeights.push(SHEET_DEFAULTS.defaultRowHeight);
  }
}

// ---------------------------------------------------------------------------
// Validation
// ---------------------------------------------------------------------------

function validate(
  data: TemplateData,
  totalCols: number,
  errors: string[],
  warnings: string[],
): void {
  if (!['A4', 'A3'].includes(data.paper.type)) {
    errors.push(`paper.type="${data.paper.type}" 无效，仅支持 A4/A3`);
  }

  const mergeSet = new Set<string>();
  const totalRows = data.cells.length;
  for (const m of data.merges) {
    if (m.r1 < 0 || m.c1 < 0 || m.r2 < m.r1 || m.c2 < m.c1 || !Number.isFinite(m.r2)) {
      errors.push(`merge 坐标无效: {r1:${m.r1},c1:${m.c1},r2:${m.r2},c2:${m.c2}}`);
    }
    if (m.r2 >= totalRows) {
      errors.push(`merge r2=${m.r2} 超出行数${totalRows}`);
    }
    if (m.c2 >= totalCols) {
      errors.push(`merge c2=${m.c2} 超出列数${totalCols}`);
    }
    for (let r = m.r1; r <= m.r2; r += 1) {
      for (let c = m.c1; c <= m.c2; c += 1) {
        const key = `${r}:${c}`;
        if (r === m.r1 && c === m.c1) continue;
        if (mergeSet.has(key)) {
          errors.push(`merge 交叉: 单元格 ${key} 被多个 merge 区域覆盖`);
        }
        mergeSet.add(key);
      }
    }
  }

  if (data.subformRegions) {
    for (const sr of data.subformRegions) {
      if (sr.anchorRow < 0) {
        errors.push(`子表 ${sr.id}: anchorRow=${sr.anchorRow} 不能为负数`);
      }
      if (sr.tables.length === 0) {
        errors.push(`子表 ${sr.id}: tables 不能为空`);
      }
      if (sr.mode === 'multi' && !sr.tables.some((t) => t.isPrimary)) {
        errors.push(`子表 ${sr.id}: multi 模式必须有一个 isPrimary=true 的 table`);
      }
    }
  }
}

function buildEmptyTemplate(): TemplateData {
  const cells: Cell[][] = [];
  const rowHeights: number[] = [];
  for (let r = 0; r < SHEET_DEFAULTS.rows; r += 1) {
    cells.push(Array.from({ length: SHEET_DEFAULTS.cols }, () => makeCell()));
    rowHeights.push(SHEET_DEFAULTS.defaultRowHeight);
  }
  return {
    cells,
    rowHeights,
    colWidths: Array(SHEET_DEFAULTS.cols).fill(SHEET_DEFAULTS.defaultColWidth),
    merges: [],
    printOptions: makeDefaultPrintOptions(),
    paper: makeDefaultPaper(),
  };
}

// ---------------------------------------------------------------------------
// Browser / Dev Console Export
// ---------------------------------------------------------------------------

if (typeof window !== 'undefined') {
  (window as unknown as Record<string, unknown>).__ptcfConvert = convertPtcf;
}

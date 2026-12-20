/**
 * 统一 TemplateData 运行时校验 / 版本识别
 * 供：文件导入、远端 get、AI 生成、平台选用 复用
 */
import {
  type MergeRegion,
  SHEET_DEFAULTS,
  type TemplateData,
  makeDefaultPaper,
  makeDefaultPrintOptions,
} from '../types';

/** 当前导出写入的 schema 版本 */
export const TEMPLATE_SCHEMA_VERSION = '3.0';

/** 可接受的版本（缺省按 3.0 宽容处理并警告） */
const ACCEPTED_VERSIONS = new Set(['3.0', '2.0', '1.0']);

const MAX_ROWS = SHEET_DEFAULTS.rows;
const MAX_COLS = SHEET_DEFAULTS.cols;

export interface TemplateValidateOk {
  ok: true;
  data: TemplateData;
  warnings: string[];
  schemaVersion: string;
}

export interface TemplateValidateFail {
  ok: false;
  errors: string[];
  warnings: string[];
}

export type TemplateValidateResult = TemplateValidateOk | TemplateValidateFail;

function isPlainObject(v: unknown): v is Record<string, unknown> {
  return Boolean(v) && typeof v === 'object' && !Array.isArray(v);
}

function validateMerges(
  merges: unknown,
  errors: string[],
  warnings: string[],
  maxR: number,
  maxC: number,
): MergeRegion[] {
  if (merges === null || merges === undefined) return [];
  if (!Array.isArray(merges)) {
    errors.push('merges 必须是数组');
    return [];
  }
  const candidates: Array<{ merge: MergeRegion; index: number }> = [];
  for (let i = 0; i < merges.length; i += 1) {
    const m = merges[i];
    if (!isPlainObject(m)) {
      errors.push(`merges[${i}] 不是对象`);
      continue;
    }
    const r1 = Number(m.r1);
    const c1 = Number(m.c1);
    const r2 = Number(m.r2);
    const c2 = Number(m.c2);
    if (![r1, c1, r2, c2].every(Number.isFinite)) {
      errors.push(`merges[${i}] 坐标无效`);
      continue;
    }
    if (r1 < 0 || c1 < 0 || r2 < r1 || c2 < c1 || r2 >= maxR || c2 >= maxC) {
      errors.push(`merges[${i}] 越界或顺序错误: (${r1},${c1})-(${r2},${c2})`);
      continue;
    }
    candidates.push({ merge: { r1, c1, r2, c2 }, index: i });
  }

  // 兼容旧版二次合并遗留的交叉记录：新合并总是追加在数组末尾，
  // 因而从后向前保留，较新的大区域会吸收较早的小区域。
  // 坐标损坏、越界仍是硬错误，不能在此静默吞掉。
  const keptNewestFirst: Array<{ merge: MergeRegion; index: number }> = [];
  for (let i = candidates.length - 1; i >= 0; i -= 1) {
    const candidate = candidates[i]!;
    const coveredBy = keptNewestFirst.find(({ merge }) => {
      return !(
        candidate.merge.r2 < merge.r1 ||
        candidate.merge.r1 > merge.r2 ||
        candidate.merge.c2 < merge.c1 ||
        candidate.merge.c1 > merge.c2
      );
    });
    if (coveredBy) {
      warnings.push(
        `已移除与较新合并区 merges[${coveredBy.index}] 交叉的 merges[${candidate.index}]`,
      );
      continue;
    }
    keptNewestFirst.push(candidate);
  }
  return keptNewestFirst.reverse().map(({ merge }) => merge);
}

/**
 * 校验并规范化未知 JSON 为 TemplateData。
 * - 支持顶层 `{ name, data, version }` 或直接 `TemplateData`
 * - 缺 version 时按 3.0 宽容，并写入 warning
 */
export function validateTemplateData(raw: unknown): TemplateValidateResult {
  const errors: string[] = [];
  const warnings: string[] = [];

  if (!isPlainObject(raw)) {
    return { ok: false, errors: ['根节点必须是对象'], warnings };
  }

  let version =
    typeof raw.version === 'string'
      ? raw.version.trim()
      : typeof raw.schemaVersion === 'string'
        ? raw.schemaVersion.trim()
        : '';
  let payload: Record<string, unknown> = raw;
  if (isPlainObject(raw.data)) {
    payload = raw.data as Record<string, unknown>;
    if (!version && typeof raw.version === 'string') version = raw.version.trim();
  }

  if (!version) {
    version = TEMPLATE_SCHEMA_VERSION;
    warnings.push('缺少 version/schemaVersion，按 3.0 处理');
  } else if (!ACCEPTED_VERSIONS.has(version)) {
    errors.push(`不支持的模板版本「${version}」，支持: ${[...ACCEPTED_VERSIONS].join(', ')}`);
    return { ok: false, errors, warnings };
  }

  if (!Array.isArray(payload.cells)) {
    errors.push('data.cells 必须是二维数组');
    return { ok: false, errors, warnings };
  }

  const cells = payload.cells as unknown[];
  if (cells.length === 0) {
    errors.push('data.cells 不能为空');
    return { ok: false, errors, warnings };
  }
  if (cells.length > MAX_ROWS) {
    errors.push(`行数 ${cells.length} 超过上限 ${MAX_ROWS}`);
    return { ok: false, errors, warnings };
  }

  let maxCols = 0;
  for (let r = 0; r < cells.length; r += 1) {
    const row = cells[r];
    if (!Array.isArray(row)) {
      errors.push(`cells[${r}] 必须是数组`);
      continue;
    }
    if (row.length > MAX_COLS) {
      errors.push(`第 ${r} 行列数 ${row.length} 超过上限 ${MAX_COLS}`);
    }
    maxCols = Math.max(maxCols, row.length);
  }
  if (errors.length) return { ok: false, errors, warnings };
  if (maxCols <= 0) {
    errors.push('cells 列数无效');
    return { ok: false, errors, warnings };
  }

  const merges = validateMerges(payload.merges, errors, warnings, cells.length, maxCols);
  if (errors.length) return { ok: false, errors, warnings };

  const rowHeights = Array.isArray(payload.rowHeights)
    ? (payload.rowHeights as number[]).map((n) =>
        Number.isFinite(Number(n)) ? Number(n) : SHEET_DEFAULTS.defaultRowHeight,
      )
    : [];
  const colWidths = Array.isArray(payload.colWidths)
    ? (payload.colWidths as number[]).map((n) =>
        Number.isFinite(Number(n)) ? Number(n) : SHEET_DEFAULTS.defaultColWidth,
      )
    : [];

  const paper = isPlainObject(payload.paper)
    ? { ...makeDefaultPaper(), ...(payload.paper as object) }
    : makeDefaultPaper();
  const printOptions = isPlainObject(payload.printOptions)
    ? { ...makeDefaultPrintOptions(), ...(payload.printOptions as object) }
    : makeDefaultPrintOptions();

  const data = {
    ...payload,
    cells: payload.cells,
    rowHeights,
    colWidths,
    merges,
    paper,
    printOptions,
    subformRegions: Array.isArray(payload.subformRegions) ? payload.subformRegions : [],
    fillWidthBands: Array.isArray(payload.fillWidthBands) ? payload.fillWidthBands : [],
    looseSideLabels: Array.isArray(payload.looseSideLabels) ? payload.looseSideLabels : [],
    repeatRows: Array.isArray(payload.repeatRows) ? payload.repeatRows : [],
  } as TemplateData;

  return { ok: true, data, warnings, schemaVersion: version };
}

/**
 * 保存 / 加载前的统一语义校验：结构 + 子表区域 + 重复行 + 铺满带宽。
 * 供 persist.save / loadById / 导入 复用。
 */
export function validateBeforeSave(raw: unknown): TemplateValidateResult {
  const base = validateTemplateData(
    isPlainObject(raw) && isPlainObject((raw as Record<string, unknown>).data)
      ? raw
      : { version: TEMPLATE_SCHEMA_VERSION, data: raw },
  );
  if (!base.ok) return base;

  const errors: string[] = [];
  const warnings = [...base.warnings];
  const data = base.data;
  const rowCount = data.cells.length;
  const colCount = Math.max(0, ...data.cells.map((r) => r?.length ?? 0));

  const regions = Array.isArray(data.subformRegions) ? data.subformRegions : [];
  for (let i = 0; i < regions.length; i += 1) {
    const sr = regions[i] as {
      anchorRow?: number;
      anchorCol?: number;
      spanRows?: number;
      spanCols?: number;
      cells?: unknown[][];
    };
    const ar = Number(sr?.anchorRow);
    const ac = Number(sr?.anchorCol);
    const spanR = Number(sr?.spanRows);
    const spanC = Number(sr?.spanCols);
    if (![ar, ac, spanR, spanC].every(Number.isFinite) || spanR < 1 || spanC < 1) {
      errors.push(`subformRegions[${i}] 锚点或尺寸无效`);
      continue;
    }
    if (ar < 0 || ac < 0 || ar + spanR > rowCount || ac + spanC > colCount) {
      errors.push(
        `subformRegions[${i}] 越界: 锚点(${ar},${ac}) 尺寸(${spanR}x${spanC})，网格 ${rowCount}x${colCount}`,
      );
    }
    if (Array.isArray(sr.cells) && sr.cells.length > 0) {
      if (sr.cells.length !== spanR) {
        warnings.push(
          `subformRegions[${i}] cells 行数(${sr.cells.length})与 spanRows(${spanR})不一致`,
        );
      }
    }
  }

  // 子表区域两两不得重叠
  for (let i = 0; i < regions.length; i += 1) {
    const a = regions[i] as {
      anchorRow: number;
      anchorCol: number;
      spanRows: number;
      spanCols: number;
    };
    for (let j = i + 1; j < regions.length; j += 1) {
      const b = regions[j] as {
        anchorRow: number;
        anchorCol: number;
        spanRows: number;
        spanCols: number;
      };
      const overlapR =
        a.anchorRow < b.anchorRow + b.spanRows && b.anchorRow < a.anchorRow + a.spanRows;
      const overlapC =
        a.anchorCol < b.anchorCol + b.spanCols && b.anchorCol < a.anchorCol + a.spanCols;
      if (overlapR && overlapC) {
        errors.push(`subformRegions[${i}] 与 subformRegions[${j}] 区域重叠`);
      }
    }
  }

  const repeatRows = Array.isArray(data.repeatRows) ? data.repeatRows : [];
  for (let i = 0; i < repeatRows.length; i += 1) {
    const rr = Number(repeatRows[i]);
    if (!Number.isFinite(rr) || rr < 0 || rr >= rowCount) {
      errors.push(`repeatRows[${i}]=${repeatRows[i]} 越界或不合法`);
    }
  }

  const bands = Array.isArray(data.fillWidthBands) ? data.fillWidthBands : [];
  for (let i = 0; i < bands.length; i += 1) {
    const band = bands[i] as { r1?: number; r2?: number; c1?: number; c2?: number };
    const r1 = Number(band?.r1);
    const r2 = Number(band?.r2);
    const c1 = Number(band?.c1);
    const c2 = Number(band?.c2);
    if (
      ![r1, r2, c1, c2].every(Number.isFinite) ||
      r1 < 0 ||
      r2 < r1 ||
      r2 >= rowCount ||
      c1 < 0 ||
      c2 < c1 ||
      c2 >= colCount
    ) {
      errors.push(`fillWidthBands[${i}] 范围无效`);
    }
  }

  if (errors.length) return { ok: false, errors, warnings };
  return { ok: true, data, warnings, schemaVersion: base.schemaVersion };
}

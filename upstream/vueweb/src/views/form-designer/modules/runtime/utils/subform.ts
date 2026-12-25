import type { FieldSchema, FieldType } from '@/views/form-designer/types/schema';
import { applyStaticDefaultToRecord } from '../../../utils/default-value-utils';
import { markNewSubformRow, preserveSubformRowId } from '../../../utils/subform-row-identity';
import { getVisibleSubformChildren } from './runtime-node';

export interface SubformRowBounds {
  defaultRows: number;
  minRows: number;
  maxRows: number;
}

function toOptionalNumber(value: unknown): number | undefined {
  if (value === null || value === undefined || value === '') return undefined;
  const n = Number(value);
  return Number.isFinite(n) ? n : undefined;
}

function clampSubformInitialRowCount(
  defaultRows: number,
  minRows: number,
  maxRows: number,
): number {
  let n = Math.max(defaultRows, minRows);
  if (maxRows !== Number.POSITIVE_INFINITY) {
    n = Math.min(n, maxRows);
  }
  return Math.max(n, minRows);
}

/** 从 specialSettings 解析子表行数约束（语义对齐 Cube RowDialog） */
export function resolveSubformRowBoundsFromSettings(
  specialSettings: Record<string, unknown> | undefined,
): SubformRowBounds {
  const ss = specialSettings ?? {};
  const minRows = Math.max(1, Math.floor(toOptionalNumber(ss.minRows) ?? 1));
  let defaultRows = toOptionalNumber(ss.defaultRows);
  if (defaultRows === undefined || !Number.isFinite(defaultRows)) defaultRows = 1;
  defaultRows = Math.max(1, Math.floor(defaultRows));

  const maxRaw = toOptionalNumber(ss.maxRows);
  const maxRows =
    maxRaw !== undefined && Number.isFinite(maxRaw) && maxRaw >= 1
      ? Math.floor(maxRaw)
      : Number.POSITIVE_INFINITY;

  return {
    defaultRows: clampSubformInitialRowCount(defaultRows, minRows, maxRows),
    minRows,
    maxRows,
  };
}

export function canAddSubformRow(rowCount: number, bounds: SubformRowBounds): boolean {
  if (bounds.maxRows === Number.POSITIVE_INFINITY) return true;
  return rowCount < bounds.maxRows;
}

export function canRemoveSubformRow(rowCount: number, bounds: SubformRowBounds): boolean {
  return rowCount > bounds.minRows;
}

/**
 * 空表按 defaultRows 补行；行数低于 minRows 时补齐。
 * 返回 changed 供容器侧避免无效写回。
 */
export function ensureSubformRowsMeetBounds(
  subformField: FieldSchema,
  rows: Record<string, unknown>[],
): { rows: Record<string, unknown>[]; changed: boolean } {
  const children = getVisibleSubformChildren(subformField);
  const bounds = resolveSubformRowBoundsFromSettings(subformField.specialSettings);

  if (!rows.length) {
    return {
      rows: Array.from({ length: bounds.defaultRows }, () => createSubformRow(children)),
      changed: true,
    };
  }

  if (rows.length < bounds.minRows) {
    const next = [...rows];
    while (next.length < bounds.minRows) {
      next.push(createSubformRow(children));
    }
    return { rows: next, changed: true };
  }

  return { rows, changed: false };
}

/** 子表新行单元格类型空值（语义对齐 Cube initSubformCellDefault，不含业务默认值） */
export function resolveSubformCellDefaultValue(type: FieldType): unknown {
  if (type === 'date_range') return [];
  if (type === 'checkbox' || type === 'multi_select') return [];
  if (type === 'number') return '';
  if (type === 'attachment' || type === 'image_upload') return [];
  if (type === 'select_data') return null;
  return '';
}

function initSubformCellDefault(field: FieldSchema, target: Record<string, unknown>): void {
  target[field.id] = resolveSubformCellDefaultValue(field.type);
}

/** 创建子表新行，键为子字段 field.id；先填类型空值，再补列上配置的静态默认值 */
export function createSubformRow(children: FieldSchema[]): Record<string, unknown> {
  const row: Record<string, unknown> = {};
  for (const child of children) {
    initSubformCellDefault(child, row);
    applyStaticDefaultToRecord(child, row);
  }
  return markNewSubformRow(row);
}

/** 子表行数超过一页时按页展示 */
export const SUBFORM_PAGE_SIZE = 20;

export function resolveSubformPageCount(rowCount: number, pageSize = SUBFORM_PAGE_SIZE): number {
  if (rowCount <= 0 || pageSize <= 0) return 1;
  return Math.ceil(rowCount / pageSize);
}

/** 把页码收敛到 [1, 总页数]，删行后当前页可能已不存在 */
export function clampSubformPage(
  page: number,
  rowCount: number,
  pageSize = SUBFORM_PAGE_SIZE,
): number {
  const pageCount = resolveSubformPageCount(rowCount, pageSize);
  if (!Number.isFinite(page) || page < 1) return 1;
  return Math.min(Math.floor(page), pageCount);
}

/** 当前页第一行在完整行数组中的下标 */
export function resolveSubformPageStart(
  page: number,
  rowCount: number,
  pageSize = SUBFORM_PAGE_SIZE,
): number {
  return (clampSubformPage(page, rowCount, pageSize) - 1) * pageSize;
}

/** 从子表行数组中移除指定索引的行 */
export function removeSubformRow(
  rows: Record<string, unknown>[],
  index: number,
): Record<string, unknown>[] {
  if (index < 0 || index >= rows.length) return [...rows];
  return rows.filter((_, rowIndex) => rowIndex !== index);
}

/** 向子表行数组追加一行 */
export function appendSubformRow(
  rows: Record<string, unknown>[],
  row: Record<string, unknown>,
): Record<string, unknown>[] {
  return [...rows, row];
}

/** 基于子表字段 schema 创建并追加一行 */
export function addSubformRowToModel(
  subformField: FieldSchema,
  rows: Record<string, unknown>[],
): Record<string, unknown>[] {
  const children = getVisibleSubformChildren(subformField);
  return appendSubformRow(rows, createSubformRow(children));
}

/** 一次性合并子表指定行的多个字段值 */
export function mergeSubformRowValues(
  rows: Record<string, unknown>[],
  rowIndex: number,
  updates: Record<string, unknown>,
): Record<string, unknown>[] {
  if (rowIndex < 0 || rowIndex >= rows.length) return [...rows];
  return rows.map((row, index) =>
    index === rowIndex
      ? preserveSubformRowId(row, {
          ...row,
          ...updates,
        })
      : row,
  );
}

/** 更新子表指定行内字段值 */
// eslint-disable-next-line max-params -- rowIndex/fieldId/value 为子表 cell 更新最小参数集
export function updateSubformRowValue(
  rows: Record<string, unknown>[],
  rowIndex: number,
  fieldId: string,
  value: unknown,
): Record<string, unknown>[] {
  if (rowIndex < 0 || rowIndex >= rows.length) return [...rows];
  return rows.map((row, index) =>
    index === rowIndex
      ? preserveSubformRowId(row, {
          ...row,
          [fieldId]: value,
        })
      : row,
  );
}

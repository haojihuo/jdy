/**
 * 预置模板字段 vs 当前表单字段：缺字段检测
 */
import type { Cell, TemplateData } from '@/views/form-print/editor/types';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';

export interface BoundFieldRef {
  key: string;
  fieldCode: string;
  fieldLabel: string;
  /** 模板绑定上的字段类型（可能缺失） */
  fieldType?: string;
  subformFieldId?: string;
  /** 展示名：子表.字段 或 字段 */
  display: string;
}

export interface FieldMismatchResult {
  missing: BoundFieldRef[];
  /** cell 坐标 key: `r:c` */
  missingCellKeys: Set<string>;
}

function walkCells(
  cells: Cell[][] | undefined,
  visit: (cell: Cell, r: number, c: number) => void,
): void {
  if (!cells) return;
  for (let r = 0; r < cells.length; r += 1) {
    const row = cells[r];
    if (!row) continue;
    for (let c = 0; c < row.length; c += 1) {
      const cell = row[c];
      if (cell) visit(cell, r, c);
    }
  }
}

function bindingKey(fieldCode: string, subformFieldId?: string | null): string {
  return subformFieldId ? `sf:${subformFieldId}:${fieldCode}` : `main:${fieldCode}`;
}

/** 从模板收集所有字段绑定 */
export function collectBoundFields(data: TemplateData): BoundFieldRef[] {
  const map = new Map<string, BoundFieldRef>();

  const take = (cell: Cell) => {
    const b = cell.binding;
    if (!b) return;
    // 普通字段绑定
    if (b.type === 'field' && b.fieldCode) {
      const key = bindingKey(b.fieldCode, b.subformFieldId);
      const label = b.fieldLabel || b.fieldCode;
      const prev = map.get(key);
      const fieldType = b.fieldType || prev?.fieldType;
      map.set(key, {
        key,
        fieldCode: b.fieldCode,
        fieldLabel: label,
        fieldType,
        subformFieldId: b.subformFieldId || undefined,
        display: b.subformFieldId ? `${b.subformFieldId}.${label}` : label,
      });
      return;
    }
    // 二维码：仅旧「字段值即码」需对照表单 schema；entry/config 走 QRStudio，不报缺字段
    if (b.type === 'qrcode' && b.qrMode === 'field' && b.fieldCode) {
      const key = bindingKey(b.fieldCode, b.subformFieldId);
      const label = b.fieldLabel || b.fieldCode;
      const prev = map.get(key);
      const fieldType = b.fieldType || prev?.fieldType;
      map.set(key, {
        key,
        fieldCode: b.fieldCode,
        fieldLabel: label,
        fieldType,
        subformFieldId: b.subformFieldId || undefined,
        display: b.subformFieldId ? `${b.subformFieldId}.${label}` : `二维码:${label}`,
      });
    }
  };

  walkCells(data.cells, take);
  for (const region of data.subformRegions ?? []) {
    walkCells(region.cells, (cell) => take(cell));
    // 补全子表显示名
    const sfLabel =
      region.tables.find((t) => t.isPrimary)?.subformLabel ?? region.tables[0]?.subformLabel;
    if (sfLabel) {
      for (const [k, ref] of map) {
        if (
          ref.subformFieldId &&
          region.tables.some((t) => t.subformFieldId === ref.subformFieldId)
        ) {
          map.set(k, { ...ref, display: `${sfLabel}.${ref.fieldLabel}` });
        }
      }
    }
  }

  return [...map.values()];
}

/** 表单 schema 是否覆盖该绑定 */
export function formHasBinding(fields: PersistedFieldSchema[], ref: BoundFieldRef): boolean {
  if (ref.subformFieldId) {
    const parent = fields.find((f) => f.id === ref.subformFieldId || f.code === ref.subformFieldId);
    if (!parent) return false;
    return fields.some(
      (f) => f.parentId === parent.id && (f.code === ref.fieldCode || f.id === ref.fieldCode),
    );
  }
  return fields.some((f) => !f.parentId && (f.code === ref.fieldCode || f.id === ref.fieldCode));
}

export function analyzeFieldMismatch(
  data: TemplateData,
  fields: PersistedFieldSchema[],
): FieldMismatchResult {
  const bound = collectBoundFields(data);
  const missing = bound.filter((ref) => !formHasBinding(fields, ref));
  const missingKeys = new Set(missing.map((m) => m.key));

  const missingCellKeys = new Set<string>();
  const mark = (cell: Cell, r: number, c: number, rowOffset = 0, colOffset = 0) => {
    const b = cell.binding;
    if (!b || !('fieldCode' in b) || !b.fieldCode) return;
    if (b.type !== 'field' && !(b.type === 'qrcode' && b.qrMode === 'field')) return;
    const key = bindingKey(b.fieldCode, b.subformFieldId);
    if (missingKeys.has(key)) {
      missingCellKeys.add(`${r + rowOffset}:${c + colOffset}`);
    }
  };

  walkCells(data.cells, (cell, r, c) => mark(cell, r, c));
  for (const region of data.subformRegions ?? []) {
    walkCells(region.cells, (cell, lr, lc) => {
      mark(cell, lr, lc, region.anchorRow, region.anchorCol);
    });
  }

  return { missing, missingCellKeys };
}

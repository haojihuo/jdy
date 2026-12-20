/**
 * 从 `{{标签}}` / `{{子表.字段}}` 纯文本还原字段 binding。
 * 用于复制粘贴走到系统剪贴板纯文本时，避免预览只剩占位符、图片不显示。
 */
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import type { Cell, CellBinding, SubformRegionV2 } from '../types';
import { softMigrateFieldImageConfig } from './image-fill-slot';
import { buildPlainFieldBinding, fieldPlaceholderText } from './place-field-on-grid';

export type PlaceholderFieldSource = Pick<
  PersistedFieldSchema,
  'id' | 'code' | 'label' | 'type' | 'parentId'
>;

function isImageFieldType(type: string | undefined): boolean {
  const t = String(type || '').toLowerCase();
  return (
    t === 'image_upload' ||
    t === 'image' ||
    t === 'photo' ||
    t === 'picture' ||
    t === 'signature_pad'
  );
}

/** 解析 `{{a}}` 或 `{{a.b}}`；非占位返回 null */
export function parsePlaceholderToken(raw: string): { head: string; tail?: string } | null {
  const text = String(raw ?? '').trim();
  const m = /^\{\{\s*(.+?)\s*\}\}$/.exec(text);
  if (!m?.[1]) return null;
  const inner = m[1].trim();
  if (!inner) return null;
  const dot = inner.indexOf('.');
  if (dot > 0 && dot < inner.length - 1) {
    return { head: inner.slice(0, dot).trim(), tail: inner.slice(dot + 1).trim() };
  }
  return { head: inner };
}

function fieldMatchKey(f: PlaceholderFieldSource): string[] {
  return [f.label, f.code, f.id].map((v) => String(v ?? '').trim()).filter(Boolean);
}

function findRootField(
  fields: PlaceholderFieldSource[],
  token: string,
): PlaceholderFieldSource | undefined {
  const t = token.trim();
  if (!t) return undefined;
  return fields.find((f) => {
    if (f.parentId) return false;
    if (
      f.type === 'subform' ||
      f.type === 'child_table' ||
      f.type === 'divider' ||
      f.type === 'tabs'
    ) {
      return false;
    }
    return fieldMatchKey(f).includes(t);
  });
}

function findSubformContainer(
  fields: PlaceholderFieldSource[],
  token: string,
): PlaceholderFieldSource | undefined {
  const t = token.trim();
  if (!t) return undefined;
  return fields.find((f) => {
    if (f.type !== 'subform' && f.type !== 'child_table') return false;
    return fieldMatchKey(f).includes(t);
  });
}

function findChildField(
  fields: PlaceholderFieldSource[],
  parentId: string,
  token: string,
): PlaceholderFieldSource | undefined {
  const t = token.trim();
  if (!t) return undefined;
  return fields.find((f) => {
    if (f.parentId !== parentId) return false;
    return fieldMatchKey(f).includes(t);
  });
}

/**
 * 把占位纯文本还原成与侧栏拖入一致的 binding；还原不了返回 null。
 */
export function resolveBindingFromPlaceholderText(
  raw: string,
  fields: PlaceholderFieldSource[] | null | undefined,
): CellBinding | null {
  const list = Array.isArray(fields) ? fields : [];
  const parsed = parsePlaceholderToken(raw);
  if (!parsed) return null;

  if (parsed.tail) {
    const sf = findSubformContainer(list, parsed.head);
    if (!sf?.id) return null;
    const child = findChildField(list, sf.id, parsed.tail);
    if (!child) return null;
    const code = child.code || child.id;
    if (!code) return null;
    return buildPlainFieldBinding({
      fieldCode: code,
      fieldLabel: child.label || parsed.tail,
      schemaFieldType: child.type,
      subformFieldId: sf.id,
    });
  }

  const root = findRootField(list, parsed.head);
  if (!root) return null;
  const code = root.code || root.id;
  if (!code) return null;
  return buildPlainFieldBinding({
    fieldCode: code,
    fieldLabel: root.label || parsed.head,
    schemaFieldType: root.type,
  });
}

/** 按 fieldCode / id（及子表 parentId）找到 schema 字段定义 */
export function findSchemaFieldForBinding(
  binding: Extract<CellBinding, { type: 'field' }> | Extract<CellBinding, { type: 'qrcode' }>,
  fields: PlaceholderFieldSource[] | null | undefined,
): PlaceholderFieldSource | undefined {
  const list = Array.isArray(fields) ? fields : [];
  const code =
    binding.type === 'field'
      ? binding.fieldCode
      : binding.qrMode === 'field'
        ? binding.fieldCode
        : undefined;
  if (!code) return undefined;
  const subformFieldId = binding.subformFieldId;
  const label = binding.fieldLabel;

  return list.find((f) => {
    if (subformFieldId) {
      if (f.parentId !== subformFieldId) return false;
    } else if (f.parentId) {
      return false;
    }
    return f.code === code || f.id === code || (label && f.label === label);
  });
}

function resolveSubformLabelFromSchema(
  subformFieldId: string | undefined,
  fields: PlaceholderFieldSource[],
  fallback?: string,
): string | undefined {
  if (!subformFieldId) return fallback?.trim() || undefined;
  const sf = fields.find(
    (f) =>
      (f.type === 'subform' || f.type === 'child_table') &&
      (f.id === subformFieldId || f.code === subformFieldId),
  );
  return (sf?.label || fallback || '').trim() || undefined;
}

/**
 * 已绑定字段的格子：若 value 是纯 `{{…}}`，改写成当前标题对应的标准占位。
 * （绑定格的 value 本就由拖入生成；避免字段/子表改名后纸面仍露旧控件名。）
 */
function rewriteBoundFieldPlaceholderValue(
  cell: Cell,
  nextFieldLabel: string,
  subformLabel?: string,
): boolean {
  const trimmed = String(cell.value ?? '').trim();
  if (!parsePlaceholderToken(trimmed)) return false;
  const nextPh = fieldPlaceholderText(nextFieldLabel, subformLabel);
  if (trimmed === nextPh) return false;
  cell.value = nextPh;
  return true;
}

/**
 * 补全已有 field binding 的 fieldType / imageConfig，并把 fieldLabel 同步到当前 schema 标题。
 * 返回是否有改动。
 */
export function enrichFieldBindingFromSchema(
  binding: CellBinding,
  fields: PlaceholderFieldSource[] | null | undefined,
): boolean {
  if (binding.type !== 'field' && !(binding.type === 'qrcode' && binding.qrMode === 'field')) {
    return false;
  }
  const list = Array.isArray(fields) ? fields : [];
  let changed = false;

  if (binding.type === 'qrcode') {
    const def = findSchemaFieldForBinding(binding, list);
    if (def?.label && binding.fieldLabel !== def.label) {
      binding.fieldLabel = def.label;
      changed = true;
    }
    if (def?.type && !binding.fieldType) {
      binding.fieldType = def.type;
      changed = true;
    }
    return changed;
  }

  const def = findSchemaFieldForBinding(binding, list);

  if (def?.label && binding.fieldLabel !== def.label) {
    binding.fieldLabel = def.label;
    changed = true;
  }

  if (def?.type && !binding.fieldType) {
    binding.fieldType = def.type;
    changed = true;
  }

  const type = binding.fieldType || def?.type;
  if (isImageFieldType(type)) {
    if (!binding.fieldType && type) {
      binding.fieldType = type;
      changed = true;
    }
    const next = softMigrateFieldImageConfig(binding.imageConfig);
    if (JSON.stringify(next) !== JSON.stringify(binding.imageConfig ?? null)) {
      binding.imageConfig = next;
      changed = true;
    }
  }

  return changed;
}

/**
 * 按 schema 同步格子里冻结的 fieldLabel 与 `{{旧标题}}` 占位（数据仍按 fieldCode 绑定）。
 * 返回改动次数（binding / value 各计一次）。
 */
export function syncCellLabelsFromSchema(
  cells: Cell[][] | undefined,
  fields: PlaceholderFieldSource[] | null | undefined,
): number {
  if (!cells?.length) return 0;
  const list = Array.isArray(fields) ? fields : [];
  let fixed = 0;

  for (const row of cells) {
    if (!row) continue;
    for (const cell of row) {
      if (!cell?.binding) continue;
      const binding = cell.binding;

      if (binding.type === 'field') {
        if (enrichFieldBindingFromSchema(binding, list)) fixed += 1;
        const sfLabel = resolveSubformLabelFromSchema(binding.subformFieldId, list);
        if (rewriteBoundFieldPlaceholderValue(cell, binding.fieldLabel, sfLabel)) fixed += 1;
        continue;
      }

      if (binding.type === 'qrcode' && binding.qrMode === 'field') {
        if (enrichFieldBindingFromSchema(binding, list)) fixed += 1;
        const nextLabel = binding.fieldLabel || '';
        if (nextLabel && rewriteBoundFieldPlaceholderValue(cell, nextLabel)) fixed += 1;
      }
    }
  }
  return fixed;
}

/**
 * 同步子表区域：tables.subformLabel、数据行 `{{}}`、表头纯文字标题。
 */
export function syncSubformRegionLabelsFromSchema(
  region: SubformRegionV2,
  fields: PlaceholderFieldSource[] | null | undefined,
): number {
  const list = Array.isArray(fields) ? fields : [];
  let fixed = 0;

  for (const table of region.tables) {
    const sf = list.find(
      (f) =>
        (f.type === 'subform' || f.type === 'child_table') &&
        (f.id === table.subformFieldId || f.code === table.subformFieldCode),
    );
    if (sf?.label && table.subformLabel !== sf.label) {
      table.subformLabel = sf.label;
      fixed += 1;
    }
  }

  // 表头：在改 binding 前，用「同列数据格旧 fieldLabel」对齐纯文字
  if (region.showHeaders && region.cells[0] && region.cells[1]) {
    const headerRow = region.cells[0];
    const dataRow = region.cells[1];
    for (let c = 0; c < dataRow.length; c += 1) {
      const dataCell = dataRow[c];
      const headerCell = headerRow[c];
      const b = dataCell?.binding;
      if (!dataCell || !headerCell || b?.type !== 'field') continue;
      const def = findSchemaFieldForBinding(b, list);
      if (!def?.label || def.label === b.fieldLabel) continue;
      const headerText = String(headerCell.value ?? '').trim();
      if (headerText === b.fieldLabel || headerText === '') {
        headerCell.value = def.label;
        fixed += 1;
      }
    }
  }

  fixed += syncCellLabelsFromSchema(region.cells, list);
  return fixed;
}

/** 主表格子 + 全部子表区域：字段改名后同步占位标题 */
export function syncTemplateLabelsFromSchema(
  cells: Cell[][] | undefined,
  regions: SubformRegionV2[] | null | undefined,
  fields: PlaceholderFieldSource[] | null | undefined,
): number {
  let fixed = syncCellLabelsFromSchema(cells, fields);
  for (const region of regions ?? []) {
    fixed += syncSubformRegionLabelsFromSchema(region, fields);
  }
  return fixed;
}

/** 修复格子：无 binding 的 {{占位}} 还原；已有 field 补全类型/图片配置并同步标题 */
export function repairCellFieldBindings(
  cells: Cell[][] | undefined,
  fields: PlaceholderFieldSource[] | null | undefined,
): number {
  if (!cells?.length) return 0;
  let fixed = 0;
  for (const row of cells) {
    if (!row) continue;
    for (const cell of row) {
      if (!cell) continue;
      if (!cell.binding) {
        const rebound = resolveBindingFromPlaceholderText(cell.value || '', fields);
        if (rebound) {
          cell.binding = rebound;
          fixed += 1;
        }
        continue;
      }
    }
  }
  fixed += syncCellLabelsFromSchema(cells, fields);
  return fixed;
}

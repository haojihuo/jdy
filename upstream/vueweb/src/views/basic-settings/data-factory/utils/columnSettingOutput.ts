/**
 * 列设置节点：上游输出字段 / 本节点 outputFields 构建与合并（供下游列设置、预览、保存）。
 */
import type { CleanFormulaField, CleanNodeConfig, CleanSelectedField } from '../types/cleanNode';
import { inferFieldTypeFromPreviewRows } from './cleanUpstreamFieldSchema';
import {
  listCleanOutputItems,
  nextCleanSortOrder,
  normalizeCleanConfig,
  slugifyFieldCode,
} from './cleanNodePreview';
import { type PreviewColumnLabels, uniqueDisplayNames } from './previewShape';

export type ColumnSettingOutputShape = {
  columns: string[];
  rows: Array<Record<string, unknown>>;
  labels?: PreviewColumnLabels;
};

/** 列设置节点正式输出列名（勾选普通列 + 公式列，顺序与页面一致） */
export function buildColumnSettingOutputColumns(config: CleanNodeConfig): string[] {
  const out: string[] = [];
  const seen = new Set<string>();
  for (const it of listCleanOutputItems(config)) {
    const name = String(it.field.name ?? '').trim();
    if (!name || seen.has(name)) continue;
    seen.add(name);
    out.push(name);
  }
  return out;
}

/** 保存用 output_fields 描述（与 selected_fields + formula_fields 对齐） */
export function buildColumnSettingOutputFieldDescriptors(
  config: CleanNodeConfig,
): Array<Record<string, unknown>> {
  const list: Array<Record<string, unknown>> = [];
  let order = 0;
  for (const it of listCleanOutputItems(config)) {
    if (it.kind === 'source') {
      const f = it.field;
      const fieldName = String(f.name ?? '').trim();
      if (!fieldName) continue;
      list.push({
        field_key: f.field_code || slugifyFieldCode(fieldName),
        field_name: fieldName,
        origin_field_name: f.source_column || fieldName,
        type: f.type || 'string',
        source_type: 'origin',
        enabled: true,
        order: order++,
      });
      continue;
    }
    const ff = it.field;
    const fieldName = String(ff.name ?? '').trim();
    if (!fieldName) continue;
    list.push({
      field_key: slugifyFieldCode(fieldName),
      field_name: fieldName,
      type: ff.type || 'decimal',
      source_type: 'formula',
      expression: ff.expression,
      enabled: true,
      order: order++,
    });
  }
  return list;
}

/** 将 output_fields 写入节点 config（保存前调用） */
export function attachColumnSettingOutputFields(config: Record<string, unknown>): void {
  const norm = normalizeCleanConfig(config);
  config.output_fields = buildColumnSettingOutputFieldDescriptors(norm);
  config.output_columns = buildColumnSettingOutputColumns(norm);
}

/**
 * 根据上游完整输出形状生成下游 selected_fields 种子（含上游公式列）。
 */
export function buildSelectedFieldsFromUpstreamOutput(
  shape: ColumnSettingOutputShape,
  upstreamConfig?: Record<string, unknown> | null,
): CleanSelectedField[] {
  const norm = upstreamConfig ? normalizeCleanConfig(upstreamConfig) : null;
  const typeByName = new Map<string, string>();
  const sourceByName = new Map<string, string>();
  const codeByName = new Map<string, string>();

  if (norm) {
    for (const f of norm.selected_fields) {
      if (!f.enabled) continue;
      const name = String(f.name ?? '').trim();
      if (!name) continue;
      typeByName.set(name, f.type);
      sourceByName.set(name, String(f.source_column || name).trim() || name);
      codeByName.set(name, f.field_code || slugifyFieldCode(name));
    }
    for (const ff of norm.formula_fields) {
      const name = String(ff.name ?? '').trim();
      if (!name) continue;
      typeByName.set(name, ff.type);
      sourceByName.set(name, name);
      codeByName.set(name, slugifyFieldCode(name));
    }
  }

  const sample = shape.rows.slice(0, 100);
  const displayNames = uniqueDisplayNames(shape.columns, shape.labels);
  return shape.columns
    .map((col, i) => {
      const key = String(col ?? '').trim();
      if (!key) {
        return {
          field_code: 'field',
          name: '',
          type: 'string',
          enabled: true,
          source_column: '',
          sort_order: i,
        };
      }
      const name = displayNames[i] || key;
      return {
        field_code: codeByName.get(key) || slugifyFieldCode(key),
        name,
        type:
          typeByName.get(key) || typeByName.get(name) || inferFieldTypeFromPreviewRows(key, sample),
        enabled: true,
        source_column: sourceByName.get(key) || key,
        sort_order: i,
      };
    })
    .filter((f) => f.name !== '');
}

/**
 * 上游输出列变化时合并到当前节点：保留勾选/改名/类型/顺序，追加新列。
 * 是否仍存在看 source_column（改名后的 name 对不上上游列名）。
 */
export function mergeSelectedFieldsFromUpstream(
  current: CleanSelectedField[],
  upstreamSeeds: CleanSelectedField[],
  upstreamColumnNames?: Set<string>,
  formulaFields: CleanFormulaField[] = [],
): CleanSelectedField[] {
  const seedByOrigin = new Map<string, CleanSelectedField>();
  for (const s of upstreamSeeds) {
    const origin = String(s.source_column || s.name || '').trim();
    if (origin) seedByOrigin.set(origin, s);
    const nm = String(s.name ?? '').trim();
    if (nm && !seedByOrigin.has(nm)) seedByOrigin.set(nm, s);
  }
  const merged: CleanSelectedField[] = [];
  const used = new Set<string>();

  for (const old of current) {
    const origin = String(old.source_column || old.name || '').trim();
    const renamed = String(old.name ?? '').trim();
    if (
      upstreamColumnNames &&
      !upstreamColumnNames.has(origin) &&
      !(renamed !== '' && upstreamColumnNames.has(renamed))
    ) {
      continue;
    }
    const up =
      (origin ? seedByOrigin.get(origin) : undefined) ||
      (renamed ? seedByOrigin.get(renamed) : undefined) ||
      upstreamSeeds.find(
        (s) =>
          (old.field_code && s.field_code === old.field_code) ||
          (old.source_column && s.source_column === old.source_column),
      );
    if (!up) continue;
    const oldName = String(old.name ?? '').trim();
    const oldSrc = String(old.source_column ?? '').trim();
    const userRenamed = oldName !== '' && oldSrc !== '' && oldName !== oldSrc;
    merged.push({
      field_code: old.field_code || up.field_code,
      name: userRenamed ? oldName : up.name || oldName,
      type: old.type || up.type,
      enabled: old.enabled,
      source_column: old.source_column || up.source_column,
      sort_order: old.sort_order ?? up.sort_order,
    });
    used.add(String(up.source_column || up.name || '').trim());
    used.add(String(up.name ?? '').trim());
  }

  let nextOrder = nextCleanSortOrder({
    selected_fields: merged,
    formula_fields: formulaFields,
    filters: { logic: 'AND', children: [] },
  });
  for (const up of upstreamSeeds) {
    const origin = String(up.source_column || up.name || '').trim();
    if (used.has(origin) || used.has(String(up.name ?? '').trim())) continue;
    merged.push({ ...up, enabled: true, sort_order: nextOrder });
    nextOrder += 1;
    used.add(origin);
    used.add(String(up.name ?? '').trim());
  }

  return merged;
}

export function defaultCleanConfigFromUpstreamShape(
  shape: ColumnSettingOutputShape,
  upstreamConfig?: Record<string, unknown> | null,
): CleanNodeConfig {
  return {
    selected_fields: buildSelectedFieldsFromUpstreamOutput(shape, upstreamConfig),
    formula_fields: [],
    filters: { logic: 'AND', children: [] },
  };
}

/** 上游公式列元数据（变量面板 is_formula 标记） */
export function upstreamFormulaFieldNames(
  upstreamConfig?: Record<string, unknown> | null,
): Set<string> {
  const set = new Set<string>();
  if (!upstreamConfig) return set;
  const norm = normalizeCleanConfig(upstreamConfig);
  for (const ff of norm.formula_fields) {
    const name = String(ff.name ?? '').trim();
    if (name) set.add(name);
  }
  return set;
}

export function formulaFieldsToFieldSchemas(
  formulaFields: CleanFormulaField[],
  excludeFromIndex?: number | null,
) {
  const current =
    excludeFromIndex != null && excludeFromIndex >= 0 ? formulaFields[excludeFromIndex] : undefined;
  const beforeOrder = current?.sort_order;
  const out: Array<{
    field_code: string;
    name: string;
    type: string;
    source?: string;
    is_formula?: boolean;
  }> = [];
  for (let i = 0; i < formulaFields.length; i++) {
    if (excludeFromIndex != null && i === excludeFromIndex) continue;
    const f = formulaFields[i]!;
    if (typeof beforeOrder === 'number') {
      const o = f.sort_order;
      if (typeof o === 'number' && o >= beforeOrder) continue;
    } else if (excludeFromIndex != null && i >= excludeFromIndex) {
      continue;
    }
    const name = String(f.name ?? '').trim();
    if (!name) continue;
    out.push({
      field_code: slugifyFieldCode(name),
      name,
      type: String(f.type ?? 'decimal').toLowerCase(),
      source: 'formula',
      is_formula: true,
    });
  }
  return out;
}

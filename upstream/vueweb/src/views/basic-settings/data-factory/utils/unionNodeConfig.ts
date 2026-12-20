/**
 * 合并（Append / UNION ALL）节点配置 — 与后端 config_json 约定一致（蛇形为主，兼容驼峰）。
 */

import { normalizeCleanConfig } from './cleanNodePreview';

export type UnionMode = 'union_all' | 'union';

export type UnionEmptyFillMode = 'null' | 'empty_string';

export interface UnionPostProcessOptions {
  emptyFill: UnionEmptyFillMode;
  dedupeEnabled: boolean;
  dedupeFields: string[];
}

export interface UnionColumnMeta {
  source_column: string;
  field_type: string;
}

export interface UnionResultField {
  id: string;
  key: string;
  /** 上游原始列名（数据源/列设置 source_column），用于悬停提示 */
  source_column?: string;
  /** 列设置或元数据中的字段类型 */
  field_type?: string;
}

export interface UnionSourceMapping {
  branchIndex: number;
  fieldMap: Record<string, string>;
}

/** 多表字段名并集：按首表列顺序，再依次追加其他表出现的新列 */
export function computeUnionColumnOrder(branchColumnLists: string[][]): string[] {
  const seen = new Set<string>();
  const out: string[] = [];
  for (const cols of branchColumnLists) {
    for (const c of cols) {
      const k = String(c ?? '').trim();
      if (!k || seen.has(k)) continue;
      seen.add(k);
      out.push(k);
    }
  }
  return out;
}

/** 从行中按映射字段名取值（精确键 → 大小写不敏感 → trim 相等） */
export function unionPickCell(row: Record<string, unknown>, fieldKey: string): unknown {
  const k = String(fieldKey ?? '').trim();
  if (!k) return undefined;
  if (Object.hasOwn(row, k)) return row[k];
  const lower = k.toLowerCase();
  for (const rk of Object.keys(row)) {
    if (String(rk).toLowerCase() === lower) return row[rk];
  }
  for (const rk of Object.keys(row)) {
    if (String(rk).trim() === k) return row[rk];
  }
  return undefined;
}

export function readUnionPostProcessOptions(
  raw: Record<string, unknown> | null | undefined,
): UnionPostProcessOptions {
  const fillRaw = String(raw?.union_empty_fill ?? raw?.unionEmptyFill ?? 'null').trim();
  const emptyFill: UnionEmptyFillMode = fillRaw === 'empty_string' ? 'empty_string' : 'null';
  const dedupeEnabled = Boolean(raw?.union_dedupe_enabled ?? raw?.unionDedupeEnabled ?? false);
  const src = raw?.union_dedupe_fields ?? raw?.unionDedupeFields;
  const dedupeFields: string[] = [];
  if (Array.isArray(src)) {
    for (const x of src) {
      const s = String(x ?? '').trim();
      if (s) dedupeFields.push(s);
    }
  }
  return { emptyFill, dedupeEnabled, dedupeFields };
}

function applyUnionEmptyFillValue(raw: unknown, emptyFill: UnionEmptyFillMode): unknown {
  if (raw !== null && raw !== undefined) return raw;
  return emptyFill === 'empty_string' ? '' : null;
}

function applyUnionDedupeRows(
  rows: Array<Record<string, unknown>>,
  fieldKeys: string[],
): Array<Record<string, unknown>> {
  const codes = fieldKeys.map((k) => k.trim()).filter(Boolean);
  if (codes.length === 0) return rows;
  const seen = new Set<string>();
  const out: Array<Record<string, unknown>> = [];
  for (const row of rows) {
    const parts: string[] = [];
    for (const fc of codes) {
      const v = unionPickCell(row, fc);
      parts.push(v === null || v === undefined ? '' : String(v));
    }
    const key = parts.join('\u001E');
    if (seen.has(key)) continue;
    seen.add(key);
    out.push(row);
  }
  return out;
}

export function normalizeUnionMappingRows(
  rows: Array<{ output_key: string; branch_fields: string[] }>,
  branchCount: number,
): Array<{ output_key: string; branch_fields: string[] }> {
  return rows
    .filter((r) => String(r.output_key ?? '').trim() !== '')
    .map((r) => {
      let bf = [...(r.branch_fields ?? [])].map((x) => String(x ?? ''));
      if (bf.length < branchCount) bf = [...bf, ...Array(branchCount - bf.length).fill('')];
      else bf = bf.slice(0, branchCount);
      return { output_key: String(r.output_key).trim(), branch_fields: bf };
    });
}

/** 纵向堆叠多分支预览形状，与后端 UnionResultBuilder 语义对齐 */
export function buildUnionStack(
  branchShapes: Array<{ columns: string[]; rows: Array<Record<string, unknown>> }>,
  mappings: Array<{ output_key: string; branch_fields: string[] }>,
  options?: UnionPostProcessOptions,
): { columns: string[]; rows: Array<Record<string, unknown>> } {
  if (!branchShapes.length || !mappings.length) return { columns: [], rows: [] };
  const bc = branchShapes.length;
  const norm = normalizeUnionMappingRows(mappings, bc);
  if (!norm.length) return { columns: [], rows: [] };
  const opts = options ?? readUnionPostProcessOptions(null);
  const cols = norm.map((m) => m.output_key);
  const rows: Array<Record<string, unknown>> = [];
  branchShapes.forEach((shape, bi) => {
    for (const row of shape.rows) {
      const line: Record<string, unknown> = {};
      for (const map of norm) {
        const src = String(map.branch_fields[bi] ?? '').trim();
        const picked = src === '' ? null : unionPickCell(row, src);
        line[map.output_key] = applyUnionEmptyFillValue(picked, opts.emptyFill);
      }
      rows.push(line);
    }
  });
  let outRows = rows;
  if (opts.dedupeEnabled && opts.dedupeFields.length > 0) {
    outRows = applyUnionDedupeRows(rows, opts.dedupeFields);
  }
  return { columns: cols, rows: outRows };
}

/** 同名列自动对齐：各分支 fieldMap[resultKey] = 若分支存在该列则实际列名，否则 '' */
export function buildDefaultFieldMaps(
  resultKeys: string[],
  branchColumnLists: string[][],
): Record<string, string>[] {
  return branchColumnLists.map((cols) => {
    const trimmed = cols.map((c) => String(c ?? '').trim()).filter(Boolean);
    const exactSet = new Set(trimmed);
    const byLower = new Map<string, string>();
    for (const c of trimmed) {
      const lk = c.toLowerCase();
      if (!byLower.has(lk)) byLower.set(lk, c);
    }
    const m: Record<string, string> = {};
    for (const k of resultKeys) {
      if (exactSet.has(k)) {
        m[k] = k;
      } else {
        const hit = byLower.get(k.toLowerCase());
        m[k] = hit ?? '';
      }
    }
    return m;
  });
}

export function newUnionFieldId(prefix = 'rf'): string {
  return `${prefix}_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 8)}`;
}

/** 列设置/清洗节点：源列名、field_code、旧显示名 → 当前输出列名 */
export function collectRenameAliasesFromCleanConfig(
  raw: Record<string, unknown> | null | undefined,
): Record<string, string> {
  const norm = normalizeCleanConfig(raw ?? {});
  const aliases: Record<string, string> = {};
  for (const f of norm.selected_fields) {
    if (!f.enabled) continue;
    const name = String(f.name ?? '').trim();
    if (!name) continue;
    const src = String(f.source_column ?? f.field_code ?? name).trim();
    if (src) aliases[src] = name;
    if (f.field_code) aliases[String(f.field_code).trim()] = name;
    aliases[name] = name;
  }
  for (const ff of norm.formula_fields) {
    const nm = String(ff.name ?? '').trim();
    if (nm) aliases[nm] = nm;
  }
  return aliases;
}

export interface UnionBranchUpstreamMeta {
  columns: string[];
  renameAliases: Record<string, string>;
  /** 当前分支预览列名 → 元数据 */
  columnMeta: Record<string, UnionColumnMeta>;
}

/** 从列设置/清洗配置或列名列表构建列元数据 */
export function buildBranchColumnMeta(
  columns: string[],
  parentCleanConfig: Record<string, unknown> | null | undefined,
  datasetTypeByColumn: Record<string, string> = {},
): Record<string, UnionColumnMeta> {
  const meta: Record<string, UnionColumnMeta> = {};
  const cols = columns.map((c) => String(c ?? '').trim()).filter(Boolean);
  if (parentCleanConfig) {
    const norm = normalizeCleanConfig(parentCleanConfig);
    const byDisplay = new Map<string, UnionColumnMeta>();
    for (const f of norm.selected_fields) {
      if (!f.enabled) continue;
      const name = String(f.name ?? '').trim();
      if (!name) continue;
      byDisplay.set(name, {
        source_column: String(f.source_column ?? f.field_code ?? name).trim() || name,
        field_type: String(f.type ?? 'string').trim() || 'string',
      });
    }
    for (const ff of norm.formula_fields) {
      const name = String(ff.name ?? '').trim();
      if (!name) continue;
      byDisplay.set(name, {
        source_column: name,
        field_type: String(ff.type ?? 'string').trim() || 'string',
      });
    }
    for (const col of cols) {
      meta[col] = byDisplay.get(col) ?? {
        source_column: col,
        field_type: datasetTypeByColumn[col] ?? 'string',
      };
    }
    return meta;
  }
  for (const col of cols) {
    meta[col] = {
      source_column: col,
      field_type: datasetTypeByColumn[col] ?? 'string',
    };
  }
  return meta;
}

/** 合并输出列元数据：优先取首个在分支中出现的列设置定义 */
export function resolveUnionFieldMetaForKey(
  displayKey: string,
  branches: UnionBranchUpstreamMeta[],
): UnionColumnMeta {
  const k = String(displayKey ?? '').trim();
  if (!k) return { source_column: '', field_type: 'string' };
  for (const b of branches) {
    const hit = b.columnMeta?.[k];
    if (hit) return hit;
  }
  return { source_column: k, field_type: 'string' };
}

export function parseUnionResultFieldRow(
  raw: Record<string, unknown>,
  key: string,
  id: string,
): UnionResultField {
  const source_column = String(raw.source_column ?? raw.sourceColumn ?? '').trim();
  const field_type = String(raw.field_type ?? raw.fieldType ?? '').trim();
  return {
    id,
    key,
    ...(source_column ? { source_column } : {}),
    ...(field_type ? { field_type } : {}),
  };
}

export function unionResultFieldTooltip(rf: UnionResultField, typeLabel?: string): string {
  const display = String(rf.key ?? '').trim();
  const orig = String(rf.source_column ?? display).trim();
  const type = String(typeLabel ?? rf.field_type ?? '').trim();
  const lines: string[] = [];
  if (orig) lines.push(`原始名称：${orig}`);
  if (display && display !== orig) lines.push(`显示名称：${display}`);
  if (type) lines.push(`类型：${type}`);
  return lines.join('\n') || display || '空';
}

export interface UnionSyncedEditorState {
  resultFields: UnionResultField[];
  branchMaps: Record<string, string>[];
}

export interface SyncUnionSchemaOptions {
  /** 为 true 时仅保留已有合并结果列，不自动追加各分支上游列并集 */
  preserveResultKeysOnly?: boolean;
}

/** 合并结果列按输出 key 去重（保留首次出现；空 key 占位列保留） */
export function dedupeUnionResultFieldsByKey(
  fields: UnionResultField[],
  branchMaps: Record<string, string>[] = [],
): UnionSyncedEditorState {
  const seen = new Set<string>();
  const resultFields: UnionResultField[] = [];
  for (const rf of fields) {
    const k = String(rf.key ?? '').trim();
    if (!k) {
      resultFields.push(rf);
      continue;
    }
    if (seen.has(k)) continue;
    seen.add(k);
    resultFields.push(rf);
  }
  const validKeys = new Set(resultFields.map((r) => String(r.key ?? '').trim()).filter(Boolean));
  const trimmedMaps =
    branchMaps.length > 0
      ? branchMaps.map((m) => {
          const o: Record<string, string> = {};
          for (const k of validKeys) o[k] = String(m[k] ?? '').trim();
          return o;
        })
      : [];
  return { resultFields, branchMaps: trimmedMaps };
}

function buildGlobalRenameAliasMap(branches: UnionBranchUpstreamMeta[]): Map<string, string> {
  const m = new Map<string, string>();
  for (const b of branches) {
    for (const [from, to] of Object.entries(b.renameAliases)) {
      const f = String(from).trim();
      const t = String(to).trim();
      if (f && t) m.set(f, t);
    }
  }
  return m;
}

function resolveCanonicalOutputKey(
  key: string,
  alias: Map<string, string>,
  targetSet: Set<string>,
): string {
  const k = key.trim();
  if (!k) return '';
  if (targetSet.has(k)) return k;
  let cur = k;
  const visited = new Set<string>();
  for (let i = 0; i < 12; i++) {
    if (visited.has(cur)) break;
    visited.add(cur);
    const next = alias.get(cur);
    if (!next || next === cur) break;
    cur = next;
    if (targetSet.has(cur)) return cur;
  }
  return '';
}

/**
 * 按各分支上游预览列（含列设置重命名后）同步合并结果列与分支映射；保留可匹配的列 id。
 */
export function syncUnionSchemaFromBranches(
  branches: UnionBranchUpstreamMeta[],
  existing?: { resultFields: UnionResultField[]; branchMaps: Record<string, string>[] },
  options?: SyncUnionSchemaOptions,
): UnionSyncedEditorState {
  const branchCols = branches.map((b) =>
    b.columns.map((c) => String(c ?? '').trim()).filter(Boolean),
  );
  const oldFields = existing?.resultFields ?? [];
  const oldMaps = existing?.branchMaps ?? [];
  const upstreamKeys = computeUnionColumnOrder(branchCols);
  const existingKeys = oldFields.map((rf) => String(rf.key ?? '').trim()).filter(Boolean);
  const targetKeys: string[] = [];
  const seenKeys = new Set<string>();
  for (const k of existingKeys) {
    if (!k || seenKeys.has(k)) continue;
    seenKeys.add(k);
    targetKeys.push(k);
  }
  if (!options?.preserveResultKeysOnly) {
    for (const k of upstreamKeys) {
      if (!k || seenKeys.has(k)) continue;
      seenKeys.add(k);
      targetKeys.push(k);
    }
  }
  if (targetKeys.length === 0) {
    targetKeys.push(...upstreamKeys);
  }
  const targetSet = new Set(targetKeys);
  const alias = buildGlobalRenameAliasMap(branches);

  const idByTarget = new Map<string, string>();

  for (const rf of oldFields) {
    const oldK = String(rf.key ?? '').trim();
    if (!oldK) continue;
    const canon =
      resolveCanonicalOutputKey(oldK, alias, targetSet) || (targetSet.has(oldK) ? oldK : '');
    if (canon && !idByTarget.has(canon)) {
      idByTarget.set(canon, rf.id);
    }
    if (targetSet.has(oldK) && !idByTarget.has(oldK)) {
      idByTarget.set(oldK, rf.id);
    }
  }

  const metaByKey = new Map<string, UnionColumnMeta>();
  for (const rf of oldFields) {
    const oldK = String(rf.key ?? '').trim();
    if (!oldK) continue;
    const canon =
      resolveCanonicalOutputKey(oldK, alias, targetSet) || (targetSet.has(oldK) ? oldK : '');
    if (!canon) continue;
    if (rf.source_column || rf.field_type) {
      metaByKey.set(canon, {
        source_column: String(rf.source_column ?? canon).trim() || canon,
        field_type: String(rf.field_type ?? 'string').trim() || 'string',
      });
    }
  }

  const resultFields: UnionResultField[] = targetKeys.map((k) => {
    const resolved = metaByKey.get(k) ?? resolveUnionFieldMetaForKey(k, branches);
    return {
      id: idByTarget.get(k) ?? newUnionFieldId(),
      key: k,
      source_column: resolved.source_column,
      field_type: resolved.field_type,
    };
  });
  const defaultMaps = buildDefaultFieldMaps(targetKeys, branchCols);
  const branchMaps = Array.from({ length: branchCols.length }, (_, bi) => {
    const prev = oldMaps[bi] ?? {};
    const o: Record<string, string> = {};
    for (const k of targetKeys) {
      const prevVal = String(prev[k] ?? '').trim();
      o[k] = prevVal !== '' ? prevVal : String(defaultMaps[bi]?.[k] ?? '').trim();
    }
    return o;
  });

  return dedupeUnionResultFieldsByKey(resultFields, branchMaps);
}

/** 是否已保存合并结果列（result_fields） */
export function hasUnionSavedResultFields(
  cfg: Record<string, unknown> | null | undefined,
): boolean {
  const rf = cfg?.result_fields ?? cfg?.resultFields;
  return Array.isArray(rf) && rf.length > 0;
}

/** 严格按已保存的 result_fields 顺序 + source_mappings 生成映射（不覆盖为上游列并集） */
export function unionNormRowsFromSavedConfig(
  cfg: Record<string, unknown> | null | undefined,
  branchCount: number,
): Array<{ output_key: string; branch_fields: string[] }> {
  if (!cfg || branchCount < 1) return [];
  const norm = nodeConfigToNormRows(cfg, branchCount);
  return norm
    .filter((r) => String(r.output_key ?? '').trim() !== '')
    .map((r) => ({
      output_key: String(r.output_key).trim(),
      branch_fields: [...r.branch_fields],
    }));
}

/** 预览/下游：优先用已保存配置；无配置时才按上游列并集自动对齐 */
export function resolveUnionNormRowsFromBranches(
  branches: UnionBranchUpstreamMeta[],
  existingCfg?: Record<string, unknown>,
): Array<{ output_key: string; branch_fields: string[] }> {
  const bc = branches.length;
  if (existingCfg && bc > 0 && hasUnionSavedResultFields(existingCfg)) {
    const saved = unionNormRowsFromSavedConfig(existingCfg, bc);
    if (saved.length > 0) {
      return normalizeUnionMappingRows(saved, bc);
    }
  }

  let existing:
    | { resultFields: UnionResultField[]; branchMaps: Record<string, string>[] }
    | undefined;
  if (existingCfg && bc > 0) {
    const norm = nodeConfigToNormRows(existingCfg, bc);
    const rfRaw = existingCfg.result_fields ?? existingCfg.resultFields;
    const rfByKey = new Map<string, Record<string, unknown>>();
    if (Array.isArray(rfRaw)) {
      for (const row of rfRaw as Array<Record<string, unknown>>) {
        if (!row || typeof row !== 'object') continue;
        const k = String(row.key ?? row.output_key ?? '').trim();
        if (k) rfByKey.set(k, row);
      }
    }
    existing = {
      resultFields: norm.map((r) =>
        parseUnionResultFieldRow(
          rfByKey.get(r.output_key) ?? { id: r.id, key: r.output_key },
          r.output_key,
          r.id,
        ),
      ),
      branchMaps: Array.from({ length: bc }, (_, bi) => {
        const o: Record<string, string> = {};
        for (const r of norm) o[r.output_key] = r.branch_fields[bi] ?? '';
        return o;
      }),
    };
  }
  const synced = syncUnionSchemaFromBranches(branches, existing);
  return synced.resultFields.map((rf) => ({
    output_key: rf.key,
    branch_fields: synced.branchMaps.map((m) => String(m[rf.key] ?? '').trim()),
  }));
}

export function unionSchemaSignature(branches: UnionBranchUpstreamMeta[]): string {
  return branches
    .map(
      (b) =>
        `${b.columns.join(',')}:${Object.entries(b.renameAliases).sort().join(';')}:${Object.entries(
          b.columnMeta ?? {},
        )
          .map(([k, m]) => `${k}=${m.source_column}/${m.field_type}`)
          .sort()
          .join(';')}`,
    )
    .join('||');
}

/** 与 PHP {@see UnionNodeConfigNormalizer} 语义一致，供预览栈与旧 UI 复用 */
export function nodeConfigToNormRows(
  cfg: Record<string, unknown> | undefined,
  branchCount: number,
): Array<{ id: string; output_key: string; branch_fields: string[] }> {
  if (!cfg || branchCount < 1) return [];

  const resultFields = cfg.result_fields ?? cfg.resultFields;
  const sourceMaps = cfg.source_mappings ?? cfg.sourceMappings;

  if (
    Array.isArray(resultFields) &&
    resultFields.length > 0 &&
    Array.isArray(sourceMaps) &&
    sourceMaps.length > 0
  ) {
    const byBranch: Record<number, Record<string, string>> = {};
    for (const sm of sourceMaps as Array<Record<string, unknown>>) {
      if (!sm || typeof sm !== 'object') continue;
      const bi = Number(sm.branch_index ?? sm.branchIndex ?? -1);
      if (!Number.isInteger(bi) || bi < 0 || bi >= branchCount) continue;
      const fm = (sm.field_map ?? sm.fieldMap) as Record<string, unknown> | undefined;
      const m: Record<string, string> = {};
      if (fm && typeof fm === 'object') {
        for (const [k, v] of Object.entries(fm)) m[String(k)] = String(v ?? '').trim();
      }
      byBranch[bi] = m;
    }
    const out: Array<{ id: string; output_key: string; branch_fields: string[] }> = [];
    for (const rf of resultFields as Array<Record<string, unknown>>) {
      if (!rf || typeof rf !== 'object') continue;
      const key = String(rf.key ?? rf.output_key ?? rf.outputKey ?? '').trim();
      if (!key) continue;
      const id = String(rf.id ?? newUnionFieldId());
      const branch_fields = Array.from({ length: branchCount }, (_, i) =>
        String(byBranch[i]?.[key] ?? '').trim(),
      );
      const parsed = parseUnionResultFieldRow(rf, key, id);
      out.push({ id: parsed.id, output_key: parsed.key, branch_fields });
    }
    return out;
  }

  const legacy = cfg.union_column_mappings ?? cfg.unionColumnMappings;
  if (!Array.isArray(legacy)) return [];
  const rows: Array<{ id: string; output_key: string; branch_fields: string[] }> = [];
  for (const row of legacy as Array<Record<string, unknown>>) {
    if (!row || typeof row !== 'object') continue;
    const output_key = String(row.output_key ?? row.outputKey ?? '').trim();
    if (!output_key) continue;
    let bf = Array.isArray(row.branch_fields)
      ? (row.branch_fields as unknown[]).map((x) => String(x ?? '').trim())
      : Array.isArray(row.branchFields)
        ? (row.branchFields as unknown[]).map((x) => String(x ?? '').trim())
        : [];
    if (bf.length < branchCount) bf = [...bf, ...Array(branchCount - bf.length).fill('')];
    else bf = bf.slice(0, branchCount);
    rows.push({
      id: String(row.id ?? newUnionFieldId()),
      output_key,
      branch_fields: bf,
    });
  }
  return rows;
}

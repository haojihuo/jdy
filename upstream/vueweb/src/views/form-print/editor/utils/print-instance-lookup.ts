/**
 * 打印预览：实例字段取值（兼容 code / id 双键；表单内字段缺值视为已绑定）。
 */
export function buildFieldKeyAliasMap(
  fields: Array<{ id?: string; code?: string; label?: string }>,
): Map<string, string[]> {
  const map = new Map<string, string[]>();
  for (const f of fields) {
    const id = String(f.id ?? '').trim();
    const code = String(f.code ?? '').trim();
    const label = String(f.label ?? '').trim();
    const keys = [id, code, label].filter(Boolean);
    if (!keys.length) continue;
    const uniq = [...new Set(keys)];
    for (const k of uniq) {
      const cur = map.get(k) ?? [];
      for (const a of uniq) {
        if (!cur.includes(a)) cur.push(a);
      }
      map.set(k, cur);
    }
  }
  return map;
}

/** 从 record 按 fieldCode（及 id/code/label 别名）取值 */
export function lookupRecordValue(
  record: Record<string, unknown> | null | undefined,
  fieldCode: string,
  aliases?: Map<string, string[]>,
): { value: unknown; found: boolean } {
  if (!record || !fieldCode) return { value: null, found: false };

  if (Object.hasOwn(record, fieldCode)) {
    return { value: record[fieldCode], found: true };
  }

  const alts = aliases?.get(fieldCode) ?? [];
  for (const k of alts) {
    if (k === fieldCode) continue;
    if (Object.hasOwn(record, k)) {
      return { value: record[k], found: true };
    }
  }

  // 绑定字段属于当前表单 schema：值未存也算「已接上」，显示空而不是 {{姓名}}
  if (aliases?.has(fieldCode)) {
    return { value: null, found: true };
  }

  return { value: null, found: false };
}

/**
 * 更积极的取值：code → label → 别名 → 在 root 里按 label/code 扫键。
 * 用于模板绑码与实例存键不一致的情况。
 */
export function lookupRecordValueLoose(
  record: Record<string, unknown> | null | undefined,
  fieldCode: string,
  fieldLabel?: string,
  aliases?: Map<string, string[]>,
  fields?: Array<{ id?: string; code?: string; label?: string }>,
): { value: unknown; found: boolean } {
  const primary = lookupRecordValue(record, fieldCode, aliases);
  if (
    primary.found &&
    primary.value !== null &&
    primary.value !== undefined &&
    primary.value !== ''
  ) {
    return primary;
  }

  const label = String(fieldLabel ?? '').trim();
  if (label) {
    const byLabel = lookupRecordValue(record, label, aliases);
    if (
      byLabel.found &&
      byLabel.value !== null &&
      byLabel.value !== undefined &&
      byLabel.value !== ''
    ) {
      return byLabel;
    }
  }

  if (primary.found) return primary;

  if (!record) return { value: null, found: false };

  // 用 schema 反查：label/code/id 任一命中后，用该字段全部键再取
  const needle = [fieldCode, label].map((s) => s.trim()).filter(Boolean);
  if (fields?.length && needle.length) {
    for (const f of fields) {
      const keys = [f.id, f.code, f.label].map((x) => String(x ?? '').trim()).filter(Boolean);
      if (!keys.some((k) => needle.includes(k))) continue;
      for (const k of keys) {
        if (Object.hasOwn(record, k)) {
          return { value: record[k], found: true };
        }
      }
      // schema 有字段但实例没存
      return { value: null, found: true };
    }
  }

  // 最后：root 键名等于中文 label
  if (label && Object.hasOwn(record, label)) {
    return { value: record[label], found: true };
  }

  return { value: null, found: false };
}

/** 子表行列表：兼容模板绑 code、实例存 id（及反向） */
export function lookupSubformRows(
  sfValues: Record<string, Array<Record<string, unknown>>> | null | undefined,
  subformFieldId: string,
  subformFieldCode?: string,
  fields?: Array<{ id?: string; code?: string; type?: string }>,
): Array<Record<string, unknown>> {
  if (!sfValues || typeof sfValues !== 'object') return [];

  const keys: string[] = [];
  const add = (raw?: string | null) => {
    const s = String(raw ?? '').trim();
    if (s && !keys.includes(s)) keys.push(s);
  };
  add(subformFieldId);
  add(subformFieldCode);

  if (fields?.length) {
    for (const f of fields) {
      if (f.type && f.type !== 'subform') continue;
      const id = String(f.id ?? '').trim();
      const code = String(f.code ?? '').trim();
      const hit =
        (subformFieldId && (id === subformFieldId || code === subformFieldId)) ||
        (subformFieldCode && (id === subformFieldCode || code === subformFieldCode));
      if (!hit) continue;
      add(id);
      add(code);
    }
  }

  for (const k of keys) {
    const rows = sfValues[k];
    if (Array.isArray(rows) && rows.length) return rows;
  }
  for (const k of keys) {
    if (Array.isArray(sfValues[k])) return sfValues[k]!;
  }
  return [];
}

/**
 * 把子表数据同时挂到 id / code 上，避免「模板绑 purchase_items、实例只存 field_xxx」。
 */
export function mirrorSubformValueKeys(
  sfValues: Record<string, Array<Record<string, unknown>>> | null | undefined,
  fields?: Array<{ id?: string; code?: string; type?: string }>,
): Record<string, Array<Record<string, unknown>>> {
  const out: Record<string, Array<Record<string, unknown>>> = {
    ...(sfValues && typeof sfValues === 'object' ? sfValues : {}),
  };
  if (!fields?.length) return out;
  for (const f of fields) {
    if (f.type !== 'subform') continue;
    const id = String(f.id ?? '').trim();
    const code = String(f.code ?? '').trim();
    const rows =
      (id && Array.isArray(out[id]) ? out[id] : null) ||
      (code && Array.isArray(out[code]) ? out[code] : null);
    if (!rows) continue;
    if (id && !Object.hasOwn(out, id)) out[id] = rows;
    if (code && code !== id && !Object.hasOwn(out, code)) out[code] = rows;
  }
  return out;
}

export function hasInstancePayload(
  data?: {
    root_values?: Record<string, unknown>;
    subform_values?: Record<string, unknown>;
  } | null,
): boolean {
  if (!data) return false;
  const root = data.root_values;
  if (root && typeof root === 'object' && Object.keys(root).length > 0) return true;
  const sf = data.subform_values;
  if (!sf || typeof sf !== 'object') return false;
  return Object.values(sf).some((rows) => Array.isArray(rows) && rows.length > 0);
}

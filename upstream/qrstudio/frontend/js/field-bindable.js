/**
 * 与打印模板 NON_BINDABLE_TYPES 对齐的可绑定字段规则。
 * 文档：print-template-code-review/qr-field-filter-sync.md
 */
export const NON_BINDABLE_TYPES = new Set([
  "subform",
  "child_table",
  "divider",
  "tabs",
  "query",
  "select_data"
]);

function normalizeType(type) {
  return String(type || "").trim().toLowerCase();
}

function hasText(value) {
  return String(value ?? "").trim().length > 0;
}

/** 将上游可能返回的层级分隔符统一成产品展示约定的“子表.字段”。 */
export function normalizeFieldDisplayPath(value) {
  return String(value ?? "")
    .trim()
    .replace(/[>＞\/／→]+/g, ".")
    .replace(/\s*\.\s*/g, ".")
    .replace(/\.{2,}/g, ".")
    .replace(/^\.|\.$/g, "");
}

/** 判断字段是否为子表单中的可选字段，而不是子表容器本身。 */
export function isSubformField(field) {
  if (!field) return false;
  if (field.isSubformField === true || field.subformField === true) return true;
  if (field.fieldScope === "subform" || field.scope === "subform") return true;
  if (Number(field.depth) > 0) return true;
  return hasText(field.parentFieldId) || hasText(field.parent_field_id);
}

/** 字段在配置页统一使用的名称：主表字段名，或子表名.子表字段名。 */
export function fieldDisplayName(field) {
  if (!field) return "";
  const base = String(field.name || field.label || field.code || "").trim();
  const path = normalizeFieldDisplayPath(field.displayPath || field.display_path);
  if (!isSubformField(field)) return path.includes(".") ? path : (base || path);
  if (path.includes(".")) return path;
  const parent = String(field.parentName || field.parentFieldName || field.parentLabel || "").trim();
  if (parent && path) return `${parent}.${path}`;
  return path || base;
}

/** 字段是否可作为编码来源 / 扫码展示绑定（两侧同一套基础规则）。 */
export function isBindableField(field) {
  if (!field) return false;
  const code = String(field.code || "").trim();
  if (!code) return false;
  const type = normalizeType(field.controlType || field.type);
  if (field.isSubformContainer === true || field.subformContainer === true) return false;
  // 子表容器与分隔线/页签等布局控件一律不可绑定；子表里的普通数据字段不在此集合中。
  if (NON_BINDABLE_TYPES.has(type)) return false;
  if (field.qrSupported === false) return false;
  if (field.status && field.status !== "enabled") return false;
  return true;
}

/** 去重：同一 id/code 只保留一条；稳定顺序沿用接口顺序。 */
export function filterBindableFields(items) {
  const list = Array.isArray(items) ? items : [];
  const seen = new Set();
  const out = [];
  for (const field of list) {
    if (!isBindableField(field)) continue;
    const key = String(field.id || field.code || "").trim();
    if (!key || seen.has(key)) continue;
    seen.add(key);
    out.push(field);
  }
  return out;
}

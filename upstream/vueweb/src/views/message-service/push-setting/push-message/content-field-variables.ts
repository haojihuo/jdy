import {
  CUSTOM_TEXT_FIXED_GREETING,
  type RemindType,
  SYSTEM_LOCKED_VARIABLES,
  resolveLockedVariableDisplayLabel,
  resolveScenarioPlaceholdersInContent,
} from './push-message-form-types';

export const CONTENT_VARIABLE_PATTERN = /\{\{([^{}]+)\}\}/g;

export interface ContentFieldRef {
  field_id: string;
  label: string;
}

export interface ContentDateFieldRef {
  fieldId: string;
  label: string;
}

export function wrapContentVariable(name: string): string {
  return `{{${String(name || '').trim()}}}`;
}

export function extractContentVariableNames(content: string): Set<string> {
  const names = new Set<string>();
  for (const match of String(content || '').matchAll(CONTENT_VARIABLE_PATTERN)) {
    const name = match[1]?.trim();
    if (name) names.add(name);
  }
  return names;
}

export function isLockedContentVariable(name: string): boolean {
  return SYSTEM_LOCKED_VARIABLES.has(String(name || '').trim());
}

export function buildFieldInsertSnippet(label: string, fieldId: string): string {
  const id = String(fieldId || '').trim();
  const title = String(label || '').trim() || id;
  return `${title}：${wrapContentVariable(id)}`;
}

export function buildContentFieldMapFromFields(
  fields: Array<{ field_id?: string; label?: string }>,
): Record<string, string> {
  const map: Record<string, string> = {};
  for (const field of fields) {
    const id = String(field.field_id || '').trim();
    if (id && !isLockedContentVariable(id)) {
      map[id] = String(field.label || '').trim() || id;
    }
  }
  return map;
}

/** 只保留正文里实际出现的字段 ID，避免 meta 残留已删变量 */
export function collectContentFieldMap(
  content: string,
  fieldLabelById: Record<string, string> | undefined | null,
): Record<string, string> {
  const source = fieldLabelById ?? {};
  const map: Record<string, string> = {};
  for (const name of extractContentVariableNames(content)) {
    if (!isLockedContentVariable(name)) {
      const label = String(source[name] || '').trim();
      if (label) map[name] = label;
    }
  }
  return map;
}

export function normalizeContentFieldMap(raw: unknown): Record<string, string> {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return {};
  const map: Record<string, string> = {};
  for (const [key, value] of Object.entries(raw as Record<string, unknown>)) {
    const id = String(key || '').trim();
    const label = String(value ?? '').trim();
    if (id && !isLockedContentVariable(id) && label) {
      map[id] = label;
    }
  }
  return map;
}

function readFieldLabel(
  fieldLabelById: Record<string, string> | Map<string, string> | undefined,
  fieldId: string,
): string {
  if (!fieldLabelById) return '';
  if (fieldLabelById instanceof Map) return String(fieldLabelById.get(fieldId) || '').trim();
  return String(fieldLabelById[fieldId] || '').trim();
}

/** 编辑器 chip：锁定变量显示场景名，业务字段显示 {{字段标题}}，存盘仍是 {{field_id}} */
export function resolveContentVariableDisplayLabel(
  name: string,
  options?: {
    scenarioLabel?: string | null;
    fieldLabelById?: Record<string, string> | Map<string, string>;
  },
): string {
  const token = String(name || '').trim();
  if (!token) return '';
  if (isLockedContentVariable(token)) {
    return resolveLockedVariableDisplayLabel(token, options?.scenarioLabel);
  }
  const label = readFieldLabel(options?.fieldLabelById, token);
  return wrapContentVariable(label || token);
}

/** 正文里还有未映射到标题的业务字段 ID 时，需要按表单字段名册补齐 */
export function hasUnresolvedContentFieldIds(
  content: string,
  fieldLabelById?: Record<string, string> | null,
): boolean {
  const map = fieldLabelById ?? {};
  for (const name of extractContentVariableNames(content)) {
    if (!isLockedContentVariable(name) && !String(map[name] || '').trim()) {
      return true;
    }
  }
  return false;
}

/** 预览/详情：系统名表单名换成真名，字段 ID 换成 {{字段标题}}，便于阅读 */
export function resolveContentPlaceholdersForDisplay(
  content: string,
  options?: {
    scenarioLabel?: string | null;
    fieldLabelById?: Record<string, string>;
  },
): string {
  let next = resolveScenarioPlaceholdersInContent(content, options?.scenarioLabel);
  const fieldLabelById = options?.fieldLabelById ?? {};
  for (const name of extractContentVariableNames(next)) {
    const label = String(fieldLabelById[name] || '').trim();
    if (!isLockedContentVariable(name) && label && label !== name) {
      next = next.replaceAll(wrapContentVariable(name), wrapContentVariable(label));
    }
  }
  return next;
}

/**
 * B/C 默认正文。业务字段占位一律 {{field_id}}，发送侧按 ID 取单据值。
 * B：提醒日期字段优先写出（即使未勾进正文字段）。
 */
export function buildDefaultCustomBody(
  remindType: RemindType,
  fields: ContentFieldRef[],
  dateField?: ContentDateFieldRef | null,
): string {
  const scoped = '【{{系统名称}}】「{{表单名称}}」';
  const event = remindType === 'on_submit' ? '有新提交' : '有事项需关注';
  const action = remindType === 'on_submit' ? '请及时查看' : '请及时处理';

  const attrParts: string[] = [];
  let restFields = fields;
  if (remindType === 'form_datetime' && dateField?.fieldId) {
    attrParts.push(buildFieldInsertSnippet(dateField.label, dateField.fieldId));
    restFields = fields.filter((item) => item.field_id !== dateField.fieldId);
  }
  const restText = restFields
    .map((field) => buildFieldInsertSnippet(field.label, field.field_id))
    .join('，');
  if (restText) attrParts.push(restText);

  const attrText = attrParts.join('，');
  const middle = attrText
    ? `${scoped}${event}，${attrText}，${action}`
    : `${scoped}${event}，${action}`;
  return `${CUSTOM_TEXT_FIXED_GREETING}${middle}。`;
}

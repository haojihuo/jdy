export type AiActionKind =
  | 'append_field'
  | 'append_subform'
  | 'append_subform_field'
  | 'delete_field'
  | 'move_field'
  | 'update_field'
  | 'delete_batch'
  | 'undo'
  | 'redo'
  | 'create_form'
  | 'update_layout'
  | 'unknown';

export interface ParsedSubformFieldSpec {
  label: string;
  type?: string;
}

export interface ParsedAiAction {
  kind: AiActionKind;
  label?: string;
  labels?: string[];
  anchorLabel?: string;
  required?: boolean;
  targetIndex?: number;
  batchTarget?: string;
  fieldType?: string;
  subformLabel?: string;
  subformFields?: ParsedSubformFieldSpec[];
}

const ACTION_KIND_MAP: Record<string, AiActionKind> = {
  append_field: 'append_field',
  add_field: 'append_field',
  append_fields: 'append_field',
  batch_append_fields: 'append_field',
  append_subform: 'append_subform',
  add_subform: 'append_subform',
  append_subform_field: 'append_subform_field',
  add_subform_field: 'append_subform_field',
  delete_field: 'delete_field',
  remove_field: 'delete_field',
  move_field: 'move_field',
  reorder_field: 'move_field',
  move_field_to_index: 'move_field',
  update_field: 'update_field',
  set_required: 'update_field',
  set_field_required: 'update_field',
  set_optional: 'update_field',
  set_field_optional: 'update_field',
  unset_required: 'update_field',
  clear_required: 'update_field',
  remove_required: 'update_field',
  set_not_required: 'update_field',
  make_optional: 'update_field',
  delete_last_added_batch: 'delete_batch',
  delete_batch: 'delete_batch',
  batch_delete: 'delete_batch',
  remove_last_added_batch: 'delete_batch',
  undo: 'undo',
  redo: 'redo',
  create_form: 'create_form',
  update_layout: 'update_layout',
};

function isRecord(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object';
}

function readActionKind(raw: Record<string, unknown>): AiActionKind {
  const type = String(raw.type || raw.action || raw.name || '')
    .trim()
    .toLowerCase();
  return ACTION_KIND_MAP[type] || 'unknown';
}

const OPTIONAL_ACTION_TYPES = new Set([
  'set_optional',
  'set_field_optional',
  'unset_required',
  'clear_required',
  'remove_required',
  'set_not_required',
  'make_optional',
]);

function readTruthyFlag(value: unknown): boolean | undefined {
  if (value === true || value === 1 || value === '1' || value === 'true') return true;
  if (value === false || value === 0 || value === '0' || value === 'false') return false;
  return undefined;
}

function readActionRequired(
  raw: Record<string, unknown>,
  resolvedKind: AiActionKind,
  rawType: string,
): boolean | undefined {
  if (resolvedKind !== 'update_field') return undefined;

  const optionalFlag = readTruthyFlag(raw.optional);
  if (optionalFlag === true) return false;
  if (optionalFlag === false) return true;

  const requiredFlag = readTruthyFlag(raw.required);
  if (requiredFlag !== undefined) return requiredFlag;

  if (OPTIONAL_ACTION_TYPES.has(rawType)) return false;
  if (rawType === 'set_required' || rawType === 'set_field_required') return true;

  return undefined;
}

function mapSubformFieldSpecItem(item: unknown): ParsedSubformFieldSpec | null {
  if (typeof item === 'string') {
    const label = item.trim();
    return label ? { label } : null;
  }
  if (!isRecord(item)) return null;
  const label = String(item.label || item.name || item.title || '').trim();
  if (!label) return null;
  const type = String(item.type || item.component || item.field_type || '').trim();
  return type ? { label, type } : { label };
}

function readSubformFieldSpecs(raw: Record<string, unknown>): ParsedSubformFieldSpec[] {
  const sources = [raw.fields, raw.columns, raw.children, raw.child_fields, raw.childFields];
  for (const source of sources) {
    if (!Array.isArray(source) || !source.length) {
      // try next source
    } else {
      const specs = source
        .map((item) => mapSubformFieldSpecItem(item))
        .filter((item): item is ParsedSubformFieldSpec => Boolean(item));
      if (specs.length) return specs;
    }
  }
  return [];
}

function readActionLabels(
  raw: Record<string, unknown>,
  kind: AiActionKind,
  subformContainerLabel: string,
): string[] {
  if (kind === 'append_subform') {
    return subformContainerLabel ? [subformContainerLabel] : [];
  }
  return readLabels(raw);
}

function resolveParsedActionKind(kind: AiActionKind, fieldType: string): AiActionKind {
  if (
    (kind === 'append_field' || kind === 'unknown') &&
    ['subform', 'relation_subtable', 'sub_table', 'subtable'].includes(fieldType)
  ) {
    return 'append_subform';
  }
  return kind;
}

function readParsedActionLabel(options: {
  resolvedKind: AiActionKind;
  raw: Record<string, unknown>;
  subformContainerLabel: string;
  labels: string[];
}): string | undefined {
  const { resolvedKind, raw, subformContainerLabel, labels } = options;
  if (resolvedKind === 'append_subform') {
    return subformContainerLabel || undefined;
  }
  if (resolvedKind === 'append_subform_field') {
    return String(raw.label || raw.field_label || raw.name || '').trim() || labels[0];
  }
  return (
    labels[0] ||
    String(raw.subform_label || raw.subformLabel || raw.name || raw.title || '').trim() ||
    undefined
  );
}

function readActionTargetIndex(raw: Record<string, unknown>): number | undefined {
  if (typeof raw.target_index === 'number') return raw.target_index;
  if (typeof raw.index === 'number') return raw.index;
  return undefined;
}

function readActionFieldType(raw: Record<string, unknown>, kind: AiActionKind): string {
  return String(raw.field_type || raw.fieldType || (kind === 'append_field' ? '' : raw.type) || '')
    .trim()
    .toLowerCase();
}

function readActionSubformLabel(
  raw: Record<string, unknown>,
  kind: AiActionKind,
  subformContainerLabel: string,
): string {
  return String(
    raw.subform_label ||
      raw.subformLabel ||
      raw.parent_label ||
      raw.parentLabel ||
      (kind === 'append_subform' ? subformContainerLabel : ''),
  ).trim();
}

function buildParsedAiAction(options: {
  kind: AiActionKind;
  raw: Record<string, unknown>;
  rawType: string;
  subformContainerLabel: string;
  labels: string[];
  fieldType: string;
  subformFields: ParsedSubformFieldSpec[];
  resolvedKind: AiActionKind;
}): ParsedAiAction {
  const {
    kind,
    raw,
    rawType,
    subformContainerLabel,
    labels,
    fieldType,
    subformFields,
    resolvedKind,
  } = options;
  return {
    kind: resolvedKind,
    label: readParsedActionLabel({ resolvedKind, raw, subformContainerLabel, labels }),
    labels: labels.length ? labels : undefined,
    anchorLabel:
      String(
        raw.anchor_label || raw.anchorLabel || raw.after_label || raw.afterLabel || '',
      ).trim() || undefined,
    required: readActionRequired(raw, resolvedKind, rawType),
    targetIndex: readActionTargetIndex(raw),
    batchTarget: String(raw.batch || raw.batch_id || raw.target || '').trim() || undefined,
    fieldType: fieldType || undefined,
    subformLabel: readActionSubformLabel(raw, kind, subformContainerLabel) || undefined,
    subformFields: subformFields.length ? subformFields : undefined,
  };
}

function mapRawAgentAction(raw: Record<string, unknown>): ParsedAiAction {
  const rawType = String(raw.type || raw.action || raw.name || '')
    .trim()
    .toLowerCase();
  const kind = readActionKind(raw);
  const subformContainerLabel = String(
    raw.label || raw.name || raw.title || raw.subform_label || raw.subformLabel || '',
  ).trim();
  const labels = readActionLabels(raw, kind, subformContainerLabel);
  const fieldType = readActionFieldType(raw, kind);
  const subformFields = readSubformFieldSpecs(raw);
  const resolvedKind = resolveParsedActionKind(kind, fieldType);
  return buildParsedAiAction({
    kind,
    raw,
    rawType,
    subformContainerLabel,
    labels,
    fieldType,
    subformFields,
    resolvedKind,
  });
}

function readLabels(raw: Record<string, unknown>): string[] {
  const fromFields = raw.fields;
  if (Array.isArray(fromFields)) {
    return fromFields
      .map((item) => {
        if (typeof item === 'string') return item.trim();
        if (isRecord(item)) return String(item.label || item.name || item.title || '').trim();
        return '';
      })
      .filter(Boolean);
  }

  const single = String(
    raw.field_label ||
      raw.label ||
      raw.field ||
      raw.name ||
      raw.field_id ||
      raw.fieldId ||
      raw.target ||
      '',
  ).trim();
  return single ? [single] : [];
}

export function parseAgentActions(actions: unknown[] | undefined): ParsedAiAction[] {
  if (!Array.isArray(actions)) return [];

  return actions
    .filter(isRecord)
    .map((raw) => mapRawAgentAction(raw))
    .filter((item) => item.kind !== 'unknown' || item.label || item.labels?.length);
}

export function compressAiReplyDisplay(reply: string): string {
  const text = reply
    .trim()
    .replace(/^已为你/, '已')
    .replace(/\s*·\s*已更新画布$/u, '')
    .replace(/[。.!！]+$/, '');

  const countedAddMatch = text.match(/^已添加(?:了)?(.+?)([一二两三四五六七八九十]|\d+)个字段$/);
  if (countedAddMatch) {
    const names = countedAddMatch[1]
      .split(/[、,，和与及]/)
      .map((item) => item.trim())
      .filter(Boolean);
    const countToken = countedAddMatch[2];
    const countMap: Record<string, number> = { 一: 1, 二: 2, 两: 2, 三: 3, 四: 4, 五: 5 };
    const count = countMap[countToken] ?? (Number(countToken) || names.length);
    if (names.length >= 2) {
      return `已添加 ${count} 个字段：${names.join('、')}`;
    }
  }

  const listedAddMatch = text.match(/^已添加(?:了)?(.+?)字段$/);
  if (listedAddMatch) {
    const body = listedAddMatch[1].trim();
    const names = body
      .split(/[、,，和与及]/)
      .map((item) => item.trim())
      .filter(Boolean);
    if (names.length >= 2) {
      return `已添加 ${names.length} 个字段：${names.join('、')}`;
    }
    if (names.length === 1) {
      return `已添加 ${names[0]} 字段`;
    }
  }

  return text;
}

function uniqueLabels(labels: string[]): string[] {
  return [...new Set(labels.map((item) => item.trim()).filter(Boolean))];
}

function summarizeAppendActions(actions: ParsedAiAction[]): string | null {
  const appendLabels = uniqueLabels(
    actions
      .filter((item) => item.kind === 'append_field')
      .flatMap((item) => item.labels || (item.label ? [item.label] : [])),
  );
  if (appendLabels.length === 1) return `已添加 ${appendLabels[0]} 字段`;
  if (appendLabels.length > 1) {
    return `已添加 ${appendLabels.length} 个字段：${appendLabels.join('、')}`;
  }
  return null;
}

function summarizeDeleteActions(actions: ParsedAiAction[]): string | null {
  const deleteLabels = uniqueLabels(
    actions
      .filter((item) => item.kind === 'delete_field')
      .flatMap((item) => item.labels || (item.label ? [item.label] : [])),
  );
  if (deleteLabels.length === 1) return `已删除 ${deleteLabels[0]} 字段`;
  if (deleteLabels.length > 1) {
    return `已删除 ${deleteLabels.length} 个字段：${deleteLabels.join('、')}`;
  }
  return null;
}

function summarizeMoveAction(actions: ParsedAiAction[]): string | null {
  const moveAction = actions.find((item) => item.kind === 'move_field');
  if (!moveAction?.label) return null;
  if (moveAction.anchorLabel) {
    return `已将「${moveAction.label}」移动到「${moveAction.anchorLabel}」后面`;
  }
  if (typeof moveAction.targetIndex === 'number') {
    return `已将「${moveAction.label}」移动到第 ${moveAction.targetIndex + 1} 位`;
  }
  return `已移动 ${moveAction.label} 字段`;
}

function summarizeBatchDeleteAction(actions: ParsedAiAction[]): string | null {
  const batchDelete = actions.find((item) => item.kind === 'delete_batch');
  if (!batchDelete) return null;
  const count = batchDelete.labels?.length;
  if (count && count > 1) {
    return `已删除刚才添加的 ${count} 个字段：${batchDelete.labels!.join('、')}`;
  }
  return '已删除刚才添加的字段';
}

function summarizeUpdateAction(actions: ParsedAiAction[]): string | null {
  const updateAction = actions.find((item) => item.kind === 'update_field');
  if (!updateAction?.label) return null;
  if (updateAction.required === false) return `已将 ${updateAction.label} 设为非必填`;
  if (updateAction.required === true) return `已将 ${updateAction.label} 设为必填`;
  return `已更新 ${updateAction.label} 字段`;
}

export function buildActionSummaryText(actions: ParsedAiAction[]): string | null {
  if (!actions.length) return null;

  const appendSummary = summarizeAppendActions(actions);
  if (appendSummary) return appendSummary;

  const subformAction = actions.find((item) => item.kind === 'append_subform');
  if (subformAction?.subformFields?.length) {
    const childLabels = uniqueLabels(subformAction.subformFields.map((field) => field.label));
    const subformLabel = subformAction.label || '子表';
    return `已添加 ${subformLabel}：${childLabels.join('、')}`;
  }

  const deleteSummary = summarizeDeleteActions(actions);
  if (deleteSummary) return deleteSummary;

  const batchDeleteSummary = summarizeBatchDeleteAction(actions);
  if (batchDeleteSummary) return batchDeleteSummary;

  const moveSummary = summarizeMoveAction(actions);
  if (moveSummary) return moveSummary;

  const updateSummary = summarizeUpdateAction(actions);
  if (updateSummary) return updateSummary;

  if (actions.some((item) => item.kind === 'update_layout')) return '已更新画布';

  if (actions.some((item) => item.kind === 'undo')) return '已撤销上一步操作';
  if (actions.some((item) => item.kind === 'redo')) return '已重做上一步操作';
  if (actions.some((item) => item.kind === 'create_form')) return '已创建表单';

  return null;
}

function normalizeForCompare(text: string): string {
  return text
    .replace(/\s+/g, '')
    .replace(/[·.。\s]/g, '')
    .toLowerCase();
}

function isRedundantReply(reply: string, summary: string): boolean {
  const normalizedReply = normalizeForCompare(reply);
  const normalizedSummary = normalizeForCompare(summary);
  if (!normalizedReply || !normalizedSummary) return false;
  if (normalizedReply === normalizedSummary) return true;
  if (normalizedReply.includes(normalizedSummary) || normalizedSummary.includes(normalizedReply)) {
    return true;
  }
  const replyVerb = normalizedReply.slice(0, 6);
  const summaryVerb = normalizedSummary.slice(0, 6);
  return replyVerb === summaryVerb && replyVerb.startsWith('已');
}

function inferBatchAddFromPrompt(userPrompt: string, reply: string): string | null {
  const lines = userPrompt
    .split(/\r?\n/)
    .map((line) => line.trim())
    .filter(Boolean);
  if (lines.length < 2) return null;
  if (!/添加|增加|字段/.test(userPrompt)) return null;

  const labels = lines
    .map((line) => line.replace(/^(添加|增加|新建|创建)\s*/u, '').trim())
    .filter(Boolean);
  if (labels.length < 2) return null;
  if (/已添加/.test(reply)) return null;
  return `已添加 ${labels.length} 个字段：${labels.join('、')}`;
}

/** 根据用户输入推断成功提示（无 actions 时兜底） */
export function inferSuccessTextFromPrompt(userPrompt: string): string | null {
  const text = userPrompt.trim();
  if (!text) return null;

  if (/^(生成|创建|新建).*(表单|表)/u.test(text)) return '已创建表单';
  if (/优化.*表单/u.test(text)) return '已优化当前表单';
  if (/补全.*(缺失)?字段/u.test(text)) return '已补全当前表单缺失字段';

  const multiAdd = text.match(/^添加[：:]?\s*(.+)$/u);
  if (multiAdd) {
    const names = multiAdd[1]
      .split(/[、,，和与及]/)
      .map((item) => item.trim())
      .filter(Boolean);
    if (names.length > 1) return `已添加 ${names.length} 个字段：${names.join('、')}`;
    if (names.length === 1) return `已添加 ${names[0]} 字段`;
  }

  const deleteMatch = text.match(/^删除/u);
  if (deleteMatch) return '已删除字段';

  const moveMatch = text.match(/把(.+?)移动到(.+?)后面/u);
  if (moveMatch) {
    const label = moveMatch[1].trim();
    const anchor = moveMatch[2].trim();
    if (label && anchor) return `已将「${label}」移动到「${anchor}」后面`;
  }

  return null;
}

function hasExplicitOperationText(text: string): boolean {
  return /已(创建表单|添加|删除|移动|更新|优化|补全)/u.test(text);
}

export function buildAssistantDisplayText(options: {
  reply: string;
  actions?: unknown[];
  userPrompt?: string;
}): string {
  const actionSummary = buildActionSummaryText(parseAgentActions(options.actions));
  const compressedReply = compressAiReplyDisplay(options.reply || '已完成');

  if (actionSummary) {
    if (isRedundantReply(compressedReply, actionSummary)) {
      return actionSummary;
    }
    return actionSummary;
  }

  const batchHint = options.userPrompt
    ? inferBatchAddFromPrompt(options.userPrompt, compressedReply)
    : null;
  if (batchHint) return batchHint;

  const promptHint = options.userPrompt ? inferSuccessTextFromPrompt(options.userPrompt) : null;
  if (
    promptHint &&
    (compressedReply === '已完成' || isRedundantReply(compressedReply, promptHint))
  ) {
    return promptHint;
  }

  if (promptHint && /已(生成|创建|更新|完成)/u.test(compressedReply)) {
    return promptHint;
  }

  return compressedReply;
}

export function appendCanvasSyncHint(
  text: string,
  sync: { canvasSynced: boolean; syncFailed: boolean },
): string {
  const base = text
    .replace(/\s*·\s*已更新画布$/u, '')
    .replace(/\s*·\s*画布同步失败，请手动导入$/u, '')
    .trim();

  if (sync.syncFailed) return `${base} · 画布同步失败，请手动导入`;
  if (sync.canvasSynced && !hasExplicitOperationText(base)) {
    return `${base} · 已更新画布`;
  }
  return base;
}

const FIELD_TYPE_SHORT_LABEL: Record<string, string> = {
  input_text: '文本',
  textarea: '多行文本',
  number: '数字',
  date_time: '日期',
  date_range: '日期范围',
  radio: '单选',
  checkbox: '复选',
  select: '下拉',
  multi_select: '下拉多选',
  member_picker: '人员',
  member_multi: '人员多选',
  department_picker: '部门',
  department_multi: '部门多选',
  subform: '子表单',
  attachment: '附件',
  image_upload: '图片',
  rich_text: '富文本',
  divider: '分割线',
  serial_number: '流水号',
  tabs: '标签页',
  select_data: '选择数据',
  query: '查询',
};

export function buildFieldSummaryText(
  fields: Array<{ label: string; type: string; parentId?: string }>,
  title?: string,
): string {
  const topFields = fields.filter((f) => !f.parentId);
  if (!topFields.length) return '';

  const header = title ? `已创建「${title}」。` : '已创建表单。';
  const lines = topFields.slice(0, 12).map((f) => {
    const typeLabel = FIELD_TYPE_SHORT_LABEL[f.type] || f.type;
    return `✓ ${f.label}（${typeLabel}）`;
  });
  const suffix = topFields.length > 12 ? `\n…共 ${topFields.length} 个字段` : '';
  return `${header}\n\n${lines.join('\n')}${suffix}`;
}

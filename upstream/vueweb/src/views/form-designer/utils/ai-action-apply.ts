import type { ParsedAiAction } from './ai-chat-display';
import { isSubformIntent } from './ai-create-form-intent';
import { type WorkspaceField, createWorkspaceField } from './ai-form-schema-context';
import type { AiDslDesignerSchema } from './llm-updated-schema-adapter';

function normalizeMatchText(text: string): string {
  return text.trim().toLowerCase().replace(/\s+/g, '');
}

function readFieldMatchValues(field: WorkspaceField): string[] {
  const record = field as Record<string, unknown>;
  return [
    field.id,
    field.label,
    field.key,
    field.field,
    String(record.schemaFieldId || ''),
    String(record.schemaFieldCode || ''),
  ]
    .map((item) => normalizeMatchText(String(item || '')))
    .filter(Boolean);
}

/** 统一匹配系统模板 / AI / 手动字段 */
export function findWorkspaceFieldIndex(fields: WorkspaceField[], query: string): number {
  const normalizedQuery = normalizeMatchText(query);
  if (!normalizedQuery) return -1;

  const exactIdx = fields.findIndex((field) =>
    readFieldMatchValues(field).includes(normalizedQuery),
  );
  if (exactIdx >= 0) return exactIdx;

  return fields.findIndex((field) => {
    const label = normalizeMatchText(field.label);
    return label.includes(normalizedQuery) || normalizedQuery.includes(label);
  });
}

function inferFieldTypeFromLabel(label: string): string {
  const text = label.toLowerCase();
  if (/手机|电话|手机号/.test(text)) return 'input_text';
  if (/邮箱|邮件/.test(text)) return 'input_text';
  if (/时间|日期/.test(text)) return 'date_time';
  if (/数量|金额|天数|数字/.test(text)) return 'number';
  if (/照片|图片/.test(text)) return 'image_upload';
  if (/附件|文件/.test(text)) return 'attachment';
  if (/描述|备注|内容|说明/.test(text)) return 'textarea';
  return 'input_text';
}

function cleanMutationLabel(label: string): string {
  return label
    .trim()
    .replace(/^(一个|字段|项)$/u, '')
    .replace(/字段$/u, '')
    .trim();
}

function splitMutationLabels(text: string): string[] {
  return text
    .split(/[、,，和与及]/)
    .map((item) => cleanMutationLabel(item))
    .filter(Boolean);
}

function pushRequiredUpdates(actions: ParsedAiAction[], labels: string[], required: boolean): void {
  const names = labels.flatMap((item) => splitMutationLabels(item));
  for (const name of names) {
    actions.push({ kind: 'update_field', label: name, required });
  }
}

const OPTIONAL_UNSET_MARKERS =
  /非必填|不必填|选填|可选|不(?:需要|用|要)必填|取消必填|去掉.+必填|.+去掉必填/u;

function inferOptionalUnsetFromPrompt(text: string): ParsedAiAction[] | null {
  if (text.startsWith('删除')) return null;

  if (/^全部(?:字段)?/u.test(text) && OPTIONAL_UNSET_MARKERS.test(text)) {
    return [{ kind: 'update_field', label: '__all_fields__', required: false }];
  }

  if (/^去掉(?:全部|所有)?(?:字段)?必填$/u.test(text)) {
    return [{ kind: 'update_field', label: '__all_fields__', required: false }];
  }

  const actions: ParsedAiAction[] = [];
  const optionalPatterns = [
    /^把(.+?)改为(?:非必填|不必填|选填|可选)$/u,
    /^把(.+?)改成(?:非必填|不必填|选填|可选)$/u,
    /^把(.+?)设置为?(?:非必填|不必填|选填|可选)$/u,
    /^把(.+?)设为(?:非必填|不必填|选填|可选)$/u,
    /^把(.+?)改成非必填$/u,
    /^把(.+?)取消必填$/u,
    /^取消(.+?)的必填$/u,
    /^去掉(.+?)的必填$/u,
    /^去掉(.+?)必填$/u,
    /^去掉(.+?)字段必填$/u,
    /^(.+?)去掉必填$/u,
    /^取消(.+?)(?:字段)?(?:的)?必填$/u,
    /^去掉(.+?)(?:字段)?(?:的)?必填$/u,
    /^(.+?)不需要必填$/u,
    /^(.+?)不必填$/u,
    /^(.+?)改为(?:非必填|不必填|选填|可选)$/u,
    /^(.+?)改成(?:非必填|不必填|选填|可选)$/u,
    /^(.+?)改为选填$/u,
    /^(.+?)改成选填$/u,
  ];

  for (const pattern of optionalPatterns) {
    const match = text.match(pattern);
    if (match?.[1]) {
      pushRequiredUpdates(actions, [match[1]], false);
      if (actions.length) return actions;
    }
  }

  return null;
}

function inferRequiredSetFromPrompt(text: string): ParsedAiAction[] | null {
  if (/^全部(?:字段)?/u.test(text) && /必填/u.test(text) && !OPTIONAL_UNSET_MARKERS.test(text)) {
    return [{ kind: 'update_field', label: '__all_fields__', required: true }];
  }

  const actions: ParsedAiAction[] = [];
  const requiredPatterns = [
    /^把(.+?)改成必填$/u,
    /^把(.+?)设为必填$/u,
    /^把(.+?)设置为必填$/u,
    /^(.+?)改为必填$/u,
    /^(.+?)改成必填$/u,
  ];

  for (const pattern of requiredPatterns) {
    const match = text.match(pattern);
    if (match?.[1]) {
      pushRequiredUpdates(actions, [match[1]], true);
      if (actions.length) return actions;
    }
  }

  return null;
}

function readActionTargetLabels(action: ParsedAiAction): string[] {
  if (action.labels?.length) {
    return action.labels.map((item) => cleanMutationLabel(item)).filter(Boolean);
  }
  if (action.label && action.label !== '__all_fields__') {
    return [cleanMutationLabel(action.label)];
  }
  return [];
}

function labelMatchesDeleteTarget(target: string, deleteLabel: string): boolean {
  const normalizedTarget = normalizeMatchText(target);
  const normalizedDelete = normalizeMatchText(deleteLabel);
  if (!normalizedTarget || !normalizedDelete) return false;
  return (
    normalizedTarget === normalizedDelete ||
    normalizedTarget.includes(normalizedDelete) ||
    normalizedDelete.includes(normalizedTarget)
  );
}

function conflictsWithDeleteIntent(action: ParsedAiAction, deleteLabels: string[]): boolean {
  if (action.kind !== 'update_field') return false;
  const targets = readActionTargetLabels(action);
  if (!targets.length) return false;
  return targets.some((target) =>
    deleteLabels.some((deleteLabel) => labelMatchesDeleteTarget(target, deleteLabel)),
  );
}

/** 用户明确说「删除」时，以 prompt 推断的删除为准，避免 LLM 返回 remove_required 等动作抢占。 */
export function mergeActionsWithDeleteIntent(
  llmActions: ParsedAiAction[],
  userPrompt: string,
): ParsedAiAction[] {
  const inferredDeletes = inferMutationsFromPrompt(userPrompt).filter(
    (action) => action.kind === 'delete_field',
  );
  if (!inferredDeletes.length) return llmActions;

  const deleteLabels = inferredDeletes.flatMap((action) => readActionTargetLabels(action));
  const kept = llmActions.filter((action) => {
    if (action.kind === 'delete_field' || action.kind === 'delete_batch') return false;
    return !conflictsWithDeleteIntent(action, deleteLabels);
  });

  return [...inferredDeletes, ...kept];
}

function conflictsWithRequiredUpdate(
  action: ParsedAiAction,
  updateTargets: string[],
  allFields = false,
): boolean {
  if (action.kind !== 'update_field' || action.required === undefined) return false;
  if (allFields) return true;
  const targets = readActionTargetLabels(action);
  return targets.some((target) =>
    updateTargets.some((updateTarget) => labelMatchesDeleteTarget(target, updateTarget)),
  );
}

/** 用户明确说取消/设置必填时，以 prompt 推断为准，避免 LLM 返回无 required 的 update_field 抢占。 */
export function mergeActionsWithPromptInference(
  llmActions: ParsedAiAction[],
  userPrompt: string,
): ParsedAiAction[] {
  const inferred = inferMutationsFromPrompt(userPrompt);
  const inferredDeletes = inferred.filter((action) => action.kind === 'delete_field');
  if (inferredDeletes.length) {
    return mergeActionsWithDeleteIntent(llmActions, userPrompt);
  }

  const inferredRequiredUpdates = inferred.filter(
    (action) => action.kind === 'update_field' && action.required !== undefined,
  );
  if (!inferredRequiredUpdates.length) return llmActions;

  const allFieldsUpdate = inferredRequiredUpdates.find(
    (action) => action.label === '__all_fields__',
  );
  if (allFieldsUpdate) {
    const kept = llmActions.filter(
      (action) => action.kind !== 'update_field' || action.required === undefined,
    );
    return [allFieldsUpdate, ...kept];
  }

  const updateTargets = inferredRequiredUpdates.flatMap((action) => readActionTargetLabels(action));
  const kept = llmActions.filter((action) => !conflictsWithRequiredUpdate(action, updateTargets));
  const nonRequiredUpdates = kept.filter(
    (action) => !(action.kind === 'update_field' && action.required !== undefined),
  );

  return [...inferredRequiredUpdates, ...nonRequiredUpdates];
}

export function inferMutationsFromPrompt(prompt: string): ParsedAiAction[] {
  const text = prompt.trim();
  if (!text) return [];

  const actions: ParsedAiAction[] = [];

  const deleteMatch = text.match(/^删除[：:]?\s*(.+)$/u);
  if (deleteMatch) {
    const names = splitMutationLabels(deleteMatch[1]);
    for (const name of names) {
      actions.push({ kind: 'delete_field', label: name });
    }
    if (actions.length) return actions;
  }

  const addMatch = text.match(/^添加[：:]?\s*(.+?)(?:字段)?$/u);
  if (addMatch) {
    actions.push({ kind: 'append_field', label: cleanMutationLabel(addMatch[1]) });
    return actions;
  }

  const moveMatch = text.match(/把(.+?)移动到(.+?)后面/u);
  if (moveMatch) {
    actions.push({
      kind: 'move_field',
      label: cleanMutationLabel(moveMatch[1]),
      anchorLabel: cleanMutationLabel(moveMatch[2]),
    });
    return actions;
  }

  const optionalActions = inferOptionalUnsetFromPrompt(text);
  if (optionalActions?.length) return optionalActions;

  const requiredActions = inferRequiredSetFromPrompt(text);
  if (requiredActions?.length) return requiredActions;

  return actions;
}

function moveFieldAfter(
  fields: WorkspaceField[],
  label: string,
  anchorLabel: string,
): WorkspaceField[] {
  const fromIdx = findWorkspaceFieldIndex(fields, label);
  const anchorIdx = findWorkspaceFieldIndex(fields, anchorLabel);
  if (fromIdx < 0 || anchorIdx < 0) return fields;

  const next = [...fields];
  const [movingField] = next.splice(fromIdx, 1);
  const anchorIdxAfterRemoval = findWorkspaceFieldIndex(next, anchorLabel);
  if (anchorIdxAfterRemoval < 0 || !movingField) return fields;

  next.splice(anchorIdxAfterRemoval + 1, 0, movingField);
  return next;
}

function schemasEqual(a: WorkspaceField[], b: WorkspaceField[]): boolean {
  if (a.length !== b.length) return false;
  return a.every((field, index) => {
    const other = b[index];
    return (
      field.id === other.id &&
      field.label === other.label &&
      field.required === other.required &&
      field.type === other.type
    );
  });
}

function readMutationActionLabels(action: ParsedAiAction): string[] {
  if (action.labels?.length) return action.labels;
  if (action.label) return [action.label];
  return [];
}

function applyDeleteFieldAction(
  fieldSchema: WorkspaceField[],
  action: ParsedAiAction,
): { fieldSchema: WorkspaceField[]; messages: string[] } {
  const labels = readMutationActionLabels(action);
  if (!labels.length) return { fieldSchema, messages: [] };

  let nextSchema = fieldSchema;
  const messages: string[] = [];
  for (const rawLabel of labels) {
    const label = cleanMutationLabel(rawLabel);
    if (label) {
      const idx = findWorkspaceFieldIndex(nextSchema, label);
      if (idx >= 0) {
        const deletedLabel = nextSchema[idx]?.label || label;
        nextSchema = nextSchema.filter((_, index) => index !== idx);
        messages.push(`已删除 ${deletedLabel} 字段`);
      }
    }
  }
  return { fieldSchema: nextSchema, messages };
}

function applyAppendFieldAction(
  fieldSchema: WorkspaceField[],
  action: ParsedAiAction,
): { fieldSchema: WorkspaceField[]; messages: string[] } {
  let labels: string[] = [];
  if (action.labels?.length) {
    labels = action.labels;
  } else if (action.label) {
    labels = [action.label];
  }
  let nextSchema = fieldSchema;
  const messages: string[] = [];
  for (const rawLabel of labels) {
    const label = cleanMutationLabel(rawLabel);
    if (!label) {
      // skip empty label
    } else {
      nextSchema = [
        ...nextSchema,
        createWorkspaceField({
          label,
          type: inferFieldTypeFromLabel(label),
        }),
      ];
      messages.push(`已添加 ${label} 字段`);
    }
  }
  return { fieldSchema: nextSchema, messages };
}

function applyMoveFieldAction(
  fieldSchema: WorkspaceField[],
  action: ParsedAiAction,
): { fieldSchema: WorkspaceField[]; message?: string } {
  if (!action.label || !action.anchorLabel) return { fieldSchema };
  const nextFields = moveFieldAfter(fieldSchema, action.label, action.anchorLabel);
  if (schemasEqual(nextFields, fieldSchema)) return { fieldSchema };
  return {
    fieldSchema: nextFields,
    message: `已将「${action.label}」移动到「${action.anchorLabel}」后面`,
  };
}

function applyUpdateFieldAction(
  fieldSchema: WorkspaceField[],
  action: ParsedAiAction,
): { fieldSchema: WorkspaceField[]; messages: string[] } {
  if (action.required === undefined) return { fieldSchema, messages: [] };

  if (action.label === '__all_fields__') {
    const requiredText = action.required ? '必填' : '非必填';
    return {
      fieldSchema: fieldSchema.map((field) => ({ ...field, required: action.required! })),
      messages: [`已将全部字段设为${requiredText}`],
    };
  }

  const labels = readMutationActionLabels(action);
  if (!labels.length) return { fieldSchema, messages: [] };

  let nextSchema = fieldSchema;
  const messages: string[] = [];
  const requiredText = action.required ? '必填' : '非必填';

  for (const rawLabel of labels) {
    const label = cleanMutationLabel(rawLabel);
    if (label) {
      const idx = findWorkspaceFieldIndex(nextSchema, label);
      if (idx >= 0) {
        const fieldLabel = nextSchema[idx]?.label || label;
        nextSchema = nextSchema.map((field, index) =>
          index === idx ? { ...field, required: action.required! } : field,
        );
        messages.push(`已将 ${fieldLabel} 设为${requiredText}`);
      }
    }
  }

  return { fieldSchema: nextSchema, messages };
}

export function applyAgentActionsToDslSchema(
  schema: AiDslDesignerSchema,
  actions: ParsedAiAction[],
  userPrompt?: string,
): { schema: AiDslDesignerSchema; changed: boolean; messages: string[] } {
  const promptText = userPrompt || '';
  let promptActions = actions.length ? mergeActionsWithPromptInference(actions, promptText) : [];

  if (!promptActions.length) {
    promptActions = isSubformIntent(promptText) ? [] : inferMutationsFromPrompt(promptText);
  }
  if (!promptActions.length) {
    return { schema, changed: false, messages: [] };
  }

  let fieldSchema = [...schema.fieldSchema];
  const messages: string[] = [];

  for (const action of promptActions) {
    if (action.kind === 'delete_field' || action.kind === 'delete_batch') {
      const result = applyDeleteFieldAction(fieldSchema, action);
      fieldSchema = result.fieldSchema;
      messages.push(...result.messages);
    } else if (action.kind === 'append_field') {
      const result = applyAppendFieldAction(fieldSchema, action);
      fieldSchema = result.fieldSchema;
      messages.push(...result.messages);
    } else if (action.kind === 'move_field') {
      const result = applyMoveFieldAction(fieldSchema, action);
      fieldSchema = result.fieldSchema;
      if (result.message) messages.push(result.message);
    } else if (action.kind === 'update_field') {
      const result = applyUpdateFieldAction(fieldSchema, action);
      fieldSchema = result.fieldSchema;
      messages.push(...result.messages);
    }
  }

  const changed = !schemasEqual(fieldSchema, schema.fieldSchema);
  if (!changed) {
    return { schema, changed: false, messages: [] };
  }

  return {
    schema: {
      ...schema,
      fieldSchema,
    },
    changed: true,
    messages,
  };
}

export function buildLocalMutationReply(messages: string[], fallback?: string): string {
  if (messages.length === 1) return messages[0]!;
  if (messages.length > 1) return messages.join('；');
  return fallback || '已完成';
}

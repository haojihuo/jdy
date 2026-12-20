import type { ParsedAiAction } from './ai-chat-display';
import { isCreateFormIntent, isSubformIntent } from './ai-create-form-intent';
import { mergeSubformsIntoDslSchema } from './ai-subform-apply';
import { inferMutationsFromPrompt } from './ai-action-apply';
import type { AiDslDesignerSchema } from './llm-updated-schema-adapter';
import {
  adaptLlmUpdatedSchema,
  extractSubformFieldsFromUpdatedSchema,
  hasNonEmptyUpdatedSchemaFields,
} from './llm-updated-schema-adapter';

export type LlmResponseApplyMode = 'create_form' | 'incremental' | 'none';

const INCREMENTAL_ACTION_KINDS = new Set<ParsedAiAction['kind']>([
  'append_field',
  'append_subform',
  'append_subform_field',
  'delete_field',
  'move_field',
  'update_field',
  'delete_batch',
]);

export function collectEffectiveAiActions(
  actions: ParsedAiAction[],
  userPrompt: string,
): ParsedAiAction[] {
  if (actions.length) return actions;
  if (isSubformIntent(userPrompt)) return [];
  return inferMutationsFromPrompt(userPrompt);
}

/** 纯子表指令下剔除 create_form，避免误走整表覆盖；首行是创建整表意图时保留。 */
export function stripCreateFormActionsForSubformIntent(
  actions: ParsedAiAction[],
  userPrompt: string,
): ParsedAiAction[] {
  if (isCreateFormIntent(userPrompt)) return actions;
  if (!isSubformIntent(userPrompt)) return actions;
  return actions.filter((action) => action.kind !== 'create_form');
}

export function resolveLlmResponseApplyMode(options: {
  actions: ParsedAiAction[];
  userPrompt: string;
  hasUpdatedSchema: boolean;
}): LlmResponseApplyMode {
  const effectiveActions = stripCreateFormActionsForSubformIntent(
    collectEffectiveAiActions(options.actions, options.userPrompt),
    options.userPrompt,
  );

  if (effectiveActions.some((action) => action.kind === 'create_form')) {
    return 'create_form';
  }

  if (isCreateFormIntent(options.userPrompt)) {
    return 'create_form';
  }

  if (isSubformIntent(options.userPrompt)) {
    if (effectiveActions.some((action) => INCREMENTAL_ACTION_KINDS.has(action.kind))) {
      return 'incremental';
    }
    if (options.hasUpdatedSchema || effectiveActions.length > 0) {
      return 'incremental';
    }
    return 'none';
  }

  if (effectiveActions.some((action) => INCREMENTAL_ACTION_KINDS.has(action.kind))) {
    return 'incremental';
  }

  if (options.hasUpdatedSchema) {
    return 'create_form';
  }

  return effectiveActions.length ? 'incremental' : 'none';
}

function normalizeFieldLabel(label: string): string {
  return label.trim().replace(/\s+/g, '').toLowerCase();
}

function incomingCoversBaseSchema(
  base: AiDslDesignerSchema,
  incoming: AiDslDesignerSchema['fieldSchema'],
): boolean {
  if (!base.fieldSchema.length || incoming.length < base.fieldSchema.length) {
    return false;
  }
  const incomingIds = new Set(incoming.map((field) => field.id));
  const incomingLabels = new Set(incoming.map((field) => normalizeFieldLabel(field.label)));
  return base.fieldSchema.every(
    (field) => incomingIds.has(field.id) || incomingLabels.has(normalizeFieldLabel(field.label)),
  );
}

/** LLM 返回的 updated_schema 字段数少于当前画布，且均为已有字段 → 视为删除。 */
function incomingIsSubsetOfBaseSchema(
  base: AiDslDesignerSchema,
  incoming: AiDslDesignerSchema['fieldSchema'],
): boolean {
  if (!base.fieldSchema.length || !incoming.length) return false;
  if (incoming.length >= base.fieldSchema.length) return false;

  const baseIds = new Set(base.fieldSchema.map((field) => field.id));
  const baseLabels = new Set(base.fieldSchema.map((field) => normalizeFieldLabel(field.label)));

  return incoming.every((field) => {
    const id = String(field.id || '').trim();
    const label = normalizeFieldLabel(field.label);
    return (id && baseIds.has(id)) || (label && baseLabels.has(label));
  });
}

function isNonEmptyRecord(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object' && Object.keys(value).length > 0;
}

function mergeFieldSpecialSettings(
  base: Record<string, unknown> | undefined,
  incoming: Record<string, unknown> | undefined,
): Record<string, unknown> {
  if (!isNonEmptyRecord(incoming)) return base ?? {};
  if (!isNonEmptyRecord(base)) return incoming;
  return { ...base, ...incoming };
}

function mergeMatchedField(
  matched: AiDslDesignerSchema['fieldSchema'][number],
  inField: AiDslDesignerSchema['fieldSchema'][number],
): AiDslDesignerSchema['fieldSchema'][number] {
  return {
    ...matched,
    ...inField,
    id: matched.id,
    label: inField.label || matched.label,
    specialSettings: mergeFieldSpecialSettings(
      matched.specialSettings as Record<string, unknown> | undefined,
      inField.specialSettings as Record<string, unknown> | undefined,
    ),
  };
}

function reconcileIncomingSubset(
  baseFields: AiDslDesignerSchema['fieldSchema'],
  incoming: AiDslDesignerSchema['fieldSchema'],
): AiDslDesignerSchema['fieldSchema'] {
  const baseById = new Map(baseFields.map((field) => [field.id, field]));
  const baseByLabel = new Map(baseFields.map((field) => [normalizeFieldLabel(field.label), field]));
  const usedIds = new Set<string>();
  const result: AiDslDesignerSchema['fieldSchema'] = [];

  for (const inField of incoming) {
    const matched = baseById.get(inField.id) || baseByLabel.get(normalizeFieldLabel(inField.label));
    if (matched && !usedIds.has(matched.id)) {
      result.push(mergeMatchedField(matched, inField));
      usedIds.add(matched.id);
    } else if (!matched) {
      result.push(inField);
    }
  }

  return result;
}

/** 在保留画布字段元数据的前提下，合并 LLM 返回的属性更新（如 required）。 */
function reconcileIncomingCover(
  baseFields: AiDslDesignerSchema['fieldSchema'],
  incoming: AiDslDesignerSchema['fieldSchema'],
): AiDslDesignerSchema['fieldSchema'] {
  const baseById = new Map(baseFields.map((field) => [field.id, field]));
  const baseByLabel = new Map(baseFields.map((field) => [normalizeFieldLabel(field.label), field]));
  const result: AiDslDesignerSchema['fieldSchema'] = [];

  for (const inField of incoming) {
    const matched = baseById.get(inField.id) || baseByLabel.get(normalizeFieldLabel(inField.label));
    if (matched) {
      result.push(mergeMatchedField(matched, inField));
    } else {
      result.push(inField);
    }
  }

  return result;
}

/** 将 updated_schema 合并进当前画布 DSL；子表 intent 下默认仅合并子表相关字段。 */
export function mergeUpdatedSchemaIntoDslSchema(
  base: AiDslDesignerSchema,
  updatedSchema: unknown,
  options?: { subformOnly?: boolean },
): AiDslDesignerSchema {
  const adapted = adaptLlmUpdatedSchema(updatedSchema);
  if (!adapted.dslSchema?.fieldSchema.length) {
    return base;
  }

  if (options?.subformOnly) {
    const incoming = extractSubformFieldsFromUpdatedSchema(updatedSchema);
    if (!incoming.length) return base;
    return mergeSubformsIntoDslSchema(base, incoming).schema;
  }

  const incoming = adapted.dslSchema.fieldSchema;
  if (incomingCoversBaseSchema(base, incoming)) {
    return {
      ...base,
      title: adapted.dslSchema.title || base.title,
      layoutMode: adapted.dslSchema.layoutMode || base.layoutMode,
      fieldSchema: reconcileIncomingCover(base.fieldSchema, incoming),
    };
  }

  if (incomingIsSubsetOfBaseSchema(base, incoming)) {
    return {
      ...base,
      title: adapted.dslSchema.title || base.title,
      layoutMode: adapted.dslSchema.layoutMode || base.layoutMode,
      fieldSchema: reconcileIncomingSubset(base.fieldSchema, incoming),
    };
  }

  const mergedById = new Map(base.fieldSchema.map((field) => [field.id, field]));
  for (const field of incoming) {
    mergedById.set(field.id, field);
  }

  const merged: AiDslDesignerSchema['fieldSchema'] = [];
  const seen = new Set<string>();
  for (const field of base.fieldSchema) {
    merged.push(mergedById.get(field.id) ?? field);
    seen.add(field.id);
  }
  for (const field of incoming) {
    if (!seen.has(field.id)) {
      merged.push(field);
      seen.add(field.id);
    }
  }

  return {
    ...base,
    title: adapted.dslSchema.title || base.title,
    layoutMode: adapted.dslSchema.layoutMode || base.layoutMode,
    fieldSchema: merged,
  };
}

export function shouldReportEmptyLlmFields(response: {
  actions?: unknown[];
  updated_schema?: unknown;
  pending_suggestion?: unknown;
}): boolean {
  if (response.pending_suggestion) return false;
  if (hasNonEmptyUpdatedSchemaFields(response.updated_schema)) return false;
  return !Array.isArray(response.actions) || response.actions.length === 0;
}

export { hasNonEmptyUpdatedSchemaFields };

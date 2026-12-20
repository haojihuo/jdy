import type { ParsedAiAction } from './ai-chat-display';
import { parseAgentActions } from './ai-chat-display';
import { isSubformIntent } from './ai-create-form-intent';
import { type WorkspaceField, createWorkspaceField } from './ai-form-schema-context';
import type { AiDslDesignerSchema } from './llm-updated-schema-adapter';
import { extractSubformFieldsFromUpdatedSchema } from './llm-updated-schema-adapter';

export interface SubformApplyResult {
  schema: AiDslDesignerSchema;
  changed: boolean;
  reply: string | null;
}

function normalizeLabel(label: string): string {
  return label.trim().replace(/\s+/g, '').toLowerCase();
}

function inferFieldTypeFromLabel(label: string): string {
  const text = label.toLowerCase();
  if (/序列号|序号|编号/.test(text)) return 'number';
  if (/手机|电话|手机号/.test(text)) return 'input_text';
  if (/邮箱|邮件/.test(text)) return 'input_text';
  if (/时间|日期/.test(text)) return 'date_time';
  if (/数量|金额|天数|数字/.test(text)) return 'number';
  if (/名称|姓名/.test(text)) return 'input_text';
  if (/照片|图片/.test(text)) return 'image_upload';
  if (/附件|文件/.test(text)) return 'attachment';
  if (/描述|备注|内容|说明/.test(text)) return 'textarea';
  return 'input_text';
}

export function inferSubformChildLabelsFromPrompt(prompt: string): string[] {
  const contentMatch =
    prompt.match(/内容有[：:为]?\s*(.+)$/u) || prompt.match(/包含[：:为]?\s*(.+)$/u);
  if (!contentMatch?.[1]) return [];
  return contentMatch[1]
    .split(/[、,，和与及\s]+/)
    .map((item) => item.trim())
    .filter(Boolean);
}

export function inferSubformLabelFromPrompt(prompt: string): string {
  const match = prompt.match(
    /(?:添加|创建|生成|追加)(?:一个)?(.+?)(?:申请单|表单)?的?子表(?:单)?/u,
  );
  if (match?.[1]) {
    const subject = match[1].replace(/申请单$/u, '').trim();
    if (subject) return `${subject}明细子表`;
  }
  return '明细子表';
}

function buildSubformFlatFields(
  subformLabel: string,
  childSpecs: Array<{ label: string; type?: string }>,
): WorkspaceField[] {
  const subform = createWorkspaceField({ label: subformLabel, type: 'subform' });
  subform.layoutSpan = 'full';
  subform.parentId = '';

  const children = childSpecs.map((spec) => {
    const child = createWorkspaceField({
      label: spec.label,
      type: spec.type || inferFieldTypeFromLabel(spec.label),
    });
    child.parentId = subform.id;
    child.layoutSpan = '1/3';
    return child;
  });

  return [subform, ...children];
}

function findRootSubformIndex(fields: WorkspaceField[], label: string): number {
  const normalized = normalizeLabel(label);
  return fields.findIndex(
    (field) =>
      field.type === 'subform' &&
      !String(field.parentId || '').trim() &&
      normalizeLabel(field.label) === normalized,
  );
}

function findChildIndex(fields: WorkspaceField[], parentId: string, label: string): number {
  const normalized = normalizeLabel(label);
  return fields.findIndex(
    (field) => field.parentId === parentId && normalizeLabel(field.label) === normalized,
  );
}

function buildSubformReplyMessage(options: {
  subformLabel: string;
  childLabels: string[];
  isMerge: boolean;
}): string {
  const names = options.childLabels.join('、');
  if (options.isMerge) {
    return `已补全 ${options.subformLabel}字段：${names}`;
  }
  return `已添加 ${options.subformLabel}：${names}`;
}

export function mergeSubformsIntoDslSchema(
  base: AiDslDesignerSchema,
  incomingSubformFlat: WorkspaceField[],
): SubformApplyResult {
  if (!incomingSubformFlat.length) {
    return { schema: base, changed: false, reply: null };
  }

  const fieldSchema = [...base.fieldSchema];
  let changed = false;
  const replyParts: string[] = [];

  const incomingRoots = incomingSubformFlat.filter(
    (field) => field.type === 'subform' && !String(field.parentId || '').trim(),
  );

  for (const incomingSubform of incomingRoots) {
    const incomingChildren = incomingSubformFlat.filter(
      (field) => field.parentId === incomingSubform.id,
    );
    const existingIdx = findRootSubformIndex(fieldSchema, incomingSubform.label);

    if (existingIdx < 0) {
      fieldSchema.push(incomingSubform, ...incomingChildren);
      changed = true;
      replyParts.push(
        buildSubformReplyMessage({
          subformLabel: incomingSubform.label,
          childLabels: incomingChildren.map((child) => child.label),
          isMerge: false,
        }),
      );
    } else {
      const existingSubform = fieldSchema[existingIdx]!;
      const addedChildLabels = incomingChildren
        .filter((child) => findChildIndex(fieldSchema, existingSubform.id, child.label) < 0)
        .map((child) => {
          fieldSchema.push({ ...child, parentId: existingSubform.id });
          return child.label;
        });

      if (addedChildLabels.length) {
        changed = true;
        replyParts.push(
          buildSubformReplyMessage({
            subformLabel: existingSubform.label,
            childLabels: addedChildLabels,
            isMerge: true,
          }),
        );
      }
    }
  }

  return {
    schema: changed ? { ...base, fieldSchema } : base,
    changed,
    reply: replyParts.length ? replyParts.join('；') : null,
  };
}

function readChildSpecsFromAction(
  action: ParsedAiAction,
  userPrompt: string,
): Array<{ label: string; type: string }> {
  if (action.subformFields?.length) {
    return action.subformFields.map((field) => ({
      label: field.label,
      type: field.type || inferFieldTypeFromLabel(field.label),
    }));
  }
  return inferSubformChildLabelsFromPrompt(userPrompt).map((label) => ({
    label,
    type: inferFieldTypeFromLabel(label),
  }));
}

function appendSubformActionFields(
  incoming: WorkspaceField[],
  action: ParsedAiAction,
  userPrompt: string,
): void {
  const subformLabel = action.label || inferSubformLabelFromPrompt(userPrompt);
  const childSpecs = readChildSpecsFromAction(action, userPrompt);
  if (childSpecs.length) {
    incoming.push(...buildSubformFlatFields(subformLabel, childSpecs));
  }
}

function buildIncomingFromActions(
  parsedActions: ParsedAiAction[],
  userPrompt: string,
  options?: { skipPromptFallback?: boolean },
): WorkspaceField[] {
  const incoming: WorkspaceField[] = [];

  for (const action of parsedActions) {
    if (action.kind === 'append_subform') {
      appendSubformActionFields(incoming, action, userPrompt);
    } else if (action.kind === 'append_subform_field' && action.label) {
      const subformLabel = action.subformLabel || inferSubformLabelFromPrompt(userPrompt);
      incoming.push(
        ...buildSubformFlatFields(subformLabel, [
          {
            label: action.label,
            type: action.fieldType || inferFieldTypeFromLabel(action.label),
          },
        ]),
      );
    } else if (action.kind === 'append_field' && action.fieldType === 'subform') {
      appendSubformActionFields(incoming, action, userPrompt);
    }
  }

  if (!options?.skipPromptFallback && !incoming.length && isSubformIntent(userPrompt)) {
    const childLabels = inferSubformChildLabelsFromPrompt(userPrompt);
    if (childLabels.length) {
      incoming.push(
        ...buildSubformFlatFields(
          inferSubformLabelFromPrompt(userPrompt),
          childLabels.map((label) => ({
            label,
            type: inferFieldTypeFromLabel(label),
          })),
        ),
      );
    }
  }

  return incoming;
}

function dedupeIncomingSubforms(incoming: WorkspaceField[]): WorkspaceField[] {
  const roots = incoming.filter(
    (field) => field.type === 'subform' && !String(field.parentId || '').trim(),
  );
  if (roots.length <= 1) return incoming;

  const merged: WorkspaceField[] = [];
  const seen = new Set<string>();
  for (const root of roots) {
    const key = normalizeLabel(root.label);
    if (!seen.has(key)) {
      seen.add(key);
      merged.push(root, ...incoming.filter((field) => field.parentId === root.id));
    }
  }
  return merged;
}

export function shouldApplySubformFromResponse(options: {
  userPrompt: string;
  rawActions: unknown[] | undefined;
  updatedSchema: unknown;
}): boolean {
  if (isSubformIntent(options.userPrompt)) return true;

  const actions = parseAgentActions(options.rawActions);
  if (
    actions.some(
      (action) =>
        action.kind === 'append_subform' ||
        action.kind === 'append_subform_field' ||
        (action.kind === 'append_field' && action.fieldType === 'subform'),
    )
  ) {
    return true;
  }

  return extractSubformFieldsFromUpdatedSchema(options.updatedSchema).length > 0;
}

export function applySubformResponseToDslSchema(options: {
  baseSchema: AiDslDesignerSchema;
  rawActions: unknown[] | undefined;
  updatedSchema: unknown;
  userPrompt: string;
}): SubformApplyResult {
  if (!shouldApplySubformFromResponse(options)) {
    return { schema: options.baseSchema, changed: false, reply: null };
  }

  const parsedActions = parseAgentActions(options.rawActions).filter(
    (action) => action.kind !== 'create_form',
  );

  const fromSchema = extractSubformFieldsFromUpdatedSchema(options.updatedSchema);
  const fromActions = buildIncomingFromActions(parsedActions, options.userPrompt, {
    skipPromptFallback: fromSchema.length > 0,
  });
  const incoming = dedupeIncomingSubforms([...fromActions, ...fromSchema]);

  return mergeSubformsIntoDslSchema(options.baseSchema, incoming);
}

import type { FieldSchema, FieldType } from '../types/schema';

/** 数据源侧可作为填充来源的字段类型（不含布局/关联/附件等） */
const FILL_SOURCE_TYPES = new Set<FieldType>([
  'input_text',
  'textarea',
  'number',
  'date_time',
  'date_range',
  'radio',
  'checkbox',
  'select',
  'multi_select',
  'member_picker',
  'member_multi',
  'department_picker',
  'department_multi',
  'serial_number',
]);

/** 当前表单侧可接收填充值的目标字段类型 */
const FILL_TARGET_TYPES = new Set<FieldType>([
  'input_text',
  'textarea',
  'number',
  'date_time',
  'date_range',
  'radio',
  'checkbox',
  'select',
  'multi_select',
  'member_picker',
  'member_multi',
  'department_picker',
  'department_multi',
]);

const TEXT_TARGETS = new Set<FieldType>(['input_text', 'textarea']);
const SINGLE_CHOICE = new Set<FieldType>(['radio', 'select']);
const MULTI_CHOICE = new Set<FieldType>(['checkbox', 'multi_select']);
const MEMBER_SINGLE = new Set<FieldType>(['member_picker']);
const MEMBER_MULTI = new Set<FieldType>(['member_multi']);
const DEPT_SINGLE = new Set<FieldType>(['department_picker']);
const DEPT_MULTI = new Set<FieldType>(['department_multi']);

export type SelectDataFillMappingRule = {
  id: string;
  sourceFieldId: string;
  sourceDisplayPath: string;
  sourceType: string;
  targetFieldId: string;
  targetFieldLabel: string;
};

export function isSelectDataFillSourceType(type: string): boolean {
  return FILL_SOURCE_TYPES.has(type as FieldType);
}

/**
 * 「填充到新字段」时新建字段的类型：源字段类型本身可接收填充值就沿用，
 * 否则（如流水号）降级为单行文本，保证填充值一定能落下去。
 */
export function resolveFillTargetFieldType(sourceType: string): FieldType {
  const type = sourceType as FieldType;
  return FILL_TARGET_TYPES.has(type) ? type : 'input_text';
}

export function isSelectDataFillTargetField(field: FieldSchema): boolean {
  return FILL_TARGET_TYPES.has(field.type);
}

function canFillTextTarget(source: FieldType): boolean {
  return (
    TEXT_TARGETS.has(source) ||
    source === 'number' ||
    source === 'date_time' ||
    SINGLE_CHOICE.has(source) ||
    source === 'serial_number'
  );
}

function canFillSinglePickerTarget(
  source: FieldType,
  target: FieldType,
  pickerSet: Set<FieldType>,
): boolean {
  return pickerSet.has(source) && (pickerSet.has(target) || TEXT_TARGETS.has(target));
}

function canFillMultiPickerTarget(
  source: FieldType,
  target: FieldType,
  pickerSet: Set<FieldType>,
): boolean {
  return pickerSet.has(source) && pickerSet.has(target);
}

/**
 * 同类型可填；文本类可接收多数标量；单选/下拉互通；多选互通。
 */
export function canFillSourceToTarget(sourceType: string, targetType: string): boolean {
  const source = sourceType as FieldType;
  const target = targetType as FieldType;
  if (!FILL_SOURCE_TYPES.has(source) || !FILL_TARGET_TYPES.has(target)) {
    return false;
  }
  if (source === target) return true;

  if (TEXT_TARGETS.has(target) && canFillTextTarget(source)) {
    return true;
  }

  if (SINGLE_CHOICE.has(source) && (SINGLE_CHOICE.has(target) || TEXT_TARGETS.has(target))) {
    return true;
  }

  if (MULTI_CHOICE.has(source) && MULTI_CHOICE.has(target)) {
    return true;
  }

  if (
    (source === 'date_time' && target === 'date_time') ||
    (source === 'date_range' && target === 'date_range')
  ) {
    return true;
  }

  return (
    canFillSinglePickerTarget(source, target, MEMBER_SINGLE) ||
    canFillMultiPickerTarget(source, target, MEMBER_MULTI) ||
    canFillSinglePickerTarget(source, target, DEPT_SINGLE) ||
    canFillMultiPickerTarget(source, target, DEPT_MULTI)
  );
}

export type FillTargetFieldOption = {
  id: string;
  label: string;
  /** 子表内字段为「子表单.数量」 */
  displayLabel: string;
  type: FieldType;
  subformContainerId: string | null;
};

export function createSelectDataFillRuleId(): string {
  return `fill_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
}

export function normalizeSelectDataFillRule(raw: unknown): SelectDataFillMappingRule | null {
  if (!raw || typeof raw !== 'object') return null;
  const item = raw as Record<string, unknown>;

  const legacySource = String(item.sourceField ?? '');
  const legacyTarget = String(item.targetField ?? '');
  const sourceFieldId = String(item.sourceFieldId ?? item.source_field_id ?? '');
  const sourceDisplayPath = String(
    item.sourceDisplayPath ?? item.source_display_path ?? legacySource,
  );
  const sourceType = String(item.sourceType ?? item.source_type ?? 'input_text');
  const targetFieldId = String(item.targetFieldId ?? item.target_field_id ?? '');
  const targetFieldLabel = String(item.targetFieldLabel ?? item.target_field_label ?? legacyTarget);

  if (!sourceDisplayPath && !sourceFieldId) return null;

  return {
    id: String(item.id ?? createSelectDataFillRuleId()),
    sourceFieldId,
    sourceDisplayPath,
    sourceType,
    targetFieldId,
    targetFieldLabel,
  };
}

export function parseSelectDataFillRules(raw: unknown): SelectDataFillMappingRule[] {
  if (!Array.isArray(raw)) return [];
  return raw
    .map((item) => normalizeSelectDataFillRule(item))
    .filter((item): item is SelectDataFillMappingRule => item !== null);
}

function flattenFieldsForLookup(fields: FieldSchema[]): FieldSchema[] {
  const out: FieldSchema[] = [];
  const walk = (list: FieldSchema[]): void => {
    for (const field of list) {
      out.push(field);
      if (field.children?.length) walk(field.children);
    }
  };
  walk(fields);
  return out;
}

export type FillTargetQuery = {
  allFields: FieldSchema[];
  excludeFieldId: string;
  sourceType: string;
  sourceSubformFieldId?: string | null;
  /** 选择数据字段自身所在的子表 id；有值时只能填充该子表当前行的列 */
  ownerSubformFieldId?: string | null;
};

type FillTargetWalkContext = {
  bucket: FillTargetFieldOption[];
  excludeFieldId: string;
  sourceType: string;
};

type FillTargetCandidate = {
  field: FieldSchema;
  displayLabel: string;
  subformContainerId: string | null;
};

function tryPushFillTargetOption(ctx: FillTargetWalkContext, candidate: FillTargetCandidate): void {
  const { field, displayLabel, subformContainerId } = candidate;
  if (field.id === ctx.excludeFieldId) return;
  if (!isSelectDataFillTargetField(field)) return;
  if (!canFillSourceToTarget(ctx.sourceType, field.type)) return;
  ctx.bucket.push({
    id: field.id,
    label: field.label || field.id,
    displayLabel,
    type: field.type,
    subformContainerId,
  });
}

function walkSubformFillTargetColumns(
  ctx: FillTargetWalkContext,
  subform: FieldSchema,
  columns: FieldSchema[],
): void {
  const subformLabel = subform.label?.trim() || '子表单';
  for (const col of columns) {
    if (col.type === 'tabs') {
      walkSubformFillTargetColumns(ctx, subform, col.children || []);
    } else if (col.type !== 'divider') {
      tryPushFillTargetOption(ctx, {
        field: col,
        displayLabel: `${subformLabel}.${col.label || col.id}`,
        subformContainerId: subform.id,
      });
    }
  }
}

function appendRootTabChildren(ctx: FillTargetWalkContext, children: FieldSchema[]): void {
  for (const child of children) {
    if (child.type !== 'divider') {
      tryPushFillTargetOption(ctx, {
        field: child,
        displayLabel: child.label || child.id,
        subformContainerId: null,
      });
    }
  }
}

function findSubformFieldById(fields: FieldSchema[], subformFieldId: string): FieldSchema | null {
  for (const field of fields) {
    if (field.type === 'subform' && field.id === subformFieldId) return field;
    if (field.children?.length) {
      const found = findSubformFieldById(field.children, subformFieldId);
      if (found) return found;
    }
  }
  return null;
}

function findOwnerSubformId(
  fields: FieldSchema[],
  fieldId: string,
  subformFieldId: string | null,
): { found: boolean; subformFieldId: string | null } {
  for (const field of fields) {
    if (field.id === fieldId) return { found: true, subformFieldId };
    if (field.children?.length) {
      const next = findOwnerSubformId(
        field.children,
        fieldId,
        field.type === 'subform' ? field.id : subformFieldId,
      );
      if (next.found) return next;
    }
  }
  return { found: false, subformFieldId: null };
}

/** 字段所在的子表 id；字段在主表（含主表多标签页）内时返回 null */
export function resolveOwnerSubformFieldId(
  allFields: FieldSchema[],
  fieldId: string,
): string | null {
  const id = String(fieldId || '').trim();
  if (!id) return null;
  return findOwnerSubformId(allFields, id, null).subformFieldId;
}

/**
 * 选择数据在子表内时只填当前行，候选仅为同一子表的其它列；
 * 数据源子表字段是多行来源，无法落到单行，此时不给候选。
 */
function collectOwnerSubformFillTargets(
  ctx: FillTargetWalkContext,
  allFields: FieldSchema[],
  ownerSubformFieldId: string,
): FillTargetFieldOption[] {
  const owner = findSubformFieldById(allFields, ownerSubformFieldId);
  if (owner) {
    walkSubformFillTargetColumns(ctx, owner, owner.children || []);
  }
  return ctx.bucket;
}

/**
 * 主表字段只能填主表；数据源子表字段只能填当前表单子表内字段（displayLabel 带「子表单.」前缀）。
 */
export function getFillTargetFieldOptions(query: FillTargetQuery): FillTargetFieldOption[] {
  const { allFields, excludeFieldId, sourceType, sourceSubformFieldId } = query;
  const ctx: FillTargetWalkContext = {
    bucket: [],
    excludeFieldId,
    sourceType,
  };
  const sourceFromSubform = Boolean(sourceSubformFieldId);
  const ownerSubformFieldId = String(query.ownerSubformFieldId ?? '').trim();

  if (ownerSubformFieldId) {
    if (sourceFromSubform) return [];
    return collectOwnerSubformFillTargets(ctx, allFields, ownerSubformFieldId);
  }

  for (const field of allFields) {
    if (field.type === 'subform') {
      if (sourceFromSubform) {
        walkSubformFillTargetColumns(ctx, field, field.children || []);
      }
    } else if (field.type === 'tabs') {
      if (!sourceFromSubform) {
        appendRootTabChildren(ctx, field.children || []);
      }
    } else if (field.type !== 'divider' && !sourceFromSubform) {
      tryPushFillTargetOption(ctx, {
        field,
        displayLabel: field.label || field.id,
        subformContainerId: null,
      });
    }
  }

  return ctx.bucket;
}

export function getFillTargetFields(query: FillTargetQuery): FieldSchema[] {
  const options = getFillTargetFieldOptions(query);
  const idSet = new Set(options.map((item) => item.id));
  return flattenFieldsForLookup(query.allFields).filter((field) => idSet.has(field.id));
}

function isPlainObject(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isSubformFillRows(value: unknown): value is Record<string, unknown>[] {
  return Array.isArray(value) && value.length > 0 && value.every((row) => isPlainObject(row));
}

function mergeStringishFillValues(existing: unknown, incoming: unknown): unknown {
  const left = String(existing ?? '').trim();
  const right = String(incoming ?? '').trim();
  if (!left) return incoming;
  if (!right) return existing;
  return `${left}、${right}`;
}

function mergeArrayFillValues(existing: unknown, incoming: unknown): unknown {
  const left = Array.isArray(existing) ? existing : [];
  const right = Array.isArray(incoming) ? incoming : [];
  return [...left, ...right];
}

/**
 * 多选填充合并：文本类拼接；数组/子表行追加；其余标量以后写入为准。
 * 单选场景不应调用多次，保持 applySelectDataFillRules 单次结果不变。
 */
export function mergeSelectDataFillUpdates(
  base: Record<string, unknown>,
  next: Record<string, unknown>,
): Record<string, unknown> {
  const merged = { ...base };
  for (const [key, incoming] of Object.entries(next)) {
    const existing = merged[key];
    if (existing === undefined) {
      merged[key] = incoming;
    } else if (isSubformFillRows(incoming) || isSubformFillRows(existing)) {
      merged[key] = mergeArrayFillValues(existing, incoming);
    } else if (Array.isArray(incoming) || Array.isArray(existing)) {
      merged[key] = mergeArrayFillValues(existing, incoming);
    } else if (typeof existing === 'string' || typeof incoming === 'string') {
      merged[key] = mergeStringishFillValues(existing, incoming);
    } else {
      merged[key] = incoming;
    }
  }
  return merged;
}

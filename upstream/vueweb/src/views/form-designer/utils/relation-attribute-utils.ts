import type { FieldSchema } from '../types/schema';

export interface RadioRelationCandidate {
  /** 下拉展示：关联单选字段的标题 */
  label: string;
  fieldId: string;
  /** 本阶段与 runtime key 对齐为所选 radio 的 id */
  fieldKey: string;
  options: Array<{ label: string; value: string }>;
}

export function normalizeRadioOption(
  option: unknown,
  index: number,
): { label: string; value: string } {
  const o = option as { label?: unknown; value?: unknown };
  const labelRaw = String(o.label ?? '').trim();
  const label = labelRaw || `选项${index + 1}`;
  const valueRaw = String(o.value ?? '').trim();
  const value = valueRaw || label;
  return { label, value };
}

/**
 * 改选项显示名时保留取值。没有单独取值时，用改名前的标题固定下来。
 * 关联和已保存数据认的是这个取值，不能跟着标题一起变。
 */
export function renameChoiceOptionLabel<T extends { label?: unknown; value?: unknown }>(
  option: T,
  nextLabel: string,
): T {
  const previousLabel = String(option.label ?? '');
  if (nextLabel === previousLabel) return { ...option, label: nextLabel };
  const frozen = String(option.value ?? '').trim() || previousLabel.trim();
  if (!frozen) return { ...option, label: nextLabel };
  return { ...option, label: nextLabel, value: frozen };
}

type ChoiceOptionDraft = { label?: unknown; value?: unknown; color?: unknown };

/** 未设颜色的选项按位置取默认色，挪位置前先固定下来，否则换位后颜色会跟着变 */
function freezeOptionColor<T extends ChoiceOptionDraft>(
  option: T,
  index: number,
  defaultColor: (index: number) => string,
): T {
  return String(option.color ?? '').trim() ? option : { ...option, color: defaultColor(index) };
}

/**
 * 调整选项顺序：整项（含取值）一起移动，历史数据和关联按取值认的仍是原来那一项。
 * 越界或原地不动时原样返回副本。
 */
export function moveChoiceOption<T extends ChoiceOptionDraft>(
  list: T[],
  move: { from: number; to: number },
  defaultColor: (index: number) => string,
): T[] {
  const { from, to } = move;
  const next = list.map((option, index) => freezeOptionColor(option, index, defaultColor));
  if (from === to || from < 0 || to < 0 || from >= next.length || to >= next.length) {
    return next;
  }
  const [moved] = next.splice(from, 1);
  next.splice(to, 0, moved!);
  return next;
}

/** 选项实际存进数据的取值：有单独取值用取值，否则用标题 */
export function choiceOptionStoredValue(option: ChoiceOptionDraft): string {
  return String(option.value ?? '').trim() || String(option.label ?? '').trim();
}

/** 当前选项的稳定取值。显式 value 优先，没有时回退标题，不按显示标题单独认。 */
export function listChoiceOptionStoredValues(options: unknown): string[] {
  if (!Array.isArray(options)) return [];
  const values: string[] = [];
  const seen = new Set<string>();
  for (const option of options) {
    if (option && typeof option === 'object') {
      const value = choiceOptionStoredValue(option as ChoiceOptionDraft);
      if (value && !seen.has(value)) {
        seen.add(value);
        values.push(value);
      }
    }
  }
  return values;
}

/** 选项设置里记录的已删除选项取值；旧表单没有该字段时为空 */
export function readRetiredChoiceValues(raw: unknown): string[] {
  if (!Array.isArray(raw)) return [];
  return raw.map((item) => String(item ?? '').trim()).filter(Boolean);
}

/**
 * 删除选项时记下它的取值。历史数据还存着这个值，
 * 以后新加的选项若再用它，旧数据就会被当成选中了新选项。
 */
export function retireChoiceValues(retired: string[], removed: ChoiceOptionDraft[]): string[] {
  const next = new Set(retired);
  for (const option of removed) {
    const value = choiceOptionStoredValue(option);
    if (value) next.add(value);
  }
  return [...next];
}

function collectTakenChoiceValues(options: ChoiceOptionDraft[], retired: string[]): Set<string> {
  const taken = new Set(retired);
  for (const option of options) {
    const value = choiceOptionStoredValue(option);
    if (value) taken.add(value);
  }
  return taken;
}

/** 取值被占用时依次加后缀 -2、-3……，保持可读，删除后在列表里按原文显示也看得懂 */
function uniqueChoiceValue(base: string, taken: Set<string>): string {
  if (!taken.has(base)) return base;
  let n = 2;
  while (taken.has(`${base}-${n}`)) n += 1;
  return `${base}-${n}`;
}

/**
 * 新建一个选项，保证取值不与现有选项、已删除选项重复。
 * 标题本身不撞时不写单独取值，和原来手动添加的选项结构一致。
 */
export function createChoiceOption(
  label: string,
  context: { options: ChoiceOptionDraft[]; retired: string[] },
): { label: string; value?: string } {
  const taken = collectTakenChoiceValues(context.options, context.retired);
  const value = uniqueChoiceValue(label, taken);
  return value === label ? { label } : { label, value };
}

/** 「添加选项」的默认标题：从「选项{数量+1}」起跳过已被占用的取值和标题 */
export function nextDefaultChoiceLabel(options: ChoiceOptionDraft[], retired: string[]): string {
  const taken = collectTakenChoiceValues(options, retired);
  for (const option of options) {
    const label = String(option.label ?? '').trim();
    if (label) taken.add(label);
  }
  let n = options.length + 1;
  while (taken.has(`选项${n}`)) n += 1;
  return `选项${n}`;
}

/**
 * 批量编辑回填选项。
 *
 * 与已有选项同名的行沿用那一项（取值、颜色不变），调换行顺序等同于排序；
 * 其余行若同位置的旧选项还没被认领，视为改名（保留取值）；否则作为新选项，
 * 新选项的取值避开保留下来的选项和已删除选项。没被沿用的旧选项视为删除，取值记入 retired。
 */
export function applyBatchChoiceLabels<T extends ChoiceOptionDraft>(
  previous: T[],
  batch: { labels: string[]; retired: string[] },
  defaultColor: (index: number) => string,
): { options: Array<T | { label: string; value?: string; color: string }>; retired: string[] } {
  const { labels } = batch;
  const claimed = new Set<number>();
  const byLine = labels.map((label) => {
    const hit = previous.findIndex(
      (option, index) => !claimed.has(index) && String(option.label ?? '').trim() === label,
    );
    if (hit >= 0) claimed.add(hit);
    return hit;
  });

  const kept: Array<T | null> = labels.map((label, index) => {
    const hit = byLine[index]!;
    if (hit >= 0) return freezeOptionColor(previous[hit]!, hit, defaultColor);
    const current = previous[index];
    if (current && !claimed.has(index)) {
      claimed.add(index);
      return freezeOptionColor(renameChoiceOptionLabel(current, label), index, defaultColor);
    }
    return null;
  });

  const retired = retireChoiceValues(
    batch.retired,
    previous.filter((_, index) => !claimed.has(index)),
  );
  const created: ChoiceOptionDraft[] = kept.filter((option): option is T => option !== null);

  const options = labels.map((label, index) => {
    const option = kept[index];
    if (option) return option;
    const fresh = {
      ...createChoiceOption(label, { options: created, retired }),
      color: defaultColor(index),
    };
    created.push(fresh);
    return fresh;
  });

  return { options, retired };
}

export function getRadioNormalizedOptions(
  field: FieldSchema,
): Array<{ label: string; value: string }> {
  const raw = field.specialSettings?.options;
  if (!Array.isArray(raw) || !raw.length) return [];
  return raw.map((item, index) => normalizeRadioOption(item, index));
}

function collectRadioOptions(field: FieldSchema): Array<{ label: string; value: string }> {
  return getRadioNormalizedOptions(field);
}

/**
 * 自根字段列表深度遍历，收集画板内可作为「关联属性」数据源的单选（radio）字段。
 */
export function collectRadioRelationCandidates(
  rootFields: FieldSchema[],
  currentFieldId: string,
): RadioRelationCandidate[] {
  const result: RadioRelationCandidate[] = [];
  const stack = [...rootFields];
  while (stack.length) {
    const f = stack.shift();
    if (f !== undefined) {
      if (f.children?.length) stack.push(...f.children);
      if (f.id !== currentFieldId && f.type === 'radio') {
        result.push({
          label: String(f.label || '').trim() || f.id,
          fieldId: f.id,
          fieldKey: f.id,
          options: collectRadioOptions(f),
        });
      }
    }
  }
  return result;
}

export function findFieldByIdInTree(fields: FieldSchema[], id: string): FieldSchema | undefined {
  if (!id) return undefined;
  const stack = [...fields];
  while (stack.length) {
    const f = stack.shift();
    if (f !== undefined) {
      if (f.id === id) return f;
      if (f.children?.length) stack.push(...f.children);
    }
  }
  return undefined;
}

function optionLabelForValue(field: FieldSchema | undefined, value: string): string | undefined {
  if (!field || !value) return undefined;
  const opts = collectRadioOptions(field);
  const hit = opts.find((o) => o.value === value);
  return hit?.label;
}

type RadioSourceQuery = {
  fields: FieldSchema[];
  model: Record<string, unknown>;
  sourceId: string;
  expected: string;
};

function isPlainRecord(value: unknown): value is Record<string, unknown> {
  return Boolean(value) && typeof value === 'object' && !Array.isArray(value);
}

/** 按字段树定位数据作用域；子表源字段在任意一行匹配即可。Tabs 不改变数据作用域。 */
function matchesRadioSource(query: RadioSourceQuery): boolean {
  const { fields, model, sourceId, expected } = query;
  return fields.some((field) => {
    if (field.id === sourceId) {
      return field.type === 'radio' && String(model[sourceId] ?? '') === expected;
    }
    const children = field.children;
    if (!children?.length) return false;
    if (field.type === 'subform') {
      const rows = model[field.id];
      return (
        Array.isArray(rows) &&
        rows.some(
          (row) =>
            isPlainRecord(row) && matchesRadioSource({ ...query, fields: children, model: row }),
        )
      );
    }
    return matchesRadioSource({ ...query, fields: children });
  });
}

/** 源字段或选项已删除时，关联失效，不再限制字段显隐。 */
export function isFieldRelationInvalid(field: FieldSchema, rootFields: FieldSchema[]): boolean {
  const rc = field.relationConfig;
  if (!rc?.enabled) return false;
  const sourceId = String(rc.sourceFieldId || rc.sourceFieldKey || '').trim();
  const source = findFieldByIdInTree(rootFields, sourceId);
  return (
    !source ||
    source.type !== 'radio' ||
    !getRadioNormalizedOptions(source).some((option) => option.value === String(rc.value ?? ''))
  );
}

/** 仅「关联属性」规则（不含设计器「可见」开关） */
export function getPreviewRelationRuleVisible(
  field: FieldSchema,
  rootFields: FieldSchema[],
  model: Record<string, unknown>,
): boolean {
  const rc = field.relationConfig;
  if (!rc?.enabled) return true;
  if (isFieldRelationInvalid(field, rootFields)) return true;
  const srcId = String(rc.sourceFieldId || rc.sourceFieldKey || '').trim();
  if (!srcId) return false;
  return matchesRadioSource({
    fields: rootFields,
    model,
    sourceId: srcId,
    expected: String(rc.value ?? ''),
  });
}

/** 预览中是否展示整块字段（设计器 visible + 关联规则） */
export function getPreviewFieldShellVisible(
  field: FieldSchema,
  rootFields: FieldSchema[],
  model: Record<string, unknown> | null | undefined,
): boolean {
  if (field.visible === false) return false;
  if (!model) return true;
  return getPreviewRelationRuleVisible(field, rootFields, model);
}

/**
 * 子表单元格显隐：优先用当前行 model 解析 relation 源字段，否则回退根 model。
 * 不修改 relation 核心，仅复用 getPreviewRelationRuleVisible。
 */
export function getSubformCellShellVisible(input: {
  field: FieldSchema;
  subformChildren: FieldSchema[];
  rootFields: FieldSchema[];
  rootModel: Record<string, unknown>;
  rowModel: Record<string, unknown>;
}): boolean {
  const { field, subformChildren, rootFields, rootModel, rowModel } = input;
  if (field.visible === false) return false;
  const rc = field.relationConfig;
  if (!rc?.enabled) return true;
  if (isFieldRelationInvalid(field, rootFields)) return true;

  const srcId = String(rc.sourceFieldId || rc.sourceFieldKey || '').trim();
  if (!srcId) return false;

  const sourceInSubform = subformChildren.some((child) => child.id === srcId);
  if (sourceInSubform) {
    return matchesRadioSource({
      fields: subformChildren,
      model: rowModel,
      sourceId: srcId,
      expected: String(rc.value ?? ''),
    });
  }

  return getPreviewRelationRuleVisible(field, rootFields, rootModel);
}

/** 子表列在任意一行可见时保留；根级关联在无行时也可直接判断。 */
export function getSubformColumnShellVisible(input: {
  field: FieldSchema;
  subformChildren: FieldSchema[];
  rootFields: FieldSchema[];
  rootModel: Record<string, unknown>;
  rows: Record<string, unknown>[];
}): boolean {
  const { rows, ...context } = input;
  const rowsToCheck = rows.length ? rows : [{}];
  return rowsToCheck.some((rowModel) => getSubformCellShellVisible({ ...context, rowModel }));
}

/**
 * 收集「因字段关联规则而隐藏」的字段 id（根区 + Tabs 内，跳过子表）。
 * 用于运行态清值与提交时排除，评估基于运行态 model（键为 field.id）。
 */
export function collectRelationHiddenFieldIds(
  rootFields: FieldSchema[],
  model: Record<string, unknown> | null | undefined,
): Set<string> {
  const hidden = new Set<string>();
  if (!model) return hidden;

  const walk = (fields: FieldSchema[]): void => {
    for (const f of fields) {
      if (f.type === 'subform') {
        /* 子表关联按行处理，此处跳过 */
      } else if (f.type === 'tabs') {
        if (f.children?.length) walk(f.children);
      } else {
        if (f.relationConfig?.enabled && !getPreviewFieldShellVisible(f, rootFields, model)) {
          hidden.add(f.id);
        }
        if (f.children?.length) walk(f.children);
      }
    }
  };

  walk(rootFields);
  return hidden;
}

type ClearHiddenContext = {
  fields: FieldSchema[];
  record: Record<string, unknown>;
  rootFields: FieldSchema[];
  rootModel: Record<string, unknown>;
  subformChildren?: FieldSchema[];
  parentHidden?: boolean;
};

function fieldVisibleForClear(context: ClearHiddenContext, field: FieldSchema): boolean {
  const { record, rootFields, rootModel, subformChildren, parentHidden = false } = context;
  if (parentHidden) return false;
  if (!subformChildren) return getPreviewFieldShellVisible(field, rootFields, rootModel);
  return getSubformCellShellVisible({
    field,
    subformChildren,
    rootFields,
    rootModel,
    rowModel: record,
  });
}

function clearHiddenSubformRows(context: ClearHiddenContext, field: FieldSchema): boolean {
  const rows = context.record[field.id];
  if (!Array.isArray(rows)) return false;
  const children = field.children || [];
  let changed = false;
  for (const row of rows) {
    if (isPlainRecord(row)) {
      changed =
        clearHiddenInRecord({
          ...context,
          fields: children,
          record: row,
          subformChildren: children,
          parentHidden: false,
        }) || changed;
    }
  }
  return changed;
}

function clearHiddenInRecord(context: ClearHiddenContext): boolean {
  const { fields, record, subformChildren } = context;
  let changed = false;
  for (const field of fields) {
    const visible = fieldVisibleForClear(context, field);
    if (!visible && Object.hasOwn(record, field.id)) {
      Reflect.deleteProperty(record, field.id);
      changed = true;
    }
    if (field.type === 'subform') {
      changed = clearHiddenSubformRows(context, field) || changed;
    } else if (field.children?.length) {
      changed =
        clearHiddenInRecord({
          ...context,
          fields: field.children,
          subformChildren,
          parentHidden: !visible,
        }) || changed;
    }
  }
  return changed;
}

/** 隐藏时清值；子表按行判断，重复处理直到级联关联稳定。调用方须排除只读查看模式。 */
export function clearHiddenFieldValues(
  rootFields: FieldSchema[],
  model: Record<string, unknown>,
): void {
  let changed = true;
  while (changed) {
    changed = clearHiddenInRecord({
      fields: rootFields,
      record: model,
      rootFields,
      rootModel: model,
    });
  }
}

export function flattenFieldsPreorder(
  fields: FieldSchema[],
  bucket: FieldSchema[] = [],
): FieldSchema[] {
  for (const f of fields) {
    bucket.push(f);
    if (f.children?.length) flattenFieldsPreorder(f.children, bucket);
  }
  return bucket;
}

function isEffectivelyEmptyPreviewValue(v: unknown): boolean {
  if (v === undefined || v === null) return true;
  if (Array.isArray(v)) return v.length === 0;
  if (typeof v === 'string') return v.trim() === '';
  return false;
}

/** 预览「必填」探测：仅根 model 中有值的字段视为已填（与本轮可编辑 radio 一致） */
export function isPreviewFieldValueMissing(
  field: FieldSchema,
  model: Record<string, unknown>,
): boolean {
  return isEffectivelyEmptyPreviewValue(model[field.id]);
}

/**
 * Designer 画布弱提示文案（不改变布局语义，仅占位文案）。
 */
export function getRelationAttributeHintLine(
  field: FieldSchema,
  rootFields: FieldSchema[],
): string {
  const rc = field.relationConfig;
  if (!rc?.enabled) return '';
  if (isFieldRelationInvalid(field, rootFields)) {
    return '关联已失效：原单选字段或选项已删除，请重新配置关联';
  }
  const source = findFieldByIdInTree(rootFields, rc.sourceFieldId);
  const radioTitle = source ? String(source.label || '').trim() || '单选字段' : '单选字段';
  const optLabel =
    optionLabelForValue(source, rc.value) || (rc.value ? rc.value.trim() || '选项' : '选项');
  return `关联属性：当【${radioTitle}】=【${optLabel}】时显示`;
}

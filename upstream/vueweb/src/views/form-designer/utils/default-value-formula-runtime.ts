import {
  collectFormulaInputIssues,
  evaluateFormula,
} from '@/views/basic-settings/data-factory/utils/cleanNodePreview';
import {
  rewriteFormulaReferences,
  scanFormulaAtoms,
  scanFormulaReferences,
} from '@/features/formula-editor/utils/formula-atoms';
import type { FieldSchema } from '../types/schema';
import { buildFieldDependencyGraph, orderFieldDependencies } from './field-dependencies';
import {
  coerceDefaultValueByFieldType,
  hasEffectiveModelValueForCustomDefault,
  normalizeDefaultFormulaFieldRefs,
  readDefaultFormulaText,
  readDefaultMode,
} from './default-value-utils';
import { formulaSyntaxError } from './formula-syntax';

function safeFormulaOrder(targets: FieldSchema[], context: FieldSchema[]): FieldSchema[] {
  const { ordered } = orderFieldDependencies(buildFieldDependencyGraph(context));
  const byId = new Map(targets.map((field) => [field.id, field]));
  return ordered.flatMap((id) => {
    const field = byId.get(id);
    return field ? [field] : [];
  });
}
const FORMULA_FIELD_TYPES = new Set([
  'input_text',
  'textarea',
  'number',
  'radio',
  'checkbox',
  'select',
  'multi_select',
  'date_time',
]);

function walkFormulaContextFields(
  fields: FieldSchema[],
  excludeFieldId: string,
  out: FieldSchema[],
): void {
  for (const field of fields) {
    if (field.id === excludeFieldId) {
      /* skip self */
    } else if (field.type === 'divider' || field.type === 'query') {
      /* skip */
    } else if (field.type === 'subform' || field.type === 'tabs') {
      if (field.children?.length) walkFormulaContextFields(field.children, excludeFieldId, out);
    } else if (FORMULA_FIELD_TYPES.has(field.type)) {
      out.push(field);
    }
  }
}

export function listDefaultFormulaContextFields(
  allFields: FieldSchema[],
  excludeFieldId: string,
): FieldSchema[] {
  const out: FieldSchema[] = [];
  walkFormulaContextFields(allFields, excludeFieldId, out);
  return out;
}

export interface DefaultFormulaCandidateField {
  field: FieldSchema;
  /** 所属子表名；主表字段为空 */
  subformLabel: string;
  /** 与目标字段同属一个子表：引用取当前行的值，按字段自身类型参与运算而非多行数组 */
  sameSubform: boolean;
}

/** 目标字段所在子表 id，主表字段返回空串 */
function resolveOwnerSubformId(fields: FieldSchema[], fieldId: string): string {
  for (const field of fields) {
    if (field.type === 'subform') {
      if ((field.children ?? []).some((child) => child.id === fieldId)) return field.id;
    } else if (field.type === 'tabs' && field.children?.length) {
      const found = resolveOwnerSubformId(field.children, fieldId);
      if (found) return found;
    }
  }
  return '';
}

/**
 * 公式编辑器的字段候选：子表列一律带上所属子表名，便于与主表字段区分。
 * 目标字段在子表内时只给同一子表的列（跨子表引用没有逐行语义）。
 */
export function listDefaultFormulaCandidateFields(
  allFields: FieldSchema[],
  excludeFieldId: string,
): DefaultFormulaCandidateField[] {
  const ownerSubformId = resolveOwnerSubformId(allFields, excludeFieldId);
  const out: DefaultFormulaCandidateField[] = [];

  const walk = (list: FieldSchema[], subform: FieldSchema | null): void => {
    for (const field of list) {
      if (field.id === excludeFieldId || field.type === 'divider' || field.type === 'query') {
        /* skip */
      } else if (field.type === 'subform') {
        if (!ownerSubformId || ownerSubformId === field.id) walk(field.children ?? [], field);
      } else if (field.type === 'tabs') {
        if (field.children?.length) walk(field.children, subform);
      } else if (FORMULA_FIELD_TYPES.has(field.type)) {
        out.push({
          field,
          subformLabel: subform ? String(subform.label || '').trim() : '',
          sameSubform: Boolean(subform && subform.id === ownerSubformId),
        });
      }
    }
  };

  walk(allFields, null);
  return out;
}

/** 子表列引用的限定名，如「销售子表单-总价」（短横线比点号更易一眼区分所属子表） */
export function buildSubformColumnRefLabel(subformLabel: string, columnLabel: string): string {
  const subform = String(subformLabel || '').trim();
  const column = String(columnLabel || '').trim();
  if (!subform || !column) return column;
  return `${subform}-${column}`;
}

/** 历史限定名「子表名.列名」，仅用于运行时兼容已保存公式 */
function buildLegacySubformColumnRefLabel(subformLabel: string, columnLabel: string): string {
  const subform = String(subformLabel || '').trim();
  const column = String(columnLabel || '').trim();
  if (!subform || !column) return column;
  return `${subform}.${column}`;
}

export function buildDefaultFormulaEvalRow(input: {
  model: Record<string, unknown>;
  dialogFields: Array<Record<string, unknown>>;
  schemaFields: FieldSchema[];
  excludeFieldId: string;
}): Record<string, unknown> {
  const row: Record<string, unknown> = { ...input.model };
  const ctxFields = listDefaultFormulaContextFields(input.schemaFields, input.excludeFieldId);

  for (const field of ctxFields) {
    const label = String(field.label || field.id).trim();
    if (label) {
      const key = field.id;
      const fromModel = input.model[key];
      if (fromModel !== undefined) {
        row[label] = fromModel;
        row[key] = fromModel;
      }
    }
  }

  for (const dialogField of input.dialogFields) {
    const key = String(dialogField.key ?? '');
    const label = String(dialogField.label ?? key).trim();
    if (key && label) {
      const val = input.model[key];
      if (val !== undefined) {
        row[label] = val;
        row[key] = val;
      }
    }
  }

  return row;
}

/** 去掉浮点运算噪声（如 6*1.8 得到 10.799999999999999） */
function normalizeFormulaNumberNoise(value: unknown): unknown {
  if (typeof value === 'number' && Number.isFinite(value) && !Number.isInteger(value)) {
    return Number(value.toFixed(10));
  }
  return value;
}

/** 求值器按运算符/逗号/括号/引号拆分表达式时不把 `[..]` 当原子，字段名含这些字符会被误拆 */
const FORMULA_REF_UNSAFE_CHAR_PATTERN = /[+\-*/,()'"[\]]/;

/**
 * 把字段名含运算符等字符的引用换成安全占位符，并把对应值按占位符登记进求值行。
 * 例如「含税价格/元」若原样传入，斜杠会被当作除号，整个引用被拆成两段而取不到值。
 */
export function maskUnsafeFormulaFieldRefs(
  formulaText: string,
  evalRow: Record<string, unknown>,
): { formulaText: string; evalRow: Record<string, unknown> } {
  const text = String(formulaText ?? '');
  const tokenByLabel = new Map<string, string>();
  let seq = 0;

  const masked = rewriteFormulaReferences(text, ({ kind, label }, whole) => {
    if (kind !== 'bracket' || !FORMULA_REF_UNSAFE_CHAR_PATTERN.test(label)) return whole;

    const existing = tokenByLabel.get(label);
    if (existing) return `[${existing}]`;

    let token = `__DVFREF${seq}__`;
    while (Object.hasOwn(evalRow, token)) {
      seq += 1;
      token = `__DVFREF${seq}__`;
    }
    seq += 1;
    tokenByLabel.set(label, token);
    return `[${token}]`;
  });

  if (tokenByLabel.size === 0) return { formulaText: text, evalRow };

  const nextRow: Record<string, unknown> = { ...evalRow };
  for (const [label, token] of tokenByLabel) nextRow[token] = evalRow[label];
  return { formulaText: masked, evalRow: nextRow };
}

function evaluateDefaultFormulaWithEvalRow(input: {
  formulaText: string;
  targetFieldType: string;
  evalRow: Record<string, unknown>;
}): unknown {
  const rawFormula = String(input.formulaText ?? '').trim();
  if (!rawFormula) return undefined;
  // 未闭合的 SUM( 会被求值器当成空参数，求和得到 0。这里直接视为无法计算。
  if (formulaSyntaxError(rawFormula)) return undefined;

  const masked = maskUnsafeFormulaFieldRefs(
    normalizeDefaultFormulaFieldRefs(rawFormula),
    input.evalRow,
  );

  try {
    const result = evaluateFormula(masked.formulaText, masked.evalRow, {
      resultType: input.targetFieldType === 'number' ? 'number' : 'string',
    });
    if (result === null || result === undefined) return undefined;
    return coerceDefaultValueByFieldType(
      normalizeFormulaNumberNoise(result),
      input.targetFieldType,
    );
  } catch {
    return undefined;
  }
}

/** 求值器按单值处理参数，聚合函数内的子表列引用需先按行展开成多个参数 */
const SUBFORM_AGGREGATE_CALL_PATTERN =
  /\b(SUM|AVERAGE|PRODUCT|MAX|MIN|COUNT|LARGE|SMALL)\s*\(([^()]*)\)/gi;

/** 子表列可被主表公式聚合引用：字段名 / 字段 id → 该列各行的值 */
export function collectSubformColumnValues(
  fields: FieldSchema[],
  model: Record<string, unknown>,
): Map<string, unknown[]> {
  const columnValues = new Map<string, unknown[]>();

  const register = (key: string, values: unknown[]): void => {
    if (key && !columnValues.has(key)) columnValues.set(key, values);
  };

  const walk = (list: FieldSchema[]): void => {
    for (const field of list) {
      if (field.type === 'subform') {
        const rawRows = model[field.id];
        const rows = Array.isArray(rawRows) ? rawRows : [];
        for (const column of field.children ?? []) {
          const values = rows.map((row) =>
            row && typeof row === 'object'
              ? (row as Record<string, unknown>)[column.id]
              : undefined,
          );
          const columnLabel = String(column.label || '').trim();
          register(buildSubformColumnRefLabel(field.label, columnLabel), values);
          register(buildLegacySubformColumnRefLabel(field.label, columnLabel), values);
          register(columnLabel, values);
          register(column.id, values);
        }
      } else if (field.type === 'tabs' && field.children?.length) {
        walk(field.children);
      }
    }
  };

  walk(fields);
  return columnValues;
}

function toFormulaNumericLiterals(values: unknown[]): string[] {
  const literals: string[] = [];
  for (const value of values) {
    if (!isEmptyFormulaOperand(value)) {
      const num = Number(value);
      if (Number.isFinite(num)) literals.push(String(num));
    }
  }
  return literals;
}

type SumIfColumnGroup = {
  subformLabel: string;
  columns: FieldSchema[];
  rows: Array<Record<string, unknown>>;
};

type SumIfColumnBinding = {
  group: SumIfColumnGroup;
  columnId: string;
};

/**
 * 把聚合函数参数里的子表列引用替换成该列各行的值，
 * 如两行总价 10.8 / 47.84 时 `SUM([总价])` → `SUM(10.8,47.84)`。
 * 同名字段以主表为准。SUMIF 不在这里摊平，改由按行判断后累加。
 */
export function expandSubformAggregateRefs(input: {
  formulaText: string;
  evalRow: Record<string, unknown>;
  columnValues: Map<string, unknown[]>;
}): string {
  if (!input.columnValues.size) return input.formulaText;

  const text = input.formulaText;
  const syntax = text.split('');
  for (const { start, end } of scanFormulaAtoms(text)) syntax.fill('~', start, end);

  let result = '';
  let offset = 0;
  for (const match of syntax.join('').matchAll(SUBFORM_AGGREGATE_CALL_PATTERN)) {
    const [call, fnName, argSyntax] = match;
    const end = match.index + call.length;
    const args: string[] = [];
    let expanded = false;
    const argStart = end - 1 - argSyntax.length;
    for (const arg of splitFormulaArgs(text.slice(argStart, end - 1))) {
      const ref = standaloneBracketRef(arg);
      const values = ref ? input.columnValues.get(ref) : undefined;
      if (values && !Object.hasOwn(input.evalRow, ref)) {
        args.push(...toFormulaNumericLiterals(values));
        expanded = true;
      } else if (arg) {
        args.push(arg);
      }
    }
    if (expanded) {
      result += `${text.slice(offset, match.index)}${fnName}(${args.join(',')})`;
      offset = end;
    }
  }
  return result + text.slice(offset);
}

function standaloneBracketRef(text: string): string {
  const [ref] = scanFormulaReferences(text);
  return ref?.kind === 'bracket' && ref.start === 0 && ref.end === text.length ? ref.label : '';
}

function indexSumIfColumns(
  fields: FieldSchema[],
  model: Record<string, unknown>,
): Map<string, SumIfColumnBinding> {
  const byLabel = new Map<string, SumIfColumnBinding>();

  const register = (key: string, binding: SumIfColumnBinding): void => {
    if (key && !byLabel.has(key)) byLabel.set(key, binding);
  };

  const walk = (list: FieldSchema[]): void => {
    for (const field of list) {
      if (field.type === 'subform') {
        const rawRows = model[field.id];
        const rows = Array.isArray(rawRows)
          ? rawRows.map((row) =>
              row && typeof row === 'object' ? (row as Record<string, unknown>) : {},
            )
          : [];
        const subformLabel = String(field.label || '').trim();
        const group: SumIfColumnGroup = {
          subformLabel,
          columns: field.children ?? [],
          rows,
        };
        for (const column of group.columns) {
          const columnLabel = String(column.label || '').trim();
          const binding = { group, columnId: column.id };
          register(buildSubformColumnRefLabel(subformLabel, columnLabel), binding);
          register(buildLegacySubformColumnRefLabel(subformLabel, columnLabel), binding);
          register(columnLabel, binding);
          register(column.id, binding);
        }
      } else if (field.type === 'tabs' && field.children?.length) {
        walk(field.children);
      }
    }
  };

  walk(fields);
  return byLabel;
}

function matchingParen(text: string, open: number): number {
  let depth = 0;
  const atoms = new Map(
    scanFormulaAtoms(text.slice(open)).map((atom) => [open + atom.start, open + atom.end]),
  );
  for (let i = open; i < text.length; i += 1) {
    const ch = text[i] ?? '';
    const end = atoms.get(i);
    if (end !== undefined) {
      i = end - 1;
    } else if (ch === '(') {
      depth += 1;
    } else if (ch === ')') {
      depth -= 1;
      if (depth === 0) return i;
    }
  }
  return -1;
}

function splitFormulaArgs(inner: string): string[] {
  const parts: string[] = [];
  let buf = '';
  let depth = 0;
  const atoms = new Map(scanFormulaAtoms(inner).map((atom) => [atom.start, atom.end]));
  for (let i = 0; i < inner.length; i += 1) {
    const ch = inner[i] ?? '';
    const end = atoms.get(i);
    if (end !== undefined) {
      buf += inner.slice(i, end);
      i = end - 1;
    } else if (ch === '(') {
      depth += 1;
      buf += ch;
    } else if (ch === ')') {
      depth -= 1;
      buf += ch;
    } else if (ch === ',' && depth === 0) {
      parts.push(buf.trim());
      buf = '';
    } else {
      buf += ch;
    }
  }
  if (buf.trim() || parts.length > 0) parts.push(buf.trim());
  return parts;
}

function isSumIfCallAt(text: string, index: number): boolean {
  if (text.slice(index, index + 5).toUpperCase() !== 'SUMIF') return false;
  const prev = index > 0 ? (text[index - 1] ?? '') : '';
  if (prev && /[A-Za-z0-9_]/.test(prev)) return false;
  return /^\s*\(/.test(text.slice(index + 5));
}

function formulaNumberLiteral(value: number): string {
  if (!Number.isFinite(value)) return '(0)';
  const normalized = Number.isInteger(value) ? value : Number(value.toFixed(10));
  return `(${String(normalized)})`;
}

function scalarSumIfOnRow(input: {
  call: string;
  group: SumIfColumnGroup;
  row: Record<string, unknown>;
  evalRow: Record<string, unknown>;
}): number {
  const rowEval: Record<string, unknown> = { ...input.evalRow };
  for (const column of input.group.columns) {
    const columnLabel = String(column.label || '').trim();
    const value = input.row[column.id];
    rowEval[column.id] = value;
    if (columnLabel) {
      rowEval[columnLabel] = value;
      rowEval[buildSubformColumnRefLabel(input.group.subformLabel, columnLabel)] = value;
      rowEval[buildLegacySubformColumnRefLabel(input.group.subformLabel, columnLabel)] = value;
    }
  }
  const masked = maskUnsafeFormulaFieldRefs(input.call, rowEval);
  const result = evaluateFormula(masked.formulaText, masked.evalRow, { resultType: 'number' });
  const num = typeof result === 'number' ? result : Number(result);
  return Number.isFinite(num) ? num : 0;
}

/** 条件字段是子表列时，按该子表逐行做单值 SUMIF 再相加；主表同名字段仍走原来的单值判断。 */
function reduceSumIfCall(input: {
  call: string;
  inner: string;
  bindings: Map<string, SumIfColumnBinding>;
  evalRow: Record<string, unknown>;
}): string {
  const args = splitFormulaArgs(input.inner);
  if (args.length < 3) return input.call;
  const ref = standaloneBracketRef(args[0] ?? '');
  if (!ref || Object.hasOwn(input.evalRow, ref)) return input.call;
  const binding = input.bindings.get(ref);
  if (!binding) return input.call;

  let total = 0;
  for (const row of binding.group.rows) {
    if (!isEmptyFormulaOperand(row[binding.columnId])) {
      total += scalarSumIfOnRow({
        call: input.call,
        group: binding.group,
        row,
        evalRow: input.evalRow,
      });
    }
  }
  return formulaNumberLiteral(total);
}

function expandSumIfSubformCalls(input: {
  formulaText: string;
  evalRow: Record<string, unknown>;
  schemaFields: FieldSchema[];
  model: Record<string, unknown>;
}): string {
  const bindings = indexSumIfColumns(input.schemaFields, input.model);
  if (!bindings.size) return input.formulaText;

  const text = input.formulaText;
  let out = '';
  const atoms = new Map(scanFormulaAtoms(text).map((atom) => [atom.start, atom.end]));
  for (let i = 0; i < text.length; i += 1) {
    const ch = text[i] ?? '';
    const end = atoms.get(i);
    if (end !== undefined) {
      out += text.slice(i, end);
      i = end - 1;
    } else if (isSumIfCallAt(text, i)) {
      const open = text.indexOf('(', i);
      const close = open >= 0 ? matchingParen(text, open) : -1;
      if (close < 0) {
        out += text.slice(i);
        break;
      }
      out += reduceSumIfCall({
        call: text.slice(i, close + 1),
        inner: text.slice(open + 1, close),
        bindings,
        evalRow: input.evalRow,
      });
      i = close;
    } else {
      out += ch;
    }
  }
  return out;
}

export function resolveDefaultFormulaValue(input: {
  formulaText: string;
  targetFieldType: string;
  model: Record<string, unknown>;
  dialogFields: Array<Record<string, unknown>>;
  schemaFields: FieldSchema[];
  excludeFieldId: string;
}): unknown {
  const evalRow = buildDefaultFormulaEvalRow({
    model: input.model,
    dialogFields: input.dialogFields,
    schemaFields: input.schemaFields,
    excludeFieldId: input.excludeFieldId,
  });

  const formulaText = normalizeDefaultFormulaFieldRefs(String(input.formulaText ?? ''));
  return evaluateDefaultFormulaWithEvalRow({
    formulaText: expandSubformAggregateRefs({
      formulaText: expandSumIfSubformCalls({
        formulaText,
        evalRow,
        schemaFields: input.schemaFields,
        model: input.model,
      }),
      evalRow,
      columnValues: collectSubformColumnValues(input.schemaFields, input.model),
    }),
    targetFieldType: input.targetFieldType,
    evalRow,
  });
}

type SubformDefaultFormulaTarget = {
  subform: FieldSchema;
  /** 该子表内配了默认公式的列 */
  columns: FieldSchema[];
};

function walkSubformDefaultFormulaTargets(
  fields: FieldSchema[],
  out: SubformDefaultFormulaTarget[],
): void {
  for (const field of fields) {
    if (field.type === 'subform') {
      const columns = (field.children ?? []).filter(
        (child) =>
          readDefaultMode(child.specialSettings) === 'formula' &&
          readDefaultFormulaText(child.specialSettings) !== '',
      );
      if (columns.length) out.push({ subform: field, columns });
    } else if (field.type === 'tabs' && field.children?.length) {
      walkSubformDefaultFormulaTargets(field.children, out);
    }
  }
}

/** 行内列按 id、列名、「子表名-列名」登记；同时保留「子表名.列名」兼容历史公式 */
function registerSubformRowColumnValue(input: {
  evalRow: Record<string, unknown>;
  column: FieldSchema;
  value: unknown;
  subformLabel: string;
}): void {
  input.evalRow[input.column.id] = input.value;

  const label = String(input.column.label || input.column.id).trim();
  if (!label) return;

  input.evalRow[label] = input.value;
  const refLabel = buildSubformColumnRefLabel(input.subformLabel, label);
  if (refLabel !== label) input.evalRow[refLabel] = input.value;
  const legacyRefLabel = buildLegacySubformColumnRefLabel(input.subformLabel, label);
  if (legacyRefLabel !== label && legacyRefLabel !== refLabel) {
    input.evalRow[legacyRefLabel] = input.value;
  }
}

/** 子表行公式的求值行：主表上下文 + 当前行同表列（行内值覆盖同名主表值） */
function buildSubformRowFormulaEvalRow(input: {
  rootEvalRow: Record<string, unknown>;
  columns: FieldSchema[];
  row: Record<string, unknown>;
  targetColumnId: string;
  subformLabel: string;
}): Record<string, unknown> {
  const evalRow: Record<string, unknown> = { ...input.rootEvalRow };

  for (const column of input.columns) {
    const value = column.id === input.targetColumnId ? undefined : input.row[column.id];
    if (value !== undefined) {
      registerSubformRowColumnValue({
        evalRow,
        column,
        value,
        subformLabel: input.subformLabel,
      });
    }
  }

  return evalRow;
}

/**
 * 子表列默认公式：对 model[子表id] 的每一行独立求值并写回该行。
 * recalculate=false 时只补空单元格（编辑态加载已有数据不覆盖）。
 */
export function applyDefaultFormulasToSubformRows(
  fields: FieldSchema[],
  model: Record<string, unknown>,
  options?: ApplyDefaultFormulasToRuntimeModelOptions & {
    includeRow?: (row: object) => boolean;
  },
): void {
  const targets: SubformDefaultFormulaTarget[] = [];
  walkSubformDefaultFormulaTargets(fields, targets);
  const { blocked } = orderFieldDependencies(buildFieldDependencyGraph(fields));

  for (const target of targets) {
    const rows = model[target.subform.id];
    if (Array.isArray(rows)) {
      const columns = target.subform.children ?? [];
      const rootEvalRow = buildDefaultFormulaEvalRow({
        model,
        dialogFields: [],
        schemaFields: fields,
        excludeFieldId: target.subform.id,
      });

      for (const row of rows) {
        if (row && typeof row === 'object' && (options?.includeRow?.(row) ?? true)) {
          applyDefaultFormulasToSubformRow({
            row: row as Record<string, unknown>,
            columns,
            targetColumns: target.columns.filter((column) => !blocked.has(column.id)),
            rootEvalRow,
            subformLabel: String(target.subform.label || '').trim(),
            recalculate: Boolean(options?.recalculate),
          });
        }
      }
    }
  }
}

function isEmptyFormulaOperand(value: unknown): boolean {
  if (value === null || value === undefined) return true;
  if (Array.isArray(value)) return value.length === 0;
  if (typeof value === 'string') return value.trim() === '';
  if (typeof value === 'number') return Number.isNaN(value);
  return false;
}

/**
 * 公式引用的字段全为空时不计算，避免空行被写成 0；
 * 无字段引用的常量/函数公式（如 NOW()）照常计算。
 */
function hasComputableFormulaOperand(
  formulaText: string,
  evalRow: Record<string, unknown>,
): boolean {
  const refs = scanFormulaReferences(formulaText)
    .map(({ label }) => label)
    .filter(Boolean);
  if (!refs.length) return true;
  return refs.some((ref) => !isEmptyFormulaOperand(evalRow[ref]));
}

function applyDefaultFormulasToSubformRow(input: {
  row: Record<string, unknown>;
  columns: FieldSchema[];
  targetColumns: FieldSchema[];
  rootEvalRow: Record<string, unknown>;
  subformLabel: string;
  recalculate: boolean;
}): void {
  for (const column of safeFormulaOrder(input.targetColumns, [
    {
      id: '__subform__',
      label: input.subformLabel,
      type: 'subform',
      children: input.columns,
    } as FieldSchema,
  ])) {
    const shouldSkip =
      !input.recalculate && hasEffectiveModelValueForCustomDefault(input.row[column.id]);
    if (!shouldSkip) {
      const formulaText = readDefaultFormulaText(column.specialSettings);
      const evalRow = buildSubformRowFormulaEvalRow({
        rootEvalRow: input.rootEvalRow,
        columns: input.columns,
        row: input.row,
        targetColumnId: column.id,
        subformLabel: input.subformLabel,
      });

      if (formulaSyntaxError(formulaText)) {
        if (input.recalculate) input.row[column.id] = '';
      } else if (hasComputableFormulaOperand(formulaText, evalRow)) {
        const value = evaluateDefaultFormulaWithEvalRow({
          formulaText,
          targetFieldType: column.type,
          evalRow,
        });
        if (value !== undefined) {
          input.row[column.id] = value;
        }
      } else if (input.recalculate && !isEmptyFormulaOperand(input.row[column.id])) {
        input.row[column.id] = '';
      }
    }
  }
}

const DATE_INPUT_FUNCTIONS = /\b(EDATE|DATEDIF)\s*\(/i;

/**
 * EDATE、DATEDIF 因为日期或月数不对而算不出来的字段，供填表页提示。
 * 每条形如「到期日：日期「abc」不对」，没有问题返回空数组。
 */
export function listDefaultFormulaInputIssues(
  fields: FieldSchema[],
  model: Record<string, unknown>,
): string[] {
  const out: string[] = [];
  const isTarget = (field: FieldSchema) =>
    readDefaultMode(field.specialSettings) === 'formula' &&
    DATE_INPUT_FUNCTIONS.test(readDefaultFormulaText(field.specialSettings));
  const add = (label: string, run: () => void) => {
    for (const issue of collectFormulaInputIssues(run)) out.push(`${label}：${issue}`);
  };

  const targets: FieldSchema[] = [];
  walkSchemaDefaultFormulaFields(fields, targets);
  for (const field of targets.filter(isTarget)) {
    add(String(field.label || field.id), () =>
      resolveDefaultFormulaValue({
        formulaText: readDefaultFormulaText(field.specialSettings),
        targetFieldType: field.type,
        model,
        dialogFields: [],
        schemaFields: fields,
        excludeFieldId: field.id,
      }),
    );
  }

  const subforms: SubformDefaultFormulaTarget[] = [];
  walkSubformDefaultFormulaTargets(fields, subforms);
  for (const { subform, columns } of subforms) {
    const rows = model[subform.id];
    if (Array.isArray(rows) && columns.some(isTarget)) {
      rows.forEach((row, index) => {
        if (!row || typeof row !== 'object') return;
        add(`${subform.label}第 ${index + 1} 行`, () =>
          applyDefaultFormulasToSubformRows(
            fields,
            { ...model, [subform.id]: [{ ...row }] },
            { recalculate: true },
          ),
        );
      });
    }
  }
  return out;
}

export async function applyDefaultFormulasToDialogModel(input: {
  dialogFields: Array<Record<string, unknown>>;
  model: Record<string, unknown>;
  schemaFields: FieldSchema[];
}): Promise<void> {
  const { blocked } = orderFieldDependencies(buildFieldDependencyGraph(input.schemaFields));
  const tasks = input.dialogFields.map(async (field) => {
    const specialSettings = (field.specialSettings ?? {}) as Record<string, unknown>;
    if (readDefaultMode(specialSettings) !== 'formula') return;
    const formulaText = readDefaultFormulaText(specialSettings);
    const key = String(field.key ?? '');
    const schemaFieldId = String(field.schemaFieldId ?? '');
    if (!key || !formulaText || blocked.has(schemaFieldId)) return;

    const value = resolveDefaultFormulaValue({
      formulaText,
      targetFieldType: String(field.type ?? ''),
      model: input.model,
      dialogFields: input.dialogFields,
      schemaFields: input.schemaFields,
      excludeFieldId: schemaFieldId,
    });
    if (value !== undefined) {
      input.model[key] = value;
    }
  });
  await Promise.all(tasks);
}

function walkSchemaDefaultFormulaFields(fields: FieldSchema[], out: FieldSchema[]): void {
  for (const field of fields) {
    if (field.type === 'divider' || field.type === 'query' || field.type === 'subform') {
      /* skip */
    } else if (field.type === 'tabs') {
      if (field.children?.length) walkSchemaDefaultFormulaFields(field.children, out);
    } else if (readDefaultMode(field.specialSettings) === 'formula') {
      out.push(field);
    }
  }
}

export function applyDefaultFormulasToSchemaModel(
  fields: FieldSchema[],
  model: Record<string, unknown>,
): void {
  // 先算子表行，主表公式才能聚合到本轮的行内结果
  applyDefaultFormulasToSubformRows(fields, model);

  const targets: FieldSchema[] = [];
  walkSchemaDefaultFormulaFields(fields, targets);
  for (const field of safeFormulaOrder(targets, fields)) {
    const formulaText = readDefaultFormulaText(field.specialSettings);
    if (formulaText) {
      const value = resolveDefaultFormulaValue({
        formulaText,
        targetFieldType: field.type,
        model,
        dialogFields: [],
        schemaFields: fields,
        excludeFieldId: field.id,
      });
      if (value !== undefined) {
        model[field.id] = value;
      }
    }
  }
}

export interface ApplyDefaultFormulasToRuntimeModelOptions {
  /**
   * 为 true 时随依赖字段变化重算默认公式（如预览/新建中用户改动了引用字段）。
   * 为 false 时仅对空字段写入（编辑态加载已有数据时不覆盖）。
   */
  recalculate?: boolean;
}

/** Runtime 默认公式：使用 model[field.id]；默认仅对空字段写入 */
export function applyDefaultFormulasToRuntimeModel(
  fields: FieldSchema[],
  model: Record<string, unknown>,
  options?: ApplyDefaultFormulasToRuntimeModelOptions,
): void {
  // 先算子表行，主表公式才能聚合到本轮的行内结果
  applyDefaultFormulasToSubformRows(fields, model, options);

  const targets: FieldSchema[] = [];
  walkSchemaDefaultFormulaFields(fields, targets);
  for (const field of safeFormulaOrder(targets, fields)) {
    const shouldSkip =
      !options?.recalculate && hasEffectiveModelValueForCustomDefault(model[field.id]);
    const formulaText = readDefaultFormulaText(field.specialSettings);
    if (!shouldSkip && formulaText && formulaSyntaxError(formulaText)) {
      if (options?.recalculate) model[field.id] = '';
    } else if (!shouldSkip && formulaText) {
      const value = resolveDefaultFormulaValue({
        formulaText,
        targetFieldType: field.type,
        model,
        dialogFields: [],
        schemaFields: fields,
        excludeFieldId: field.id,
      });
      if (value !== undefined) {
        model[field.id] = value;
      }
    }
  }

  applyDefaultFormulasToSubformRows(fields, model, options);
}

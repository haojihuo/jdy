import dayjs from 'dayjs';
import type { AssistField, AssistRef } from '@/service/api/formula-assist';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { normalizeDateTypeFormat } from '@/views/form-designer/utils/date-display';
import {
  applyDefaultFormulasToRuntimeModel,
  buildSubformColumnRefLabel,
  listDefaultFormulaCandidateFields,
  listDefaultFormulaInputIssues,
} from '@/views/form-designer/utils/default-value-formula-runtime';
import { getRadioNormalizedOptions } from '@/views/form-designer/utils/relation-attribute-utils';

/**
 * 「用一句话设置」的样例：造几行有代表性的输入，交给填表时用的同一个公式引擎算。
 * 这里只造输入，不算结果；结果一个字都不由 AI 给。
 */

const FORMULA_TYPES = new Set(['input_text', 'textarea', 'number', 'radio', 'checkbox', 'select', 'multi_select', 'date_time']);
const CHOICE_TYPES = new Set(['radio', 'checkbox', 'select', 'multi_select']);

export function supportsFormulaAssist(field: FieldSchema | null | undefined): boolean {
  return Boolean(field && FORMULA_TYPES.has(field.type));
}

function ownerSubform(fields: FieldSchema[], id: string): FieldSchema | null {
  for (const field of fields) {
    if (field.type === 'subform' && field.children?.some((child) => child.id === id)) return field;
    const inner = field.type === 'tabs' && field.children?.length ? ownerSubform(field.children, id) : null;
    if (inner) return inner;
  }
  return null;
}

function toAssistField(field: FieldSchema, group: string): AssistField {
  const out: AssistField = { label: String(field.label || field.id).trim(), type: field.type };
  if (group) out.group = group;
  if (field.type === 'date_time') out.format = normalizeDateTypeFormat(String(field.specialSettings?.format ?? ''));
  if (CHOICE_TYPES.has(field.type)) {
    out.options = getRadioNormalizedOptions(field)
      .slice(0, 200)
      .map((item) => ({ label: String(item.label), value: String(item.value) }));
  }
  return out;
}

/** 设计器里现在的字段（可能还没保存）→ 接口要的清单 */
export function buildAssistFields(allFields: FieldSchema[], field: FieldSchema): { target: AssistField; fields: AssistField[] } {
  const owner = ownerSubform(allFields, field.id);
  return {
    target: toAssistField(field, owner ? String(owner.label || '').trim() : ''),
    fields: listDefaultFormulaCandidateFields(allFields, field.id).map((item) => toAssistField(item.field, item.subformLabel)),
  };
}

/** 输入框里的提示说法：用这张表自己的字段拼，不写死行业 */
export function exampleSentences(target: AssistField, fields: AssistField[]): string[] {
  const usable = fields.filter((item) => !item.group || item.group === target.group);
  const dates = usable.filter((item) => item.type === 'date_time').map((item) => item.label);
  const nums = usable.filter((item) => item.type === 'number').map((item) => item.label);
  const texts = usable.filter((item) => item.type === 'input_text').map((item) => item.label);
  const columns = fields.filter((item) => item.group && item.group !== target.group && item.type === 'number');
  const out: string[] = [];
  if (target.type === 'date_time') {
    if (dates[0]) out.push(`从${dates[0]}往后推 6 年`, `${dates[0]}往前推 30 天`, `${dates[0]}当月最后一天`);
  } else if (target.type === 'number') {
    if (nums[1]) out.push(`${nums[0]}乘${nums[1]}，没填就空着`);
    if (columns[0]) out.push(`${columns[0].group}里${columns[0].label}的合计`);
    if (dates[1]) out.push(`从${dates[0]}到${dates[1]}相差几天`);
    if (nums[0] && out.length < 3) out.push(`${nums[0]}加 6%，保留两位小数`);
  } else {
    if (nums[0]) out.push(`如果${nums[0]}大于 100 就写超标，否则写正常`);
    if (texts[1]) out.push(`${texts[0]}和${texts[1]}连起来，中间用横杠隔开`);
    else if (texts[0]) out.push(`${texts[0]}的后四位`);
  }
  return out.slice(0, 3);
}

export interface SampleColumn {
  ref: string;
  label: string;
  kind: AssistRef['kind'];
  /** 目标在主表、它在明细里：一行样例里填的是一列数，用逗号隔开 */
  many: boolean;
  format: string;
  options: Array<{ label: string; value: string }>;
}

export interface SampleRow {
  note: string;
  values: Record<string, string>;
}

export interface SampleTable {
  columns: SampleColumn[];
  rows: SampleRow[];
}

const UNIT_NUMBERS: Record<string, string[]> = {
  years: ['3', '1', '1'],
  quarters: ['2', '1', '4'],
  months: ['6', '1', '12'],
  weeks: ['2', '1', '4'],
  days: ['30', '1', '365'],
};
const PLAIN_NUMBERS = [
  ['10', '3', '2.5'],
  ['20', '8', '4'],
  ['5', '100', '1.2'],
];
const COLUMN_NUMBERS = ['10, 20, 30', '5', '1.5, 2.5'];
const TEXTS = ['张三', '李小明', 'A-1024'];
const TIMES = [' 09:00', ' 17:30', ' 20:15'];

function findRef(allFields: FieldSchema[], targetId: string, ref: string) {
  return listDefaultFormulaCandidateFields(allFields, targetId).find((item) => {
    const label = String(item.field.label || item.field.id).trim();
    return (item.subformLabel ? buildSubformColumnRefLabel(item.subformLabel, label) : label) === ref;
  });
}

function dateValue(row: number, order: number, format: string): string {
  // 平常的一天、1 月 31 日、闰年 2 月 29 日；第二个日期依次晚一个多月、29 天、一年差一天
  const starts = ['2026-03-15', '2024-01-31', '2024-02-29'];
  const ends = ['2026-04-20', '2024-02-29', '2025-02-28'];
  const base = order === 0 ? starts[row] : dayjs(ends[row]).add((order - 1) * 7, 'day').format('YYYY-MM-DD');
  const text = base + (format.includes('H') ? TIMES[order % TIMES.length] : '') + (format.includes('s') ? ':00' : '');
  return format === 'YYYY-MM' ? base.slice(0, 7) : text;
}

function sampleValue(col: SampleColumn, ref: AssistRef, row: number, order: number): string {
  if (col.many) return COLUMN_NUMBERS[row];
  if (col.kind === 'date') return dateValue(row, order, col.format);
  if (col.kind === 'num') {
    if (ref.unit) return UNIT_NUMBERS[ref.unit]?.[row] ?? '1';
    return ref.tries[row] ?? PLAIN_NUMBERS[order % PLAIN_NUMBERS.length][row];
  }
  if (col.kind === 'text') return ref.tries[row] ?? TEXTS[(row + order) % TEXTS.length];
  const said = ref.tries[0];
  const others = col.options.map((item) => item.value).filter((value) => value !== said);
  return (said ? [said, ...others] : others)[row] ?? said ?? others[0] ?? '';
}

/** 3 行有值（含月底、闰年 2 月 29 日）+ 1～2 行没填 */
export function buildSamples(allFields: FieldSchema[], field: FieldSchema, refs: AssistRef[]): SampleTable {
  const order: Record<string, number> = {};
  const columns = refs.map((ref): SampleColumn => {
    const hit = findRef(allFields, field.id, ref.ref);
    return {
      ref: ref.ref,
      label: ref.group ? `${ref.group}·${ref.label}` : ref.label,
      kind: ref.kind,
      many: Boolean(hit?.subformLabel && !hit.sameSubform),
      format: ref.kind === 'date' ? normalizeDateTypeFormat(String(hit?.field.specialSettings?.format ?? '')) : '',
      options: hit && CHOICE_TYPES.has(hit.field.type) ? getRadioNormalizedOptions(hit.field).map((item) => ({ label: String(item.label), value: String(item.value) })) : [],
    };
  });
  const orders = columns.map((col) => {
    order[col.kind] = (order[col.kind] ?? -1) + 1;
    return order[col.kind];
  });
  if (!columns.length) return { columns, rows: [{ note: '', values: {} }] };

  const hasDate = columns.some((col) => col.kind === 'date' && col.format !== 'YYYY-MM');
  const notes = hasDate ? ['平常的一天', '月底', '闰年 2 月 29 日'] : ['', '', ''];
  const rows: SampleRow[] = notes.map((note, row) => ({
    note,
    values: Object.fromEntries(columns.map((col, i) => [col.ref, sampleValue(col, refs[i], row, orders[i])])),
  }));
  // 选项少的时候会造出一样的行，留一行就够
  const seen = new Set<string>();
  for (let i = 0; i < rows.length; i += 1) {
    const key = JSON.stringify(rows[i].values);
    if (seen.has(key)) rows.splice(i--, 1);
    seen.add(key);
  }
  if (columns.length > 1) {
    // 最后一项没填：前面的照第一行填
    const last = columns[columns.length - 1];
    rows.push({ note: `${last.label}没填`, values: { ...rows[0].values, [last.ref]: '' } });
  }
  rows.push({ note: columns.length > 1 ? '都没填' : '没填', values: Object.fromEntries(columns.map((col) => [col.ref, ''])) });
  return { columns, rows };
}

/** 只留目标字段的公式，别的字段自己的公式、联动、默认值不参与，样例才只反映这一条公式 */
function isolate(fields: FieldSchema[], targetId: string, formula: string): FieldSchema[] {
  return fields.map((field) => ({
    ...field,
    specialSettings: {
      ...field.specialSettings,
      defaultValue: '',
      defaultLinkage: null,
      formulaText: '',
      defaultCurrentTime: false,
      defaultMode: field.id === targetId ? 'formula' : 'custom',
      defaultFormulaText: field.id === targetId ? formula : '',
    },
    children: field.children?.length ? isolate(field.children, targetId, formula) : field.children,
  })) as FieldSchema[];
}

function typed(col: SampleColumn, type: string, text: string): unknown {
  const value = text.trim();
  if (value === '') return type === 'checkbox' || type === 'multi_select' ? [] : '';
  if (col.kind === 'num') {
    const n = Number(value);
    return Number.isNaN(n) ? value : n;
  }
  return type === 'checkbox' || type === 'multi_select' ? [value] : value;
}

function show(value: unknown, field: FieldSchema): string {
  if (value === null || value === undefined || value === '') return '';
  if (Array.isArray(value)) return value.map(String).join('、');
  if (field.type === 'date_time') {
    const d = dayjs(String(value));
    return d.isValid() ? d.format(normalizeDateTypeFormat(String(field.specialSettings?.format ?? ''))) : String(value);
  }
  if (field.type === 'number' && Number.isFinite(Number(value))) {
    const s = field.specialSettings as { keepDecimalDigits?: boolean; precision?: number } | undefined;
    return s?.keepDecimalDigits && Number.isInteger(s.precision) ? Number(value).toFixed(s.precision) : String(Number(Number(value).toFixed(8)));
  }
  if (CHOICE_TYPES.has(field.type)) {
    const hit = getRadioNormalizedOptions(field).find((item) => String(item.value) === String(value));
    return hit ? String(hit.label) : String(value);
  }
  return String(value);
}

export interface SampleResult {
  /** 空 = 这一行算出来是空的 */
  text: string;
  /** 算不出来的原因，例如月数不是数字 */
  issue: string;
}

/** 用填表时的公式引擎算一行 */
export function runSample(allFields: FieldSchema[], field: FieldSchema, formula: string, table: SampleTable, row: SampleRow): SampleResult {
  const fields = isolate(allFields, field.id, formula);
  const owner = ownerSubform(fields, field.id);
  const model: Record<string, unknown> = {};
  const line: Record<string, unknown> = {};
  for (const col of table.columns) {
    const hit = findRef(allFields, field.id, col.ref);
    const text = row.values[col.ref] ?? '';
    if (hit && col.many) {
      const sub = ownerSubform(allFields, hit.field.id);
      const cells = text.split(/[,，、\s]+/).filter(Boolean);
      const rows = ((sub && model[sub.id]) || []) as Array<Record<string, unknown>>;
      cells.forEach((cell, i) => {
        rows[i] = { ...rows[i], [hit.field.id]: typed(col, hit.field.type, cell) };
      });
      if (sub) model[sub.id] = rows;
    } else if (hit) {
      (hit.sameSubform ? line : model)[hit.field.id] = typed(col, hit.field.type, text);
    }
  }
  if (owner) model[owner.id] = [line];
  try {
    applyDefaultFormulasToRuntimeModel(fields, model, { recalculate: true });
    const value = owner ? (model[owner.id] as Array<Record<string, unknown>>)[0]?.[field.id] : model[field.id];
    const issue = (listDefaultFormulaInputIssues(fields, model)[0] ?? '').replace(/^[^：]*：/, '');
    return { text: show(value, field), issue };
  } catch {
    return { text: '', issue: '这一行算不出来' };
  }
}

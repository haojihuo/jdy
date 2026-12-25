import type { CounterConfig, CounterExceed, CounterLimit, CounterLine, CounterMeta, CounterOp, CounterRef, CounterRule, CounterScope, CounterSign, CounterTarget, CounterTargetNumber } from '@/service/api/counters';
import { isNumericField, opNeedsValue } from './automation-text';
import { type LineText, counterSentence, isPlainNumber, numText } from './counter-text';

/** 自动加减规则：界面上的样子 ↔ 存下来的样子，和保存前的检查 */

export interface LineForm {
  sign: CounterSign;
  amountKind: 'field' | 'const';
  amountField: string;
  amountConst: string;
  /** 改哪张表：`系统id:栏目id` */
  target: string;
  ref: string;
  number: string;
}

export interface LimitForm {
  min: string;
  max: string;
  exceed: CounterExceed;
}

export interface ConditionForm {
  field: string;
  op: CounterOp | '';
  value: string;
}

export interface CounterForm {
  name: string;
  named: boolean;
  each: string;
  where: ConditionForm[];
  lines: LineForm[];
  /** 键是 numberKey：上下限设在「被改的数」上，几处改同一个数时共用一份 */
  limits: Record<string, LimitForm>;
  /** 不够时告诉填表人还剩多少 */
  tell: boolean;
}

/** 目标表不归这个人管时，后端把要改的数换成这个编号，名字换成「看不到」一类的说法，也不给上下限 */
export const HIDDEN = 'hidden';
export const isHiddenRule = (rule: Pick<CounterRule, 'config'>) => rule.config.lines.some((l) => l.field === HIDDEN);

export const tableKey = (t: { system_id: number; column_id: number }) => `${t.system_id}:${t.column_id}`;
export const numberKey = (line: Pick<LineForm, 'target' | 'number'>) => `${line.target}:${line.number}`;
export const emptyLine = (): LineForm => ({ sign: '-', amountKind: 'field', amountField: '', amountConst: '1', target: '', ref: '', number: '' });
export const emptyLimit = (): LimitForm => ({ min: '0', max: '', exceed: 'block' });

export const scopeOf = (meta: CounterMeta, each: string): CounterScope | undefined => meta.scopes.find((s) => s.each === each);
export const targetOf = (meta: CounterMeta, key: string): CounterTarget | undefined => meta.targets.find((t) => tableKey(t) === key);
export const numberOf = (meta: CounterMeta, line: Pick<LineForm, 'target' | 'number'>): CounterTargetNumber | undefined => targetOf(meta, line.target)?.numbers.find((n) => n.id === line.number);

/** 能用来找那一条的字段：按行算时，行里的和主表的都行 */
export function refsOf(meta: CounterMeta, each: string): CounterRef[] {
  const own = scopeOf(meta, each)?.refs ?? [];
  if (each === 'root') return own;
  return [...own, ...(scopeOf(meta, 'root')?.refs ?? []).map((r) => ({ ...r, label: `主表 · ${r.label}` }))];
}

export function limitFrom(limit: Omit<CounterLimit, 'field'>): LimitForm {
  return { min: numText(limit.min), max: numText(limit.max), exceed: limit.on_exceed };
}

export function lineText(meta: CounterMeta, each: string, line: LineForm): LineText {
  const amount = scopeOf(meta, each)?.amounts.find((a) => a.id === line.amountField);
  return {
    sign: line.sign,
    amountLabel: line.amountKind === 'field' ? (amount?.label ?? '') : '',
    amountConst: line.amountKind === 'const' ? line.amountConst.trim() : '',
    refLabel: refsOf(meta, each).find((r) => r.field === line.ref)?.label ?? '',
    target: targetOf(meta, line.target)?.name ?? '',
    number: numberOf(meta, line)?.label ?? '',
  };
}

export function formSentence(form: CounterForm, meta: CounterMeta, source: string): string {
  // 看不到的数没有上下限可说，不能拿默认值充数
  const first = form.lines.length === 1 && form.lines[0].number !== HIDDEN ? form.limits[numberKey(form.lines[0])] : undefined;
  return counterSentence({
    source,
    each: form.each === 'root' ? '' : (scopeOf(meta, form.each)?.label ?? '明细'),
    conditions: form.where.filter((w) => w.field && w.op).map((w) => ({ label: meta.conditions.find((f) => f.id === w.field)?.label ?? '（已删除的字段）', op: w.op as CounterOp, value: w.value })),
    lines: form.lines.map((l) => lineText(meta, form.each, l)),
    exceed: first?.exceed ?? null,
  });
}

function lineFrom(line: CounterLine, meta: CounterMeta, each: string): LineForm {
  const ref = refsOf(meta, each).find((r) => r.field === line.target.field);
  return {
    sign: line.sign,
    amountKind: line.amount.kind,
    amountField: line.amount.kind === 'field' ? line.amount.value : '',
    amountConst: line.amount.kind === 'const' ? numText(line.amount.value) : '1',
    target: ref ? tableKey(ref) : '',
    ref: ref?.field ?? '',
    number: line.field,
  };
}

export function formFromRule(rule: CounterRule, meta: CounterMeta): CounterForm {
  const { each, where, lines } = rule.config;
  const form: CounterForm = { name: rule.name, named: true, each, where: where.map((w) => ({ ...w })), lines: lines.map((l) => lineFrom(l, meta, each)), limits: {}, tell: rule.config.show_remaining === true };
  for (const line of form.lines) {
    const saved = rule.limits.find((l) => l.field === line.number && (!l.column_id || line.target === tableKey({ system_id: l.system_id ?? rule.system_id, column_id: l.column_id })));
    const now = numberOf(meta, line)?.limit ?? saved;
    form.limits[numberKey(line)] = now ? limitFrom(now) : emptyLimit();
  }
  return form;
}

export function counterRuleSentence(rule: CounterRule, source: string, meta: CounterMeta): string {
  return formSentence(formFromRule(rule, meta), meta, source);
}

/** 这里改不了的规则（通过接口配了「改本单自己」）：只能看，不能在页面上存 */
export const editableHere = (rule: CounterRule) => rule.config.lines.every((l) => l.target.by === 'field');

// ---------- 检查：返回每一步的问题 ----------

export function checkWhere(form: CounterForm, meta: CounterMeta): string[] {
  const out: string[] = [];
  if (!scopeOf(meta, form.each)) out.push('原来用的明细已经不在表单里了，请重新选按什么算');
  for (const w of form.where) {
    const field = meta.conditions.find((f) => f.id === w.field);
    if (!field || !w.op) out.push('有一个条件没有选完整，请补上或者删掉');
    else if (opNeedsValue(w.op) && !w.value.trim()) out.push(`条件「${field.label}」还没有填要比的内容`);
    else if (opNeedsValue(w.op) && isNumericField(field.type) && !isPlainNumber(w.value)) out.push(`条件「${field.label}」要填数字`);
  }
  return [...new Set(out)];
}

const tag = (form: CounterForm, i: number) => (form.lines.length > 1 ? `第 ${i + 1} 处：` : '');

export function checkAmounts(form: CounterForm, meta: CounterMeta): string[] {
  const amounts = scopeOf(meta, form.each)?.amounts ?? [];
  return form.lines.flatMap((l, i) => {
    if (l.amountKind === 'field') return amounts.some((a) => a.id === l.amountField) ? [] : [`${tag(form, i)}还没有选按哪个数量`];
    return isPlainNumber(l.amountConst) && Number(l.amountConst) > 0 ? [] : [`${tag(form, i)}固定的数要大于 0，最多 6 位小数`];
  });
}

export function checkTargets(form: CounterForm, meta: CounterMeta): string[] {
  const refs = refsOf(meta, form.each);
  const out = form.lines.flatMap((l, i) => {
    if (!targetOf(meta, l.target)) return [`${tag(form, i)}还没有选改哪张表`];
    const number = numberOf(meta, l);
    if (!number) return [`${tag(form, i)}还没有选改哪个数`];
    if (number.blocked) return [`${tag(form, i)}「${number.label}」不能选：${number.blocked}`];
    return refs.some((r) => r.field === l.ref && tableKey(r) === l.target) ? [] : [`${tag(form, i)}还没有选靠哪个字段找到那一条`];
  });
  const same = form.lines.map((l) => `${numberKey(l)}|${l.ref}`);
  if (!out.length && new Set(same).size < same.length) out.push('有两处改的是同一条的同一个数，请合成一处');
  return out;
}

export function usedNumbers(form: CounterForm, meta: CounterMeta): Array<{ key: string; label: string; table: string; number: CounterTargetNumber }> {
  const out = new Map<string, { key: string; label: string; table: string; number: CounterTargetNumber }>();
  for (const line of form.lines) {
    const number = numberOf(meta, line);
    if (number) out.set(numberKey(line), { key: numberKey(line), label: number.label, table: targetOf(meta, line.target)?.name ?? '', number });
  }
  return [...out.values()];
}

/** 有会拦、会提醒的上下限，才谈得上要不要告诉还剩多少 */
export const canTell = (form: CounterForm, meta: CounterMeta) => usedNumbers(form, meta).some(({ key }) => (form.limits[key]?.exceed ?? 'none') !== 'none');

export function checkLimits(form: CounterForm, meta: CounterMeta): string[] {
  const out: string[] = [];
  for (const { key, label } of usedNumbers(form, meta)) {
    const l = form.limits[key];
    const limited = l && l.exceed !== 'none';
    if (limited && [l.min, l.max].some((v) => v.trim() && !isPlainNumber(v))) out.push(`「${label}」的上下限要填数字，不限就留空`);
    else if (limited && !l.min.trim() && !l.max.trim()) out.push(`「${label}」最低、最高至少填一个；都不想限，请选「不管」`);
    else if (limited && l.min.trim() && l.max.trim() && Number(l.min) > Number(l.max)) out.push(`「${label}」最低不能比最高还大`);
  }
  if (!form.name.trim()) out.push('给规则起个名字');
  return out;
}

export function configOf(form: CounterForm, meta: CounterMeta): CounterConfig {
  return {
    each: form.each,
    where: form.where.map((w) => ({ field: w.field, op: w.op as CounterOp, value: opNeedsValue(w.op) ? w.value.trim() : '' })),
    lines: form.lines.map((l) => ({
      target: { by: 'field', field: l.ref },
      field: l.number,
      sign: l.sign,
      amount: l.amountKind === 'field' ? { kind: 'field', value: l.amountField } : { kind: 'const', value: l.amountConst.trim() },
    })),
    show_remaining: form.tell && canTell(form, meta),
  };
}

export function limitsOf(form: CounterForm, meta: CounterMeta): CounterLimit[] {
  return usedNumbers(form, meta).map(({ key, number }) => {
    const [system, column, field] = key.split(':');
    const l = form.limits[key] ?? emptyLimit();
    const keep = (v: string) => (l.exceed === 'none' || !v.trim() ? null : v.trim());
    return { system_id: Number(system), column_id: Number(column), field, min: keep(l.min), max: keep(l.max), on_exceed: l.exceed, decimals: number.decimals };
  });
}

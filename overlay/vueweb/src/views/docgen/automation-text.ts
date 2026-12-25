import type { DocgenConditionOp, DocgenField } from '@/service/api/docgen';

/**
 * 自动化规则的「大白话」：触发时机、条件、动作各自怎么说，整条规则怎么复述。纯函数，不依赖页面。
 */

/** 规则什么时候跑：前三种是自动，manual = 成员在列表里勾选记录、自己点「生成单据」 */
export type AutomationWhen = 'submitted' | 'approved' | 'rejected' | 'manual';

export const OP_TEXT: Record<DocgenConditionOp, string> = {
  eq: '等于',
  ne: '不等于',
  gt: '大于',
  gte: '大于或等于',
  lt: '小于',
  lte: '小于或等于',
  empty: '没有填',
  not_empty: '填了内容',
};

const NUMERIC = ['number', 'currency', 'percent'];
const COMPARABLE = ['input_text', 'textarea', 'serial_number', 'select', 'radio', ...NUMERIC];

/** 这种字段能怎么比：数字能比大小，文字和选项能比等不等，别的只能看填没填（和后端同一个口径） */
export function opsForType(type: string): DocgenConditionOp[] {
  if (NUMERIC.includes(type)) return ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'empty', 'not_empty'];
  if (COMPARABLE.includes(type)) return ['eq', 'ne', 'empty', 'not_empty'];
  return ['not_empty', 'empty'];
}

export function opNeedsValue(op: string): boolean {
  return op !== '' && op !== 'empty' && op !== 'not_empty';
}

export function isNumericField(type: string): boolean {
  return NUMERIC.includes(type);
}

export function conditionText(label: string, op: DocgenConditionOp, value: string): string {
  return opNeedsValue(op) ? `「${label}」${OP_TEXT[op]}「${value}」` : `「${label}」${OP_TEXT[op]}`;
}

/** 名字多了只念前几个 */
export function listText(names: string[], max = 3): string {
  const clean = names.filter(Boolean);
  if (clean.length <= max) return clean.join('、');
  return `${clean.slice(0, max).join('、')} 等 ${clean.length} 个`;
}

export interface RecapInput {
  source: string;
  when: AutomationWhen;
  conditions: Array<{ label: string; op: DocgenConditionOp; value: string }>;
  generate: { target: string; byRow: boolean; subform: string; draft: boolean } | null;
  notify: { to: string[] } | null;
}

const WHEN_TEXT: Record<AutomationWhen, (source: string) => string> = {
  submitted: (s) => `每当有人提交一张「${s}」`,
  approved: (s) => `每当一张「${s}」的流程通过`,
  rejected: (s) => `每当一张「${s}」的流程被拒绝`,
  manual: (s) => `有人在「${s}」列表里勾选记录、点「生成单据」时`,
};

/** 整条规则一句话。还没选好的部分用「……」占位，让人看得出缺什么 */
export function recapText(input: RecapInput): string {
  const parts = [WHEN_TEXT[input.when](input.source)];
  if (input.conditions.length) parts.push(`如果${input.conditions.map((c) => conditionText(c.label, c.op, c.value)).join('，并且')}`);
  const actions: string[] = [];
  if (input.generate) {
    const target = input.generate.target ? `「${input.generate.target}」` : '……（还没选生成到哪张表单）';
    const how = input.generate.byRow ? `按「${input.generate.subform || '明细'}」每一行生成一张${target}` : `生成一张${target}`;
    actions.push(`${how}${input.generate.draft ? '草稿' : ''}`);
  }
  if (input.notify) actions.push(`给${input.notify.to.length ? listText(input.notify.to, 4) : '……（还没选通知谁）'}发一条站内通知`);
  const auto = input.when === 'manual' ? '就' : '系统就自动';
  parts.push(actions.length ? `${auto}${actions.join('，并')}` : '……（还没选做什么）');
  return `${parts.join('，')}。`;
}

/** 没起名字时的默认名称，保存前随时能改 */
export function defaultRuleName(input: Pick<RecapInput, 'source' | 'when' | 'generate' | 'notify'>): string {
  const when = { submitted: '提交后', approved: '通过后', rejected: '被拒绝后', manual: '' }[input.when];
  const what = input.generate ? `生成${input.generate.target || '单据'}` : '发通知';
  return `${input.source}${when}${what}`.slice(0, 60);
}

/** 按同名、同类型找来源字段：名称完全一样优先，其次去掉空格和标点后一样 */
export function matchField(target: DocgenField, candidates: DocgenField[], compatible: (source: string, target: string) => boolean): DocgenField | undefined {
  const plain = (s: string) => s.replace(/[\s（）()【】[\]:：、，,._-]/g, '').toLowerCase();
  const fit = candidates.filter((f) => compatible(f.type, target.type));
  const best = (list: DocgenField[]) => list.find((f) => f.type === target.type) ?? list[0];
  const exact = best(fit.filter((f) => f.label === target.label));
  if (exact) return exact;
  const key = plain(target.label);
  return key ? best(fit.filter((f) => plain(f.label) === key)) : undefined;
}

// ---------- 通知里的字段：界面上写「{{字段名称}}」，存的是「{{字段 id}}」 ----------

const TOKEN = /\{\{\s*([^{}]+?)\s*\}\}/g;

/** 每个字段在通知里叫什么：名称重复的后面加编号，保证能认回来；名称里的大括号去掉 */
export function tokenLabels(fields: Array<Pick<DocgenField, 'id' | 'label'>>): Map<string, string> {
  const used = new Map<string, number>();
  const out = new Map<string, string>();
  for (const f of fields) {
    const base = f.label.replace(/[{}]/g, '').trim() || '字段';
    const n = (used.get(base) ?? 0) + 1;
    used.set(base, n);
    out.set(f.id, n === 1 ? base : `${base}（${n}）`);
  }
  return out;
}

export const GONE_FIELD = '已删除的字段';

export function tokensToLabels(text: string, labels: Map<string, string>): string {
  return text.replace(TOKEN, (_, id: string) => `{{${labels.get(id) ?? GONE_FIELD}}}`);
}

/** 存之前换回字段 id；认不出来的名称放进 unknown，由调用方提示 */
export function labelsToTokens(text: string, labels: Map<string, string>): { text: string; unknown: string[] } {
  const ids = new Map([...labels].map(([id, label]) => [label, id]));
  const unknown: string[] = [];
  const out = text.replace(TOKEN, (whole, label: string) => {
    const id = ids.get(label);
    if (id) return `{{${id}}}`;
    if (!unknown.includes(label)) unknown.push(label);
    return whole;
  });
  return { text: out, unknown };
}

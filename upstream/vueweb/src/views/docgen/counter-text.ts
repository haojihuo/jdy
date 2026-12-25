import type { CounterExceed, CounterField, CounterNumber, CounterSign } from '@/service/api/counters';
import { type RecapInput, conditionText } from './automation-text';

/** 自动加减的「大白话」：一句话说清规则、举个带数字的例子、不够时怎么说。纯函数，不依赖页面。 */

/** 1.500000 → 1.5；大数、小数都按字符串处理，不丢精度 */
export function numText(value: CounterNumber | null | undefined): string {
  const s = String(value ?? '').trim();
  if (!s) return '';
  if (!/^[+-]?\d+(\.\d+)?$/.test(s)) return s;
  const out = s.replace(/^\+/, '').replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
  return out === '-0' ? '0' : out;
}

export function deltaText(value: CounterNumber): string {
  const s = numText(value);
  return s.startsWith('-') || s === '0' || s === '' ? s : `+${s}`;
}

export function isPlainNumber(s: string): boolean {
  return /^-?\d{1,18}(\.\d{1,6})?$/.test(s.trim());
}

const VOID = /作废|无效|取消/;

/** 有没有「状态」一类、带「作废」选项的字段：有就提醒要不要排除 */
export function voidChoice(fields: CounterField[]): { field: CounterField; option: string } | null {
  for (const field of fields) {
    const option = field.options?.find((o) => VOID.test(o));
    if (option) return { field, option };
  }
  return null;
}

export interface LineText {
  sign: CounterSign;
  /** 数量取自哪个字段；固定数时为空 */
  amountLabel: string;
  amountConst: string;
  refLabel: string;
  target: string;
  number: string;
}

const pick = (name: string, blank: string) => (name ? `「${name}」` : `……（还没选${blank}）`);

function lineSentence(l: LineText): string {
  const amount = l.amountConst ? `固定的 ${l.amountConst}` : pick(l.amountLabel, '按哪个数量');
  return `把${pick(l.target, '哪张表')}里「${l.refLabel || '……'}」对应那一条的${pick(l.number, '哪个数')}${l.sign === '-' ? '减去' : '加上'}${amount}`;
}

const EXCEED_TEXT: Record<CounterExceed, string> = { block: '不够时不让提交', warn: '不够时照常提交，并提醒管理员', none: '不够时也照常提交' };

export function counterSentence(input: { source: string; each: string; conditions: RecapInput['conditions']; lines: LineText[]; exceed: CounterExceed | null }): string {
  const parts = [`每当有人提交一张「${input.source}」`];
  if (input.conditions.length) parts.push(`如果${input.conditions.map((c) => conditionText(c.label, c.op, c.value)).join('，并且')}`);
  parts.push(`${input.each ? `「${input.each}」每一行都` : '系统就'}${input.lines.map(lineSentence).join('，同时')}`);
  return `${parts.join('，')}。${input.exceed ? `${EXCEED_TEXT[input.exceed]}。` : ''}`;
}

const round = (n: number) => numText(n.toFixed(6));

/** 带数字的例子：提交、改少、删除各变成多少，再加一个不够的 */
export function counterExample(line: LineText, limit: { min: string; exceed: CounterExceed; tell: boolean } | null): string[] {
  const name = line.number || '这个数';
  const fixed = isPlainNumber(line.amountConst);
  const amount = fixed ? Number(line.amountConst) : 5;
  if (!(amount > 0)) return [];
  const dir = line.sign === '-' ? -1 : 1;
  const min = limit && isPlainNumber(limit.min) ? Number(limit.min) : null;
  const start = Math.max(20 * amount, (min ?? 0) + 4 * amount);
  const out = [`假设「${name}」现在是 ${round(start)}。单子上${fixed ? `固定算 ${round(amount)}` : `填 ${amount}`}，提交后变成 ${round(start + dir * amount)}。`];
  if (!fixed) out.push(`后来把 ${amount} 改成 3，自动变成 ${round(start + dir * 3)}。`);
  out.push(`单子删了，变回 ${round(start)}。`);
  if (line.sign === '-' && min !== null && limit && limit.exceed !== 'none') {
    const left = Number(round(min + amount * 0.4));
    const lack = round(amount - (left - min));
    const blocked = limit.tell ? '不让提交，并告诉填表人还剩多少、差多少' : '不让提交，只告诉填表人这一项不够';
    out.push(`如果只剩 ${round(left)}${min ? `、最低要留 ${round(min)}` : ''}，还差 ${lack}：${limit.exceed === 'block' ? blocked : '照常提交，同时提醒管理员'}。`);
  }
  return out;
}

export interface ShortItem {
  row?: number | null;
  target?: string;
  field?: string;
  available?: CounterNumber | null;
  need?: CounterNumber | null;
  short?: CounterNumber | null;
  message?: string;
  /** false = 不是不够，是会超过上限 */
  out?: boolean;
}

/** 「第 2 行「某某」的「数量」不够：还剩 3，这次要 5，差 2」。规则没开「告诉填表人还剩多少」时后端不给数，只说不够 */
export function shortageText(item: ShortItem): string {
  // 没带名称的（那一格只存了编号）也要说清是第几行的哪个数
  if (!item.target && !item.field) return item.message ?? '';
  const where = `${item.row ? `第 ${item.row} 行` : ''}${item.target ? `「${item.target}」` : ''}${item.field ? `${item.row || item.target ? '的' : ''}「${item.field}」` : ''}`;
  const has = (v: unknown) => v !== null && v !== undefined && v !== '';
  if (item.out === false) {
    const room = [has(item.available) && `最多还能加 ${numText(item.available)}`, has(item.need) && `这次要加 ${numText(item.need)}`, has(item.short) && `多出 ${numText(item.short)}`].filter(Boolean);
    return `${where}会超过上限${room.length ? `：${room.join('，')}` : ''}`;
  }
  const nums = [has(item.available) && `还剩 ${numText(item.available)}`, has(item.need) && `这次要 ${numText(item.need)}`, has(item.short) && `差 ${numText(item.short)}`].filter(Boolean);
  return `${where}不够${nums.length ? `：${nums.join('，')}` : ''}`;
}

/** 批量删除有没删成的：先说删了几条，再逐条写没删成的和原因 */
export function batchDeleteText(total: number, late: number, fails: { name: string; reason: string }[]): string {
  const done = total - fails.length;
  const lines = [done ? `已删除 ${done} 条${late ? `，其中 ${late} 条的数量稍后会自动算好，不用再删` : ''}。` : '一条都没有删除。'];
  if (fails.length) lines.push(`没有删成的 ${fails.length} 条：`, ...fails.slice(0, 10).map((x) => `${x.name}：${x.reason}`));
  if (fails.length > 10) lines.push(`还有 ${fails.length - 10} 条`);
  return lines.join('\n');
}

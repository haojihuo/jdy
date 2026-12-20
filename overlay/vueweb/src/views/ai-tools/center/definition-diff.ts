import { type AiModelTier, type AiParamSpec, type AiParamType, type AiToolDefinition, isJudgementParam } from '@/service/api/ai-tools';
import { PARAM_TYPE_META_MAP } from './param-types';

/**
 * 对话修改的「改了什么」：把修改前、修改后两份定义逐项对比，给面板展示
 * 「改了哪个字段 / 修改前是什么 / 修改后是什么」。纯前端计算，不依赖后端的文字清单。
 */

export type ChangeKind = 'add' | 'remove' | 'modify';

/** 一段文字；changed = 这一段是改动的部分（修改前里是被换掉的，修改后里是新写的） */
export interface TextPart {
  text: string;
  changed: boolean;
}

export interface ChangeRow {
  label: string;
  before: string;
  after: string;
  /** 长文本（任务说明、填写说明等）才有：只留改动处和前后各一小段，没动的大段用「…」略去 */
  beforeParts?: TextPart[];
  afterParts?: TextPart[];
}

export interface DefinitionChange {
  id: string;
  kind: ChangeKind;
  /** 例：修改输出字段：风险等级 */
  title: string;
  /** add 只看 after；remove 没有行 */
  rows: ChangeRow[];
}

export interface DefinitionDiff {
  changes: DefinitionChange[];
  /** 修改后仍在、且一项没动的字段数 */
  unchangedFields: number;
}

type Zone = 'inputs' | 'outputs';

/** 一项可比较的事实：raw 用来判断变没变，shown 给人看；long = 成段的文字，变了的话按改动处对照 */
interface Fact {
  label: string;
  raw: string;
  shown: string;
  long?: boolean;
}

const EMPTY = '—';
const ZONE_LABELS: Record<Zone, string> = { inputs: '输入字段', outputs: '输出字段' };
const TIER_LABELS: Record<AiModelTier, string> = { auto: '自动', fast: '快速', thinking: '深思', vision: '视觉' };

function typeLabel(type: AiParamType): string {
  return PARAM_TYPE_META_MAP[type]?.label ?? type;
}

/** 长文本截断显示，并注明总字数（截断处之后的改动也能从字数看出来） */
function longText(value: string | null | undefined, max: number): string {
  const s = (value ?? '').trim();
  if (!s) return EMPTY;
  return s.length > max ? `${s.slice(0, max)}…（共 ${s.length} 字）` : s;
}

function fact(label: string, raw: string, shown: string = raw): Fact {
  return { label, raw, shown: shown || EMPTY };
}

/** 成段的文字：整段没法一眼看出改了哪，变了就交给 focusDiff */
function textFact(label: string, value: string | null | undefined, max: number): Fact {
  const raw = (value ?? '').trim();
  return { label, raw, shown: longText(raw, max), long: true };
}

/** 改动处前后各留多少字的上下文 */
const CONTEXT = 18;
/** 改动的部分本身最多显示多少字 */
const CHANGED_MAX = 300;

function isHighSurrogate(code: number): boolean {
  return code >= 0xd800 && code <= 0xdbff;
}

function isLowSurrogate(code: number): boolean {
  return code >= 0xdc00 && code <= 0xdfff;
}

/** 上下文尽量从一句话的开头起、到一句话的结尾止，不从半句话或 {{变量}} 中间切 */
const BREAK = /[\s。；;，,、：:！!？?]/;

/** 改动处前面的上下文：前半段里有断句就从断句后面开始；开头落在 {{变量}} 里就从变量后面开始 */
function contextAfterBreak(text: string): string {
  let out = text;
  const limit = Math.floor(text.length / 2);
  for (let i = limit - 1; i >= 0; i -= 1) {
    if (BREAK.test(text[i])) {
      out = text.slice(i + 1);
      break;
    }
  }
  const close = out.indexOf('}}');
  const open = out.indexOf('{{');
  if (close >= 0 && (open < 0 || close < open)) out = out.slice(close + 2);
  return out.replace(/^}+/, '');
}

/** 改动处后面的上下文：后半段里有断句就停在断句处；结尾落在 {{变量}} 里就停在变量前面 */
function contextBeforeBreak(text: string): string {
  let out = text;
  const limit = Math.ceil(text.length / 2);
  for (let i = limit; i < text.length; i += 1) {
    if (BREAK.test(text[i])) {
      out = text.slice(0, i + 1);
      break;
    }
  }
  const open = out.lastIndexOf('{{');
  if (open >= 0 && out.lastIndexOf('}}') < open) out = out.slice(0, open);
  return out.replace(/\{+$/, '');
}

/**
 * 两段长文本只对照改动的地方：去掉相同的开头和结尾，中间不同的部分标出来，
 * 两边各留一小段上下文，其余用「…」略去。几乎整段重写（相同部分太少）时返回 null，调用方按整段显示。
 */
export function focusDiff(before: string, after: string): { before: TextPart[]; after: TextPart[] } | null {
  if (!before || !after || before === after) return null;
  const min = Math.min(before.length, after.length);
  let head = 0;
  while (head < min && before[head] === after[head]) head += 1;
  // 不把一个字（代理对）从中间切开
  if (head > 0 && isHighSurrogate(before.charCodeAt(head - 1))) head -= 1;
  let tail = 0;
  while (tail < min - head && before[before.length - 1 - tail] === after[after.length - 1 - tail]) tail += 1;
  if (tail > 0 && isLowSurrogate(before.charCodeAt(before.length - tail))) tail -= 1;
  if (head + tail < 6) return null;

  const headText = before.slice(0, head);
  const tailText = tail > 0 ? before.slice(before.length - tail) : '';
  const headShown = headText.length > CONTEXT + 4 ? `…${contextAfterBreak(headText.slice(-CONTEXT))}` : headText;
  const tailShown = tailText.length > CONTEXT + 4 ? `${contextBeforeBreak(tailText.slice(0, CONTEXT))}…` : tailText;
  const build = (full: string): TextPart[] => {
    const mid = full.slice(head, full.length - tail);
    const midShown = mid.length > CHANGED_MAX ? `${mid.slice(0, CHANGED_MAX)}…（这一段共 ${mid.length} 字）` : mid;
    return [
      { text: headShown, changed: false },
      { text: midShown, changed: true },
      { text: tailShown, changed: false },
    ].filter((p) => p.text !== '');
  };
  return { before: build(before), after: build(after) };
}

function specFacts(spec: AiParamSpec, zone: Zone): Fact[] {
  const facts: Fact[] = [fact('名称', spec.label ?? ''), fact('标识', spec.key), fact('类型', typeLabel(spec.type))];
  if (spec.enum?.length) facts.push(fact('选项', spec.enum.join(' / ')));
  if (spec.item?.length) facts.push(fact('列', spec.item.map((c) => `${c.label}（${typeLabel(c.type)}）`).join('、')));
  if (zone === 'inputs') facts.push(fact('必填', spec.required ? '是' : '否'));
  else facts.push(fact('需人工确认', isJudgementParam(spec) ? '是' : '否'));
  facts.push(textFact('填写说明', spec.description, 80));
  return facts;
}

function logicFacts(def: AiToolDefinition): Fact[] {
  const l = def.logic;
  const ocr = l.mode === 'ocr';
  const examples = l.examples ?? [];
  const knowledge = l.knowledge ?? [];
  const refs = l.knowledge_refs ?? [];
  return [
    fact('处理方式', l.mode, ocr ? '标准证照 OCR' : 'AI 理解（通用）'),
    fact('证照类型', ocr ? (l.ocr_template ?? '') : ''),
    textFact('任务说明', ocr ? '' : l.template, 160),
    textFact('角色与规则', ocr ? '' : l.system, 160),
    fact('模型档位', l.model_tier ?? 'auto', TIER_LABELS[l.model_tier ?? 'auto']),
    // 没填按界面默认值 0.1 算，免得「没填 → 0.1」被当成一处修改
    fact('随机度', (typeof l.temperature === 'number' ? l.temperature : 0.1).toFixed(1)),
    fact('示例', JSON.stringify(examples), `${examples.length} 组`),
    fact('参考资料', JSON.stringify(knowledge), `${knowledge.length} 份`),
    fact('引用专家库', JSON.stringify(refs), `${refs.length} 个`),
    fact('动态出参', def.dynamic_outputs ? '1' : '0', def.dynamic_outputs ? '开启' : '关闭'),
    fact('涉及个人信息', def.personal_data ? '1' : '0', def.personal_data ? '是' : '否'),
  ];
}

/** 两组事实里 raw 不同的项；某一边没有这一项按「—」算 */
function changedRows(before: Fact[], after: Fact[]): ChangeRow[] {
  const beforeMap = new Map(before.map((f) => [f.label, f]));
  const afterMap = new Map(after.map((f) => [f.label, f]));
  const labels = [...new Set([...before, ...after].map((f) => f.label))];
  const rows: ChangeRow[] = [];
  labels.forEach((label) => {
    const b = beforeMap.get(label);
    const a = afterMap.get(label);
    if ((b?.raw ?? '') === (a?.raw ?? '')) return;
    const shownBefore = b?.shown ?? EMPTY;
    let shownAfter = a?.shown ?? EMPTY;
    // 数量没变但内容变了（比如换了一组示例）：显示上要能看出来
    if (shownBefore === shownAfter) shownAfter = `${shownAfter}（内容有调整）`;
    const parts = b?.long && a?.long ? focusDiff(b.raw, a.raw) : null;
    rows.push({ label, before: shownBefore, after: shownAfter, beforeParts: parts?.before, afterParts: parts?.after });
  });
  return rows;
}

function diffZone(zone: Zone, before: AiParamSpec[], after: AiParamSpec[]): { changes: DefinitionChange[]; unchanged: number } {
  const changes: DefinitionChange[] = [];
  let unchanged = 0;
  const beforeByKey = new Map(before.map((p) => [p.key, p]));
  const afterKeys = new Set(after.map((p) => p.key));
  // 标识换了但名称没换的，算「修改」而不是一删一增
  const orphans = before.filter((p) => !afterKeys.has(p.key));
  const name = ZONE_LABELS[zone];

  after.forEach((spec) => {
    let prev = beforeByKey.get(spec.key);
    if (!prev) {
      const idx = orphans.findIndex((p) => p.label === spec.label);
      if (idx >= 0) [prev] = orphans.splice(idx, 1);
    }
    if (!prev) {
      const rows = specFacts(spec, zone)
        .filter((f) => f.label !== '名称' && f.shown !== EMPTY)
        .map((f) => ({ label: f.label, before: '', after: f.shown }));
      changes.push({ id: `${zone}:add:${spec.key}`, kind: 'add', title: `新增${name}：${spec.label || spec.key}`, rows });
      return;
    }
    const rows = changedRows(specFacts(prev, zone), specFacts(spec, zone));
    if (rows.length) changes.push({ id: `${zone}:modify:${spec.key}`, kind: 'modify', title: `修改${name}：${prev.label || prev.key}`, rows });
    else unchanged += 1;
  });

  orphans.forEach((spec) => {
    changes.push({ id: `${zone}:remove:${spec.key}`, kind: 'remove', title: `删除${name}：${spec.label || spec.key}`, rows: [] });
  });

  return { changes, unchanged };
}

export function diffDefinitions(before: AiToolDefinition, after: AiToolDefinition): DefinitionDiff {
  const inputs = diffZone('inputs', before.inputs ?? [], after.inputs ?? []);
  const outputs = diffZone('outputs', before.outputs ?? [], after.outputs ?? []);
  const changes = [...inputs.changes, ...outputs.changes];
  const logicRows = changedRows(logicFacts(before), logicFacts(after));
  if (logicRows.length) changes.push({ id: 'logic', kind: 'modify', title: '修改处理方式', rows: logicRows });
  return { changes, unchangedFields: inputs.unchanged + outputs.unchanged };
}

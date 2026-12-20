import type {
  AiStudioChatResult,
  AiStudioEditMode,
  AiStudioEditModeValue,
  AiStudioPlanCard,
  AiStudioPlanCounts,
  AiStudioPlanField,
  AiStudioPlanFieldStatus,
  AiStudioPlanImpact,
  AiStudioPlanImpactResult,
  AiStudioPlanInvalid,
  AiStudioPlanLink,
  AiStudioPlanLinkStatus,
  AiStudioPlanPreview,
  AiStudioPlanSummary,
  AiStudioProposal,
  AiStudioRejected,
} from '@/service/api/ai-studio';

/**
 * 计划模式「先看方案」的纯函数（product/43-计划模式研发契约.md 第 8 节）。
 *
 * 颜色、角标、图例、排序、闪动、能不能「就这样做」都在这里定，组件只管画：
 * 同一个状态在方案卡、总览卡片、单据页签、填写项上必须是同一个颜色同一个说法。
 */

// ---------- 颜色 ----------

/** 色调：绿新增 / 蓝修改 / 红删除 / 紫挪 / 灰关联 / 橙会失效 / 没改 */
export type PlanTone = 'add' | 'mod' | 'del' | 'move' | 'rel' | 'pend' | 'same';

/** SVG 连线用的颜色（和原型一致；SVG 属性里用不了 CSS 变量） */
export const TONE_COLOR: Record<PlanTone, string> = {
  add: '#16a34a',
  mod: '#2563eb',
  del: '#dc2626',
  move: '#7c3aed',
  rel: '#94a3b8',
  pend: '#ea580c',
  same: '#94a3b8',
};

/** 图例：固定在弹窗顶部，顺序和文字照原型 */
export const LEGEND: ReadonlyArray<{ tone: PlanTone; shape: 'box' | 'arrow'; label: string }> = [
  { tone: 'add', shape: 'box', label: '绿框 新增' },
  { tone: 'mod', shape: 'box', label: '蓝框 修改' },
  { tone: 'del', shape: 'box', label: '红框 删除 / 断开' },
  { tone: 'rel', shape: 'box', label: '灰色虚线 有关联，这次不改' },
  { tone: 'move', shape: 'arrow', label: '紫色虚线箭头 挪过去' },
  { tone: 'pend', shape: 'box', label: '橙色虚线框 会失效，要你定' },
];

const FIELD_TONE: Record<AiStudioPlanFieldStatus, PlanTone> = {
  add: 'add',
  change: 'mod',
  delete: 'del',
  moved_in: 'add',
  moved_out: 'del',
  affected: 'mod',
  invalid: 'pend',
  same: 'same',
};

const FIELD_BADGE: Record<AiStudioPlanFieldStatus, string> = {
  add: '新增',
  change: '修改',
  delete: '删除',
  moved_in: '挪来',
  moved_out: '挪走',
  affected: '跟着变',
  invalid: '会失效',
  same: '',
};

export function fieldTone(status: string): PlanTone {
  return FIELD_TONE[status as AiStudioPlanFieldStatus] ?? 'same';
}

export function fieldBadge(status: string): string {
  return FIELD_BADGE[status as AiStudioPlanFieldStatus] ?? '';
}

/** 挪来 / 挪走另外带紫字 */
export function isMove(status: string): boolean {
  return status === 'moved_in' || status === 'moved_out';
}

/** 方案卡里每条前面那个色块：新增 / 修改 / 删除 / 挪 / 跟着变 / 要你定 */
export function groupChip(status: string): { tone: PlanTone; label: string } {
  switch (status) {
    case 'add':
      return { tone: 'add', label: '新增' };
    case 'change':
      return { tone: 'mod', label: '修改' };
    case 'delete':
      return { tone: 'del', label: '删除' };
    case 'moved_in':
    case 'moved_out':
      return { tone: 'move', label: '挪' };
    case 'affected':
      return { tone: 'mod', label: '跟着变' };
    case 'invalid':
      return { tone: 'pend', label: '要你定' };
    default:
      return { tone: 'same', label: '不改' };
  }
}

export function cardTone(card: Pick<AiStudioPlanCard, 'state'>): PlanTone {
  switch (card.state) {
    case 'new':
      return 'add';
    case 'removed':
      return 'del';
    case 'related':
      return 'rel';
    default:
      return 'mod';
  }
}

/** 总览卡片标题后面的小块 */
export function cardChip(card: Pick<AiStudioPlanCard, 'state' | 'kind'>): { tone: PlanTone; label: string } {
  switch (card.state) {
    case 'new':
      return { tone: 'add', label: '新的单据' };
    case 'removed':
      return { tone: 'del', label: '整张删除' };
    case 'related':
      return { tone: 'rel', label: '关联 · 不改' };
    case 'follows':
      return { tone: 'mod', label: card.kind === 'report' ? '报表 · 跟着变' : '跟着变' };
    default:
      return { tone: 'mod', label: '有改动' };
  }
}

const LINK_TONE: Record<AiStudioPlanLinkStatus, PlanTone> = {
  added: 'add',
  changed: 'mod',
  removed: 'del',
  unchanged: 'same',
  moved: 'move',
  // 方案里说了但还没配上的（比如「做完自动生成另一张单」还没配生成规则）：灰色虚线，不画成新连上。
  // R2 起配上了的生成规则是普通的 added 线（绿色）
  unmet: 'same',
};

/** 连线怎么画：颜色、虚实、粗细；removed 线中打 ✕ */
export function linkStyle(status: string): { tone: PlanTone; color: string; dash: string; width: number; cross: boolean } {
  const tone = LINK_TONE[status as AiStudioPlanLinkStatus] ?? 'same';
  let dash = '';
  if (tone === 'same') dash = '6 5';
  else if (tone === 'move') dash = '8 4';
  else if (tone === 'del') dash = '3 4';
  return { tone, color: TONE_COLOR[tone], dash, width: tone === 'move' ? 3 : 2, cross: tone === 'del' };
}

// ---------- 页签角标 ----------

export type BadgeTone = 'm' | 'r' | 'a' | 'p' | 'v' | 'd';

/** 「N 处 / 新的 / 要你定 / 关联 · 不改 / 这版有变化」；第 2 版起有变化的优先 */
export function tabBadge(
  card: Pick<AiStudioPlanCard, 'form' | 'state' | 'counts' | 'changed_since_previous' | 'changed_since_view'>,
  version: number,
  pendingForms: ReadonlySet<string> = new Set(),
): { tone: BadgeTone; text: string } {
  if (version > 1 && card.changed_since_previous) return { tone: 'v', text: '这版有变化' };
  if (card.changed_since_view) return { tone: 'v', text: '和刚才不一样' };
  if (card.state === 'related') return { tone: 'r', text: '关联 · 不改' };
  if (card.state === 'new') return { tone: 'a', text: '新的' };
  if (card.state === 'removed') return { tone: 'd', text: '整张删除' };
  if (pendingForms.has(card.form) || card.counts.invalid > 0) return { tone: 'p', text: '要你定' };
  const n = card.counts.add + card.counts.change + card.counts.delete;
  return { tone: 'm', text: n > 0 ? `${n} 处` : '跟着变' };
}

// ---------- 排序 ----------

const STATE_RANK: Record<string, number> = { changed: 0, removed: 1, new: 2, follows: 3, related: 4 };

/** 按后端给的 order 排；不在 order 里的按「有改动 → 删除 → 新的 → 跟着变 → 只关联」排在后面 */
export function sortCards<T extends Pick<AiStudioPlanCard, 'form' | 'state'>>(cards: T[], order: string[] = []): T[] {
  const pos = new Map(order.map((key, i) => [key, i]));
  return cards
    .map((card, i) => ({ card, i }))
    .sort((a, b) => {
      const pa = pos.get(a.card.form);
      const pb = pos.get(b.card.form);
      if (pa !== undefined && pb !== undefined) return pa - pb;
      if (pa !== undefined) return -1;
      if (pb !== undefined) return 1;
      const ra = STATE_RANK[a.card.state] ?? 9;
      const rb = STATE_RANK[b.card.state] ?? 9;
      return ra !== rb ? ra - rb : a.i - b.i;
    })
    .map((x) => x.card);
}

// ---------- 闪动 ----------

/** 只闪三下：CSS 动画的次数，组件和测试共用 */
export const FLASH_TIMES = 3;

export interface FlashSets {
  /** 比上一版有变化的单据 / 项（第 2 版起才有） */
  forms: Set<string>;
  items: Set<string>;
  /** 系统在看方案之后变过、重算后不一样的单据 / 项 */
  viewForms: Set<string>;
  viewItems: Set<string>;
}

function eachField(fields: AiStudioPlanField[] | undefined, visit: (f: AiStudioPlanField) => void) {
  (fields ?? []).forEach((f) => {
    visit(f);
    eachField(f.children, visit);
  });
}

/** 哪些要闪：第 2 版起只闪 changed_since_previous 的；changed_since_view 一样闪，文案不同 */
export function flashSets(preview: AiStudioPlanPreview): FlashSets {
  const out: FlashSets = { forms: new Set(), items: new Set(), viewForms: new Set(), viewItems: new Set() };
  const later = preview.plan.version > 1;

  if (later) {
    (preview.since_previous?.forms ?? []).forEach((k) => out.forms.add(k));
    (preview.since_previous?.items ?? []).forEach((k) => out.items.add(k));
  }
  preview.cards.forEach((card) => {
    if (later && card.changed_since_previous) out.forms.add(card.form);
    if (card.changed_since_view) out.viewForms.add(card.form);
  });
  Object.entries(preview.forms ?? {}).forEach(([key, form]) => {
    eachField(form.fields, (f) => {
      if (later && f.changed_since_previous) {
        out.items.add(f.id);
        out.forms.add(key);
      }
      if (f.changed_since_view) {
        out.viewItems.add(f.id);
        out.viewForms.add(key);
      }
    });
  });
  return out;
}

// ---------- 能不能「就这样做」 ----------

export function isUnresolved(item: Pick<AiStudioPlanInvalid, 'resolved'>): boolean {
  return item.resolved === null || item.resolved === undefined;
}

export function unresolvedInvalid(preview: Pick<AiStudioPlanPreview, 'invalid'>): AiStudioPlanInvalid[] {
  return (preview.invalid ?? []).filter(isUnresolved);
}

export interface AcceptGate {
  ok: boolean;
  /** 不能做时为什么：invalid 要你定 / stale 系统变过 / expired 过期 / questions 还有问题 */
  reason: 'invalid' | 'stale' | 'expired' | 'questions' | null;
  /** 点了要跳到哪张单据 */
  focusForm: string | null;
}

/** 原型弹窗里的〔就这样做〕：有没定的会失效项不能做，跳到那张单 */
export function previewGate(preview: AiStudioPlanPreview): AcceptGate {
  const pending = unresolvedInvalid(preview);
  if (preview.plan.status === 'expired' || preview.plan.blocked_by.includes('expired')) {
    return { ok: false, reason: 'expired', focusForm: null };
  }
  if (pending.length) return { ok: false, reason: 'invalid', focusForm: pending[0].form };
  if (preview.plan.blocked_by.includes('invalid')) {
    return { ok: false, reason: 'invalid', focusForm: preview.invalid[0]?.form ?? null };
  }
  if (preview.plan.blocked_by.includes('questions')) return { ok: false, reason: 'questions', focusForm: null };
  if (preview.plan.blocked_by.includes('stale')) return { ok: false, reason: 'stale', focusForm: null };
  return { ok: preview.plan.can_accept !== false, reason: null, focusForm: null };
}

/** 方案卡上的〔就这样做〕：can_accept=false 时不发请求，打开原型跳到要你定的单据 */
export function summaryGate(summary: AiStudioPlanSummary): AcceptGate {
  if (summary.can_accept) return { ok: true, reason: null, focusForm: null };
  const reason = (summary.blocked_by[0] ?? 'invalid') as AcceptGate['reason'];
  const pending = (summary.invalid ?? []).filter(isUnresolved)[0];
  const group = summary.groups.find((g) => g.items.some((i) => i.status === 'invalid'));
  return { ok: false, reason, focusForm: pending?.form ?? group?.form ?? null };
}

// ---------- 方案上的计划摘要 ----------

function looksLikeSummary(value: unknown): value is AiStudioPlanSummary {
  return (
    typeof value === 'object' &&
    value !== null &&
    Array.isArray((value as { groups?: unknown }).groups) &&
    typeof (value as { id?: unknown }).id === 'number'
  );
}

/**
 * 方案带的计划摘要。契约写的是 `proposal.plan`，但方案上本来就有 `plan: {summary, items}`；
 * 后端放在 `plan_summary` 或直接覆盖 `plan`，这里都认。没有计划（老方案、会丢东西的确认卡）就是 null。
 */
export function planSummaryOf(proposal: AiStudioProposal | null | undefined): AiStudioPlanSummary | null {
  if (!proposal || proposal.kind === 'confirm_destructive') return null;
  if (looksLikeSummary(proposal.plan_summary)) return proposal.plan_summary;
  if (looksLikeSummary(proposal.plan)) return proposal.plan;
  return null;
}

/** 老样子的方案条目；`plan` 被计划摘要占了时给空的，别让老卡片崩 */
export function legacyPlanOf(proposal: AiStudioProposal): { summary: string; items: Array<{ title: string; detail: string }> } {
  const plan = proposal.plan as Partial<AiStudioProposal['plan']> | undefined;
  return {
    summary: typeof plan?.summary === 'string' ? plan.summary : '',
    items: Array.isArray(plan?.items) ? plan.items : [],
  };
}

// ---------- 文字 ----------

/** 「新增 N · 修改 N · 删除 N · 要你定 N」 */
export function countParts(counts: Partial<AiStudioPlanCounts> | null | undefined, withZero = false) {
  const c = { add: 0, change: 0, delete: 0, invalid: 0, ...(counts ?? {}) };
  const parts: Array<{ tone: PlanTone; text: string }> = [];
  if (c.add || withZero) parts.push({ tone: 'add', text: `新增 ${c.add}` });
  if (c.change || withZero) parts.push({ tone: 'mod', text: `修改 ${c.change}` });
  if (c.delete || withZero) parts.push({ tone: 'del', text: `删除 ${c.delete}` });
  if (c.invalid) parts.push({ tone: 'pend', text: `要你定 ${c.invalid}` });
  return parts;
}

export function countTotal(counts: Partial<AiStudioPlanCounts> | null | undefined): number {
  if (!counts) return 0;
  if (typeof counts.items === 'number') return counts.items;
  return (counts.add ?? 0) + (counts.change ?? 0) + (counts.delete ?? 0) + (counts.invalid ?? 0);
}

/** 类型：白话；「看技术细节」打开时括号里附平台叫法 */
export function typeText(type: { plain: string; tech?: string | null } | null | undefined, tech: boolean): string {
  if (!type) return '';
  return tech && type.tech ? `${type.plain}（${type.tech}）` : type.plain;
}

/** 数据条数怎么说；查不到就说没查到，绝不写 0 */
export function impactText(impact: AiStudioPlanImpact | null | undefined): string {
  if (!impact) return '';
  switch (impact.status) {
    case 'pending':
      return '正在查已有数据…';
    case 'known':
      if (impact.text) return impact.text;
      if (typeof impact.total !== 'number') return '';
      return typeof impact.filled === 'number'
        ? `已有 ${impact.total} 张，其中 ${impact.filled} 张填过`
        : `已有 ${impact.total} 张`;
    case 'unknown':
      return impact.text || '已有数据的条数没查到';
    case 'none':
      return impact.text || '还没发布，没有真实数据（演示数据会一起清掉）';
    default:
      return '';
  }
}

export function refinePlaceholder(formName: string): string {
  return formName ? `说说「${formName}」哪里不对` : '说说哪里不对，可以点名是哪张单据';
}

// ---------- 数据条数补进原型 ----------

/** 接口没回来（超时、报错）时，还挂着「正在查」的一律说没查到，不写 0 */
export const IMPACT_FAILED: AiStudioPlanImpact = {
  status: 'unknown',
  reason: 'timeout',
  text: '已有数据的条数没查到，删除前请自己确认',
};

function patchFields(
  fields: AiStudioPlanField[],
  items: Record<string, AiStudioPlanImpact>,
  leftover: AiStudioPlanImpact,
): AiStudioPlanField[] {
  return fields.map((f) => {
    const next: AiStudioPlanField = { ...f };
    const got = items[f.id];
    if (got) next.impact = got;
    // 这一项没查（只查删 / 挪 / 改类型的）：别一直挂着「正在查」
    else if (f.impact?.status === 'pending') next.impact = leftover;
    if (f.children) next.children = patchFields(f.children, items, leftover);
    return next;
  });
}

function runningText(impact: AiStudioPlanImpact): string {
  if (impact.text) return impact.text;
  if (impact.status === 'known' && typeof impact.count === 'number') {
    return `现在有 ${impact.count} 张在流程里，按老流程走完，新单子按新流程走`;
  }
  return '在流程里的单子有多少张没查到';
}

/**
 * 把 /impact 的数字和平台读回的会失效项补进原型（契约 43 · 4.5）。
 * 新冒出的会失效项插在最前面，并且〔就这样做〕跟着变成不能点。不改入参。
 */
export function mergeImpact(
  preview: AiStudioPlanPreview,
  result: AiStudioPlanImpactResult | null,
  failed = false,
): AiStudioPlanPreview {
  const impact: AiStudioPlanImpactResult | null =
    failed && !result
      ? { plan_id: preview.plan.id, preview_hash: '', fetched_at: '', records: {}, items: {}, flows: {}, platform: null }
      : result;
  if (!impact || impact.plan_id !== preview.plan.id) return preview;
  const leftover: AiStudioPlanImpact = failed ? IMPACT_FAILED : { status: 'not_applicable' };

  const forms: AiStudioPlanPreview['forms'] = {};
  Object.entries(preview.forms ?? {}).forEach(([key, form]) => {
    const records = impact.records?.[key];
    const flow = impact.flows?.[key];
    forms[key] = {
      ...form,
      records: records ?? (form.records?.status === 'pending' ? leftover : form.records),
      fields: patchFields(form.fields ?? [], impact.items ?? {}, leftover),
      flow: form.flow && flow ? { ...form.flow, running: { ...flow, text: runningText(flow) } } : form.flow,
    };
  });

  const known = new Set(preview.invalid.map((i) => i.id));
  const added = (impact.platform?.invalid_added ?? []).filter((i) => !known.has(i.id));
  const invalid = [...added, ...preview.invalid];
  const blocked = invalid.some(isUnresolved);
  const blockedBy = blocked && !preview.plan.blocked_by.includes('invalid')
    ? ['invalid' as const, ...preview.plan.blocked_by]
    : preview.plan.blocked_by;

  return {
    ...preview,
    forms,
    invalid,
    counts: added.length ? { ...preview.counts, invalid: (preview.counts.invalid ?? 0) + added.length } : preview.counts,
    plan: { ...preview.plan, can_accept: preview.plan.can_accept && !blocked, blocked_by: blockedBy },
    coverage: preview.coverage
      ? { ...preview.coverage, ...(impact.platform?.coverage ?? {}) }
      : preview.coverage,
  };
}

// ---------- 执行后「和原型对账」（契约 43 · 6） ----------

export interface PlanAuditForm {
  form: string;
  name: string;
  expected: number;
  matched: number;
  missing: Array<{ item: string; text: string; reason?: string | null }>;
  extra: Array<{ item?: string; text: string }>;
}

export interface PlanAudit {
  plan_id: number;
  expected: number;
  matched: number;
  by_form: PlanAuditForm[];
  extra: Array<{ item?: string; text: string }>;
  estimated_forms: string[];
}

/** 消息 payload.audit.plan；没有就是 null */
export function planAuditOf(payload: unknown): PlanAudit | null {
  const audit = (payload as { audit?: { plan?: unknown } } | null | undefined)?.audit;
  const plan = audit?.plan as PlanAudit | undefined;
  return plan && Array.isArray(plan.by_form) ? plan : null;
}

/** 对账一行一行怎么说：对上的打 ✓，没做到的说哪一项、为什么 */
export function auditLines(audit: PlanAudit): { ok: boolean; title: string; lines: Array<{ ok: boolean; text: string }> } {
  const ok = audit.matched >= audit.expected && audit.by_form.every((f) => !f.missing.length);
  const title = ok
    ? `和原型对账：${audit.by_form.length} 张单据、原型里的 ${audit.expected} 处都改好了 ✓`
    : `和原型对账：原型里的 ${audit.expected} 处，改好了 ${audit.matched} 处`;
  const lines: Array<{ ok: boolean; text: string }> = [];
  audit.by_form.forEach((f) => {
    if (!f.missing.length) lines.push({ ok: true, text: `${f.name}：${f.matched} 处 ✓` });
    f.missing.forEach((m) => lines.push({ ok: false, text: `${f.name}：${m.text}${m.reason ? `：${m.reason}` : ''}` }));
    f.extra.forEach((e) => lines.push({ ok: false, text: `${f.name}：原型里没有、这次多改了：${e.text}` }));
  });
  audit.extra.forEach((e) => lines.push({ ok: false, text: `原型里没有、这次多改了：${e.text}` }));
  return { ok, title, lines };
}

/**
 * 回复正文里后端也写了一段「和原型对账」；按单据分组的框已经画出来了，正文里那段就去掉，
 * 免得同一件事说两遍。只去掉以「和原型对账」开头、到空行为止的那一段。
 */
export function stripReconcile(text: string): string {
  const lines = text.split('\n');
  const start = lines.findIndex((l) => l.trim().startsWith('和原型对账'));
  if (start < 0) return text;
  let end = start + 1;
  while (end < lines.length && lines[end].trim() !== '') end += 1;
  return [...lines.slice(0, start), ...lines.slice(end + (end < lines.length ? 1 : 0))].join('\n').trimEnd();
}

// ---------- 「就这样做」被拦下 ----------

export interface AcceptOutcome {
  code: string;
  focusForm: string | null;
  previewHash: string | null;
}

/** 从 accept 的回应里认出计划模式的拦截码（契约 43 · 5.1）；没被拦是 null */
export function acceptOutcome(
  result: Pick<AiStudioChatResult, 'kind' | 'rejected' | 'focus_form' | 'preview_hash'> | null | undefined,
): AcceptOutcome | null {
  if (!result || result.kind !== 'accept_failed') return null;
  const raw: unknown = (result.rejected ?? [])[0];
  const first = typeof raw === 'object' && raw !== null ? (raw as AiStudioRejected) : null;
  // 后端可能把 focus_form / preview_hash 放在回应顶层、rejected[0] 上或 rejected[0].data 里，都认
  const pick = (key: 'focus_form' | 'preview_hash') => result[key] ?? first?.[key] ?? first?.data?.[key] ?? null;
  return { code: String(first?.code ?? ''), focusForm: pick('focus_form'), previewHash: pick('preview_hash') };
}

// ---------- 改法开关 ----------

export const EDIT_MODE_LABEL: Record<AiStudioEditModeValue, string> = { direct: '直接改', plan: '先看方案' };

export const EDIT_MODE_TIP: Record<AiStudioEditModeValue, string> = {
  direct: '说完就改，适合小改',
  plan: '先出方案和原型图，你点头了再改，适合改好几处、跨单据、删东西、改在用的系统',
};

export const EDIT_MODE_DISABLED_TIP = '系统搭好以后才能切换';

export const PLAN_PLACEHOLDER = '说说想怎么改，我先画给你看，你点头了再改';

/** 对话气泡上方的小字；老消息是 null 不显示 */
export function modeTag(value: string | null | undefined): string {
  return value === 'plan' || value === 'direct' ? EDIT_MODE_LABEL[value] : '';
}

/** 开关当前的样子：能力接口和会话里谁有就用谁（后端算好的，前端不再算） */
export function editModeOf(
  ...sources: Array<AiStudioEditMode | null | undefined>
): AiStudioEditMode | null {
  return sources.find((s): s is AiStudioEditMode => Boolean(s && (s.value === 'plan' || s.value === 'direct'))) ?? null;
}

// ---------- 总览画布布局 ----------

export interface GraphBox {
  x: number;
  y: number;
  w: number;
  h: number;
}

export interface GraphLine {
  id: string;
  link: AiStudioPlanLink;
  x1: number;
  y1: number;
  x2: number;
  y2: number;
  /** 标签位置 */
  lx: number;
  ly: number;
  /** ✕ 的位置 */
  mx: number;
  my: number;
}

export interface GraphLayout {
  width: number;
  height: number;
  boxes: Record<string, GraphBox>;
  lines: GraphLine[];
}

export const CARD_W = 240;
export const CARD_H = 150;
const GAP_X = 170;
const GAP_Y = 120;
const PAD = 20;
const PER_ROW = 4;

/** 从框中心朝 (tx, ty) 出发，交到框边上的点 */
function edgePoint(box: GraphBox, tx: number, ty: number): [number, number] {
  const cx = box.x + box.w / 2;
  const cy = box.y + box.h / 2;
  const dx = tx - cx;
  const dy = ty - cy;
  if (dx === 0 && dy === 0) return [cx, cy];
  const scale = Math.min(dx ? box.w / 2 / Math.abs(dx) : Infinity, dy ? box.h / 2 / Math.abs(dy) : Infinity);
  return [cx + dx * scale, cy + dy * scale];
}

/**
 * 卡片 + 连线的位置。只被引用的单据和报表放上面一排，动到的单据放下面；一排最多 4 张。
 * 同一对单据之间有几条线就平行错开，标签放线中间。箭头指向用数据的一方（link.to）。
 * 统计用到哪几项（data_flow_field）并进「按哪张单算」那条线，不单画。
 */
export function layoutGraph(cards: AiStudioPlanCard[], links: AiStudioPlanLink[]): GraphLayout {
  const top = cards.filter((c) => c.state === 'related' || c.state === 'follows' || c.kind === 'report');
  const main = cards.filter((c) => !top.includes(c));
  const rows: AiStudioPlanCard[][] = [];
  const chunk = (list: AiStudioPlanCard[]) => {
    for (let i = 0; i < list.length; i += PER_ROW) rows.push(list.slice(i, i + PER_ROW));
  };
  chunk(top);
  chunk(main);

  const widest = Math.max(1, ...rows.map((r) => r.length));
  const width = PAD * 2 + widest * CARD_W + (widest - 1) * GAP_X;
  const boxes: Record<string, GraphBox> = {};
  rows.forEach((row, r) => {
    const rowWidth = row.length * CARD_W + (row.length - 1) * GAP_X;
    const left = (width - rowWidth) / 2;
    row.forEach((card, i) => {
      boxes[card.form] = { x: left + i * (CARD_W + GAP_X), y: PAD + r * (CARD_H + GAP_Y), w: CARD_W, h: CARD_H };
    });
  });
  const height = PAD * 2 + rows.length * CARD_H + Math.max(0, rows.length - 1) * GAP_Y;

  const hasSource = new Set(links.filter((l) => l.kind === 'data_flow_source').map((l) => `${l.from}>${l.to}`));
  const drawn = links.filter(
    (l) => boxes[l.from] && boxes[l.to] && l.from !== l.to && !(l.kind === 'data_flow_field' && hasSource.has(`${l.from}>${l.to}`)),
  );

  const pairCount = new Map<string, number>();
  const pairKey = (l: AiStudioPlanLink) => [l.from, l.to].sort().join('|');
  drawn.forEach((l) => pairCount.set(pairKey(l), (pairCount.get(pairKey(l)) ?? 0) + 1));
  const pairSeen = new Map<string, number>();

  const lines = drawn.map((link) => {
    const a = boxes[link.from];
    const b = boxes[link.to];
    const key = pairKey(link);
    const n = pairCount.get(key) ?? 1;
    const i = pairSeen.get(key) ?? 0;
    pairSeen.set(key, i + 1);

    const acx = a.x + a.w / 2;
    const acy = a.y + a.h / 2;
    const bcx = b.x + b.w / 2;
    const bcy = b.y + b.h / 2;
    // 同一对单据的几条线按固定方向（排序后的先后）错开，来回两个方向的线也不会叠在一起
    const sign = [link.from, link.to].sort()[0] === link.from ? 1 : -1;
    const len = Math.hypot(bcx - acx, bcy - acy) || 1;
    const nx = (-(bcy - acy) / len) * sign;
    const ny = ((bcx - acx) / len) * sign;
    const off = (i - (n - 1) / 2) * 34;

    const [x1, y1] = edgePoint(a, bcx, bcy);
    const [x2, y2] = edgePoint(b, acx, acy);
    const sx1 = x1 + nx * off;
    const sy1 = y1 + ny * off;
    const sx2 = x2 + nx * off;
    const sy2 = y2 + ny * off;
    const mx = (sx1 + sx2) / 2;
    const my = (sy1 + sy2) / 2;
    return { id: link.id, link, x1: sx1, y1: sy1, x2: sx2, y2: sy2, mx, my, lx: mx, ly: my - 7 };
  });

  return { width, height, boxes, lines };
}

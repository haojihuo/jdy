import type { AiAttachment } from '@/service/api/ai-context';
import type {
  AiStudioMessage,
  AiStudioSelection,
  AiStudioStatusLine,
} from '@/service/api/ai-studio';
import { describeOps } from '../../composables/describe-ops';

/**
 * 把服务端的消息流水，排成用户看得懂的对话：我说一句，AI 回一条。
 *
 * 服务端一个回合会落下好几条记录（过程、思考、说的话），以前是一条一块平铺，看上去就是一堆碎片。
 * 这里把同一回合的合成一条 AI 消息；正在进行的回合用同样的形状接在最后，结束后原地换成落库的那份，
 * 两份的 key 一样，界面不闪。
 */

export interface StudioAgent {
  expert_id: number | null;
  name: string;
  role: 'lead' | 'member';
  /** 正在做哪张表单 / 哪个模块；总体工作为空 */
  scope: string;
  state: 'working' | 'done';
}

export interface ThinkingSection {
  key: string;
  label: string;
  text: string;
}

export interface ThreadSay {
  id: number;
  /** 给普通用户看的说法（服务端已换成业务话） */
  text: string;
  /** 原话：打开「看技术细节」时显示；和 text 一样时可以不给 */
  techText?: string;
  /** 这一轮改了什么，人话版 */
  changes: string[];
  /** 改了什么，技术说法（字段、审批节点…） */
  techChanges?: string[];
  /** 改动产出的版本；有它才能撤回 */
  blueprintId: number | null;
  proposalId: number | null;
  proposalStatus: string;
  card: string;
  actionId: number | null;
}

/** 挂小工具时说给模型听的编号，用户看不懂，气泡里不显示 */
export function humanText(text: string): string {
  return text.replace(/（toolId=\d+）/g, '').trim();
}

export type SendState = 'sending' | 'sent' | 'failed';

/** 我按了发送、服务端还没回执（或没发出去）的一句话 */
export interface LocalSend {
  clientId: string;
  text: string;
  attachments: AiAttachment[];
  selection: AiStudioSelection | null;
  model: string;
  deepThink: boolean;
  state: SendState;
  /** 没发出去的原因 */
  error: string;
  createdAt: string;
  /** 按发送那一刻，最后一条消息的 id：失败的气泡要留在原来的位置 */
  afterId: number;
  /** 上一条 AI 消息还在收尾，先排在它后面 */
  queued?: boolean;
}

export interface UserItem {
  type: 'user';
  key: string;
  id: number | null;
  clientId: string;
  text: string;
  at: string;
  selection: string;
  attachments: AiAttachment[];
  state: SendState;
  error: string;
}

export interface AiItem {
  type: 'ai';
  key: string;
  live: boolean;
  thinking: ThinkingSection[];
  /** 思考还在往外放 */
  thinkingBusy: boolean;
  /** 思考用时（秒），不知道就是 null */
  seconds: number | null;
  /** F4：这段是不是深度思考（模型真实推理）。false 时标题只说「思考」（目录阶段、没开深度思考） */
  deep?: boolean;
  lines: AiStudioStatusLine[];
  agents: StudioAgent[];
  says: ThreadSay[];
  actionIds: number[];
  error: string;
  at: string;
  stage: string;
}

/** 做完的确认卡收成的一行 */
export interface NoteItem {
  type: 'note';
  key: string;
  kind: 'clarify' | 'outline';
  text: string;
  details: string[];
}

export interface TimeItem {
  type: 'time';
  key: string;
  text: string;
}

export type ThreadItem = UserItem | AiItem | NoteItem | TimeItem;

/** 正在进行的回合 */
export interface LiveTurn {
  turnId: string;
  startedAt: string | null;
  /** 回合开始前最后一条消息的 id；刷新页面接上的不知道，为 null */
  baselineId: number | null;
  thinking: ThinkingSection[];
  thinkingBusy: boolean;
  seconds: number | null;
  lines: AiStudioStatusLine[];
  agents: StudioAgent[];
  says: ThreadSay[];
  actionIds: number[];
  error: string;
}

export interface ThreadInput {
  messages: AiStudioMessage[];
  /** 老会话没有把首句需求存成消息，用它补在最前面 */
  intentText: string;
  createdAt: string | null;
  locals: LocalSend[];
  live: LiveTurn | null;
  /** 已经按了发送 / 确认，回合还没开出来：先摆一条「正在分析…」 */
  waiting: boolean;
  /** 这次打开页面期间量到的思考用时，按 AI 消息的 key 记 */
  seconds?: Record<string, number>;
  formNames: Record<string, string>;
  notes?: Array<Pick<NoteItem, 'kind' | 'text' | 'details'>>;
  /** 待确认操作：接口没告诉我们挂在哪条消息下面时，按时间就近摆 */
  actions?: Array<{ id: number; created_at: string | null; message_id?: number | null }>;
  /** 最近一个回合没跑完的原因 */
  failure?: string;
  /** F4：正在进行的回合是不是深度思考（开了深度思考、且不在目录阶段） */
  liveDeep?: boolean;
}

const SELECTION_NOUNS: Record<string, string> = {
  field: '字段',
  flow_node: '审批节点',
  flow_branch: '审批分支',
  column: '栏目',
  print: '打印模板',
  data_flow: '报表',
};

export function describeSelection(selection: AiStudioSelection | null | undefined): string {
  if (!selection) return '';
  const noun = SELECTION_NOUNS[selection.kind] ?? '';
  const count = selection.ids?.length ?? 0;
  // 整张报表没有节点，说「0 个报表」比不说更糟
  return count > 1 ? `${count} 个${noun}` : noun;
}

/** 「安全生产专家」→「安全生产专家智能体」；「采购」→「采购专家智能体」 */
export function expertTitle(name: string): string {
  const trimmed = name.trim();
  if (!trimmed) return '专家智能体';
  if (trimmed.endsWith('智能体')) return trimmed;
  return trimmed.endsWith('专家') ? `${trimmed}智能体` : `${trimmed}专家智能体`;
}

/** 同一位专家会在好几张表单上各报一次，数人头时只算一位 */
export function uniqueExperts(agents: StudioAgent[]): StudioAgent[] {
  const seen = new Map<string, StudioAgent>();
  agents.forEach((a) => {
    const id = a.expert_id ? `#${a.expert_id}` : a.name;
    const old = seen.get(id);
    if (!old) seen.set(id, a);
    else if (old.role !== 'lead' && a.role === 'lead') seen.set(id, { ...old, role: 'lead' });
  });
  return [...seen.values()].sort((a, b) => Number(b.role === 'lead') - Number(a.role === 'lead'));
}

export function agentsSummary(agents: StudioAgent[]): string {
  const experts = uniqueExperts(agents);
  if (!experts.length) return '';
  const lead = experts[0].name.trim();
  return experts.length === 1 ? `由${lead}完成` : `由${lead}等 ${experts.length} 位专家完成`;
}

/** 过程只占一行：在跑就说在干什么，跑完就说干成了什么 */
export function processText(lines: AiStudioStatusLine[]): string {
  const failed = lines.find((l) => l.state === 'failed');
  // 失败那一步的原话多半是「正在……」，留在历史里会让人以为还在做
  if (failed) return failed.text.replace(/(^|，)正在.*$/, '$1没有做成');
  const running = [...lines].reverse().find((l) => l.state === 'running');
  return (running ?? lines[lines.length - 1])?.text ?? '';
}

function agentsOf(message: AiStudioMessage): StudioAgent[] {
  const raw = message.payload?.agents;
  if (!Array.isArray(raw)) return [];
  return raw
    .filter((a) => a && typeof a.name === 'string' && a.name.trim() !== '')
    .map((a) => ({
      expert_id: Number(a.expert_id) || null,
      name: String(a.name),
      role: a.role === 'lead' ? 'lead' : 'member',
      scope: String(a.scope ?? ''),
      state: 'done',
    }));
}

function sayOf(message: AiStudioMessage, formNames: Record<string, string>): ThreadSay {
  const extra = message as AiStudioMessage & { proposal_status?: string | null; tech_content?: string | null };
  return {
    id: message.id,
    text: message.content.trim(),
    techText: (extra.tech_content ?? message.content).trim(),
    changes: describeOps(message.ops, formNames),
    techChanges: describeOps(message.ops, formNames, true),
    blueprintId: message.blueprint_id ?? null,
    proposalId: message.proposal_id ?? null,
    proposalStatus: extra.proposal_status ?? '',
    card: typeof message.payload?.card === 'string' ? message.payload.card : '',
    actionId: Number(message.payload?.action_id) || null,
  };
}

/** 归一化后比较：标点、空白不算 */
function paragraphKey(text: string): string {
  return text.replace(/[\s\p{P}]+/gu, '');
}

/**
 * 同一段思考出现了好几遍时只留第一遍。
 *
 * 一个回合里模型会被调好几次（判意图、改系统、校验没过再修一两轮），每次都把差不多同一段「我理解您要……」
 * 写一遍，接在一起就是同一段话原样出现 2～3 次（2026-12-17 实测第 2a、2c、10、12a、14a 句）。
 * 正在往外放的最后一段，如果是前面某段的开头，也先不显示，等它写出不一样的内容再说。
 */
export function dedupeThinking(text: string): string {
  const paragraphs = text.split(/\n{2,}/);
  const seen: string[] = [];
  const kept: string[] = [];

  paragraphs.forEach((paragraph, i) => {
    const key = paragraphKey(paragraph);
    if (!key) return;
    if (seen.includes(key)) return;
    const last = i === paragraphs.length - 1;
    if (last && key.length < 400 && seen.some((s) => s.startsWith(key))) return;
    seen.push(key);
    kept.push(paragraph.trim());
  });

  return kept.join('\n\n');
}

export function dedupeSections(sections: ThinkingSection[]): ThinkingSection[] {
  return sections.map((section) => {
    const text = dedupeThinking(section.text);
    return text === section.text ? section : { ...section, text };
  });
}

/** 这条落库的消息是不是正在进行的那个回合写的（是就先不画，画直播的那份） */
export function belongsToLive(message: AiStudioMessage, live: LiveTurn): boolean {
  if (message.role === 'user') return false;
  if (message.turn_id) return message.turn_id === live.turnId;
  if (live.baselineId !== null) return message.id > live.baselineId;
  if (!live.startedAt || !message.created_at) return false;
  const at = Date.parse(message.created_at);
  const started = Date.parse(live.startedAt);
  // 时间只到秒：上一回合的答复和这一回合的开始常在同一秒里，说的话算上一回合的
  return (message.kind ?? 'say') === 'say' ? at > started : at >= started;
}

interface Group {
  ids: number[];
  turnId: string;
  hasStatus: boolean;
  item: AiItem;
}

function emptyAi(key: string): AiItem {
  return {
    type: 'ai',
    key,
    live: false,
    thinking: [],
    thinkingBusy: false,
    seconds: null,
    lines: [],
    agents: [],
    says: [],
    actionIds: [],
    error: '',
    at: '',
    stage: '',
  };
}

/** 一个回合最多一条过程、一条思考：又来一条，就是下一个回合了 */
function startsNewGroup(group: Group | null, message: AiStudioMessage): boolean {
  if (!group) return true;
  if (message.turn_id && group.turnId) return message.turn_id !== group.turnId;
  if (message.kind === 'status') return group.hasStatus;
  if (message.kind === 'thinking') {
    return group.item.thinking.length > 0 || (group.hasStatus && group.item.says.length > 0);
  }
  return false;
}

function isEmpty(item: AiItem): boolean {
  return (
    !item.thinking.length &&
    !item.lines.length &&
    !item.says.length &&
    !item.actionIds.length &&
    !item.error
  );
}

const GAP_MS = 10 * 60 * 1000;

function pad(n: number) {
  return String(n).padStart(2, '0');
}

export function timeLabel(at: string, now = new Date()): string {
  const d = new Date(at);
  if (Number.isNaN(d.getTime())) return '';
  const clock = `${pad(d.getHours())}:${pad(d.getMinutes())}`;
  const day = (x: Date) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime();
  const days = Math.round((day(now) - day(d)) / 86400000);
  if (days === 0) return clock;
  if (days === 1) return `昨天 ${clock}`;
  const date = `${d.getMonth() + 1}月${d.getDate()}日 ${clock}`;
  return d.getFullYear() === now.getFullYear() ? date : `${d.getFullYear()}年${date}`;
}

/** 隔得久了才插一行时间，不给每条消息都挂一个 */
function withTimes(items: ThreadItem[], now?: Date): ThreadItem[] {
  const out: ThreadItem[] = [];
  let last = 0;
  items.forEach((item) => {
    const at = item.type === 'user' || item.type === 'ai' ? item.at : '';
    const ms = at ? Date.parse(at) : Number.NaN;
    if (!Number.isNaN(ms)) {
      if (item.type === 'user' && ms - last >= GAP_MS) {
        out.push({ type: 'time', key: `t:${item.key}`, text: timeLabel(at, now) });
      }
      last = Math.max(last, ms);
    }
    out.push(item);
  });
  return out;
}

/**
 * 「同意，另外……」：方案落了之后，追加的那句在同一回合里被当成一句新话再记一次。
 * 用户只说了一次，所以这条不画。只认回合里补记的（带 turn_id），而且原话里就有这句。
 */
export function isFollowUpEcho(
  previous: { turnId: string; text: string } | null,
  message: Pick<AiStudioMessage, 'turn_id' | 'attachments'>,
  text: string,
): boolean {
  if (!previous || !message.turn_id || message.attachments?.length) return false;
  if (previous.turnId && previous.turnId !== message.turn_id) return false;
  const squash = (value: string) => value.replace(/[\s\p{P}]+/gu, '');
  const said = squash(text);

  return said !== '' && squash(previous.text).includes(said);
}

export function buildThread(input: ThreadInput, now?: Date): ThreadItem[] {
  const { live, formNames } = input;
  const items: ThreadItem[] = [];
  const groups: Group[] = [];
  /** 每个用户气泡后面的第几条 AI 消息：直播的和落库的算出来一样 */
  let anchor = 'start';
  let ordinal = 0;
  let group: Group | null = null;
  let liveSeen = false;

  /** 上一条用户的话：「同意，另外……」时后台把追加那句又记了一条，界面上只留原话 */
  let lastUser: { turnId: string; text: string } | null = null;

  /** 记下用户说的话；是后台补记的追加那句就返回 true（不画） */
  const skipEcho = (message: AiStudioMessage): boolean => {
    if (message.role !== 'user') {
      // 控制器先记的那句不带回合号：拿它后面第一条 AI 消息的回合号认领
      if (lastUser && !lastUser.turnId && message.turn_id) lastUser.turnId = message.turn_id;
      return false;
    }
    const text = humanText(message.content);
    if (isFollowUpEcho(lastUser, message, text)) return true;
    lastUser = { turnId: message.turn_id ?? '', text };
    return false;
  };

  const locals = input.locals.filter((l) => !l.queued);
  const echoed = new Set(input.messages.map((m) => m.client_id).filter(Boolean));

  const pushUser = (item: UserItem) => {
    items.push(item);
    anchor = item.key;
    ordinal = 0;
    group = null;
  };

  const pushLocal = (local: LocalSend) => {
    pushUser({
      type: 'user',
      key: `u:${local.clientId}`,
      id: null,
      clientId: local.clientId,
      text: humanText(local.text),
      at: local.createdAt,
      selection: describeSelection(local.selection),
      attachments: local.attachments,
      state: local.state,
      error: local.error,
    });
  };

  const openGroup = (turnId: string): Group => {
    const next: Group = {
      ids: [],
      turnId,
      hasStatus: false,
      item: emptyAi(`ai:${anchor}:${ordinal}`),
    };
    ordinal += 1;
    items.push(next.item);
    groups.push(next);
    return next;
  };

  // 老会话：首句需求只存在会话上，没有对应的消息。新会话的第一条就是用户自己说的，不用补
  const firstIsUser = input.messages[0]?.role === 'user';
  if (input.intentText.trim() && !firstIsUser) {
    const first = input.messages[0]?.created_at;
    pushUser({
      type: 'user',
      key: 'u:intent',
      id: null,
      clientId: '',
      text: input.intentText.trim(),
      at: input.createdAt ?? first ?? '',
      selection: '',
      attachments: [],
      state: 'sent',
      error: '',
    });
  }

  input.messages.forEach((message) => {
    while (locals.length && locals[0].afterId < message.id) {
      const local = locals.shift() as LocalSend;
      if (!echoed.has(local.clientId)) pushLocal(local);
    }
    if (skipEcho(message)) return;

    if (message.role === 'user') {
      const text = humanText(message.content);
      const attachments = message.attachments ?? [];
      if (!text && !attachments.length) return;
      pushUser({
        type: 'user',
        key: message.client_id ? `u:${message.client_id}` : `u:#${message.id}`,
        id: message.id,
        clientId: message.client_id ?? '',
        text,
        at: message.created_at ?? '',
        selection: describeSelection(message.selection),
        attachments,
        state: 'sent',
        error: '',
      });
      return;
    }

    if (live && belongsToLive(message, live)) {
      liveSeen = true;
      return;
    }
    // 改完系统会紧接着自动重查，那一回合可能已经落库，而这一回合的思考还没放完：
    // 先不画，不然结果会排到正在进行的这条前面去
    if (live && liveSeen) return;

    const kind = message.kind ?? 'say';
    const scopes = (message.payload?.scopes ?? []).filter((s) => s.text.trim() !== '');
    const lines = message.payload?.lines ?? [];
    const agents = agentsOf(message);
    if (kind === 'status' && !lines.length && !agents.length) return;
    if (kind === 'thinking' && !scopes.length) return;
    if (kind === 'say' && !message.content.trim() && !message.payload?.action_id) return;

    if (startsNewGroup(group, message)) group = openGroup(message.turn_id ?? '');
    const current = group as unknown as Group;
    const { item } = current;
    current.ids.push(message.id);
    if (message.turn_id && !current.turnId) current.turnId = message.turn_id;
    if (!item.at) item.at = message.created_at ?? '';
    item.stage = message.stage ?? item.stage;
    if (agents.length) item.agents = agents;

    if (kind === 'status') {
      current.hasStatus = true;
      // 回合早就结束了，没收尾的那一行别一直转圈
      item.lines = lines.map((l) => ({ ...l, state: l.state === 'running' ? 'done' : l.state }));
    } else if (kind === 'thinking') {
      item.thinking = scopes.map((s) => ({
        key: s.scope ?? '',
        label: s.label ?? '',
        text: dedupeThinking(s.text.trim()),
      }));
      // F4：服务端记了这一回合有没有真实推理（payload.deep）；老消息没记，目录阶段的按没开算
      const deep = message.payload?.deep;
      item.deep = typeof deep === 'boolean' ? deep : message.stage !== 'outline';
      const seconds = Number(message.payload?.seconds);
      // 生成那种长回合边做边想，页面上量到的只是开头那一段，以大的为准
      item.seconds = Math.max(input.seconds?.[item.key] ?? 0, Math.round(seconds) || 0) || null;
    } else {
      const say = sayOf(message, formNames);
      item.says.push(say);
      if (say.actionId) item.actionIds.push(say.actionId);
    }
  });

  locals.forEach((local) => {
    if (!echoed.has(local.clientId)) pushLocal(local);
  });

  if (live) {
    const next = openGroup(live.turnId);
    Object.assign(next.item, {
      live: true,
      thinking: dedupeSections(live.thinking),
      thinkingBusy: live.thinkingBusy,
      seconds: live.seconds,
      deep: input.liveDeep ?? true,
      lines: live.lines,
      agents: live.agents,
      says: live.says,
      actionIds: [...live.actionIds],
      error: live.error,
    } satisfies Partial<AiItem>);
  } else if (input.waiting) {
    openGroup('').item.live = true;
  } else if (input.failure) {
    // 失败的原因只挂在会话上；最后一条是我说的话，说明 AI 那边什么都没留下，单独补一条
    const tail = items[items.length - 1];
    if (tail?.type === 'ai') tail.error = input.failure;
    else if (tail?.type === 'user' && tail.state === 'sent') openGroup('').item.error = input.failure;
  }

  input.locals.filter((l) => l.queued).forEach(pushLocal);

  placeActions(input, groups, items, live);

  const shown = items.filter((item) => item.type !== 'ai' || item.live || !isEmpty(item));
  return withTimes(placeNotes(input, groups, shown), now);
}

/** 没说清挂在哪的确认卡：放到提出它的那段时间里最近的一条 AI 消息下面 */
function placeActions(input: ThreadInput, groups: Group[], items: ThreadItem[], live: LiveTurn | null) {
  const placed = new Set(groups.flatMap((g) => g.item.actionIds));

  (input.actions ?? []).forEach((action) => {
    if (placed.has(action.id)) return;
    let target = action.message_id
      ? groups.find((g) => g.ids.includes(action.message_id as number))
      : undefined;

    if (!target) {
      const at = action.created_at ? Date.parse(action.created_at) : Number.POSITIVE_INFINITY;
      // 接口时间只到秒，放宽两秒
      const before = groups.filter((g) => g.item.at && Date.parse(g.item.at) <= at + 2000);
      target = before[before.length - 1];
      // 正在进行的回合提出来的，等它的事件来认领，别先挂到上一条下面
      if (live?.startedAt && at >= Date.parse(live.startedAt)) return;
    }

    if (target) {
      target.item.actionIds.push(action.id);
      return;
    }
    const item = emptyAi(`ai:action:${action.id}`);
    item.actionIds.push(action.id);
    items.push(item);
  });
}

/** 已经确认过的需求 / 目录，在当时的位置留一行 */
function placeNotes(input: ThreadInput, groups: Group[], items: ThreadItem[]): ThreadItem[] {
  const out = [...items];

  (input.notes ?? []).forEach((note) => {
    const entry: NoteItem = { type: 'note', key: `n:${note.kind}`, ...note };
    const done = groups.filter((g) => !g.item.live);
    let host: Group | undefined;

    if (note.kind === 'outline') {
      const own = done.filter((g) => g.item.stage === 'outline');
      host = own[own.length - 1];
    } else {
      // 确认需求之后还有一轮复核，也算在这个阶段里：那一轮要排在「已确认」后面
      const own = done.filter((g) => g.item.stage === 'clarify' || g.item.stage === 'intent');
      host = own.length > 1 ? own[own.length - 2] : own[0];
    }

    const at = host ? out.indexOf(host.item) : -1;
    if (at >= 0) out.splice(at + 1, 0, entry);
  });

  return out;
}

/** 先猜一个再问「……可以吗？」：回答下面摆「可以 / 不对」，点了就当他说了这句 */
export const CONFIRM_REPLIES = ['可以', '不对'] as const;

export function asksToConfirm(text: string): boolean {
  return /(?:可以|行|对)吗[？?]?\s*$/u.test(text.trim());
}

/** 回复末尾提了「可以撤回」（这条自己没带撤回按钮时）：给一个「撤回」，点了就发「撤回」 */
export function offersUndo(text: string): boolean {
  const tail = text.trim().slice(-80);
  return /可以撤回|撤回这次改动|「撤回」/u.test(tail) && !/没有可以撤回/u.test(tail);
}

/** 这条回答下面摆哪些现成的回话 */
export function quickReplies(say: Pick<ThreadSay, 'text' | 'blueprintId'>): string[] {
  if (asksToConfirm(say.text)) return [...CONFIRM_REPLIES];
  if (!say.blueprintId && offersUndo(say.text)) return ['撤回'];
  return [];
}

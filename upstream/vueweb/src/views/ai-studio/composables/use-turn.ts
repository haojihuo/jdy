import { getCurrentScope, onScopeDispose, reactive } from 'vue';
import type {
  AiStudioStatusLine,
  AiStudioTurn,
  AiStudioTurnEvent,
} from '@/service/api/ai-studio';
import { fetchStudioEvents, streamStudioEvents } from '@/service/api/ai-studio';
import type { StudioAgent, ThinkingSection, ThreadSay } from '../modules/chat/thread';
import { Typewriter } from '../modules/chat/typewriter';

/** 深度思考的一组：专家模式规划目录时每个模块一组，其余情况只有一组（scope 为空串） */
export interface TurnThinkingScope {
  scope: string;
  label: string;
  text: string;
}

/** 正在逐字打印的一段 JSON（目录阶段：专家模式一模块一条） */
export interface TurnJsonStream {
  key: string;
  label: string;
  text: string;
  done: boolean;
  ok: boolean;
  error: string | null;
}

/** 一项（一张表单 / 一个产物）刚刚完成 */
export interface TurnItem {
  stage: string;
  key: string;
  name: string;
  /** form | flow | print | report | batch */
  kind: string;
  ok: boolean;
  at: number;
}

export interface TurnState {
  id: string;
  kind: string;
  label: string;
  status: 'idle' | 'running' | 'done' | 'failed';
  message: string | null;
  statusLines: AiStudioStatusLine[];
  /** 已经收到的思考全文。界面上画的是 reveal（按可读速度放出来的那部分） */
  thinking: TurnThinkingScope[];
  /** 放出来的思考 */
  reveal: ThinkingSection[];
  /** 思考还没放完，后面的内容都在等它 */
  revealing: boolean;
  /** 思考用时（秒），还没想完是 null */
  thinkingSeconds: number | null;
  /** 参与这一回合的专家 */
  agents: StudioAgent[];
  /** 这一回合 AI 说的话（等思考放完才放进来） */
  says: ThreadSay[];
  /** 这一回合提出的待确认操作 */
  actionIds: number[];
  startedAt: string | null;
  /** 回合开始前最后一条消息的 id；刷新页面接上的是 null */
  baselineId: number | null;
  json: TurnJsonStream[];
  items: TurnItem[];
  /** 最近一帧 progress 事件的原样载荷（流水线阶段） */
  progress: Record<string, any> | null;
  /** done 事件的载荷：回合干完之后留下的结论（对话回合里是这句话被当成了什么） */
  result: Record<string, any> | null;
  lastEventId: number;
}

export interface TurnHooks {
  /** AI 说了一句话：立刻摆进对话流，不等回合结束 */
  onSay?: (payload: { message_id: number; text: string; [key: string]: unknown }) => void;
  /** 该刷新卡片了（问题卡 / 追问卡 / 目录卡） */
  onCard?: (kind: string, payload: Record<string, any>) => void;
  onItem?: (item: TurnItem) => void;
  onProgress?: (payload: Record<string, any>) => void;
}

function emptyTurn(): TurnState {
  return {
    id: '',
    kind: '',
    label: '',
    status: 'idle',
    message: null,
    statusLines: [],
    thinking: [],
    reveal: [],
    revealing: false,
    thinkingSeconds: null,
    agents: [],
    says: [],
    actionIds: [],
    startedAt: null,
    baselineId: null,
    json: [],
    items: [],
    progress: null,
    result: null,
    lastEventId: 0,
  };
}

/**
 * 回合事件流在浏览器这头的状态机。
 *
 * 服务端把一回合里发生的一切（状态行、深度思考的增量、JSON 逐字、每张表单完成、
 * 说的话）按顺序落成事件；这里按同样的顺序把它们折叠成一份随时能画出来的状态。
 * 刷新页面从 `first_event_id` 重放一遍，得到的状态和一直看着的人看到的一样。
 */
export function useTurn(sessionId: number, hooks: TurnHooks = {}) {
  const turn = reactive<TurnState>(emptyTurn());
  let abortController: AbortController | null = null;

  // ---------- 思考按可读速度放 ----------

  /** 刷新页面接上的回合：这个编号之前的是旧内容，直接摆出来，不重放 */
  let instantUntil = 0;
  /** 刚连上的一瞬间涌进来的，也是旧内容 */
  let instantBefore = 0;
  let beganAt = 0;

  const typewriter = new Typewriter({
    // 页签在后台时定时器会被浏览器压得很慢，干脆不逐字；系统开了「减少动态效果」也不逐字
    instant: () =>
      typeof document !== 'undefined' &&
      (document.hidden || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true),
    onChange: syncReveal,
  });

  function syncReveal() {
    typewriter.sections.forEach((section, i) => {
      const text = section.full.slice(0, section.shown);
      const old = turn.reveal[i];
      if (!old || old.key !== section.key) {
        turn.reveal.splice(i, 1, { key: section.key, label: section.label, text });
        return;
      }
      if (old.text !== text) old.text = text;
      if (old.label !== section.label) old.label = section.label;
    });
    turn.revealing = typewriter.busy;
  }

  /** 回到前台：后台那段时间到的直接补齐 */
  function onVisible() {
    if (typewriter.busy) typewriter.flush();
  }

  if (typeof document !== 'undefined' && getCurrentScope()) {
    document.addEventListener('visibilitychange', onVisible);
    onScopeDispose(() => {
      document.removeEventListener('visibilitychange', onVisible);
      typewriter.dispose();
    });
  }

  function markThought() {
    if (turn.thinkingSeconds !== null || !turn.reveal.length || !beganAt) return;
    turn.thinkingSeconds = Math.max(1, Math.round((Date.now() - beganAt) / 1000));
  }

  /** 思考放完之后再做：说的话、问题卡、目录卡都走这里 */
  function afterThinking(run: () => void) {
    const { id } = turn;
    typewriter.whenCaughtUp(() => {
      if (turn.id !== id) return;
      markThought();
      run();
    });
  }

  /** 过程行、专家状态也排在思考后面：字还在出就写「分析完成」，前后对不上 */
  function inStep(run: () => void) {
    const { id } = turn;
    typewriter.whenCaughtUp(() => {
      if (turn.id === id) run();
    });
  }

  function applyStatus(p: Record<string, any>) {
    const key = String(p.key ?? '');
    const state: AiStudioStatusLine['state'] = p.state === 'done' || p.state === 'failed' ? p.state : 'running';
    const existing = turn.statusLines.find((l) => l.key === key);

    if (state === 'running') {
      // 新的一行开始跑，前一条还在跑的自动算完成 —— 和服务端的规则一致
      turn.statusLines.forEach((l) => {
        if (l.key !== key && l.state === 'running') l.state = 'done';
      });
    }

    if (existing) {
      existing.text = String(p.text ?? existing.text);
      existing.state = state;
    } else {
      turn.statusLines.push({ key, text: String(p.text ?? ''), state });
    }
  }

  /** 回合结束了，等思考放完（没有就立刻）；用户点跳过、切页签也会让它提前结束 */
  function settled(): Promise<void> {
    typewriter.end();
    return new Promise((resolve) => {
      typewriter.whenCaughtUp(() => {
        markThought();
        resolve();
      });
    });
  }

  function skipThinking() {
    typewriter.skip();
  }

  function applyAgent(p: Record<string, any>) {
    const name = String(p.name ?? '').trim();
    if (!name) return;
    const next: StudioAgent = {
      expert_id: Number(p.expert_id) || null,
      name,
      role: p.role === 'lead' ? 'lead' : 'member',
      scope: String(p.scope ?? ''),
      state: p.state === 'done' ? 'done' : 'working',
    };
    const at = turn.agents.findIndex(
      (a) => a.expert_id === next.expert_id && a.name === next.name && a.scope === next.scope,
    );
    if (at >= 0) turn.agents.splice(at, 1, next);
    else turn.agents.push(next);
  }

  function reset(next: AiStudioTurn | null, baselineId: number | null = null) {
    // 先换掉回合再清打字机：上一回合还在排队的内容看到编号变了就不会画到这一回合里
    Object.assign(turn, emptyTurn(), { baselineId });
    typewriter.reset();
    instantUntil = 0;
    instantBefore = 0;
    beganAt = Date.now();

    if (!next) return;

    turn.startedAt = next.started_at;

    turn.id = next.id;
    turn.kind = next.kind;
    turn.label = next.label;
    turn.status = next.status;
    turn.message = next.message;
  }

  function scopeOf(scope: string | null | undefined, label: string | null | undefined) {
    const key = scope ?? '';
    let entry = turn.thinking.find((s) => s.scope === key);

    if (!entry) {
      entry = { scope: key, label: label ?? '', text: '' };
      turn.thinking.push(entry);
    } else if (label && !entry.label) {
      entry.label = label;
    }

    return entry;
  }

  function addAction(id: number) {
    if (id > 0 && !turn.actionIds.includes(id)) turn.actionIds.push(id);
  }

  /** 同一个事件只收一次：断线重连、轮询接手时会把已经收过的再发一遍，思考的字就会重复贴上去 */
  function seenBefore(event: AiStudioTurnEvent): boolean {
    return event.id > 0 && event.id <= turn.lastEventId && !String(event.turn_id ?? '').startsWith('local-');
  }

  function apply(event: AiStudioTurnEvent) {
    // 只认当前回合的事件：尾随是按会话的，可能夹着上一回合的尾巴
    if (turn.id && event.turn_id !== turn.id) return;
    if (seenBefore(event)) return;

    turn.lastEventId = Math.max(turn.lastEventId, event.id);
    const p = event.payload ?? {};

    switch (event.event) {
      case 'begin':
        turn.status = 'running';
        if (p.kind) turn.kind = String(p.kind);
        if (p.label) turn.label = String(p.label);
        break;

      case 'status':
        inStep(() => applyStatus(p));
        break;

      case 'thinking_delta': {
        const text = String(p.text ?? '');
        const scope = scopeOf(p.scope, p.label);
        scope.text += text;
        // 流水线跑几分钟，边做边说；已经有话说出来以后，后面的旁白不再逐字，免得结果等它
        const aside = turn.kind === 'pipeline' && turn.says.length > 0;
        const old = event.id <= instantUntil || Date.now() < instantBefore;
        typewriter.push(scope.scope, scope.label, text, old || aside);
        break;
      }

      case 'agent':
        inStep(() => applyAgent(p));
        break;

      case 'json_start':
        if (!turn.json.find((j) => j.key === p.key)) {
          turn.json.push({
            key: String(p.key ?? ''),
            label: String(p.label ?? ''),
            text: '',
            done: false,
            ok: true,
            error: null,
          });
        }
        break;

      case 'json_delta': {
        let stream = turn.json.find((j) => j.key === p.key);
        if (!stream) {
          stream = { key: String(p.key ?? ''), label: '', text: '', done: false, ok: true, error: null };
          turn.json.push(stream);
        }
        stream.text += String(p.text ?? '');
        break;
      }

      case 'json_end': {
        const stream = turn.json.find((j) => j.key === p.key);
        if (stream) {
          stream.done = true;
          stream.ok = p.ok !== false;
          stream.error = p.error ?? null;
        }
        break;
      }

      case 'item_done': {
        const item: TurnItem = {
          stage: String(p.stage ?? ''),
          key: String(p.key ?? ''),
          name: String(p.name ?? p.key ?? ''),
          kind: String(p.kind ?? ''),
          ok: p.ok !== false,
          at: Date.now(),
        };
        turn.items.push(item);
        hooks.onItem?.(item);
        break;
      }

      case 'progress':
        turn.progress = p;
        hooks.onProgress?.(p);
        break;

      case 'say':
        afterThinking(() => {
          const say = p as { message_id: number; text: string; [key: string]: unknown };
          if (!turn.says.some((s) => s.id === say.message_id)) {
            turn.says.push({
              id: say.message_id,
              text: String(say.text ?? '').trim(),
              techText: String(say.text ?? '').trim(),
              changes: [],
              techChanges: [],
              blueprintId: null,
              proposalId: Number(say.proposal_id) || null,
              proposalStatus: '',
              card: typeof say.card === 'string' ? say.card : '',
              actionId: null,
            });
          }
          if (say.action_id) addAction(Number(say.action_id));
          hooks.onSay?.(say);
        });
        break;

      case 'card':
        afterThinking(() => {
          if (p.kind === 'action' && p.action_id) addAction(Number(p.action_id));
          hooks.onCard?.(String(p.kind ?? ''), p);
        });
        break;

      case 'done':
        turn.status = 'done';
        turn.result = p;
        typewriter.end();
        inStep(() => {
          turn.agents.forEach((a) => {
            a.state = 'done';
          });
          turn.statusLines.forEach((l) => {
            l.state = 'done';
          });
        });
        break;

      case 'failed':
        turn.status = 'failed';
        turn.message = String(p.message ?? '生成失败');
        // 没做完就别让人再等字慢慢出了
        typewriter.flush();
        turn.agents.forEach((a) => {
          a.state = 'done';
        });
        // 老服务端不会把状态行标 failed：这里兜底，别让转圈一直转
        turn.statusLines.forEach((l) => {
          if (l.state === 'running') l.state = 'failed';
        });
        break;

      default:
        break;
    }
  }

  /**
   * 跟着一个回合直到它结束。
   *
   * 从 `first_event_id` 之前开始尾随 —— 不管是刚开的回合还是刷新页面接上的，
   * 都从头重放一遍，状态机算出来的结果一样。SSE 用不了就退回每秒轮询。
   *
   * @param baselineId 这一回合是刚开的：传开始前最后一条消息的 id。刷新页面接上的传 null，
   *   已经过去的那部分思考直接摆出来，不再逐字重放
   * @returns 结束时的回合；拿不到（超时 / 连接异常）就是 null
   */
  async function follow(
    next: AiStudioTurn,
    baselineId: number | null = null,
  ): Promise<AiStudioTurn | null> {
    reset(next, baselineId);
    const resumed = baselineId === null;
    if (resumed) {
      instantUntil = next.last_event_id || 0;
      const started = next.started_at ? Date.parse(next.started_at) : Number.NaN;
      // 思考用时从回合真正开始的时候算；两边时钟对不上就不显示
      beganAt = started > 0 && started <= Date.now() ? started : 0;
    }

    let after = Math.max(0, (next.first_event_id || 0) - 1);
    let final: AiStudioTurn | null = null;

    abortController?.abort();
    abortController = new AbortController();
    const { signal } = abortController;

    // 服务端一条 SSE 最多挂 25 分钟；流水线可能跑半小时，到期就从断点再连一次。
    // 连不上（被代理缓冲、网络抖动）退回轮询，别让回合在界面上「消失」
    // jdy2-audit: Z-047 服务端现在会限制单条 SSE 的时长和每人的并发数（网关 / ai-service），
    // 一条连接可能几分钟就被收尾，也可能被网关直接掐断（没有 end 帧）或者被 429 拒绝。
    // 所以：1) 重连次数放宽，按总时长兜底；2) 没等到 end 帧就断了，从断点重连，而不是当成回合失败；
    // 3) 连接刚建就断（服务端在拒绝 / 限流）时不反复重试，退回轮询，免得自己把并发额度占满。
    const followDeadline = Date.now() + 45 * 60 * 1000;
    let quickDrops = 0;
    let needPoll = false;
    let polled = false;
    for (let attempt = 0; attempt < 30 && !signal.aborted && Date.now() < followDeadline; attempt += 1) {
      let streamed = false;
      let ended: AiStudioTurn | null | undefined;
      const openedAt = Date.now();
      let first = resumed && attempt === 0;

      try {
        // eslint-disable-next-line no-await-in-loop -- 一条连接断了才知道要不要再连
        streamed = await streamStudioEvents(
          sessionId,
          after,
          {
            onTurn: ({ turn: current }) => {
              if (current && current.id === turn.id) {
                if (first) instantUntil = Math.max(instantUntil, current.last_event_id || 0);
                turn.status = current.status;
                turn.message = current.message;
              }
            },
            onEvent: (event) => {
              if (first) {
                first = false;
                instantBefore = Date.now() + 400;
              }
              apply(event);
              after = Math.max(after, event.id);
            },
            onEnd: ({ turn: current }) => {
              ended = current;
            },
          },
          signal,
        );
      } catch {
        if (signal.aborted) return null;
        streamed = false;
      }

      if (!streamed) {
        polled = true;
        // eslint-disable-next-line no-await-in-loop
        final = await poll(after, signal);
        break;
      }

      if (ended === undefined) {
        // 连接断了但没有 end 帧：回合多半还在后台跑。连着两次都是 10 秒内就断，说明这条路走不通，改轮询
        quickDrops = Date.now() - openedAt < 10 * 1000 ? quickDrops + 1 : 0;
        if (quickDrops >= 2) {
          needPoll = true;
          break;
        }
        // eslint-disable-next-line no-await-in-loop -- 稍等再连，别贴着服务端的限流重试
        await new Promise((resolve) => {
          setTimeout(resolve, 1500);
        });
        continue;
      }

      const current = ended ?? null;
      const stillRunning = current?.id === turn.id && current?.status === 'running';

      if (!stillRunning) {
        final = current;
        break;
      }
      // 到期但回合还在跑：接着连
    }

    // 重连次数用完 / 链路不通，但回合还没有结局：用轮询把它等完
    if (!final && !polled && !signal.aborted && turn.status === 'running' && (needPoll || Date.now() < followDeadline)) {
      final = await poll(after, signal);
    }

    if (final && final.id === turn.id) {
      turn.status = final.status;
      turn.message = final.message;
    } else if (turn.status === 'running' && !signal.aborted) {
      // 服务端始终没给结局，按失败收，别让界面转到天荒地老
      turn.status = 'failed';
      turn.message = turn.message ?? '等待超时，请刷新页面查看结果';
    }

    return final;
  }

  /**
   * 浏览器本地的「假回合」：发布 / 同步这类在网关队列里跑、不写事件流的动作，
   * 也用同一套状态行 + 深度思考的样子呈现。事件只在本地走一遍 apply，不落库。
   */
  function beginLocal(kind: string, label: string) {
    const id = `local-${kind}-${Date.now()}`;
    reset({
      id,
      kind,
      status: 'running',
      stage: '',
      label,
      message: null,
      started_at: null,
      finished_at: null,
      first_event_id: 0,
      last_event_id: 0,
      alive: true,
    });

    let seq = 0;
    const emit = (event: string, payload: Record<string, any>) => {
      seq += 1;
      apply({ id: seq, turn_id: id, seq, event, payload, at: null });
    };

    return {
      status: (key: string, text: string, state: 'running' | 'done' = 'running') =>
        emit('status', { key, text, state }),
      done: () => emit('done', {}),
      fail: (message: string) => emit('failed', { message }),
    };
  }

  async function poll(start: number, signal: AbortSignal): Promise<AiStudioTurn | null> {
    const deadline = Date.now() + 25 * 60 * 1000;
    let after = start;
    let idleRounds = 0;

    while (Date.now() < deadline && !signal.aborted) {
      // eslint-disable-next-line no-await-in-loop -- 就是在等后台
      await new Promise((resolve) => {
        setTimeout(resolve, 1000);
      });

      // eslint-disable-next-line no-await-in-loop
      const page = await fetchStudioEvents(sessionId, after).catch(() => null);
      if (!page) continue;

      page.events.forEach((event) => {
        apply(event);
        after = Math.max(after, event.id);
      });

      const current = page.turn;
      const running = current?.id === turn.id && current?.status === 'running';

      if (page.events.length === 0) {
        idleRounds += 1;
        if (!running && idleRounds >= 2) return current;
      } else {
        idleRounds = 0;
      }
    }

    return null;
  }

  function abort() {
    abortController?.abort();
    abortController = null;
  }

  return { turn, reset, apply, follow, abort, beginLocal, settled, skipThinking };
}

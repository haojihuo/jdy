import { type InjectionKey, computed, onBeforeUnmount, ref, shallowRef } from 'vue';
import {
  type AssistantActivity,
  type AssistantEvent,
  type AssistantState,
  type AssistantStatus,
  CustomPageError,
  answerAssistantQuestion,
  decideAssistantPlan,
  fetchAssistantState,
  fetchAssistantThread,
  resetAssistant,
  sendAssistantMessage,
  stopAssistant,
} from '@/service/api/custom-page';

/**
 * 页面助手的对话：发消息、回答它的问题、确认方案、停下，以及把它一步一步在干什么取回来。
 * 接口约定在 page-service/docs/assistant-api.md。
 *
 * 助手干活慢（写一遍页面一两分钟、看一眼截图约两分钟），任务在服务器的后台进程里跑，这里只是每隔一两秒问一次进展。
 * 所以关掉页面、刷新都不影响它；重新进来从头把事件取一遍，就接上了。
 * 事件会变（正在说的话变长、步骤从进行中变成完成），变了的会带着原来的序号再来一次——按序号覆盖，不是往后追加。
 */

type PlanEvent = Extract<AssistantEvent, { type: 'plan' }>;
type QuestionEvent = Extract<AssistantEvent, { type: 'question' }>;
type UserEvent = Extract<AssistantEvent, { type: 'user_message' }>;

const POLL_BUSY_MS = 1500;
const POLL_IDLE_MS = 8000;
const POLL_OFF_MS = 60000;
const STATE_EVERY_TICKS = 8;

export interface AssistantHooks {
  pageId: () => number | null;
  /** 助手存了新的一版（只在看着的时候发生的才通知，历史里的不算） */
  onVersion: (versionId: number) => void;
  /** 有一份方案在等人定 */
  onPlan: () => void;
  onBusy: (busy: boolean) => void;
}

function sayError(error: unknown, fallback: string): string {
  return error instanceof CustomPageError && error.message ? error.message : fallback;
}

export function useAssistant(hooks: AssistantHooks) {
  /** 头一次问到结果之前是 false */
  const ready = ref(false);
  const enabled = ref(false);
  const reason = ref('');
  /** 问不到（网络、服务重启）：不是「不能用」，过一会儿会再问 */
  const unreachable = ref(false);
  const info = shallowRef<AssistantState | null>(null);
  const status = ref<AssistantStatus>('idle');
  const activity = ref<AssistantActivity | null>(null);
  const fallback = ref(false);
  const events = shallowRef<AssistantEvent[]>([]);
  /** 连着几次没问到进展 */
  const lagging = ref(false);
  const acting = ref(false);
  /** 每秒跳一下，算「这一步已经多久了」 */
  const now = ref(Date.now());

  const bySeq = new Map<number, AssistantEvent>();
  /** 步骤是什么时候在这里头一次看到在进行、什么时候看到它结束的（毫秒） */
  const seenRunning = new Map<number, number>();
  const seenEnded = new Map<number, number>();
  let cursor = 0;
  let timer: ReturnType<typeof setTimeout> | undefined;
  let clock: ReturnType<typeof setInterval> | undefined;
  let alive = true;
  let failures = 0;
  let ticks = 0;
  let primed = false;
  let turn = 0;

  const busy = computed(() => status.value === 'running');
  const waiting = computed(() => status.value === 'waiting_user' || status.value === 'waiting_plan');
  const plans = computed(() => events.value.filter((e): e is PlanEvent => e.type === 'plan'));
  const latestPlan = computed(() => plans.value[plans.value.length - 1] ?? null);
  const pendingPlan = computed(() => plans.value.filter((p) => p.status === 'pending').pop() ?? null);
  const pendingQuestions = computed(() =>
    events.value.filter((e): e is QuestionEvent => e.type === 'question' && e.answered === null),
  );
  const lastUserText = computed(
    () => events.value.filter((e): e is UserEvent => e.type === 'user_message').pop()?.text ?? '',
  );

  function setStatus(next: AssistantStatus) {
    const wasBusy = status.value !== 'idle';
    status.value = next;
    const isBusy = next !== 'idle';
    if (wasBusy !== isBusy) hooks.onBusy(isBusy);
    if (isBusy && !clock) {
      clock = setInterval(() => {
        now.value = Date.now();
      }, 1000);
    } else if (!isBusy && clock) {
      clearInterval(clock);
      clock = undefined;
    }
  }

  /** 记下一个步骤是什么时候看到它开始、什么时候看到它结束的 */
  function clockStep(event: AssistantEvent, at: number) {
    if (event.type !== 'step') return;
    if (event.status === 'running') {
      if (!seenRunning.has(event.seq)) seenRunning.set(event.seq, at);
    } else if (seenRunning.has(event.seq) && !seenEnded.has(event.seq)) {
      seenEnded.set(event.seq, at);
    }
  }

  /** 看着的时候新来的事件要不要做点什么：存了新版 → 通知；回「有方案在等」「这一轮结束了」 */
  function react(event: AssistantEvent, before: AssistantEvent | undefined): '' | 'plan' | 'finished' {
    if (event.type === 'version' && !before) hooks.onVersion(event.version_id);
    if (event.type === 'plan' && event.status === 'pending') {
      return before && (before as PlanEvent).status === 'pending' ? '' : 'plan';
    }
    if ((event.type === 'done' || event.type === 'error') && !before) return 'finished';
    return '';
  }

  function merge(incoming: AssistantEvent[]) {
    const list = incoming.filter((event) => event && typeof event.seq === 'number');
    if (!list.length) return;
    const at = Date.now();
    const seen = new Set<string>();
    for (const event of list) {
      const before = bySeq.get(event.seq);
      bySeq.set(event.seq, event);
      clockStep(event, at);
      // 历史里的不算：只对「看着的时候新来的」做反应（历史里的版本不用再刷一遍预览）
      if (primed) seen.add(react(event, before));
    }
    events.value = [...bySeq.values()].sort((a, b) => a.seq - b.seq);
    if (seen.has('plan')) hooks.onPlan();
    if (seen.has('finished')) loadState().catch(() => undefined);
  }

  /** 问「能不能用」没问成：是真的不能用，还是一时连不上 */
  function explainFailure(error: unknown): { text: string; unreachable: boolean } {
    const e = error instanceof CustomPageError ? error : null;
    if (e?.code === 'ASSISTANT_DISABLED' || e?.code === 'ASSISTANT_NOT_CONFIGURED') {
      return { text: e.message, unreachable: false };
    }
    if (e?.code === 'PAGE_FORBIDDEN') return { text: '你没有这个页面的设计权限，用不了页面助手。', unreachable: false };
    // 接口还不存在：这台服务器上的页面服务还没有带上助手
    if (e?.status === 404 || e?.status === 405) return { text: '页面助手还没有上线。', unreachable: false };
    return { text: sayError(error, '页面助手暂时连不上。'), unreachable: true };
  }

  function applyState(state: AssistantState) {
    info.value = state;
    enabled.value = state.enabled === true;
    reason.value = state.enabled ? '' : state.reason || '这家企业还没有开通页面助手。';
    unreachable.value = false;
    fallback.value = state.fallback_in_use === true;
    setStatus(state.enabled ? state.status : 'idle');
    if (state.enabled) activity.value = state.activity ?? null;
  }

  async function loadState(): Promise<boolean> {
    const pageId = hooks.pageId();
    if (!pageId) return false;
    const mine = turn;
    try {
      const state = await fetchAssistantState(pageId);
      if (mine !== turn) return false;
      applyState(state);
      return true;
    } catch (error) {
      if (mine !== turn) return false;
      const why = explainFailure(error);
      enabled.value = false;
      setStatus('idle');
      reason.value = why.text;
      unreachable.value = why.unreachable;
      return false;
    } finally {
      if (mine === turn) ready.value = true;
    }
  }

  async function poll() {
    const pageId = hooks.pageId();
    if (!pageId || !enabled.value) return;
    const mine = turn;
    const thread = await fetchAssistantThread(pageId, cursor);
    if (mine !== turn) return;
    merge(thread.events ?? []);
    cursor = Number(thread.cursor ?? thread.last_seq ?? cursor) || cursor;
    setStatus(thread.status);
    activity.value = thread.activity ?? null;
    fallback.value = thread.fallback_in_use === true;
    if (!primed) {
      primed = true;
      if (thread.status === 'waiting_plan') hooks.onPlan();
    }
  }

  function schedule(delay: number) {
    if (timer) clearTimeout(timer);
    if (!alive) return;
    timer = setTimeout(tick, delay);
  }

  async function tick() {
    timer = undefined;
    if (!alive) return;
    if (!enabled.value) {
      // 用不了（没开通 / 没上线 / 连不上）：隔一会儿再看一眼，好了就接上
      await loadState();
      schedule(enabled.value ? 0 : POLL_OFF_MS);
      return;
    }
    try {
      await poll();
      failures = 0;
      lagging.value = false;
      ticks += 1;
      if (status.value !== 'idle' && ticks % STATE_EVERY_TICKS === 0) loadState().catch(() => undefined);
    } catch (error) {
      failures += 1;
      lagging.value = failures >= 3;
      const e = error instanceof CustomPageError ? error : null;
      if (e?.code === 'ASSISTANT_DISABLED' || e?.status === 403 || e?.status === 404) {
        await loadState();
      }
    }
    const base = status.value === 'idle' ? POLL_IDLE_MS : POLL_BUSY_MS;
    const slow = document.hidden ? 3 : 1;
    schedule(Math.min(15000, base * slow * (failures > 0 ? Math.min(6, failures + 1) : 1)));
  }

  /** 进工作台、页面号定下来以后调一次 */
  async function start() {
    turn += 1;
    primed = false;
    cursor = 0;
    bySeq.clear();
    seenRunning.clear();
    seenEnded.clear();
    events.value = [];
    ready.value = false;
    await loadState();
    schedule(enabled.value ? 0 : POLL_OFF_MS);
  }

  /** 做了一个动作以后马上问一次，不等下一拍 */
  function nudge() {
    schedule(0);
  }

  async function act<T>(fn: (pageId: number) => Promise<T>, fallbackText: string): Promise<{ ok: boolean; message: string; data?: T }> {
    const pageId = hooks.pageId();
    if (!pageId) return { ok: false, message: '页面还没有准备好' };
    acting.value = true;
    try {
      const data = await fn(pageId);
      return { ok: true, message: '', data };
    } catch (error) {
      return { ok: false, message: sayError(error, fallbackText) };
    } finally {
      acting.value = false;
    }
  }

  async function send(text: string) {
    const result = await act((pageId) => sendAssistantMessage(pageId, text), '没有发出去，请稍后再试');
    if (result.ok && result.data) setStatus(result.data.status ?? 'running');
    nudge();
    return result;
  }

  async function answer(questionId: string, input: { option_id?: string; text?: string }) {
    const result = await act(
      (pageId) => answerAssistantQuestion(pageId, { question_id: questionId, ...input }),
      '没有答上，请稍后再试',
    );
    if (result.ok && result.data) setStatus(result.data.status);
    nudge();
    return result;
  }

  async function decide(planId: string, decision: 'accept' | 'revise', feedback = '') {
    const result = await act(
      (pageId) => decideAssistantPlan(pageId, { plan_id: planId, decision, ...(feedback ? { feedback } : {}) }),
      '没有提交上，请稍后再试',
    );
    if (result.ok && result.data) setStatus(result.data.status);
    nudge();
    return result;
  }

  async function stop() {
    const result = await act((pageId) => stopAssistant(pageId), '没有停下来，请稍后再试');
    nudge();
    return result;
  }

  async function reset() {
    const result = await act((pageId) => resetAssistant(pageId), '没有清空，请稍后再试');
    if (result.ok) {
      cursor = 0;
      bySeq.clear();
      seenRunning.clear();
      seenEnded.clear();
      events.value = [];
      loadState().catch(() => undefined);
    }
    nudge();
    return result;
  }

  /** 一个步骤已经做了多少秒；不知道（历史里的）回 null */
  function stepSeconds(seq: number): number | null {
    const from = seenRunning.get(seq);
    if (!from) return null;
    const to = seenEnded.get(seq) ?? now.value;
    return Math.max(0, Math.round((to - from) / 1000));
  }

  onBeforeUnmount(() => {
    alive = false;
    turn += 1;
    if (timer) clearTimeout(timer);
    if (clock) clearInterval(clock);
  });

  return {
    ready,
    enabled,
    reason,
    unreachable,
    info,
    status,
    activity,
    fallback,
    events,
    lagging,
    acting,
    now,
    busy,
    waiting,
    latestPlan,
    pendingPlan,
    pendingQuestions,
    lastUserText,
    start,
    nudge,
    send,
    answer,
    decide,
    stop,
    reset,
    stepSeconds,
    recheck: loadState,
  };
}

export type Assistant = ReturnType<typeof useAssistant>;
export const assistantKey: InjectionKey<Assistant> = Symbol('customPageAssistant');
export type AssistantPlanEvent = PlanEvent;
export type AssistantQuestionEvent = QuestionEvent;

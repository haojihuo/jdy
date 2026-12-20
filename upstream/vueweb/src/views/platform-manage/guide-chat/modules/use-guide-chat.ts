import { computed, onBeforeUnmount, ref } from 'vue';
import { ElMessage } from 'element-plus';
import type { GuideCard, GuideFile } from '@/service/api/ai-guide-config';
import {
  type GuideAskMode,
  type GuideFeedback,
  type GuideSessionRow,
  type GuideTurn,
  cancelGuideTurn,
  createGuideSession,
  deleteGuideSession,
  fetchGuideSession,
  fetchGuideSessions,
  fetchGuideTurn,
  guideErrorCode,
  sendGuideFeedback,
  streamGuideAsk,
} from '@/service/api/ai-guide';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import {
  type GuideTurnView,
  QUESTION_MAX,
  failTurn,
  findLostTurn,
  fromTurn,
  newTurnView,
  reduceTurn,
  settleTurn,
} from './guide-turn';

const INTERRUPTED = '连接中断，这次没有答完，请重试';
/** 这么久没有任何动静，就主动去查一次结果（中间层可能把内容攒住了） */
const QUIET_MS = 15_000;
const POLL_MS = 2_000;
/** 一轮最长的等待；超过还没结果就当中断 */
const MAX_WAIT_MS = 10 * 60_000;

const sleep = (ms: number) =>
  new Promise<void>((resolve) => {
    setTimeout(resolve, ms);
  });

/** 会话列表、当前对话、提问与断线补全。收到确认卡就交给 onCards，由 use-config-cards 管 */
export function useGuideChat(onCards: (cards: GuideCard[]) => void) {
  const sessions = ref<GuideSessionRow[]>([]);
  const sessionId = ref<number | null>(null);
  const turns = ref<GuideTurnView[]>([]);
  const loading = ref(false);
  const sending = ref(false);
  /** 没有平台管理员权限 */
  const denied = ref(false);
  let active: AbortController | null = null;
  let openToken = 0;

  const currentTitle = computed(
    () =>
      sessions.value.find((s) => s.id === sessionId.value)?.title || turns.value[0]?.question || '',
  );

  const viewOf = (uid: string) => turns.value.find((t) => t.uid === uid);
  function patch(uid: string, fn: (v: GuideTurnView) => GuideTurnView) {
    const i = turns.value.findIndex((t) => t.uid === uid);
    if (i >= 0) turns.value[i] = fn(turns.value[i]);
  }

  async function loadSessions() {
    try {
      sessions.value = await fetchGuideSessions();
      denied.value = false;
    } catch (e) {
      if ((e as { response?: { status?: number } } | null)?.response?.status === 403) {
        denied.value = true;
        return;
      }
      ElMessage.error(jdy2ErrorMessage(e, '加载对话列表失败'));
    }
  }

  let creating: Promise<number> | null = null;
  /** 没有对话就先建一个；传附件和提问同时来也只建一次 */
  async function ensureSession(): Promise<number> {
    if (sessionId.value) return sessionId.value;
    if (creating) return creating;
    const token = openToken;
    const making = createGuideSession()
      .then((s) => {
        if (token === openToken) sessionId.value = s.id;
        return s.id;
      })
      .finally(() => {
        if (creating === making) creating = null;
      });
    creating = making;
    return making;
  }

  /** 服务端给出最终结果。不是用户点的停止却被停了 = 连接断开造成的，按中断处理，给重试 */
  function settle(uid: string, turn: GuideTurn) {
    if (turn.cards?.length) onCards(turn.cards);
    patch(uid, (v) => {
      if (v.status !== 'running') return v;
      const settled = settleTurn(v, turn);
      return turn.status === 'cancelled' ? failTurn(settled, INTERRUPTED) : settled;
    });
  }

  /** 流断了：按编号查结果，直到答完 / 失败 / 超时；连编号都没拿到就从会话里找回 */
  async function recover(uid: string, sid: number, afterId: number, signal: AbortSignal) {
    const deadline = Date.now() + MAX_WAIT_MS;
    let misses = 0;
    while (Date.now() < deadline && misses < 5 && !signal.aborted) {
      const view = viewOf(uid);
      if (!view || view.status !== 'running') return;
      /* eslint-disable no-await-in-loop -- 轮询 */
      try {
        const turn = view.id
          ? await fetchGuideTurn(view.id)
          : findLostTurn((await fetchGuideSession(sid)).turns, view.question, afterId);
        if (turn) {
          misses = 0;
          patch(uid, (v) => ({ ...v, id: turn.id }));
          if (turn.status !== 'running') {
            settle(uid, turn);
            return;
          }
        } else {
          misses += 1;
        }
      } catch {
        misses += 1;
      }
      await sleep(POLL_MS);
      /* eslint-enable no-await-in-loop */
    }
    if (!signal.aborted) {
      patch(uid, (v) => (v.status === 'running' ? failTurn(v, INTERRUPTED) : v));
    }
  }

  async function ask(
    text: string,
    mode: GuideAskMode = 'auto',
    attachments: GuideFile[] = [],
  ): Promise<boolean> {
    const question = text.trim() || (attachments.length ? '请看一下附件' : '');
    if (!question || sending.value || loading.value) return false;
    if (question.length > QUESTION_MAX) {
      ElMessage.warning(`问题太长了，请控制在 ${QUESTION_MAX} 字以内`);
      return false;
    }
    sending.value = true;
    const afterId = Math.max(0, ...turns.value.map((t) => t.id ?? 0));
    const view = newTurnView(question, mode, attachments);
    const { uid } = view;
    turns.value.push(view);
    const controller = new AbortController();
    active = controller;
    let sid = sessionId.value ?? 0;
    let lastEventAt = Date.now();
    let probing = false;

    const timer = setInterval(async () => {
      const v = viewOf(uid);
      if (probing || !v?.id || v.status !== 'running' || Date.now() - lastEventAt < QUIET_MS)
        return;
      probing = true;
      try {
        const turn = await fetchGuideTurn(v.id);
        if (turn.status !== 'running') {
          settle(uid, turn);
          controller.abort();
        }
      } catch {
        // 探测失败不影响正在等的连接
      } finally {
        lastEventAt = Date.now();
        probing = false;
      }
    }, 3_000);

    try {
      if (!sid) {
        sid = await ensureSession();
        // 建会话期间点了停止：不再提问
        if (controller.signal.aborted) return true;
      }
      lastEventAt = Date.now();
      await streamGuideAsk(
        sid,
        question,
        mode,
        attachments.map((a) => a.id),
        (e) => {
          lastEventAt = Date.now();
          if (e.event === 'card') onCards([e.data]);
          if ((e.event === 'done' || e.event === 'cancelled') && e.data.turn.cards?.length)
            onCards(e.data.turn.cards);
          patch(uid, (v) => reduceTurn(v, e));
        },
        controller.signal,
      );
      if (viewOf(uid)?.status === 'running') await recover(uid, sid, afterId, controller.signal);
    } catch (e) {
      if (!controller.signal.aborted) {
        const rejected = Boolean((e as { response?: unknown } | null)?.response);
        if (rejected || !sid) {
          patch(uid, (v) =>
            failTurn(v, jdy2ErrorMessage(e, '没有连上服务器，请稍后重试'), guideErrorCode(e)),
          );
        } else {
          await recover(uid, sid, afterId, controller.signal);
        }
      }
    } finally {
      clearInterval(timer);
      if (active === controller) active = null;
      sending.value = false;
      loadSessions();
    }
    return true;
  }

  /** 停止：先定住画面，再通知服务端，最后断开连接 */
  function stop() {
    const view = turns.value[turns.value.length - 1];
    if (!sending.value || !view) return;
    if (view.status === 'running') {
      patch(view.uid, (v) => ({ ...v, status: 'cancelled', streaming: false }));
      // 断开连接不会让服务端停下，要明确通知；失败再试一次，还不行就让它答完存着
      const { id } = view;
      if (id) cancelGuideTurn(id).catch(() => cancelGuideTurn(id).catch(() => undefined));
    }
    active?.abort();
  }

  function newSession() {
    if (sending.value) return;
    openToken += 1;
    creating = null;
    loading.value = false;
    sessionId.value = null;
    turns.value = [];
  }

  async function openSession(id: number) {
    if (sending.value || (id === sessionId.value && turns.value.length)) return;
    openToken += 1;
    creating = null;
    const token = openToken;
    sessionId.value = id;
    turns.value = [];
    loading.value = true;
    try {
      const detail = await fetchGuideSession(id);
      if (token !== openToken) return;
      turns.value = detail.turns.map(fromTurn);
      onCards(detail.turns.flatMap((t) => t.cards ?? []));
    } catch (e) {
      if (token !== openToken) return;
      sessionId.value = null;
      ElMessage.error(jdy2ErrorMessage(e, '打开对话失败'));
      return;
    } finally {
      if (token === openToken) loading.value = false;
    }
    await resumeRunning(id);
  }

  /** 打开的对话里还有没答完的：刚问的接着等结果，太久的标成没答完 */
  async function resumeRunning(sid: number) {
    const last = turns.value[turns.value.length - 1];
    turns.value
      .filter((t) => t.status === 'running')
      .forEach((t) => {
        const age = Date.now() - new Date(t.createdAt ?? 0).getTime();
        if (t.uid !== last.uid || age > MAX_WAIT_MS) patch(t.uid, (v) => failTurn(v, INTERRUPTED));
      });
    if (viewOf(last?.uid ?? '')?.status !== 'running') return;
    sending.value = true;
    const controller = new AbortController();
    active = controller;
    await recover(last.uid, sid, 0, controller.signal);
    if (active === controller) active = null;
    sending.value = false;
  }

  async function removeSession(id: number) {
    try {
      await deleteGuideSession(id);
      sessions.value = sessions.value.filter((s) => s.id !== id);
      if (sessionId.value === id) newSession();
    } catch (e) {
      ElMessage.error(jdy2ErrorMessage(e, '删除失败'));
    }
  }

  async function feedback(uid: string, value: GuideFeedback, note?: string) {
    const id = viewOf(uid)?.id;
    if (!id) return;
    try {
      await sendGuideFeedback(id, value, note);
      patch(uid, (v) => ({ ...v, feedback: value }));
      ElMessage.success(value === 'up' ? '谢谢反馈' : '已记下，会出现在「没答好的问题」里');
    } catch (e) {
      ElMessage.error(jdy2ErrorMessage(e, '反馈没有提交成功'));
    }
  }

  onBeforeUnmount(() => active?.abort());

  return {
    sessions,
    sessionId,
    turns,
    loading,
    sending,
    denied,
    currentTitle,
    ensureSession,
    loadSessions,
    ask,
    stop,
    newSession,
    openSession,
    removeSession,
    feedback,
  };
}

import { computed, onScopeDispose, ref, shallowRef } from 'vue';
import {
  type ExtMessageBody,
  type ExtOrigin,
  type ExtSession,
  type ExtTarget,
  confirmExtTrial,
  createExtSession,
  fetchExtSession,
  publishExtSession,
  runExtTrial,
  sendExtMessage,
} from '@/service/api/ext-build';
import { handleQuotaError, notifyQuotaChanged } from '@/service/api/ai-quota';
import { hasSecret, isBareRun, mentionsSecret } from '../shared/secret';
import { type BuildError, UNSENT_TEXT, explainBuildError, secretError } from './errors';
import { newToken } from './view-model';

/**
 * 说话生成扩展的一次对话：说一句、试一次、说对不对、发布。
 *
 * 同一时间只做一件事（重复点没有用）。没等到结果时先看会话：做成了就接着走；没做成留着原来的内容，
 * 点「再试一次」用同一个编号，后台不会做两遍、扣两遍。没做完的那一步记在本标签页里，刷新后还能接着试。
 */

export type BuildOp =
  | { kind: 'create'; token: string; rev: number; body: { origin: ExtOrigin; studio_session_id?: number; target?: ExtTarget; template_key?: string; text?: string }; images?: string[] }
  | { kind: 'message'; token: string; rev: number; body: Pick<ExtMessageBody, 'text' | 'answers' | 'target' | 'sample_images'>; label?: string }
  | { kind: 'trial'; token: string; rev: number; body: { inputs: Record<string, unknown> } }
  | { kind: 'confirm'; token: string; rev: number; body: { run_id: number; ok: boolean; wrong_keys?: string[] } }
  | { kind: 'publish'; token: string; rev: number; body: Record<string, never> };

const POLL_MS = 2000;
const POLL_LIMIT_MS = 90_000;
const KEY = 'ext-build:';

function readOp(id: number | 'new'): BuildOp | null {
  try {
    return JSON.parse(sessionStorage.getItem(`${KEY}${id}`) ?? 'null') as BuildOp | null;
  } catch {
    return null;
  }
}

function saveOp(id: number | 'new', op: BuildOp | null): void {
  try {
    if (op) sessionStorage.setItem(`${KEY}${id}`, JSON.stringify(op));
    else sessionStorage.removeItem(`${KEY}${id}`);
  } catch {
    // 存不下就不存：只影响刷新后能不能用同一个编号再试
  }
}

/** 一层层里面的文字，照片地址不算 */
function wordsIn(v: unknown): string[] {
  if (typeof v === 'string') return /^\s*(?:https?:\/)?\/\S+\s*$/i.test(v) ? [] : [v];
  return v && typeof v === 'object' ? Object.values(v).flatMap(wordsIn) : [];
}

/** 用户自己写的字（选项答案里也可能是自己写的） */
function saidIn(op: BuildOp): string[] {
  if (op.kind === 'create') return [op.body.text ?? ''];
  if (op.kind === 'message') return [op.body.text ?? '', ...Object.values(op.body.answers ?? {})];
  return op.kind === 'trial' ? wordsIn(op.body.inputs) : [];
}

/** 上一句提到密钥，这一句只有一串字母数字。点选项的不算。said = 上一句提没提到（没做成的那句不在对话里），不知道就看对话 */
function splitIn(op: BuildOp, s: ExtSession | null, said: boolean | null): boolean {
  if (op.kind !== 'message' || !s) return false;
  const options = s.asks.flatMap((a) => a.options.map((o) => o.value));
  const own = Object.values(op.body.answers ?? {}).filter((v) => !options.includes(v));
  if (![op.body.text ?? '', ...own].some(isBareRun)) return false;
  return said ?? mentionsSecret(s.turns.filter((t) => t.role === 'user').at(-1)?.text ?? '');
}

/** 有密钥的那一步只留个空壳：页面上、内存里、浏览器缓存里都不留原文 */
function withoutWords(op: BuildOp): BuildOp {
  if (op.kind === 'create') return { ...op, body: { origin: op.body.origin } };
  if (op.kind === 'message') return { ...op, body: {}, label: undefined };
  if (op.kind === 'trial') return { ...op, body: { inputs: {} } };
  return op;
}

export function useBuildSession(options: { slot?: string; onCreated?: (s: ExtSession) => void } = {}) {
  const session = shallowRef<ExtSession | null>(null);
  const loading = ref(false);
  const loadError = ref<BuildError | null>(null);
  /** 正在做的那一步 */
  const working = shallowRef<BuildOp | null>(null);
  /** 没做成的那一步，等用户点「再试一次」 */
  const failed = shallowRef<BuildOp | null>(null);
  const problem = shallowRef<BuildError | null>(null);
  /** 这次试跑用的照片：后台没把输入带回来时页面还能显示 */
  const trialInputs = shallowRef<Record<string, unknown> | null>(null);
  let alive = true;
  /** 上一句提没提到密钥：只记提没提，不记说了什么 */
  let saidSecret: boolean | null = null;
  onScopeDispose(() => {
    alive = false;
  });

  const newSlot = `new${options.slot ?? ''}` as 'new';
  const slotOf = (op: BuildOp) => (op.kind === 'create' ? newSlot : (session.value?.id ?? newSlot));
  const busy = computed(() => working.value !== null || session.value?.busy === true);

  function accept(next: ExtSession) {
    if (session.value && session.value.id === next.id && next.rev < session.value.rev) return;
    session.value = next;
  }

  const sleep = (ms: number) =>
    new Promise<void>((resolve) => {
      setTimeout(resolve, ms);
    });

  /** 后台还在做就每 2 秒看一次，最多 90 秒。返回 true = 现在空下来了 */
  async function waitIdle(id: number): Promise<boolean> {
    const until = Date.now() + POLL_LIMIT_MS;
    let misses = 0;
    // eslint-disable-next-line no-unmodified-loop-condition -- 离开页面时会变
    while (alive && Date.now() < until) {
      try {
        // eslint-disable-next-line no-await-in-loop -- 一次一次地看，不能并着来
        const now = await fetchExtSession(id);
        accept(now);
        misses = 0;
        if (!now.busy) return true;
      } catch (error) {
        misses += 1;
        const e = explainBuildError(error, navigator.onLine);
        if (e.kind !== 'lost' || misses >= 5) return false;
      }
      // eslint-disable-next-line no-await-in-loop
      await sleep(POLL_MS);
    }
    return false;
  }

  function request(op: BuildOp): Promise<ExtSession> {
    const id = session.value?.id ?? 0;
    const rev = session.value?.rev ?? op.rev;
    switch (op.kind) {
      case 'create':
        return createExtSession({ ...op.body, client_token: op.token });
      case 'message':
        return sendExtMessage(id, { ...op.body, rev, client_token: op.token });
      case 'trial':
        return runExtTrial(id, { ...op.body, rev, client_token: op.token });
      case 'confirm':
        return confirmExtTrial(id, { ...op.body, rev });
      default:
        return publishExtSession(id, { rev, client_token: op.token });
    }
  }

  function finish(op: BuildOp) {
    saveOp(slotOf(op), null);
    failed.value = null;
    problem.value = null;
    if (op.kind !== 'confirm') notifyQuotaChanged();
    if (op.kind === 'create' && session.value) options.onCreated?.(session.value);
  }

  async function exec(op: BuildOp): Promise<boolean> {
    if (working.value) return false;
    const talking = op.kind === 'create' || op.kind === 'message';
    if (saidIn(op).some(hasSecret) || splitIn(op, session.value, saidSecret)) {
      if (talking) saidSecret = true;
      saveOp(slotOf(op), null);
      failed.value = withoutWords(op);
      problem.value = secretError(true, op.kind === 'trial');
      return false;
    }
    if (talking) saidSecret = mentionsSecret(saidIn(op).join(' '));
    working.value = op;
    problem.value = null;
    failed.value = null;
    saveOp(slotOf(op), op);
    const before = session.value?.rev ?? 0;
    try {
      accept(await request(op));
      finish(op);
      return true;
    } catch (error) {
      const e = explainBuildError(error, navigator.onLine);
      if (e.session) accept(e.session);
      const id = session.value?.id;
      if ((e.kind === 'lost' || e.kind === 'busy') && id) {
        const idle = await waitIdle(id);
        // 会话往前走了，就是刚才那一步做成了（busy 的是别的窗口那一步，不算）
        if (idle && e.kind === 'lost' && (session.value?.rev ?? 0) > before) {
          finish(op);
          return true;
        }
      }
      // 看过会话，还是没做成；后台还在做的（busy）不能说没发出去
      if (e.unreached && !session.value?.busy && (op.kind === 'message' || (op.kind === 'create' && op.body.text))) e.message = UNSENT_TEXT;
      if (e.kind === 'quota') handleQuotaError(error);
      // 有密钥的那句话不留在浏览器里
      if (e.kind === 'secret' && talking) saidSecret = true;
      if (e.kind === 'secret' || !e.retry) saveOp(slotOf(op), null);
      if (alive) {
        failed.value = e.kind === 'secret' ? withoutWords(op) : op;
        problem.value = e.kind === 'secret' && op.kind === 'trial' ? secretError(false, true) : e;
      }
      return false;
    } finally {
      working.value = null;
    }
  }

  const rev = () => session.value?.rev ?? 0;

  function create(body: Extract<BuildOp, { kind: 'create' }>['body']) {
    return exec({ kind: 'create', token: newToken(), rev: 0, body });
  }
  function say(body: Extract<BuildOp, { kind: 'message' }>['body'], label?: string) {
    return exec({ kind: 'message', token: newToken(), rev: rev(), body, label });
  }
  function tryOut(inputs: Record<string, unknown>) {
    trialInputs.value = inputs;
    return exec({ kind: 'trial', token: newToken(), rev: rev(), body: { inputs } });
  }
  function judge(ok: boolean, wrongKeys?: string[]) {
    const runId = session.value?.trial?.run_id;
    if (!runId) return Promise.resolve(false);
    return exec({ kind: 'confirm', token: newToken(), rev: rev(), body: { run_id: runId, ok, ...(wrongKeys?.length ? { wrong_keys: wrongKeys } : {}) } });
  }
  function publish() {
    return exec({ kind: 'publish', token: newToken(), rev: rev(), body: {} });
  }

  function retry() {
    const op = failed.value;
    if (!op) return Promise.resolve(false);
    // 不知道做成没有的，用同一个编号，后台不会做两遍；明确说没做成的，换新编号重新做
    return exec(problem.value?.kind === 'lost' ? op : { ...op, token: newToken() });
  }
  /** 不试了：把那一步收起来，调用方可以把文字放回输入框 */
  function dropFailed(): BuildOp | null {
    const op = failed.value;
    if (op) saveOp(slotOf(op), null);
    failed.value = null;
    problem.value = null;
    return op;
  }

  /** 上次没做完就刷新 / 关掉了：摆出来等用户再试。会话已经往前走了就是做成了 */
  function restore(id: number | 'new') {
    const op = readOp(id);
    if (!op) return;
    if (id !== newSlot && (session.value?.rev ?? 0) > op.rev) {
      saveOp(id, null);
      return;
    }
    failed.value = op;
    problem.value = { kind: 'lost', retry: true, message: '上次这一步没等到结果' };
  }

  async function open(id: number) {
    loading.value = true;
    loadError.value = null;
    try {
      const s = await fetchExtSession(id);
      session.value = s;
      restore(id);
      if (s.busy) waitIdle(id).then(() => restoreAfterWait(id));
    } catch (error) {
      loadError.value = explainBuildError(error, navigator.onLine);
    } finally {
      loading.value = false;
    }
  }

  function restoreAfterWait(id: number) {
    const op = readOp(id);
    if (op && (session.value?.rev ?? 0) > op.rev) dropFailed();
  }

  /** 从别处回来（比如刚去授权了）：悄悄取一次最新的 */
  async function refresh() {
    const id = session.value?.id;
    if (!id || working.value) return;
    try {
      accept(await fetchExtSession(id));
    } catch {
      // 取不到就先用手上的，下一步操作时会再报
    }
  }

  function reset() {
    session.value = null;
    loadError.value = null;
    failed.value = null;
    problem.value = null;
    trialInputs.value = null;
    restore(newSlot);
  }

  return { session, loading, loadError, working, failed, problem, busy, trialInputs, open, reset, refresh, create, say, tryOut, judge, publish, retry, dropFailed };
}

export type BuildSession = ReturnType<typeof useBuildSession>;

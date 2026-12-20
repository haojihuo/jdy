/* eslint-disable no-await-in-loop -- 一步做完才能做下一步 */
/**
 * AI 鼠标引擎：领步骤、一步一步做、核对、交回执；人一插手就停。
 *
 * 停住的办法：hold() 把原因放进 halt，所有动作每一帧都会看它，看到就抛 Halted 一路退出来；
 * 批和做到第几步都留着，resume() 从那一步重新走（每个动作都能原样再来一遍）。
 */
import {
  type CubeAiEngine,
  type CubeAiEngineEvents,
  type CubeAiEngineSnapshot,
  type CubeAiHold,
  type CubeAiNext,
  type CubeAiSpeed,
  type CubeAiStartOptions,
  emptySnapshot,
} from '../contract';
import { frame, keepFrames, sleep } from './clock';
import { cursorMode } from './cursor';
import { describe, watchHuman } from './guard';
import { type PaceLevel, createHand } from './hand';
import { armTicket, disarmTicket, installNet, markRequests } from './net';
import { packOf } from './registry';
import { tidyLayers, unclaim, watchLayers } from './tidy';
import {
  type ActionPack,
  type CubeBatch,
  type CubeReceipt,
  type CubeStep,
  Halted,
  type StepContext,
  StepError,
  type StepOutcome,
  type WriteResult,
} from './types';

interface Done {
  step: CubeStep;
  undo: unknown;
}

interface Progress {
  forms_total?: number;
  forms_done?: number;
  flows_total?: number;
  flows_done?: number;
  steps_total?: number;
  steps_done?: number;
}

/** 第一张表单完整演示几个字段，之后加速（P1 第 4 节） */
const FULL_FIELDS = 6;
const WRITE_TIMEOUT = 45000;
const KEEP_UNDO = 60;

export interface EngineEnv {
  push: (path: string) => Promise<unknown>;
  labelOf: (fieldId: string) => string;
  selectedLabel: () => string;
}

export function createEngine(env: EngineEnv): CubeAiEngine & { hand: ReturnType<typeof createHand> } {
  const snapshot: CubeAiEngineSnapshot = emptySnapshot();
  const listeners: { [K in keyof CubeAiEngineEvents]: Set<(v: any) => void> } = { change: new Set(), target: new Set() };

  let options: CubeAiStartOptions | null = null;
  let halt: CubeAiHold | null = null;
  let loop: Promise<void> | null = null;
  let generation = 0;
  let batch: CubeBatch | null = null;
  let index = 0;
  let attempts = 0;
  let lastNext: CubeAiNext | null = null;
  let history: Done[] = [];
  let firstUndo: unknown = null;
  let skipBatch = false;
  let fieldsShown = 0;
  let queue: CubeReceipt[] = [];
  let flushing: Promise<unknown> = Promise.resolve();
  let flushTimer = 0;
  let refs: Record<string, string | null> = {};
  let written: Record<string, string> = {};
  let progress: Progress = {};
  let formsSeen = 0;
  let flowsSeen = 0;
  let recent: number[] = [];
  /** 写请求已经发出去了：这时停手也要先等到结果，否则不知道存没存上 */
  let committed = false;
  /** AI 最后一次动完的画布；停着的时候也跟着更新，离开页面回来能原样放回去 */
  let aiCanvas = '';
  let copy: { target: string; text: string } | null = null;
  let copyTimer = 0;
  let awaySteps = 0;
  let warnedForm = '';
  const cleanups = new Set<(e?: Event) => void>();

  // ---------- 状态和事件 ----------

  function set(patch: Partial<CubeAiEngineSnapshot>): void {
    Object.assign(snapshot, patch);
    const { level } = pace();
    Object.assign(snapshot, {
      fast: snapshot.status === 'running' && level !== 'show',
      canUndoStep: history.length > 0 && !committed,
      canUndoForm: Boolean(batch) && index > 0 && !committed,
      etaSeconds: eta(),
    });
    const value = { ...snapshot };
    listeners.change.forEach((fn) => fn(value));
  }

  function eta(): number | null {
    if (snapshot.status !== 'running' || recent.length < 5) return null;
    const left = Math.max(0, snapshot.totalSteps - snapshot.doneSteps);
    const avg = recent.reduce((a, b) => a + b, 0) / recent.length;
    return Math.round((left * avg) / 1000);
  }

  const reduced = () => matchMedia('(prefers-reduced-motion: reduce)').matches;

  function pace(): { level: PaceLevel; factor: number } {
    if (snapshot.skipAll || skipBatch || document.hidden || reduced()) return { level: 'none', factor: 1 };
    const want = batch?.pace ?? (snapshot.index <= 1 ? 'slow' : snapshot.index <= 3 ? 'normal' : 'fast');
    let level: PaceLevel = want === 'slow' ? (fieldsShown > FULL_FIELDS ? 'quick' : 'show') : want === 'normal' ? 'quick' : 'burst';
    if (snapshot.speed === 'slow' && level === 'burst') level = 'quick';
    return { level, factor: snapshot.speed === 'slow' ? 0.6 : snapshot.speed === 'fast' ? 2.5 : 1 };
  }

  // ---------- 停手 ----------

  function checkpoint(): void {
    if (halt && !committed) throw new Halted(halt);
  }

  const RANK = { pause: 1, takeover: 1, away: 2, failed: 2, offline: 3, lost: 4 };

  function hold(next: CubeAiHold, e?: Event): void {
    if (snapshot.status !== 'running' && snapshot.status !== 'held') return;
    if (halt && RANK[next.kind] < RANK[halt.kind]) return;
    const first = !halt;
    halt = next;
    if (first) {
      markRequests(false);
      [...cleanups].forEach((fn) => fn(e));
      cursorMode('rest');
      listeners.target.forEach((fn) => fn(null));
      keepCopy();
      copyTimer = window.setInterval(keepCopy, 1000);
    }
    set({ status: 'held', hold: next, ...(next.kind === 'failed' ? {} : { error: null }) });
    if (first) void flush();
    // 人自己点了、按了键（含按 Esc 暂停）：浮层留给他，他可能正要用，Esc 本身也会关弹窗。其余原因停下都把 AI 开的收掉
    if (!e && next.kind !== 'takeover') tidyAfterLoop();
  }

  const io = {
    checkpoint,
    pace,
    onTarget: (rect: CubeAiEngineEvents['target']) => listeners.target.forEach((fn) => fn(rect)),
    onHalt: (fn: (e?: Event) => void) => {
      cleanups.add(fn);
      return () => {
        cleanups.delete(fn);
      };
    },
  };
  const hand = createHand(io);

  function onHuman(e: Event, kind: 'pause' | 'takeover'): void {
    // 停着的时候人点开的也算人的，收浮层时不碰
    unclaim();
    if (snapshot.status !== 'running') return;
    hold(kind === 'pause' ? { kind, text: '已暂停' } : { kind, text: describe(e.target, env.labelOf, env.selectedLabel()) }, e);
  }

  const onOffline = () => {
    if (snapshot.status === 'running') hold({ kind: 'offline', text: '网络断了，我先停在这里。没保存的内容都还在画布上' });
  };

  /** 切到别的标签页：接着搭，不放动画（标签标题上的进度由界面写）；回来说一声搭了多少 */
  function onVisibility(): void {
    if (document.hidden) {
      awaySteps = 0;
      return;
    }
    if (awaySteps > 0) set({ note: `你不在的时候我接着搭了 ${awaySteps} 步` });
    awaySteps = 0;
  }

  function attach(on: boolean): void {
    watchHuman(on ? onHuman : null);
    const act = on ? 'addEventListener' : 'removeEventListener';
    window[act]('offline', onOffline);
    document[act]('visibilitychange', onVisibility);
    keepFrames(on);
    if (on) watchLayers(true);
    if (on) installNet();
    else {
      markRequests(false);
      disarmTicket();
      cursorMode('hide');
      window.clearInterval(copyTimer);
    }
  }

  // ---------- 回执 ----------

  async function send(list: CubeReceipt[]): Promise<CubeAiNext> {
    const { transport } = options!;
    const res = await transport.report(list);
    const run = (res as { run?: { progress?: Progress } }).run;
    if (run?.progress) progress = run.progress;
    for (const r of res.results ?? []) {
      if (r.result === 'unverified') {
        const v = await transport.verify(r.id);
        if (v.state !== 'done') return { action: 'verify', code: 'TIMEOUT', message: '刚才那一步没核对上，后台没有查到它' };
      }
    }
    // 后台让核对的，上面都核对成了：不用停（例如名字本来就对、跳过了改名）
    return !res.next || res.next.action === 'verify' ? { action: 'continue' } : res.next;
  }

  function flush(): Promise<CubeAiNext> {
    window.clearTimeout(flushTimer);
    flushTimer = 0;
    const work = flushing
      .catch(() => undefined)
      .then(async (): Promise<CubeAiNext> => {
        if (!queue.length || !options) return { action: 'continue' };
        const list = queue.slice(0, 50);
        const next = await send(list);
        queue = queue.slice(list.length);
        // 攒着交的小步，没人等它的结果：后台让停就在这里停
        if (next.action === 'stop' && !halt && !list.some((r) => r.status === 'failed')) {
          hold({ kind: next.code === 'CUBE_LEASE_LOST' ? 'lost' : 'failed', text: next.message || '后台让我先停一下' });
        }
        return next;
      });
    flushing = work;
    // 出错时界面已经叫停了；没交出去的留在队列里，继续以后再交
    work.catch(() => undefined);
    return work;
  }

  function report(r: CubeReceipt, now = false): Promise<CubeAiNext> {
    queue.push(r);
    if (now || queue.length >= 20) return flush();
    flushTimer ||= window.setTimeout(() => void flush(), 2000);
    return Promise.resolve({ action: 'continue' });
  }

  // ---------- 一步 ----------

  function context(b: CubeBatch, step: CubeStep): StepContext {
    const withTicket = async <T>(
      base: number | string | null,
      act: () => Promise<T>,
      match: (method: string, path: string) => boolean = () => true,
      done?: (r: WriteResult) => void,
    ): Promise<T> => {
      checkpoint();
      if (!navigator.onLine) {
        hold({ kind: 'offline', text: '网络断了，这一步还没保存。画布上的内容都在' });
        checkpoint();
      }
      // 后台要先看到前面的步骤都做完，才发这一步的凭证
      await flush();
      checkpoint();
      const t = await options!.transport.ticket(step.id, base).catch((e) => {
        if ((e as { code?: string })?.code === 'CUBE_BASE_STALE') throw new StepError('CONFLICT', '这里刚被别人改过，我先看一眼最新的');
        throw e;
      });
      checkpoint();
      armTicket(t.ticket, match, done);
      try {
        return await act();
      } finally {
        if (!done) disarmTicket();
      }
    };
    return {
      hand,
      systemAppId: options!.systemAppId,
      batch: b,
      refs,
      written,
      brisk: () => ['burst', 'none'].includes(pace().level),
      push: env.push,
      onHalt: io.onHalt,
      withTicket,
      async write(base, match, act) {
        let result: WriteResult | null = null;
        const seen = (method: string, path: string) => {
          if (!match(method, path)) return false;
          committed = true;
          return true;
        };
        try {
          await withTicket(base, act, seen, (r) => {
            result = r;
          });
          // 设计器保存前要先做检查，请求可能晚一点才发出
          for (let i = 0; !committed && i < 90; i += 1) await hand.sleep(16);
          if (!committed) return null;
        } catch (e) {
          if (!committed) throw e;
        } finally {
          disarmTicket();
        }
        const end = performance.now() + WRITE_TIMEOUT;
        while (!result && performance.now() < end) await sleep(16);
        return result ?? { status: 0, body: null };
      },
    };
  }

  function learn(b: CubeBatch, step: CubeStep, out: StepOutcome): CubeReceipt {
    return {
      id: step.id,
      status: out.status,
      ...(out.refs ? { refs: out.refs } : {}),
      ...(out.written ? { written: out.written } : {}),
      ...(out.observed ? { observed: out.observed } : {}),
    };
  }

  /** 写请求没有回音：先问后台成没成，绝不盲目再写一次 */
  async function settleWrite(pack: ActionPack, b: CubeBatch, step: CubeStep, error: StepError): Promise<StepOutcome | null> {
    const v = await options!.transport.verify(step.id);
    if (v.state === 'done') {
      const observed = Object.fromEntries(
        ['column_id', 'definition_id', 'flow_id'].filter((k) => v[k] !== undefined && v[k] !== null).map((k) => [k, v[k]]),
      );
      if (step.action.startsWith('tree.') && observed.column_id) refs[b.target.key] = String(observed.column_id);
      if (step.action === 'form.save') {
        committed = false;
        await pack.leave?.(context(b, step));
      }
      return { status: 'done', observed };
    }
    if (v.state === 'conflict') throw new StepError('CONFLICT', '这张表单刚被别人改过');
    if (v.state === 'unknown') throw new StepError('NETWORK', '网络不稳，还查不到刚才那一步成没成', true);
    throw error;
  }

  /** 页面在后台时界面本身会变慢，做不成先等人回来再试，不算失败 */
  async function waitVisible(): Promise<void> {
    while (document.hidden) {
      checkpoint();
      await sleep(300);
    }
  }

  async function runStep(b: CubeBatch, step: CubeStep): Promise<CubeReceipt> {
    const pack = packOf(step.action);
    if (!pack) throw new StepError('UNSUPPORTED', '这一步我还不会做，没有动');
    await backToForm(pack, b, step);
    const ctx = context(b, step);
    const started = performance.now();
    let hidden = document.hidden;
    markRequests(true);
    let out: StepOutcome;
    try {
      out = await pack.run(ctx, step, b);
    } catch (e) {
      hidden ||= document.hidden;
      if (e instanceof StepError && e.code === 'NETWORK' && step.writes) {
        const settled = await settleWrite(pack, b, step, e);
        if (!settled) throw e;
        out = settled;
      } else if (e instanceof StepError && hidden && !committed && ['TIMEOUT', 'BLOCKED', 'TARGET_NOT_FOUND'].includes(e.code)) {
        await waitVisible();
        out = await pack.run(ctx, step, b);
      } else throw e;
    } finally {
      markRequests(false);
      // 动作库可能整份换掉了这两张表
      refs = ctx.refs;
      written = ctx.written;
      committed = false;
    }
    const receipt = learn(b, step, out);
    receipt.ms = Math.round(performance.now() - started);
    if (out.undo) {
      firstUndo ??= out.undo;
      history.push({ step, undo: out.undo });
      if (history.length > KEEP_UNDO) history.shift();
    }
    if (step.writes) history = [];
    aiCanvas = pack.fingerprint?.() ?? '';
    keepCopy();
    if (out.note) set({ note: out.note });
    return receipt;
  }

  // ---------- 画布副本 ----------

  function keepCopy(): void {
    if (!batch) return;
    const text = packOf(batch.steps[0]?.action ?? '')?.fingerprint?.() ?? '';
    if (text && batch.kind === 'form') copy = { target: batch.target.key, text };
  }

  /** 正在搭的表单不在眼前了（换过页面、刚查明已经建好）：先打开它，把没保存的原样放回去 */
  async function backToForm(pack: ActionPack, b: CubeBatch, step: CubeStep): Promise<void> {
    if (b.kind !== 'form' || step.action.startsWith('tree.') || pack.fingerprint?.()) return;
    const id = Number(refs[b.target.key] ?? b.target.column_id ?? 0);
    if (!id) return;
    const saved = copy?.target === b.target.key ? copy.text : '';
    markRequests(true);
    try {
      await pack.run(context(b, step), { id: step.id, seq: 0, action: 'tree.openForm', params: { column_id: id } }, b);
      if (saved) await pack.putBack?.(saved);
    } finally {
      markRequests(false);
    }
  }

  /** 别人先存了：画布已经过时，丢掉它、打开最新一版。AI 没存上的内容由后台按最新一版重新排 */
  async function openLatest(pack: ActionPack, b: CubeBatch, step: CubeStep): Promise<void> {
    copy = null;
    history = [];
    firstUndo = null;
    for (const k of Object.keys(refs)) if (k.startsWith(`${b.target.key}.`)) delete refs[k];
    await pack.leave?.(context(b, step));
    await backToForm(pack, b, step);
    aiCanvas = pack.fingerprint?.() ?? '';
  }

  // ---------- 一批 ----------

  function take(b: CubeBatch, from: 'next' | 'replan'): void {
    const fresh = from === 'next' || b.target.key !== batch?.target.key;
    batch = b;
    index = 0;
    attempts = 0;
    lastNext = null;
    if (fresh) {
      history = [];
      firstUndo = null;
      skipBatch = false;
      fieldsShown = 0;
      copy = null;
      aiCanvas = '';
      if (b.kind === 'form') formsSeen += 1;
      if (b.kind === 'approval') flowsSeen += 1;
    }
    // 还没做的「拖入」说明画布上没有它，之前登记的编号作废
    const pending = new Set(b.steps.filter((s) => s.action === 'field.add' && !isOver(s)).map((s) => s.params.field));
    for (const [code, f] of Object.entries(b.fields ?? {})) {
      const k = `${b.target.key}.${code}`;
      if (f.id && !pending.has(code)) refs[k] = f.id;
      else if (f.id && from === 'next') delete refs[k];
    }
    for (const [code, v] of Object.entries(b.refs ?? {})) {
      if (b.fields?.[code]) continue;
      if (typeof v === 'string' || typeof v === 'number') refs[code] = String(v);
    }
    for (const [k, v] of Object.entries(b.written ?? {})) if (typeof v === 'string') written[k] = v;
    if (b.target.column_id) refs[b.target.key] = String(b.target.column_id);
    const flow = b.kind === 'approval';
    const done = flow ? progress.flows_done : progress.forms_done;
    const total = flow ? progress.flows_total : progress.forms_total;
    const nth = Math.max(flow ? flowsSeen : formsSeen, (done ?? 0) + 1);
    set({
      kind: flow ? 'flow' : 'form',
      name: b.target.name || b.title,
      ...(b.kind === 'structure' ? {} : { index: nth }),
      total: Math.max(total ?? 0, b.kind === 'structure' ? 0 : nth),
      ...counts(),
      note: b.recovered ? '接着上次没搭完的地方' : snapshot.note,
    });
  }

  const isOver = (s: CubeStep) => Boolean(s.status) && !['pending', 'issued', 'failed'].includes(s.status!);

  let doneCount = 0;

  function counts() {
    const left = batch ? batch.steps.filter((s) => !isOver(s)).length : 0;
    const done = Math.max(doneCount, progress.steps_done ?? 0);
    return { doneSteps: done, totalSteps: Math.max(progress.steps_total ?? 0, done + left) };
  }

  let adopted = '';

  /**
   * 这一张开头要「打开」的表单其实已经开着，画布上还有没保存的东西（停止后再搭一次、换人接着搭）：
   * 计划不知道它们，照做会重复拖字段。先把画布现状交给后台，按「已经有的不再加」重排一次。
   */
  async function adoptOpenCanvas(b: CubeBatch): Promise<void> {
    const first = b.steps[0];
    if (b.kind !== 'form' || index !== 0 || adopted === b.id || first?.action !== 'tree.openForm' || isOver(first)) return;
    adopted = b.id;
    const pack = packOf(first.action);
    const now = pack?.current?.() as { fields?: unknown[] } | undefined;
    if (!pack?.fingerprint?.() || !now?.fields?.length || pack.column?.() !== Number(first.params.column_id)) return;
    const got = await options!.transport.replan({ batchId: b.id, reason: 'takeover', current: now });
    checkpoint();
    if (got.batch) take(got.batch as CubeBatch, 'replan');
    aiCanvas = pack.fingerprint?.() ?? '';
    if (got.changes[0]) set({ note: got.changes[0] });
  }

  async function runBatch(): Promise<void> {
    if (batch) await adoptOpenCanvas(batch);
    while (batch && index < batch.steps.length) {
      checkpoint();
      const step = batch.steps[index]!;
      if (isOver(step)) {
        index += 1;
      } else {
        if (step.action === 'field.add') fieldsShown += 1;
        const rule = step.rule ? `${step.rule.label}${step.rule.check === 'noted' ? '（AI 参考了）' : ''}` : '';
        cursorMode(pace().level === 'none' ? 'hide' : 'show');
        set({ caption: step.say || '', rule, ...counts() });
        let receipt: CubeReceipt | null = null;
        try {
          receipt = await runStep(batch, step);
        } catch (e) {
          if (!(e instanceof StepError)) throw e;
          await failed(batch, step, e);
        }
        if (receipt) {
          step.status = receipt.status;
          index += 1;
          attempts = 0;
          doneCount += 1;
          if (document.hidden) awaySteps += 1;
          recent = [...recent.slice(-19), receipt.ms ?? 0];
          set(counts());
          const next = await report(receipt, Boolean(step.writes));
          if (next.action !== 'continue') await obey(next, batch, step, new StepError(next.code || 'TIMEOUT', next.message || '后台让我先停一下'));
        }
        await frame();
      }
    }
  }

  /** 这一步没做成：先告诉后台，再按它说的办 */
  async function failed(b: CubeBatch, step: CubeStep, e: StepError): Promise<void> {
    if (e.code === 'CUBE_LEASE_LOST') {
      hold({ kind: 'lost', text: e.message });
      throw new Halted(halt!);
    }
    checkpoint();
    if (e.code === 'NETWORK' && !navigator.onLine) {
      onOffline();
      checkpoint();
    }
    attempts += 1;
    // 网关自己的错误码后台回执不收，归到「没有权限」
    const code = e.code.startsWith('CUBE_') ? 'FORBIDDEN' : e.code;
    const next = await report({ id: step.id, status: 'failed', error: { code, message: e.message } }, true);
    await obey(next, b, step, e);
  }

  async function obey(next: CubeAiNext, b: CubeBatch, step: CubeStep, e: StepError): Promise<void> {
    lastNext = next;
    if (next.action === 'retry' && attempts <= 2) {
      await hand.sleep(next.wait_ms ?? 1000);
      return;
    }
    if (next.action === 'replan') {
      const conflict = e.code === 'CONFLICT';
      const pack = packOf(step.action);
      if (conflict && b.kind === 'form') await openLatest(pack!, b, step);
      const got = await options!.transport.replan({ batchId: b.id, reason: conflict ? 'conflict' : 'failed', current: pack?.current?.() });
      if (got.batch) {
        checkpoint();
        take(got.batch as CubeBatch, 'replan');
        set({ note: got.changes[0] ?? '' });
        return;
      }
    }
    const { message } = e;
    const retryable = e.retryable || ['NETWORK', 'TIMEOUT'].includes(e.code);
    set({ error: { stepId: step.id, code: e.code, message, retryable } });
    hold({ kind: 'failed', text: message });
    checkpoint();
  }

  // ---------- 主循环 ----------

  async function drive(mine: number): Promise<void> {
    try {
      for (;;) {
        if (!batch) {
          set({ caption: snapshot.caption || '正在准备', ...counts() });
          const got = (await options!.transport.next()) as CubeBatch | null;
          if (mine !== generation) return;
          checkpoint();
          if (!got) {
            await flush();
            finish('finished');
            return;
          }
          take(got, 'next');
        }
        await runBatch();
        await flush();
        batch = null;
        skipBatch = false;
      }
    } catch (e) {
      if (mine !== generation || e instanceof Halted) return;
      if (halt) return;
      // 走到这里是没想到的错误，或界面那一层的错误但没有叫停
      const known = e instanceof StepError || (e as Error)?.name === 'CubeAiTransportError';
      const message = known ? (e as Error).message : '出了点意外，我先停在这里';
      const stepId = batch?.steps[index]?.id ?? '';
      set({ error: { stepId, code: (e as StepError).code ?? 'TIMEOUT', message, retryable: true } });
      hold({ kind: 'failed', text: message });
      if (!known) console.error('[cube-ai]', e);
    }
  }

  function go(): void {
    const previous = loop ?? Promise.resolve();
    const mine = generation;
    loop = previous.then(() => (mine === generation && !halt ? drive(mine) : undefined));
  }

  /** 等手上那一下收完，再收 AI 开的浮层。又动起来了就不收 */
  function tidyAfterLoop(): void {
    const mine = generation;
    const still = () => snapshot.status !== 'running' && (mine === generation || snapshot.status === 'stopped');
    void Promise.resolve(loop)
      .catch(() => undefined)
      .then(() => tidyLayers(still))
      .finally(() => {
        if (snapshot.status !== 'running' && snapshot.status !== 'held') watchLayers(false);
      });
  }

  function finish(status: 'finished' | 'stopped'): void {
    generation += 1;
    halt = status === 'stopped' ? { kind: 'pause', text: '已停止' } : null;
    [...cleanups].forEach((fn) => fn());
    attach(false);
    batch = null;
    history = [];
    copy = null;
    set({ status, hold: null, error: null, caption: '', rule: '', canUndoStep: false, canUndoForm: false });
    if (status === 'stopped') tidyAfterLoop();
    else watchLayers(false);
  }

  /** 重新动起来。check：先看人改了什么 */
  async function wake(check: boolean): Promise<void> {
    if (snapshot.status !== 'held' || !options) return;
    const mine = generation;
    await loop;
    // 停着时交出去的回执会回「已暂停」，等它回完再动，免得又把自己叫停
    await flushing.catch(() => undefined);
    if (mine !== generation || snapshot.status !== 'held') return;
    window.clearInterval(copyTimer);
    halt = null;
    attempts = 0;
    set({ status: 'running', hold: null, error: null, note: '' });
    cursorMode('show');
    loop = (async () => {
      try {
        const b = batch;
        const pack = b ? packOf(b.steps[0]?.action ?? '') : undefined;
        if (b && pack) {
          const open = pack.fingerprint?.() ?? '';
          if (!open && b.kind !== 'form') {
            // 审批流没存过就离开，画布已经没了：从打开那一步重来，做过的会自己跳过
            b.steps.forEach((s) => {
              // 撤销过的不再重做
              if (!s.writes && s.status !== 'undone') s.status = 'pending';
            });
            index = 0;
            history = [];
          }
          const step = b.steps[Math.min(index, b.steps.length - 1)]!;
          if (!open && index > 0 && b.kind === 'form') await backToForm(pack, b, step);
          const now = pack.fingerprint?.() ?? '';
          if (check && aiCanvas && now && now !== aiCanvas) {
            const got = await options!.transport.replan({ batchId: b.id, reason: 'takeover', current: pack.current?.() });
            checkpoint();
            if (got.batch) take(got.batch as CubeBatch, 'replan');
            set({ note: got.changes[0] ?? '你改过的地方我不会动' });
          }
        }
      } catch (e) {
        if (!(e instanceof Halted) && !halt) hold({ kind: 'failed', text: (e as Error).message });
        return;
      }
      await drive(mine);
    })();
  }

  /** 停下来，并等手上这一下收完 */
  async function standStill(): Promise<boolean> {
    if (snapshot.status === 'running') hold({ kind: 'pause', text: '已暂停' });
    await loop;
    return snapshot.status === 'held';
  }

  const engine: CubeAiEngine & { hand: typeof hand } = {
    hand,
    snapshot,
    on(event, fn) {
      listeners[event].add(fn);
      return () => {
        listeners[event].delete(fn);
      };
    },
    start(next) {
      if (snapshot.status === 'running' || snapshot.status === 'held') return;
      generation += 1;
      options = next;
      halt = null;
      batch = null;
      queue = [];
      refs = {};
      written = {};
      progress = next.progress ?? {};
      formsSeen = progress.forms_done ?? 0;
      flowsSeen = progress.flows_done ?? 0;
      doneCount = progress.steps_done ?? 0;
      recent = [];
      const { speed, skipAll } = snapshot;
      Object.assign(snapshot, emptySnapshot(), { speed: next.speed ?? speed, skipAll });
      attach(true);
      set({ status: 'running', caption: '正在准备', total: progress.forms_total ?? 0, ...counts() });
      go();
    },
    pause: () => {
      if (snapshot.status === 'running') hold({ kind: 'pause', text: '已暂停' });
    },
    hold: (h) => hold(h),
    resume: () => void wake(true),
    retry: () => {
      if (snapshot.hold?.kind === 'failed') void wake(true);
    },
    skipFailed: () => {
      if (snapshot.status !== 'held' || snapshot.hold?.kind !== 'failed' || !batch) return;
      const b = batch;
      const step = b.steps[Math.min(index, b.steps.length - 1)]!;
      void (async () => {
        await loop;
        // 后台还没把这张放进待处理的话，告诉它是人要先放着
        if (lastNext?.action !== 'next_batch') {
          await report({ id: step.id, status: 'failed', error: { code: 'SKIPPED_BY_USER', message: '先放着，搭下一张' } }, true).catch(() => undefined);
        }
        if (snapshot.status !== 'held' || batch !== b) return;
        halt = null;
        window.clearInterval(copyTimer);
        set({ status: 'running', hold: null, error: null, note: `「${b.target.name}」先放着了，回头可以单独再搭` });
        loop = (async () => {
          try {
            await packOf(step.action)?.leave?.(context(b, step));
            batch = null;
          } catch (e) {
            if (!(e instanceof Halted) && !halt) hold({ kind: 'failed', text: (e as Error).message });
            return;
          }
          await drive(generation);
        })();
      })();
    },
    stop: () => {
      if (snapshot.status !== 'running' && snapshot.status !== 'held') return;
      void flush();
      finish('stopped');
    },
    setSpeed: (speed: CubeAiSpeed) => set({ speed }),
    skipForm: () => {
      if (!batch) return;
      skipBatch = true;
      set({});
    },
    setSkipAll: (on) => set({ skipAll: on }),

    async undoStep() {
      if (!(await standStill()) || !batch) return;
      const last = history.at(-1);
      if (!last) return;
      const ctx = context(batch, last.step);
      const pack = packOf(last.step.action);
      const res = await pack?.undo?.(ctx, last.undo, last.undo);
      refs = ctx.refs;
      written = ctx.written;
      if (!res?.ok) {
        set({ note: res?.reason ?? '这一步不能撤销' });
        return;
      }
      history.pop();
      last.step.status = 'undone';
      aiCanvas = pack?.fingerprint?.() ?? '';
      keepCopy();
      set({ note: `撤销了：${last.step.say || '上一步'}` });
      await report({ id: last.step.id, status: 'undone' }).catch(() => undefined);
    },

    async undoForm() {
      if (!(await standStill()) || !batch) return;
      const b = batch;
      const pack = packOf(b.steps[0]?.action ?? '');
      const now = pack?.fingerprint?.() ?? '';
      if (now && aiCanvas && now !== aiCanvas && warnedForm !== b.id) {
        warnedForm = b.id;
        set({ note: '这张上也有你改过的内容，会一起撤掉。确定的话再点一次' });
        return;
      }
      warnedForm = '';
      const got = await options!.transport.retract(b.id).catch(() => null);
      if (!got || batch !== b) return;
      if (now && firstUndo) {
        const ctx = context(b, b.steps[0]!);
        await pack?.undo?.(ctx, firstUndo, pack.seal ? pack.seal(now) : (history.at(-1)?.undo ?? firstUndo));
        refs = ctx.refs;
        written = ctx.written;
      }
      batch = null;
      history = [];
      copy = null;
      set({
        note: got.cleanup === 'user_delete' ? `「${b.target.name}」里我搭的都撤了。表单本身已经建好，不要的话请你在左边点删除` : `「${b.target.name}」撤回了，不会再搭它`,
        caption: '',
      });
    },
  };
  return engine;
}

// 自测用假引擎：按 contract.ts 的接口走步骤，不动真画布。只在 /srv/jdy-work/D4 里放到 jdy2/cube-ai/engine/index.ts，绝不进 overlay
import { type CubeAiEngine, type CubeAiEngineSnapshot, type CubeAiHold, type CubeAiStartOptions, CubeAiTransportError, emptySnapshot } from '../contract';

const ctl = ((window as any).__d4 ??= { pace: 260, rects: [], failAt: '', log: [] });
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

function make(): CubeAiEngine {
  const s: CubeAiEngineSnapshot = emptySnapshot();
  const on: Record<string, Set<(v: any) => void>> = { change: new Set(), target: new Set() };
  let opt: CubeAiStartOptions | null = null;
  let gen = 0;
  let wake: (() => void) | null = null;
  let batch: any = null;
  let at = 0;
  let quick = false;
  const emit = () => on.change.forEach((f) => f({ ...s }));
  const target = (r: any) => on.target.forEach((f) => f(r));
  const set = (p: Partial<CubeAiEngineSnapshot>) => { Object.assign(s, p); emit(); };
  const go = () => { set({ status: 'running', hold: null, error: null, note: '' }); wake?.(); wake = null; };
  const held = async () => { while (s.status === 'held') await new Promise<void>((r) => { wake = r; }); };

  async function loop(my: number) {
    const t = opt!.transport;
    const ok = () => my === gen && s.status !== 'stopped';
    const total = { form: 3, flow: 1 };
    const seen = { form: 0, flow: 0 };
    while (ok()) {
      try {
        if (!batch) {
          batch = await t.next(); at = 0; quick = false;
          if (!ok()) return;
          if (!batch) { target(null); set({ status: 'finished' }); return; }
          const kind = batch.kind === 'approval' ? 'flow' : 'form';
          if (batch.kind !== 'structure') seen[kind] += 1;
          set({ kind, name: batch.target.name, index: Math.max(1, seen[kind]), total: total[kind], totalSteps: 76, canUndoForm: false });
        }
        while (at < batch.steps.length) {
          await held(); if (!ok()) return;
          const step = batch.steps[at];
          const { slow, normal, fast } = { slow: 1.8, normal: 1, fast: 0.4 };
          const k = { slow, normal, fast }[s.speed];
          set({ caption: step.say, rule: step.rule?.label ?? '', fast: quick, etaSeconds: Math.round((76 - s.doneSteps) * 1.1 * k) });
          const r = ctl.rects.length ? ctl.rects[s.doneSteps % ctl.rects.length] : null;
          target(r);
          await sleep(quick || s.skipAll ? 30 : ctl.pace * k);
          await held(); if (!ok()) return;
          if (ctl.failAt === step.id) {
            ctl.failAt = '';
            set({ status: 'held', error: { stepId: step.id, code: 'TARGET_NOT_FOUND', message: '没找到「必填」开关，可能被弹窗挡住了。这张还没保存', retryable: true }, hold: { kind: 'failed', text: '这一步没做成' } });
            continue;
          }
          if (step.writes) await t.ticket(step.id);
          await t.report([{ id: step.id, status: 'done', ms: 100 }]);
          ctl.log.push(step.id);
          at += 1;
          set({ doneSteps: s.doneSteps + 1, canUndoStep: !step.writes, canUndoForm: true });
        }
        batch = null;
      } catch (e) {
        if (!ok()) return;
        if (!(e instanceof CubeAiTransportError)) throw e;
        if (s.status !== 'held') set({ status: 'held', hold: { kind: 'failed', text: e.message } });
        await held();
      }
    }
  }

  window.addEventListener('pointerdown', (e) => {
    if (!e.isTrusted || s.status !== 'running' || (e.target as HTMLElement).closest('[data-cube-ai-ui]')) return;
    target(null);
    set({ status: 'held', hold: { kind: 'takeover', text: '你在操作，我先停手' } });
  }, true);

  return {
    get snapshot() { return { ...s }; },
    on: (type: any, fn: any) => { on[type].add(fn); return () => on[type].delete(fn); },
    start: (o) => { opt = o; gen += 1; batch = null; Object.assign(s, emptySnapshot(), { speed: o.speed }); go(); void loop(gen); },
    pause: () => { if (s.status === 'running') { target(null); set({ status: 'held', hold: { kind: 'pause', text: '已暂停' } }); } },
    hold: (h: CubeAiHold) => { if (s.status === 'running' || s.status === 'held') { target(null); set({ status: 'held', hold: h }); } },
    resume: go,
    retry: go,
    skipFailed: () => { const n = batch ? batch.steps.length - at : 0; at = 999; set({ doneSteps: s.doneSteps + n }); go(); },
    stop: () => { gen += 1; target(null); set({ status: 'stopped' }); wake?.(); },
    setSpeed: (speed: any) => set({ speed }),
    skipForm: () => { quick = true; set({ fast: true }); },
    setSkipAll: (skipAll: boolean) => set({ skipAll }),
    undoStep: async () => { set({ status: 'held', hold: s.hold ?? { kind: 'pause', text: '已暂停' }, canUndoStep: false, note: '已撤销上一步。点「让 AI 继续」，我从这里接着搭' }); },
    undoForm: async () => { set({ status: 'held', hold: { kind: 'pause', text: '已撤回这一张' }, canUndoForm: false, canUndoStep: false, note: `「${s.name}」已经撤回，不会再搭。你动过的地方我没碰` }); },
  } as CubeAiEngine;
}

let one: CubeAiEngine | null = null;
export const getCubeAiEngine = () => (one ??= make());
export const selfCheck = () => true;

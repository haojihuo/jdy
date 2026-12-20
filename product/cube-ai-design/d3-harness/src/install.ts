/* eslint-disable */
// D3 自测钩子：真引擎 + 假的「领步骤 / 凭证 / 回执」。只在隔离目录的测试构建里引入，不进产品
import { getCubeAiEngine, selfCheck } from '@/jdy2/cube-ai/engine';
import { CubeAiTransportError } from '@/jdy2/cube-ai/contract';
import { useDesignerState } from '@/views/form-designer/composables/use-designer-state';
import { cursorMode, place } from '@/jdy2/cube-ai/engine/cursor';
import { openMine } from '@/jdy2/cube-ai/engine/tidy';
import { flat } from '@/jdy2/cube-ai/engine/form-pack';
import { router } from '@/router';
import { FIELD_TYPE_LABEL_MAP } from '@/views/form-designer/types/schema';

// 开发模式下页面和假后端不同端口
const API = 'http://127.0.0.1:19533';
const post = (p: string, b: unknown) => fetch(API + p, { method: 'POST', body: JSON.stringify(b) }).then((r) => r.json());
const ds = useDesignerState();
const engine = getCubeAiEngine();
const log: any = { receipts: [], tickets: [], replans: [], changes: [], retracts: [], verifies: [], targets: 0, haltAt: 0, lastMove: 0 };
let known: Record<string, any> = {};
let next: any = null;

const resolve = (v: any): any => {
  if (Array.isArray(v)) return v.map(resolve);
  if (v && typeof v === 'object') {
    if (v.$ref) {
      const k = String(v.$ref).replace(/^(column|field):/, '');
      return String(v.$ref).startsWith('column:') ? Number(known[k]) : known[k];
    }
    return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, resolve(x)]));
  }
  return v;
};

function start(plan: any[], opt: any = {}) {
  const queue = JSON.parse(JSON.stringify(plan));
  Object.assign(log, { receipts: [], tickets: [], replans: [], changes: [], retracts: [], verifies: [], targets: 0 });
  known = { ...(opt.known ?? {}) };
  let current: any = null;
  const stepOf = (id: string) => plan.flatMap((b) => b.steps).find((s: any) => s.id === id);
  const forms = plan.filter((b) => b.kind === 'form').length;
  const flows = plan.filter((b) => b.kind === 'approval').length;
  engine.start({
    runId: 'r1', systemAppId: 101, systemName: '设备报修', speed: opt.speed ?? 'normal',
    progress: { forms_total: forms, flows_total: flows, steps_total: plan.reduce((n, b) => n + b.steps.length, 0), forms_done: 0, flows_done: 0, steps_done: 0 },
    transport: {
      next: async () => {
        current = queue.shift() ?? null;
        if (!current) return null;
        current = resolve(current);
        if (opt.pace) current.pace = opt.pace;
        return current;
      },
      ticket: async (stepId: string, base: any) => {
        if (!navigator.onLine) throw new CubeAiTransportError('OFFLINE', '断网');
        log.tickets.push({ stepId, base: base ?? null, at: performance.now() });
        return post('/__d3/ticket', { step: stepId, action: stepOf(stepId)?.action, base });
      },
      report: async (list: any[]) => {
        log.receipts.push(...JSON.parse(JSON.stringify(list)));
        for (const r of list) {
          for (const [k, v] of Object.entries(r.refs ?? {})) {
            const field = current?.fields?.[k];
            known[field ? `${current.target.key}.${k}` : k] = v;
            if (r.observed?.column_id && k === current?.target.key) known[k] = r.observed.column_id;
          }
          if (r.observed?.column_id && current) known[current.target.key] ??= r.observed.column_id;
        }
        const bad = list.find((r) => r.status === 'failed');
        const n = bad ? (next?.(bad) ?? { action: 'stop' }) : { action: 'continue' };
        return { results: list.map((r) => ({ id: r.id, result: 'accepted' })), next: n } as any;
      },
      verify: async (stepId: string) => {
        const v = await post('/__d3/verify', { step: stepId });
        log.verifies.push({ stepId, ...v });
        return v;
      },
      replan: async (input: any) => {
        log.replans.push(JSON.parse(JSON.stringify(input)));
        const batch = opt.replan ? opt.replan(input, current) : null;
        return { batch, changes: opt.changes ?? [] };
      },
      retract: async (id: any) => {
        log.retracts.push(id);
        return { cleanup: known[current?.target.key] ? 'user_delete' : 'canvas' };
      },
    },
  } as any);
}

engine.on('change', (s) => log.changes.push({ at: performance.now(), status: s.status, hold: s.hold, error: s.error, note: s.note, caption: s.caption, index: s.index, total: s.total, done: s.doneSteps }));
engine.on('target', () => (log.targets += 1));

/** 画布去掉随机编号，用来比较两次搭出来的是不是一样 */
function shape() {
  const all = flat();
  const name = new Map(all.map((f) => [f.id, f.label]));
  return JSON.stringify(ds.state.fields, (k, v) => (k === 'id' || k === 'code' || k === 'parentId' ? undefined : typeof v === 'string' && name.has(v) ? `@${name.get(v)}` : v));
}
Object.assign(window, {
  __d3: { engine, types: Object.keys(FIELD_TYPE_LABEL_MAP), selfCheck, ds, flat, log, start, shape, push: (p: string) => router.push(p), raw: () => JSON.stringify(ds.state.fields),
    onFail: (fn: any) => (next = fn), known: () => known },
});
Object.assign((window as any).__d3, { cursorMode, place, openMine });

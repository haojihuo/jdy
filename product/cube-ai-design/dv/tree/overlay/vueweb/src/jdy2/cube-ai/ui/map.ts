import type { CubeAiSpeed } from '../contract';
import type { CubeChecklist, CubeRun, CubeSummary, CubeSystemView } from './api';
import { you } from './words';
import type { Block, BuildPlan, FinishReport, Holder, RunBrief } from './types';

/** 接口字段 → 界面用的形状。全是纯函数 */

export function toBlock(view: CubeSystemView): Block | null {
  if (view.eligible || !view.block) return view.eligible ? null : { kind: 'unavailable', message: '这个系统暂时不能让 AI 搭。' };
  const { code } = view.block;
  const message = you(view.block.message);
  if (code === 'CUBE_SYSTEM_PUBLISHED') return { kind: 'published', message };
  if (code === 'CUBE_SYSTEM_STUDIO_MANAGED') return { kind: 'studio', message };
  if (code === 'CUBE_TOO_MANY_FORMS') return { kind: 'many', message };
  if (code === 'CUBE_FORBIDDEN' || code === 'CUBE_DELEGATE_FORBIDDEN') return { kind: 'forbidden', message };
  return { kind: 'unavailable', message };
}

export function toHolder(view: CubeSystemView): Holder | null {
  const lease = view.lease;
  if (!lease || lease.expires_in <= 0) return null;
  return { name: lease.holder_name || '有人', mine: lease.is_me, canTake: lease.is_me || lease.can_takeover === true };
}

export function toRun(run: CubeRun | null): RunBrief | null {
  if (!run) return null;
  const status = run.status === 'done' ? 'finished' : run.status === 'stopped' ? 'stopped' : run.status === 'paused' ? 'paused' : 'building';
  const { forms_done: done = 0, forms_total: total = 0 } = run.progress ?? {};
  return {
    id: String(run.id),
    status,
    currentName: run.current_name ?? run.checklist?.forms?.[done]?.name ?? '',
    doneForms: done,
    totalForms: totalOf(toPlanned(run.checklist), 'form', total),
    why: run.pause_reason === 'failed' ? you(run.pause_text ?? '') : '',
  };
}

/** 开工时清单上的合计。后台一次只排后面几张，光看它给的合计，数字会越搭越大 */
export interface Planned {
  forms: number;
  flows: number;
  /** 每种速度从头搭完要几秒 */
  seconds: Partial<Record<CubeAiSpeed, number>>;
}

/** max：点数不够时只先搭前几张 */
export function toPlanned(list: CubeChecklist | null | undefined, max: number | null = list?.max_forms ?? null): Planned | null {
  // 可能只剩审批流：上次先搭了前几张表单，这次补它们的审批流
  if (!list || !(list.forms.length || list.flows?.length)) return null;
  const forms = max ? list.forms.slice(0, max) : list.forms;
  const dropped = new Set(list.forms.slice(forms.length).map((f) => f.key));
  const part = list.forms.length ? forms.length / list.forms.length : 1;
  return {
    forms: forms.length,
    flows: (list.flows ?? []).filter((f) => !dropped.has(f.form)).length,
    seconds: Object.fromEntries(Object.entries(list.seconds ?? {}).map(([k, v]) => [k, Math.round(v * part)])),
  };
}

/** 总共几张：取清单和后台里大的那个 */
export function totalOf(planned: Planned | null, kind: 'form' | 'flow', known: number): number {
  return Math.max(known, (kind === 'flow' ? planned?.flows : planned?.forms) ?? 0);
}

/** 做到百分之几。后台每次只排后面几张，光按步数算会先冲到头再退回来 */
export function percentOf(planned: Planned | null, at: { kind: 'form' | 'flow'; index: number; done: number; steps: number }): number {
  const bySteps = at.steps ? at.done / at.steps : 0;
  const units = (planned?.forms ?? 0) + (planned?.flows ?? 0);
  const byUnits = units ? ((at.kind === 'flow' ? (planned?.forms ?? 0) : 0) + at.index) / units : 1;
  return Math.round(Math.min(bySteps, byUnits, 1) * 100);
}

/** 还要几秒：后台还没排到的，按清单上的时间摊 */
export function etaOf(planned: Planned | null, speed: CubeAiSpeed, at: { kind: 'form' | 'flow'; index: number; total: number; eta: number | null }): number | null {
  const all = planned?.seconds[speed];
  const units = (planned?.forms ?? 0) + (planned?.flows ?? 0);
  if (!planned || !all || !units) return at.eta;
  // 后台给的合计已经够数，说明都排完了，引擎算得更准
  if (at.eta !== null && at.total >= (at.kind === 'flow' ? planned.flows : planned.forms) && (at.kind === 'flow' || !planned.flows)) return at.eta;
  const before = at.kind === 'flow' ? planned.forms + at.index - 1 : at.index - 1;
  const rest = (all * Math.max(0, units - Math.max(0, before))) / units;
  return Math.max(at.eta ?? 0, Math.round(rest));
}

export function toPlan(list: CubeChecklist, speed: CubeAiSpeed, limit: number): BuildPlan {
  const { points, forms, flows } = list;
  return {
    items: [
      ...forms.map((f) => ({
        key: f.key,
        name: f.name,
        kind: f.node_type,
        detail: f.fields ? `${f.fields} 个字段` : f.node_type === 'flow_form' ? '流程表单' : '普通表单',
      })),
      ...flows.map((f) => ({
        key: `flow:${f.form}`,
        name: /审批/.test(f.name) ? f.name : `${f.name}的审批流`,
        kind: 'flow' as const,
        detail: f.note || (f.nodes ? `${f.nodes} 个节点` : '审批流'),
      })),
    ],
    forms: forms.length,
    flows: flows.length,
    notes: (list.notes ?? []).map(you),
    seconds: list.seconds?.[speed] ?? list.seconds?.normal ?? null,
    pointsMin: points.min,
    pointsMax: points.max,
    remaining: points.balance,
    enough: points.enough,
    affordable: Math.min(Math.max(0, points.affordable_forms ?? 0), forms.length),
    tooMany: forms.length > limit,
    limit,
  };
}

/** 没做的里面，哪些值得提：撤回的、人删掉的是人自己的意思，不算没搭成 */
const worthSaying = (status: string, reason = '') => ['parked', 'blocked', 'pending', 'claimed'].includes(status) || (status === 'void' && reason.startsWith('已停止'));

/** planned：开工前清单上的小字（几个字段），按名字对 */
export function toReport(sum: CubeSummary, planned: Record<string, string> = {}, kept: string[] = []): FinishReport {
  const names = new Map(sum.built.filter((b) => b.kind === 'form').map((b) => [b.column_id, b.name]));
  const todo = (kind: string, column: number | null) => sum.checks.some((c) => c.go === kind && c.column_id === column);
  // 人自己撤回的那张，靠它的审批流自然也不搭，不说成「没搭成」
  const pulled = sum.todo.filter((t) => t.status === 'retracted').map((t) => t.name);
  return {
    points: sum.points?.used ?? null,
    items: sum.built
      .filter((b) => b.kind !== 'structure')
      .map((b) => {
        const flow = b.kind === 'approval';
        const waiting = flow && todo('approval', b.column_id);
        return {
          key: b.batch_id,
          name: flow && !/审批/.test(b.name) ? `${b.name}的审批流` : b.name.replace(' · ', '的'),
          kind: flow ? ('flow' as const) : ('form' as const),
          columnId: b.column_id,
          detail: flow ? (waiting ? '等你启用' : '已启用') : planned[b.name] || '已保存',
          state: waiting ? ('todo' as const) : ('ok' as const),
        };
      }),
    checks: sum.checks.map((c, i) => ({
      key: `${c.go}${c.column_id ?? i}`,
      ok: false,
      text: you(c.text),
      action: c.go === 'approval' ? 'flow' : c.go === 'publish' || c.go === 'members' ? c.go : c.column_id ? 'form' : null,
      columnId: c.column_id,
      name: names.get(c.column_id) ?? '',
    })),
    issues: sum.todo
      .filter((t) => t.kind !== 'structure' && worthSaying(t.status, t.reason) && !(t.status === 'blocked' && pulled.some((name) => (t.reason ?? '').includes(`「${name}」`))))
      .map((t) => ({ id: t.batch_id, name: t.name, reason: you(t.reason || '没有做成') })),
    kept,
    notes: (sum.notes ?? []).map(you),
  };
}

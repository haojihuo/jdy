import type { BizFlow, FlowEdge, FlowLane, FlowSide, FlowStep, StepKind } from '../flow-types';
import { GROUP_NAMES } from '../flow-types';
import { labelWidth } from './flow-layout';

export const KIND_NAMES: Record<StepKind, string> = {
  start: '开始',
  action: '操作',
  decision: '判断',
  auto: '自动',
  end: '结束',
};

/** 卡片、筛选等小地方用的简称 */
export const SIDE_SHORT: Record<FlowSide, string> = {
  enterprise: '企业',
  partner: '机构',
  platform: '平台',
  system: '系统',
};

export interface StepView {
  step: FlowStep;
  lane: FlowLane;
  /** 顺序号，从 1 开始 */
  no: number;
  /** 上一步是别人做的，这一步换人接手 */
  handover: boolean;
}

export interface NextChoice {
  edge: FlowEdge;
  to: FlowStep;
  lane: FlowLane;
}

/** 顺序号：先看列；同一列里有先后连线的按连线，其余按书写顺序 */
export function orderSteps(flow: Pick<BizFlow, 'steps' | 'edges'>): FlowStep[] {
  const byId = new Map(flow.steps.map((s) => [s.id, s]));
  const left = new Set(flow.steps);
  const out: FlowStep[] = [];
  for (const s of [...flow.steps].sort((a, b) => a.col - b.col)) {
    const visit = (cur: FlowStep) => {
      if (!left.delete(cur)) return;
      for (const e of flow.edges) {
        const from = byId.get(e.from);
        if (e.to === cur.id && e.kind !== 'back' && from && from.col === cur.col) visit(from);
      }
      out.push(cur);
    };
    visit(s);
  }
  return out;
}

/** 这一步往前追，最近经手的人在哪些泳道（系统自动的步骤不算人，继续往前追） */
function lastPeople(flow: BizFlow, id: string, seen = new Set<string>()): Set<string> {
  const step = flow.steps.find((s) => s.id === id);
  const lane = flow.lanes.find((l) => l.id === step?.lane);
  if (!step || !lane || seen.has(id)) return new Set();
  seen.add(id);
  if (lane.side !== 'system') return new Set([lane.id]);
  const people = flow.edges
    .filter((e) => e.to === id && e.kind !== 'back')
    .flatMap((e) => [...lastPeople(flow, e.from, seen)]);
  return new Set(people);
}

/** 这条线走过去，是不是换了一个人来做 */
export function isHandover(flow: BizFlow, edge: FlowEdge): boolean {
  const to = flow.steps.find((s) => s.id === edge.to);
  const lane = flow.lanes.find((l) => l.id === to?.lane);
  if (!lane || lane.side === 'system' || edge.kind === 'back') return false;
  return [...lastPeople(flow, edge.from)].some((l) => l !== lane.id);
}

export function viewSteps(flow: BizFlow): StepView[] {
  const lanes = new Map(flow.lanes.map((l) => [l.id, l]));
  return orderSteps(flow).map((step, i) => ({
    step,
    lane: lanes.get(step.lane)!,
    no: i + 1,
    handover: flow.edges.some((e) => e.to === step.id && isHandover(flow, e)),
  }));
}

const NOT_OPEN = '【正式站未开放】';

/** 说明以「【正式站未开放】」开头的图还不能用：前缀换成标记，正文不再重复 */
export function readSummary(flow: Pick<BizFlow, 'summary'>): { notOpen: boolean; summary: string } {
  const notOpen = flow.summary.startsWith(NOT_OPEN);
  return { notOpen, summary: notOpen ? flow.summary.slice(NOT_OPEN.length).trim() : flow.summary };
}

/** 卡片上放不下完整的菜单路径时，从前面省略，留下最后真正要点的地方 */
export function shortWhere(where: string, width: number): string {
  const parts = where.split(/\s*→\s*/);
  let text = where;
  while (labelWidth(text) - 12 > width && parts.length > 1) {
    parts.shift();
    text = `… ${parts.join(' → ')}`;
  }
  return text;
}

/** 从这一步能走到哪里：往前走的排在退回的前面；不是判断的岔路按顺序号排，第一条就是主线 */
export function nextChoices(flow: BizFlow, id: string): NextChoice[] {
  const steps = new Map(flow.steps.map((s) => [s.id, s]));
  const lanes = new Map(flow.lanes.map((l) => [l.id, l]));
  const order = orderSteps(flow).map((s) => s.id);
  const rank = (e: FlowEdge) =>
    (e.kind === 'back' ? 100 : 0) + (steps.get(id)?.kind === 'decision' ? 0 : order.indexOf(e.to));
  return flow.edges
    .filter((e) => e.from === id && steps.has(e.to))
    .sort((a, b) => rank(a) - rank(b))
    .map((edge) => {
      const to = steps.get(edge.to)!;
      return { edge, to, lane: lanes.get(to.lane)! };
    });
}

/** 从开始走到某一步的最短路线（含两头）；走不到就只有它自己 */
export function pathTo(flow: BizFlow, id: string): string[] {
  const start = flow.steps.find((s) => s.kind === 'start') ?? flow.steps[0];
  if (!start) return [];
  const prev = new Map<string, string>([[start.id, '']]);
  const queue = [start.id];
  for (const cur of queue) {
    if (cur === id) break;
    for (const e of flow.edges) {
      if (e.from === cur && !prev.has(e.to)) {
        prev.set(e.to, cur);
        queue.push(e.to);
      }
    }
  }
  if (!prev.has(id)) return [id];
  const path: string[] = [];
  for (let cur = id; cur; cur = prev.get(cur)!) path.unshift(cur);
  return path;
}

/** 左侧栏目：按名字搜索、按参与方筛选，再按分组排好；空分组不显示 */
export function groupFlows(flows: BizFlow[], keyword = '', side: FlowSide | '' = '') {
  const key = keyword.trim().toLowerCase();
  const hit = flows.filter(
    (f) =>
      (!key || f.title.toLowerCase().includes(key)) &&
      (!side || f.lanes.some((l) => l.side === side)),
  );
  return (Object.keys(GROUP_NAMES) as (keyof typeof GROUP_NAMES)[])
    .map((id) => ({ id, name: GROUP_NAMES[id], items: hit.filter((f) => f.group === id) }))
    .filter((g) => g.items.length);
}

/** 地址栏里的编号找不到时回到第一张；步骤不在这张图里就当没有 */
export function resolveQuery(flows: BizFlow[], query: Record<string, unknown>) {
  const flow = flows.find((f) => f.id === query.flow) ?? flows[0];
  const step = flow?.steps.find((s) => s.id === query.step);
  return { flow, stepId: step?.id ?? '' };
}

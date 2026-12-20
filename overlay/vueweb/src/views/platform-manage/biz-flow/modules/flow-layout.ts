import type { BizFlow, FlowEdge, StepKind } from '../flow-types';

/**
 * 泳道图的排版与走线（纯计算，不碰页面）。
 * 1. 步骤按「泳道 × 列」落在格子里，格子之间留走线通道；
 * 2. 每条线在通道网格上找代价最小的直角路线：不进卡片、不与别的线重合，拐弯和交叉越少越好；
 * 3. 只给真正用到的通道留位置，再换算成像素。换算只拉伸不换序，所以第 2 步的保证不会丢。
 */

export interface Point {
  x: number;
  y: number;
}

export interface Rect extends Point {
  w: number;
  h: number;
}

export type Side = 'left' | 'right' | 'top' | 'bottom';

export interface CardBox extends Rect {
  id: string;
}

export interface LaneBox {
  id: string;
  y: number;
  h: number;
}

export interface EdgeLine {
  edge: FlowEdge;
  points: Point[];
  label?: Rect & { text: string };
}

export interface FlowLayout {
  width: number;
  height: number;
  cards: CardBox[];
  lanes: LaneBox[];
  lines: EdgeLine[];
}

export type LayoutSource = Pick<BizFlow, 'edges'> & {
  lanes: { id: string }[];
  steps: { id: string; lane: string; col: number; kind: StepKind }[];
};

export const CARD_H = 100;
/** 判断卡片左右两个尖角的深度 */
export const DECISION_CUT = 14;
const CARD_MIN = 138;
/** 只差一点就能整张放下时，卡片最多再收窄到这么宽，省得左右滑 */
const CARD_TIGHT = 114;
const CARD_MAX = 200;
const LANE_MIN = 136;
/** 同一边三个接线点的间距 */
const PORT_Y = 26;
const PORT_X = 44;
const TRACK = 14;
const LABEL_H = 20;

/** 每段通道最多几条并行线 */
const GT = 6;
const LT = 4;
const COL_SPAN = GT + 3;
const ROW_SPAN = LT * 2 + 3;

const BEND = 20;
const CROSS = 45;
const OVERLAP = 5000;

/** 方向：0 右 1 下 2 左 3 上 */
const DX = [1, 0, -1, 0];
const DY = [0, 1, 0, -1];

/** 相邻两个网格点之间的方向；点按行编号，左右差 1，上下差一整行 */
function dirOf(from: number, to: number): number {
  const step = to - from;
  if (Math.abs(step) === 1) return step === 1 ? 0 : 2;
  return step > 0 ? 1 : 3;
}

interface Port {
  side: Side;
  port: number;
  node: number;
  dir: number;
  cost: number;
}

interface Route {
  nodes: number[];
  start: Port;
  end: Port;
  cost: number;
}

/** 中文按 12px、其余按 7px 估文字宽度 */
export function labelWidth(text: string): number {
  return [...text].reduce((w, c) => w + (c.charCodeAt(0) > 255 ? 12 : 7), 0) + 12;
}

class Heap {
  private keys: number[] = [];
  private vals: number[] = [];

  get size() {
    return this.keys.length;
  }

  push(key: number, val: number) {
    const { keys, vals } = this;
    let i = keys.length;
    keys.push(key);
    vals.push(val);
    while (i > 0) {
      const p = (i - 1) >> 1;
      if (keys[p] <= key) break;
      keys[i] = keys[p];
      vals[i] = vals[p];
      i = p;
    }
    keys[i] = key;
    vals[i] = val;
  }

  pop(): [number, number] {
    const { keys, vals } = this;
    const top: [number, number] = [keys[0], vals[0]];
    const key = keys.pop()!;
    const val = vals.pop()!;
    const n = keys.length;
    if (n) {
      let i = 0;
      for (;;) {
        let c = i * 2 + 1;
        if (c >= n) break;
        if (c + 1 < n && keys[c + 1] < keys[c]) c += 1;
        if (keys[c] >= key) break;
        keys[i] = keys[c];
        vals[i] = vals[c];
        i = c;
      }
      keys[i] = key;
      vals[i] = val;
    }
    return top;
  }
}

/** 走线网格：记住每个点、每小段被谁用了 */
class Router {
  readonly nx: number;
  readonly ny: number;
  private readonly blocked: Uint8Array;
  /** 某点上横穿 / 竖穿 / 拐弯的线数 */
  private readonly passH: Uint8Array;
  private readonly passV: Uint8Array;
  private readonly corner: Uint8Array;
  private readonly px: number[] = [];
  private readonly py: number[] = [];
  private readonly ports = new Map<string, number>();
  private readonly cell = new Map<string, { c: number; l: number; kind: StepKind }>();

  constructor(
    cols: number,
    lanes: number,
    cells: { id: string; c: number; l: number; kind: StepKind }[],
  ) {
    this.nx = cols * COL_SPAN + GT;
    this.ny = lanes * ROW_SPAN;
    const size = this.nx * this.ny;
    this.blocked = new Uint8Array(size);
    this.passH = new Uint8Array(size);
    this.passV = new Uint8Array(size);
    this.corner = new Uint8Array(size);
    for (let i = 0; i < this.nx; i += 1) {
      const base = Math.floor(i / COL_SPAN) * 240;
      const k = i % COL_SPAN;
      this.px.push(base + (k < GT ? 10 + k * 13 : 165 + (k - GT - 1) * PORT_X));
    }
    for (let j = 0; j < this.ny; j += 1) {
      const base = Math.floor(j / ROW_SPAN) * 200;
      const k = j % ROW_SPAN;
      let y = 100 + (k - LT - 1) * PORT_Y;
      if (k < LT) y = 6 + k * 13;
      else if (k >= LT + 3) y = 155 + (k - LT - 3) * 13;
      this.py.push(base + y);
    }
    for (const s of cells) {
      this.cell.set(s.id, s);
      for (let i = 0; i < 3; i += 1) {
        for (let j = 0; j < 3; j += 1) {
          this.blocked[this.at(s.c * COL_SPAN + GT + i, s.l * ROW_SPAN + LT + j)] = 1;
        }
      }
    }
  }

  private at(i: number, j: number) {
    return j * this.nx + i;
  }

  private portsOf(id: string, leaving: boolean, sides: Partial<Record<Side, number>>): Port[] {
    const { c, l } = this.cell.get(id)!;
    const x0 = c * COL_SPAN + GT;
    const y0 = l * ROW_SPAN + LT;
    const out: Port[] = [];
    for (const side of Object.keys(sides) as Side[]) {
      for (const port of [1, 0, 2]) {
        const used = this.ports.get(`${id}:${side}:${port}`) ?? 0;
        const cost = sides[side]! + (port === 1 ? 0 : 7) + used * OVERLAP;
        let node = 0;
        let outward = 0;
        if (side === 'right') [node, outward] = [this.at(x0 + 3, y0 + port), 0];
        else if (side === 'bottom') [node, outward] = [this.at(x0 + port, y0 + 3), 1];
        else if (side === 'left') [node, outward] = [this.at(x0 - 1, y0 + port), 2];
        else [node, outward] = [this.at(x0 + port, y0 - 1), 3];
        out.push({ side, port, node, dir: leaving ? outward : (outward + 2) % 4, cost });
      }
    }
    return out;
  }

  /** 在这个点上从 dir 走成 next 要付的代价：直穿别人的线算交叉；碰到拐角或同向的线算重合 */
  private turn(node: number, dir: number, next: number): number {
    const h = this.passH[node];
    const v = this.passV[node];
    const k = this.corner[node];
    if (dir !== next) return BEND + (h + v + k) * OVERLAP;
    const same = dir % 2 === 0 ? h : v;
    const other = dir % 2 === 0 ? v : h;
    return other * CROSS + (same + k) * OVERLAP;
  }

  find(edge: FlowEdge): Route | null {
    const a = this.cell.get(edge.from)!;
    const b = this.cell.get(edge.to)!;
    const branch = a.kind === 'decision' ? 6 : 16;
    let from: Partial<Record<Side, number>> = { right: 0, bottom: branch, top: branch + 2 };
    let to: Partial<Record<Side, number>> = { left: 0, top: 16, bottom: 18 };
    if (edge.kind === 'back') {
      from = { bottom: 0, top: 0, left: 10, right: 30 };
      to = { bottom: 0, top: 0, right: 10, left: 24 };
    } else if (a.c === b.c) {
      from = { bottom: 0, top: 0, right: 20 };
      to = { bottom: 0, top: 0, left: 20 };
    }
    const starts = this.portsOf(edge.from, true, from);
    const ends = this.portsOf(edge.to, false, to);
    const { nx, ny } = this;
    const goal = nx * ny * 4;
    const dist = new Float64Array(goal + ends.length).fill(Infinity);
    const prev = new Int32Array(goal + ends.length).fill(-1);
    const heap = new Heap();
    const endAt = new Map<number, number[]>();
    ends.forEach((e, i) => endAt.set(e.node, [...(endAt.get(e.node) ?? []), i]));
    for (const s of starts) {
      const state = s.node * 4 + s.dir;
      if (!this.blocked[s.node] && s.cost < dist[state]) {
        dist[state] = s.cost;
        heap.push(s.cost, state);
      }
    }
    const relax = (state: number, cost: number, via: number) => {
      if (cost < dist[state]) {
        dist[state] = cost;
        prev[state] = via;
        heap.push(cost, state);
      }
    };
    while (heap.size) {
      const [cost, state] = heap.pop();
      if (cost > dist[state]) continue;
      if (state >= goal) return this.trace(state - goal, prev, starts, ends, goal, cost);
      const node = state >> 2;
      const dir = state & 3;
      for (const i of endAt.get(node) ?? []) {
        const e = ends[i];
        if ((e.dir + 2) % 4 !== dir) {
          relax(goal + i, cost + e.cost + this.turn(node, dir, e.dir), state);
        }
      }
      const x = node % nx;
      const y = (node - x) / nx;
      for (let next = 0; next < 4; next += 1) {
        const tx = x + DX[next];
        const ty = y + DY[next];
        if (next === (dir + 2) % 4 || tx < 0 || ty < 0 || tx >= nx || ty >= ny) continue;
        const target = this.at(tx, ty);
        if (this.blocked[target]) continue;
        const len = Math.abs(this.px[tx] - this.px[x]) + Math.abs(this.py[ty] - this.py[y]);
        relax(target * 4 + next, cost + this.turn(node, dir, next) + len * 0.2, state);
      }
    }
    return null;
  }

  private trace(
    endIndex: number,
    prev: Int32Array,
    starts: Port[],
    ends: Port[],
    goal: number,
    cost: number,
  ): Route {
    const nodes: number[] = [];
    let state = prev[goal + endIndex];
    let first = state;
    while (state >= 0) {
      nodes.push(state >> 2);
      first = state;
      state = prev[state];
    }
    const start = starts
      .filter((s) => s.node * 4 + s.dir === first)
      .sort((m, n) => m.cost - n.cost)[0];
    return { nodes: nodes.reverse(), start, end: ends[endIndex], cost };
  }

  /** 登记（+1）或撤掉（-1）一条线的占用 */
  mark(edge: FlowEdge, r: Route, by: 1 | -1) {
    const dirs = [r.start.dir];
    for (let i = 1; i < r.nodes.length; i += 1) {
      dirs.push(dirOf(r.nodes[i - 1], r.nodes[i]));
    }
    dirs.push(r.end.dir);
    r.nodes.forEach((n, i) => {
      if (dirs[i] !== dirs[i + 1]) this.corner[n] += by;
      else if (dirs[i] % 2 === 0) this.passH[n] += by;
      else this.passV[n] += by;
    });
    for (const [id, p] of [
      [edge.from, r.start],
      [edge.to, r.end],
    ] as const) {
      const key = `${id}:${p.side}:${p.port}`;
      this.ports.set(key, (this.ports.get(key) ?? 0) + by);
    }
  }
}

/** 先走短的、直的，再走长的，退回线最后；然后逐条拆掉重走几轮，直到不再变好 */
function routeAll(router: Router, edges: FlowEdge[], weight: (e: FlowEdge) => number): Route[] {
  const routes: Route[] = [];
  const order = edges.map((_, i) => i).sort((m, n) => weight(edges[m]) - weight(edges[n]) || m - n);
  for (const i of order) {
    const r = router.find(edges[i]);
    if (!r) throw new Error(`走不通：${edges[i].from} → ${edges[i].to}`);
    routes[i] = r;
    router.mark(edges[i], r, 1);
  }
  for (let pass = 0; pass < 3; pass += 1) {
    let better = false;
    for (const i of order) {
      router.mark(edges[i], routes[i], -1);
      const r = router.find(edges[i])!;
      // 重新估一次旧路线的代价不划算；新路线一定不比旧的差，只看路线有没有变
      if (r.nodes.join() !== routes[i].nodes.join()) better = true;
      routes[i] = r;
      router.mark(edges[i], r, 1);
    }
    if (!better) break;
  }
  return routes;
}

const hit = (a: Rect, b: Rect, gap = 0) =>
  a.x < b.x + b.w + gap && b.x < a.x + a.w + gap && a.y < b.y + b.h + gap && b.y < a.y + a.h + gap;

export function segments(points: Point[]): Rect[] {
  return points.slice(1).map((p, i) => ({
    x: Math.min(p.x, points[i].x),
    y: Math.min(p.y, points[i].y),
    w: Math.abs(p.x - points[i].x),
    h: Math.abs(p.y - points[i].y),
  }));
}

/** 分支文字压在自己的线上，优先靠近出发的那一步；避开卡片、别的线和别的文字 */
function placeLabel(text: string, points: Point[], solid: Rect[]): Rect & { text: string } {
  const w = labelWidth(text);
  const boxes: { box: Rect; score: number }[] = [];
  let walked = 0;
  for (let i = 1; i < points.length; i += 1) {
    const a = points[i - 1];
    const b = points[i];
    const len = Math.abs(b.x - a.x) + Math.abs(b.y - a.y);
    const along = a.y === b.y ? w : LABEL_H;
    const from = along / 2 + 5;
    // 最后一段给箭头留位置
    const to = len - along / 2 - (i === points.length - 1 ? 12 : 5);
    for (let d = from; d <= to; d += 4) {
      const x = a.x + Math.sign(b.x - a.x) * d;
      const y = a.y + Math.sign(b.y - a.y) * d;
      boxes.push({ box: { x: x - w / 2, y: y - LABEL_H / 2, w, h: LABEL_H }, score: walked + d });
    }
    walked += len;
  }
  const clear = boxes.filter(({ box }) => !solid.some((r) => hit(box, r, 1)));
  const best = (clear.length ? clear : boxes).sort((m, n) => m.score - n.score)[0];
  const p = points[0];
  return { ...(best?.box ?? { x: p.x + 4, y: p.y - LABEL_H / 2, w, h: LABEL_H }), text };
}

function portCut(kind: StepKind, port: number) {
  return kind === 'decision' && port !== 1 ? (DECISION_CUT * PORT_Y) / (CARD_H / 2) : 0;
}

export function layoutFlow(flow: LayoutSource, available = 0): FlowLayout {
  const usedCols = [...new Set(flow.steps.map((s) => s.col))].sort((a, b) => a - b);
  const cols = usedCols.length;
  const cells = flow.steps.map((s) => ({
    id: s.id,
    kind: s.kind,
    c: usedCols.indexOf(s.col),
    l: flow.lanes.findIndex((l) => l.id === s.lane),
  }));
  const cellOf = new Map(cells.map((s) => [s.id, s]));
  const edges = flow.edges.filter((e) => cellOf.has(e.from) && cellOf.has(e.to));
  const far = (e: FlowEdge) => {
    const a = cellOf.get(e.from)!;
    const b = cellOf.get(e.to)!;
    const span = Math.abs(a.c - b.c) * 2 + Math.abs(a.l - b.l) * 2;
    return span + (e.kind === 'back' ? 100 : 0) + (a.l === b.l ? 0 : 1);
  };
  const router = new Router(cols, flow.lanes.length, cells);
  const routes = routeAll(router, edges, far);

  // 哪些通道真的有线走，哪里要给分支文字让位
  const tracksX = Array.from({ length: cols + 1 }, () => new Set<number>());
  const tracksTop = flow.lanes.map(() => new Set<number>());
  const tracksBottom = flow.lanes.map(() => new Set<number>());
  const labelRight = Array.from({ length: cols + 1 }, () => 0);
  const labelTop = flow.lanes.map(() => false);
  const labelBottom = flow.lanes.map(() => false);
  const corners = routes.map((r, i) => {
    const list: number[] = [];
    let dir = r.start.dir;
    r.nodes.forEach((n, k) => {
      const next = k + 1 < r.nodes.length ? dirOf(n, r.nodes[k + 1]) : r.end.dir;
      if (next !== dir) {
        list.push(n);
        const x = n % router.nx;
        const y = Math.floor(n / router.nx);
        const kx = x % COL_SPAN;
        const ky = y % ROW_SPAN;
        if (kx < GT) tracksX[Math.floor(x / COL_SPAN)].add(kx);
        if (ky < LT) tracksTop[Math.floor(y / ROW_SPAN)].add(ky);
        else if (ky >= LT + 3) tracksBottom[Math.floor(y / ROW_SPAN)].add(ky - LT - 3);
      }
      dir = next;
    });
    const { label } = edges[i];
    if (label) {
      const { c, l } = cellOf.get(edges[i].from)!;
      if (r.start.side === 'right')
        labelRight[c + 1] = Math.max(labelRight[c + 1], labelWidth(label));
      if (r.start.side === 'top') labelTop[l] = true;
      if (r.start.side === 'bottom') labelBottom[l] = true;
    }
    return list;
  });

  // 横向
  const before = tracksX.map((_, g) => (labelRight[g] ? labelRight[g] + 12 : 15));
  const gapMin = tracksX.map((t, g) => {
    const inner = Math.max(0, t.size - 1) * TRACK;
    if (g === 0 || g === cols) return t.size ? before[g] + inner + 15 : 12;
    return Math.max(34, before[g] + inner + (t.size ? 20 : 18));
  });
  const fixed = gapMin.reduce((a, b) => a + b, 0);
  const room = Math.floor((available - fixed) / Math.max(1, cols));
  const cardW = room >= CARD_TIGHT ? Math.min(CARD_MAX, room) : CARD_MIN;
  const spare = Math.max(0, available - fixed - cardW * cols);
  const stretch = cols > 1 ? Math.min(60, Math.floor(spare / (cols - 1))) : 0;
  const gapX: number[] = [];
  const gapW = gapMin.map((w, g) => (g > 0 && g < cols ? w + stretch : w));
  const colX: number[] = [];
  let x = 0;
  for (let g = 0; g <= cols; g += 1) {
    gapX[g] = x;
    x += gapW[g];
    if (g < cols) {
      colX[g] = x;
      x += cardW;
    }
  }
  const width = Math.max(x, available);
  const trackX = tracksX.map((t, g) => {
    const sorted = [...t].sort((a, b) => a - b);
    const extra = g > 0 && g < cols ? stretch / 2 : 0;
    return new Map(sorted.map((k, n) => [k, gapX[g] + before[g] + extra + n * TRACK]));
  });

  // 纵向
  const lanes: LaneBox[] = [];
  const cardY: number[] = [];
  const trackTop: Map<number, number>[] = [];
  const trackBottom: Map<number, number>[] = [];
  let y = 0;
  flow.lanes.forEach((lane, l) => {
    const pad = (n: number, label: boolean) => {
      if (n) return 10 + (n - 1) * TRACK + (label ? LABEL_H + 14 : 20);
      return label ? LABEL_H + 8 : 18;
    };
    const top = pad(tracksTop[l].size, labelTop[l]);
    const bottom = pad(tracksBottom[l].size, labelBottom[l]);
    const h = Math.max(LANE_MIN, top + CARD_H + bottom);
    cardY[l] = y + top + (h - top - CARD_H - bottom) / 2;
    trackTop[l] = new Map(
      [...tracksTop[l]].sort((a, b) => a - b).map((k, n) => [k, y + 10 + n * TRACK]),
    );
    const count = tracksBottom[l].size;
    trackBottom[l] = new Map(
      [...tracksBottom[l]]
        .sort((a, b) => a - b)
        .map((k, n) => [k, y + h - 10 - (count - 1 - n) * TRACK]),
    );
    lanes.push({ id: lane.id, y, h });
    y += h;
  });

  const atX = (i: number) => {
    const c = Math.floor(i / COL_SPAN);
    const k = i % COL_SPAN;
    return k < GT ? trackX[c].get(k)! : colX[c] + cardW / 2 + (k - GT - 1) * PORT_X;
  };
  const atY = (j: number) => {
    const l = Math.floor(j / ROW_SPAN);
    const k = j % ROW_SPAN;
    if (k < LT) return trackTop[l].get(k)!;
    if (k >= LT + 3) return trackBottom[l].get(k - LT - 3)!;
    return cardY[l] + CARD_H / 2 + (k - LT - 1) * PORT_Y;
  };
  const portPoint = (id: string, p: Port): Point => {
    const { c, l, kind } = cellOf.get(id)!;
    const cx = colX[c] + cardW / 2 + (p.port - 1) * PORT_X;
    const cy = cardY[l] + CARD_H / 2 + (p.port - 1) * PORT_Y;
    if (p.side === 'left') return { x: colX[c] + portCut(kind, p.port), y: cy };
    if (p.side === 'right') return { x: colX[c] + cardW - portCut(kind, p.port), y: cy };
    return { x: cx, y: p.side === 'top' ? cardY[l] : cardY[l] + CARD_H };
  };

  const lines: EdgeLine[] = edges.map((edge, i) => {
    const points = [portPoint(edge.from, routes[i].start)];
    // 上一段是横的就只改 x，是竖的就只改 y：没拐弯的方向不必知道通道位置
    let dir = routes[i].start.dir;
    for (const n of corners[i]) {
      const last = points[points.length - 1];
      const flat = dir % 2 === 0;
      points.push({
        x: flat ? atX(n % router.nx) : last.x,
        y: flat ? last.y : atY(Math.floor(n / router.nx)),
      });
      dir = flat ? 1 : 0;
    }
    points.push(portPoint(edge.to, routes[i].end));
    return { edge, points };
  });

  const cards = cells.map((s) => ({ id: s.id, x: colX[s.c], y: cardY[s.l], w: cardW, h: CARD_H }));
  const solid: Rect[] = [...cards];
  lines.forEach((line, i) => {
    if (!line.edge.label) return;
    const others = lines.flatMap((o, k) => (k === i ? [] : segments(o.points)));
    line.label = placeLabel(line.edge.label, line.points, [...solid, ...others]);
    solid.push(line.label);
  });

  return { width, height: y, cards, lanes, lines };
}

/** 折线画成带小圆角的路径；末端缩短一点给箭头 */
export function linePath(points: Point[], radius = 6, shorten = 6): string {
  const list = points.map((p) => ({ ...p }));
  const end = list[list.length - 1];
  const pre = list[list.length - 2];
  end.x -= Math.sign(end.x - pre.x) * shorten;
  end.y -= Math.sign(end.y - pre.y) * shorten;
  let d = `M${list[0].x} ${list[0].y}`;
  for (let i = 1; i < list.length - 1; i += 1) {
    const [a, b, c] = [list[i - 1], list[i], list[i + 1]];
    const inLen = Math.abs(b.x - a.x) + Math.abs(b.y - a.y);
    const outLen = Math.abs(c.x - b.x) + Math.abs(c.y - b.y);
    const r = Math.min(radius, inLen / 2, outLen / 2);
    d += ` L${b.x - Math.sign(b.x - a.x) * r} ${b.y - Math.sign(b.y - a.y) * r}`;
    d += ` Q${b.x} ${b.y} ${b.x + Math.sign(c.x - b.x) * r} ${b.y + Math.sign(c.y - b.y) * r}`;
  }
  return `${d} L${end.x} ${end.y}`;
}

/** 箭头三角形 */
export function arrowPath(points: Point[]): string {
  const b = points[points.length - 1];
  const a = points[points.length - 2];
  const ux = Math.sign(b.x - a.x);
  const uy = Math.sign(b.y - a.y);
  const [lx, ly] = [b.x - ux * 9, b.y - uy * 9];
  return `M${b.x} ${b.y} L${lx - uy * 5} ${ly - ux * 5} L${lx + uy * 5} ${ly + ux * 5} Z`;
}

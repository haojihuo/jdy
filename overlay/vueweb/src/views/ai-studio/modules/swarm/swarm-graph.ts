import type { AiStudioDataFlowDetail, AiStudioDataFlowSummary } from '@/service/api/ai-studio';

/**
 * 审批流、数据工厂在小卡上画成什么样。
 *
 * 两样东西都是「节点 + 连线」，小卡上一律从上往下排：审批流是发起 → 审批节点 →
 * 条件分支（并排几列）→ 结束；数据工厂按上下游分层，同一层的并排。节点的名字、
 * 个数、谁连着谁都是真的，只有摆法是为了在一张小卡里看得清重新排的。
 */

export type GraphTone =
  | 'start'
  | 'end'
  | 'approval'
  | 'condition'
  | 'branch'
  | 'input'
  | 'process'
  | 'output';

export interface GraphNode {
  id: string;
  label: string;
  /** 光标名牌上写的全名（label 可能被截短了） */
  title: string;
  tone: GraphTone;
  x: number;
  y: number;
  w: number;
  h: number;
}

export interface GraphEdge {
  id: string;
  from: string;
  to: string;
  /** SVG path */
  d: string;
}

export interface GraphSketch {
  /** 顺序就是画的顺序 */
  nodes: GraphNode[];
  edges: GraphEdge[];
  height: number;
}

/** 和表单草图同一个画布宽度，小卡不用为两种草图各调一遍 */
export const GRAPH_W = 220;

const PAD = 8;
const NODE_H = 16;
const GAP_Y = 12;
const MAX_NODE_W = 104;
const MIN_NODE_W = 30;
/** 一个条件节点最多并排画几条分支，再多的小卡上挤不下 */
const MAX_BRANCHES = 3;

interface Outlet {
  id: string;
  x: number;
  y: number;
}

/** 一条从上往下的泳道：中线在哪、有多宽 */
interface Lane {
  cx: number;
  width: number;
}

/** 排到了多高、下一个节点该从哪些出口连过来 */
interface ChainCursor {
  y: number;
  heads: Outlet[];
}

function outletOf(node: GraphNode): Outlet {
  return { id: node.id, x: node.x + node.w / 2, y: node.y + node.h };
}

function record(raw: unknown): Record<string, unknown> {
  return raw && typeof raw === 'object' ? (raw as Record<string, unknown>) : {};
}

function nameOr(raw: unknown, fallback: string): string {
  const s = typeof raw === 'string' ? raw.trim() : '';
  return s || fallback;
}

/** 一段文字在 8.5px 字号下大约多宽：汉字算一个字宽，字母数字算半个多一点 */
function textWidth(text: string): number {
  let w = 0;
  for (const ch of text) w += ch.charCodeAt(0) > 255 ? 8.5 : 5;
  return w;
}

/** 截到放得下为止 */
function fit(text: string, maxW: number): string {
  if (textWidth(text) <= maxW) return text;
  let out = '';
  for (const ch of text) {
    if (textWidth(`${out}${ch}…`) > maxW) break;
    out += ch;
  }
  return out ? `${out}…` : text.slice(0, 1);
}

class Builder {
  nodes: GraphNode[] = [];

  edges: GraphEdge[] = [];

  private seq = 0;

  add(title: string, tone: GraphTone, at: { cx: number; y: number; maxW: number }): GraphNode {
    const maxW = Math.max(MIN_NODE_W, Math.min(MAX_NODE_W, at.maxW));
    const w = Math.max(MIN_NODE_W, Math.min(maxW, textWidth(title) + 14));
    this.seq += 1;
    const node: GraphNode = {
      id: `g${this.seq}`,
      label: fit(title, w - 8),
      title,
      tone,
      x: at.cx - w / 2,
      y: at.y,
      w,
      h: NODE_H,
    };
    this.nodes.push(node);
    return node;
  }

  /** 从上一层的出口连到这个节点的顶边：不在一条竖线上就拐个直角 */
  link(from: Outlet[], to: GraphNode) {
    const tx = to.x + to.w / 2;
    const mid = to.y - GAP_Y / 2;
    for (const out of from) {
      const d =
        Math.abs(out.x - tx) < 0.5
          ? `M ${out.x} ${out.y} V ${to.y}`
          : `M ${out.x} ${out.y} V ${mid} H ${tx} V ${to.y}`;
      this.edges.push({ id: `${out.id}-${to.id}`, from: out.id, to: to.id, d });
    }
  }

  /**
   * 把审批流的一串节点从上往下排进一条泳道；条件节点下面把泳道劈成几列，
   * 每条分支一列。返回这条泳道最后的出口和排到了多高。
   */
  chain(list: unknown[], lane: Lane, start: ChainCursor): ChainCursor {
    let { y, heads } = start;

    list.forEach((raw) => {
      const node = record(raw);
      const branches = Array.isArray(node.branches) ? node.branches.slice(0, MAX_BRANCHES) : [];

      if (node.type !== 'condition' || !branches.length) {
        const drawn = this.add(nameOr(node.name, '审批'), 'approval', { cx: lane.cx, y, maxW: lane.width });
        this.link(heads, drawn);
        heads = [outletOf(drawn)];
        y += NODE_H + GAP_Y;
        return;
      }

      const cond = this.add(nameOr(node.name, '条件分支'), 'condition', { cx: lane.cx, y, maxW: lane.width });
      this.link(heads, cond);
      y += NODE_H + GAP_Y;

      const colW = lane.width / branches.length;
      const left = lane.cx - lane.width / 2;
      const top = y;
      const tails: Outlet[] = [];
      let bottom = y;

      branches.forEach((rawBranch, i) => {
        const branch = record(rawBranch);
        const cx = left + colW * (i + 0.5);
        const fallback = branch.isDefault ? '其他情况' : `条件 ${i + 1}`;
        const head = this.add(nameOr(branch.name, fallback), 'branch', { cx, y: top, maxW: colW - 6 });
        this.link([outletOf(cond)], head);

        const sub = this.chain(
          Array.isArray(branch.children) ? branch.children : [],
          { cx, width: colW - 6 },
          { y: top + NODE_H + GAP_Y, heads: [outletOf(head)] },
        );
        tails.push(...sub.heads);
        bottom = Math.max(bottom, sub.y);
      });

      heads = tails;
      y = bottom;
    });

    return { y, heads };
  }

  done(bottom: number): GraphSketch {
    return { nodes: this.nodes, edges: this.edges, height: bottom + PAD };
  }
}

// ---------- 审批流 ----------

/** 审批流：发起 → 蓝图里的节点 → 结束 */
export function flowGraphOf(nodes: unknown[]): GraphSketch {
  const b = new Builder();
  const lane: Lane = { cx: GRAPH_W / 2, width: GRAPH_W - PAD * 2 };

  const start = b.add('发起', 'start', { cx: lane.cx, y: PAD, maxW: lane.width });
  const body = b.chain(Array.isArray(nodes) ? nodes : [], lane, {
    y: PAD + NODE_H + GAP_Y,
    heads: [outletOf(start)],
  });
  const end = b.add('结束', 'end', { cx: lane.cx, y: body.y, maxW: lane.width });
  b.link(body.heads, end);

  return b.done(body.y + NODE_H);
}

// ---------- 数据工厂 ----------

/** 节点没起名字时写它是干什么的；和数据工厂画布上的副标题同一套说法 */
const REPORT_NODE_LABELS: Record<string, string> = {
  input: '数据输入',
  join: '数据关联',
  multi_join: '多表联查',
  union: '数据合并',
  aggregate: '聚合计算',
  filter: '数据清洗',
  field: '列设置',
  row_filter: '数据筛选',
  dedupe: '数据去重',
  output: '结果输出',
};

function reportTone(type: string): GraphTone {
  if (type === 'input') return 'input';
  if (type === 'output') return 'output';
  return 'process';
}

/** 整张图没拉回来时的替身：只知道有输入、有加工、有一个输出的数据集 */
function fallbackReportGraph(summary: AiStudioDataFlowSummary | undefined): GraphSketch {
  const b = new Builder();
  const cx = GRAPH_W / 2;
  const maxW = GRAPH_W - PAD * 2;
  let y = PAD;
  let heads: Outlet[] = [];

  [
    { title: summary?.form_name || '数据输入', tone: 'input' as const },
    { title: summary?.kind === 'alert' ? '筛出要提醒的' : '汇总计算', tone: 'process' as const },
    { title: summary?.dataset_name || '结果输出', tone: 'output' as const },
  ].forEach((step) => {
    const node = b.add(step.title, step.tone, { cx, y, maxW });
    b.link(heads, node);
    heads = [outletOf(node)];
    y += NODE_H + GAP_Y;
  });

  return b.done(y - GAP_Y);
}

/** 数据工厂的一条流：按上下游分层，从上往下画 */
export function reportGraphOf(
  detail: AiStudioDataFlowDetail | null,
  summary?: AiStudioDataFlowSummary,
): GraphSketch {
  const rawNodes = detail?.data?.nodes ?? [];
  if (!rawNodes.length) return fallbackReportGraph(summary);

  const rawEdges = (detail?.data?.edges ?? []).filter(
    (e) => e.from_client_id !== e.to_client_id,
  );

  // 每个节点在第几层 = 它上游里最深的那个再加一；图里万一有环，转够节点数就停
  const layer = new Map<string, number>(rawNodes.map((n) => [n.client_id, 0]));
  for (let round = 0; round < rawNodes.length; round += 1) {
    let moved = false;
    rawEdges.forEach((e) => {
      const from = layer.get(e.from_client_id);
      const to = layer.get(e.to_client_id);
      if (from !== undefined && to !== undefined && to < from + 1) {
        layer.set(e.to_client_id, from + 1);
        moved = true;
      }
    });
    if (!moved) break;
  }

  const depth = Math.max(...layer.values()) + 1;
  const rows = Array.from({ length: depth }, (_, d) =>
    rawNodes
      .filter((n) => layer.get(n.client_id) === d)
      .sort((a, b2) => a.pos_y - b2.pos_y || a.pos_x - b2.pos_x),
  );

  const b = new Builder();
  const drawn = new Map<string, GraphNode>();
  const width = GRAPH_W - PAD * 2;

  rows.forEach((row, d) => {
    const colW = width / Math.max(1, row.length);
    row.forEach((raw, i) => {
      const title = nameOr(raw.name, REPORT_NODE_LABELS[raw.type] || '处理');
      const node = b.add(title, reportTone(raw.type), {
        cx: PAD + colW * (i + 0.5),
        y: PAD + d * (NODE_H + GAP_Y),
        maxW: colW - 6,
      });
      drawn.set(raw.client_id, node);

      const heads = rawEdges
        .filter((e) => e.to_client_id === raw.client_id)
        .map((e) => drawn.get(e.from_client_id))
        .filter((n): n is GraphNode => Boolean(n))
        .map(outletOf);
      b.link(heads, node);
    });
  });

  return b.done(PAD + depth * (NODE_H + GAP_Y) - GAP_Y);
}

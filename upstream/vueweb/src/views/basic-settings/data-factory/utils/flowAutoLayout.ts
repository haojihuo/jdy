/**
 * 数据流画布自动排版：拓扑分层（左→右），按自身邻接 barycenter 减少交叉，
 * 单入边继承上游 Y（泳道），多入边取上游中心，长连线在目标列前折弯。
 */

export interface FlowLayoutNode {
  id: string;
  type: string;
}

export interface FlowLayoutEdge {
  from: string;
  to: string;
}

export interface FlowAutoLayoutOptions {
  colGap?: number;
  rowGap?: number;
  originX?: number;
  originY?: number;
  /** 节点垂直中心相对左上角的偏移（与画布 NODE_CENTER_Y 一致） */
  nodeCenterYOffset?: number;
}

const TYPE_RANK: Record<string, number> = {
  input: 0,
  join: 1,
  union: 1,
  multi_join: 1,
  aggregate: 2,
  filter: 3,
  field: 3,
  row_filter: 3,
  dedupe: 3,
  output: 9,
};

function stableTypeRank(type: string): number {
  return TYPE_RANK[type] ?? 5;
}

function buildGraph(nodes: FlowLayoutNode[], edges: FlowLayoutEdge[]) {
  const ids = new Set(nodes.map((n) => n.id));
  const preds = new Map<string, string[]>();
  const succs = new Map<string, string[]>();
  const inDeg = new Map<string, number>();

  for (const n of nodes) {
    preds.set(n.id, []);
    succs.set(n.id, []);
    inDeg.set(n.id, 0);
  }

  for (const e of edges) {
    if (!ids.has(e.from) || !ids.has(e.to) || e.from === e.to) continue;
    preds.get(e.to)!.push(e.from);
    succs.get(e.from)!.push(e.to);
    inDeg.set(e.to, (inDeg.get(e.to) ?? 0) + 1);
  }

  return { preds, succs, inDeg };
}

/** 拓扑分层：layer = max(前驱层) + 1 */
function assignLayersKahn(
  nodes: FlowLayoutNode[],
  preds: Map<string, string[]>,
  inDeg: Map<string, number>,
  succs: Map<string, string[]>,
  inputIds: string[],
): Map<string, number> {
  const layer = new Map<string, number>();
  const deg = new Map(inDeg);
  const queue: string[] = [];

  for (const n of nodes) {
    if ((deg.get(n.id) ?? 0) === 0) queue.push(n.id);
  }
  if (queue.length === 0) {
    for (const id of inputIds) queue.push(id);
  }
  for (const id of queue) {
    if (!layer.has(id)) layer.set(id, 0);
  }

  const q = [...queue];
  while (q.length > 0) {
    const id = q.shift()!;
    const lv = layer.get(id) ?? 0;
    for (const to of succs.get(id) ?? []) {
      const next = Math.max(layer.get(to) ?? 0, lv + 1);
      layer.set(to, next);
      deg.set(to, (deg.get(to) ?? 0) - 1);
      if (deg.get(to) === 0) q.push(to);
    }
  }

  for (const n of nodes) {
    if (!layer.has(n.id)) {
      const ps = preds.get(n.id) ?? [];
      if (ps.length === 0) {
        layer.set(n.id, 0);
      } else {
        let m = 0;
        for (const p of ps) m = Math.max(m, (layer.get(p) ?? 0) + 1);
        layer.set(n.id, m);
      }
    }
  }

  for (const n of nodes) {
    if (n.type !== 'output') continue;
    let maxOther = 0;
    for (const m of nodes) {
      if (m.id === n.id || m.type === 'output') continue;
      maxOther = Math.max(maxOther, layer.get(m.id) ?? 0);
    }
    layer.set(n.id, maxOther + 1);
  }

  return layer;
}

function initialLayerOrder(nodeIds: string[], nodeById: Map<string, FlowLayoutNode>): string[] {
  return [...nodeIds].sort((a, b) => {
    const na = nodeById.get(a)!;
    const nb = nodeById.get(b)!;
    const ta = stableTypeRank(na.type);
    const tb = stableTypeRank(nb.type);
    if (ta !== tb) return ta - tb;
    return na.id.localeCompare(nb.id);
  });
}

function barycenterOrder(
  layerIds: string[],
  neighborsOf: (id: string) => string[],
  indexInNeighbor: Map<string, number>,
): string[] {
  if (layerIds.length <= 1) return layerIds;

  const scored = layerIds.map((id, idx) => {
    const neigh = neighborsOf(id).filter((nid) => indexInNeighbor.has(nid));
    if (neigh.length === 0) {
      // No adjacent-layer neighbor (long-span / skip-layer): pin toward the top lane.
      return { id, score: -1 };
    }
    const idxs = neigh.map((nid) => indexInNeighbor.get(nid) ?? 0).sort((a, b) => a - b);
    const mid = idxs[Math.floor((idxs.length - 1) / 2)] ?? idx;
    return { id, score: mid };
  });
  scored.sort((a, b) => a.score - b.score || layerIds.indexOf(a.id) - layerIds.indexOf(b.id));
  return scored.map((x) => x.id);
}

function isSkipSpan(
  id: string,
  lv: number,
  layer: Map<string, number>,
  succs: Map<string, string[]>,
): boolean {
  const ss = succs.get(id) ?? [];
  if (ss.length === 0) return false;
  const adjacent = ss.some((s) => (layer.get(s) ?? 0) === lv + 1);
  const long = ss.some((s) => (layer.get(s) ?? 0) > lv + 1);
  return long && !adjacent;
}

/** Long-span branches occupy the outer (top) lane so they do not sit inside a merge bundle. */
function pinSkipSpanToOuter(
  ordered: Map<number, string[]>,
  layer: Map<string, number>,
  succs: Map<string, string[]>,
): void {
  const layers = [...ordered.keys()].sort((a, b) => a - b);
  for (const lv of layers) {
    const ids = ordered.get(lv) ?? [];
    if (ids.length <= 1) continue;
    const skip = ids.filter((id) => isSkipSpan(id, lv, layer, succs));
    if (skip.length === 0) continue;
    const rest = ids.filter((id) => !isSkipSpan(id, lv, layer, succs));
    ordered.set(lv, [...skip, ...rest]);
  }
}

function orderLayers(
  nodes: FlowLayoutNode[],
  layer: Map<string, number>,
  preds: Map<string, string[]>,
  succs: Map<string, string[]>,
): Map<number, string[]> {
  const byLayer = new Map<number, string[]>();
  for (const n of nodes) {
    const lv = layer.get(n.id) ?? 0;
    const arr = byLayer.get(lv) ?? [];
    arr.push(n.id);
    byLayer.set(lv, arr);
  }

  const nodeById = new Map(nodes.map((n) => [n.id, n]));
  const maxLayer = Math.max(0, ...byLayer.keys());
  const ordered = new Map<number, string[]>();

  for (const [lv, ids] of byLayer) {
    ordered.set(lv, initialLayerOrder(ids, nodeById));
  }

  const SWEEPS = 8;
  for (let s = 0; s < SWEEPS; s++) {
    for (let lv = 1; lv <= maxLayer; lv++) {
      const ids = ordered.get(lv) ?? [];
      const prev = ordered.get(lv - 1) ?? [];
      const prevIndex = new Map(prev.map((id, i) => [id, i]));
      ordered.set(
        lv,
        barycenterOrder(ids, (id) => preds.get(id) ?? [], prevIndex),
      );
    }
    for (let lv = maxLayer - 1; lv >= 0; lv--) {
      const ids = ordered.get(lv) ?? [];
      const next = ordered.get(lv + 1) ?? [];
      const nextIndex = new Map(next.map((id, i) => [id, i]));
      ordered.set(
        lv,
        barycenterOrder(ids, (id) => succs.get(id) ?? [], nextIndex),
      );
    }
  }

  pinSkipSpanToOuter(ordered, layer, succs);
  for (let lv = maxLayer - 1; lv >= 0; lv--) {
    const ids = ordered.get(lv) ?? [];
    const next = ordered.get(lv + 1) ?? [];
    const nextIndex = new Map(next.map((id, i) => [id, i]));
    ordered.set(
      lv,
      barycenterOrder(ids, (id) => succs.get(id) ?? [], nextIndex),
    );
  }

  return ordered;
}

/** Same-layer children of one parent: spread around the parent's Y. */
function spreadSiblingGroups(
  ids: string[],
  preds: Map<string, string[]>,
  positions: Map<string, { x: number; y: number }>,
  rowGap: number,
): void {
  const groups = new Map<string, string[]>();
  for (const id of ids) {
    const ps = (preds.get(id) ?? []).filter((p) => positions.has(p));
    if (ps.length !== 1) continue;
    const list = groups.get(ps[0]) ?? [];
    list.push(id);
    groups.set(ps[0], list);
  }
  for (const [predId, children] of groups) {
    if (children.length < 2) continue;
    const pred = positions.get(predId);
    if (!pred) continue;
    const orderIndex = new Map(ids.map((id, i) => [id, i]));
    children.sort((a, b) => {
      const ya = positions.get(a)?.y ?? 0;
      const yb = positions.get(b)?.y ?? 0;
      return ya - yb || (orderIndex.get(a) ?? 0) - (orderIndex.get(b) ?? 0);
    });
    const startY = pred.y - ((children.length - 1) * rowGap) / 2;
    children.forEach((id, i) => {
      const cur = positions.get(id);
      if (cur) positions.set(id, { x: cur.x, y: Math.round(startY + i * rowGap) });
    });
  }
}

/** Keep layer order, push overlapping nodes down. */
function resolveLayerCollisions(
  ids: string[],
  positions: Map<string, { x: number; y: number }>,
  rowGap: number,
  originY: number,
): void {
  const orderIndex = new Map(ids.map((id, i) => [id, i]));
  const items = ids
    .map((id) => ({ id, y: positions.get(id)?.y ?? originY }))
    .sort((a, b) => a.y - b.y || (orderIndex.get(a.id) ?? 0) - (orderIndex.get(b.id) ?? 0));
  let prevY = Number.NEGATIVE_INFINITY;
  for (const item of items) {
    const cur = positions.get(item.id);
    if (!cur) continue;
    let y = Math.max(originY, item.y);
    if (prevY !== Number.NEGATIVE_INFINITY && y < prevY + rowGap) {
      y = prevY + rowGap;
    }
    positions.set(item.id, { x: cur.x, y });
    prevY = y;
  }
}

function assignLanePositions(
  ordered: Map<number, string[]>,
  preds: Map<string, string[]>,
  originX: number,
  originY: number,
  colGap: number,
  rowGap: number,
  centerYOffset: number,
): Map<string, { x: number; y: number }> {
  const positions = new Map<string, { x: number; y: number }>();
  const layers = [...ordered.keys()].sort((a, b) => a - b);
  for (const lv of layers) {
    const ids = ordered.get(lv) ?? [];
    const x = originX + lv * colGap;
    ids.forEach((id, index) => {
      const ps = (preds.get(id) ?? []).filter((p) => positions.has(p));
      let y = originY + index * rowGap;
      if (ps.length === 1) {
        y = positions.get(ps[0])!.y;
      } else if (ps.length >= 2) {
        const sum = ps.reduce((s, p) => s + (positions.get(p)!.y + centerYOffset), 0);
        y = Math.round(sum / ps.length - centerYOffset);
      }
      positions.set(id, { x, y });
    });
    spreadSiblingGroups(ids, preds, positions, rowGap);
    resolveLayerCollisions(ids, positions, rowGap, originY);
  }
  return positions;
}

/**
 * 计算各节点左上角坐标（画布坐标系，与 FlowDesignerPage NODE_WIDTH 列间距对齐）。
 */
export function computeFlowAutoLayoutPositions(
  nodes: FlowLayoutNode[],
  edges: FlowLayoutEdge[],
  options: FlowAutoLayoutOptions = {},
): Map<string, { x: number; y: number }> {
  const colGap = options.colGap ?? 240;
  const rowGap = options.rowGap ?? 96;
  const originX = options.originX ?? 80;
  const originY = options.originY ?? 80;
  const centerYOffset = options.nodeCenterYOffset ?? 26;

  if (nodes.length === 0) return new Map();

  const { preds, succs, inDeg } = buildGraph(nodes, edges);
  const inputIds = nodes.filter((n) => n.type === 'input').map((n) => n.id);
  const layer = assignLayersKahn(nodes, preds, inDeg, succs, inputIds);
  const ordered = orderLayers(nodes, layer, preds, succs);
  return assignLanePositions(ordered, preds, originX, originY, colGap, rowGap, centerYOffset);
}

/** 正交折线（左→右）：先沿起点 Y 走，在目标列前的缝里再垂直拐入。 */
export function buildFlowOrthogonalPath(x1: number, y1: number, x2: number, y2: number): string {
  if (x2 <= x1 + 12) {
    const dx = Math.max(40, Math.abs(x2 - x1) * 0.45);
    const c1x = x1 + dx;
    const c2x = x2 - dx;
    return `M ${x1} ${y1} C ${c1x} ${y1}, ${c2x} ${y2}, ${x2} ${y2}`;
  }
  if (Math.abs(y2 - y1) < 1) {
    return `M ${x1} ${y1} L ${x2} ${y2}`;
  }
  const gutter = 28;
  const lo = x1 + 16;
  const hi = x2 - 16;
  const elbow = Math.round(Math.max(lo, Math.min(hi, x2 - gutter)));
  return `M ${x1} ${y1} L ${elbow} ${y1} L ${elbow} ${y2} L ${x2} ${y2}`;
}

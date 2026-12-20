/**
 * 数据流画布自动排版：按有向边拓扑分层（从左到右），同层节点纵向排序以减少连线交叉。
 */

export interface FlowLayoutNode {
  id: string
  type: string
}

export interface FlowLayoutEdge {
  from: string
  to: string
}

export interface FlowAutoLayoutOptions {
  colGap?: number
  rowGap?: number
  originX?: number
  originY?: number
  /** 节点垂直中心相对左上角的偏移（与画布 NODE_CENTER_Y 一致） */
  nodeCenterYOffset?: number
}

const TYPE_RANK: Record<string, number> = {
  input: 0,
  join: 1,
  union: 1,
  aggregate: 2,
  filter: 3,
  field: 3,
  row_filter: 3,
  dedupe: 3,
  output: 9,
}

function stableTypeRank(type: string): number {
  return TYPE_RANK[type] ?? 5
}

function buildGraph(nodes: FlowLayoutNode[], edges: FlowLayoutEdge[]) {
  const ids = new Set(nodes.map((n) => n.id))
  const preds = new Map<string, string[]>()
  const succs = new Map<string, string[]>()
  const inDeg = new Map<string, number>()

  for (const n of nodes) {
    preds.set(n.id, [])
    succs.set(n.id, [])
    inDeg.set(n.id, 0)
  }

  for (const e of edges) {
    if (!ids.has(e.from) || !ids.has(e.to) || e.from === e.to) continue
    preds.get(e.to)!.push(e.from)
    succs.get(e.from)!.push(e.to)
    inDeg.set(e.to, (inDeg.get(e.to) ?? 0) + 1)
  }

  return { preds, succs, inDeg }
}

/** 拓扑分层：layer = max(前驱层) + 1 */
function assignLayersKahn(
  nodes: FlowLayoutNode[],
  preds: Map<string, string[]>,
  inDeg: Map<string, number>,
  succs: Map<string, string[]>,
  inputIds: string[],
): Map<string, number> {
  const layer = new Map<string, number>()
  const deg = new Map(inDeg)
  const queue: string[] = []

  for (const n of nodes) {
    if ((deg.get(n.id) ?? 0) === 0) queue.push(n.id)
  }
  if (queue.length === 0) {
    for (const id of inputIds) queue.push(id)
  }
  for (const id of queue) {
    if (!layer.has(id)) layer.set(id, 0)
  }

  const q = [...queue]
  while (q.length > 0) {
    const id = q.shift()!
    const lv = layer.get(id) ?? 0
    for (const to of succs.get(id) ?? []) {
      const next = Math.max(layer.get(to) ?? 0, lv + 1)
      layer.set(to, next)
      deg.set(to, (deg.get(to) ?? 0) - 1)
      if (deg.get(to) === 0) q.push(to)
    }
  }

  for (const n of nodes) {
    if (!layer.has(n.id)) {
      const ps = preds.get(n.id) ?? []
      if (ps.length === 0) {
        layer.set(n.id, 0)
      } else {
        let m = 0
        for (const p of ps) m = Math.max(m, (layer.get(p) ?? 0) + 1)
        layer.set(n.id, m)
      }
    }
  }

  for (const n of nodes) {
    if (n.type !== 'output') continue
    let maxOther = 0
    for (const m of nodes) {
      if (m.id === n.id || m.type === 'output') continue
      maxOther = Math.max(maxOther, layer.get(m.id) ?? 0)
    }
    layer.set(n.id, maxOther + 1)
  }

  return layer
}

function initialLayerOrder(nodeIds: string[], nodeById: Map<string, FlowLayoutNode>): string[] {
  return [...nodeIds].sort((a, b) => {
    const na = nodeById.get(a)!
    const nb = nodeById.get(b)!
    const ta = stableTypeRank(na.type)
    const tb = stableTypeRank(nb.type)
    if (ta !== tb) return ta - tb
    return na.id.localeCompare(nb.id)
  })
}

function barycenterOrder(
  layerIds: string[],
  neighborIds: string[],
  indexInNeighbor: Map<string, number>,
): string[] {
  if (layerIds.length <= 1) return layerIds

  const scored = layerIds.map((id, idx) => {
    const neigh = neighborIds.filter((nid) => indexInNeighbor.has(nid))
    if (neigh.length === 0) return { id, score: idx }
    const sum = neigh.reduce((s, nid) => s + (indexInNeighbor.get(nid) ?? 0), 0)
    return { id, score: sum / neigh.length }
  })
  scored.sort((a, b) => a.score - b.score || a.id.localeCompare(b.id))
  return scored.map((x) => x.id)
}

function orderLayers(
  nodes: FlowLayoutNode[],
  layer: Map<string, number>,
  preds: Map<string, string[]>,
  succs: Map<string, string[]>,
): Map<number, string[]> {
  const byLayer = new Map<number, string[]>()
  for (const n of nodes) {
    const lv = layer.get(n.id) ?? 0
    const arr = byLayer.get(lv) ?? []
    arr.push(n.id)
    byLayer.set(lv, arr)
  }

  const nodeById = new Map(nodes.map((n) => [n.id, n]))
  const maxLayer = Math.max(0, ...byLayer.keys())
  const ordered = new Map<number, string[]>()

  for (const [lv, ids] of byLayer) {
    ordered.set(lv, initialLayerOrder(ids, nodeById))
  }

  const SWEEPS = 4
  for (let s = 0; s < SWEEPS; s++) {
    for (let lv = 1; lv <= maxLayer; lv++) {
      const ids = ordered.get(lv) ?? []
      const prev = ordered.get(lv - 1) ?? []
      const prevIndex = new Map(prev.map((id, i) => [id, i]))
      const flatPreds = [...new Set(ids.flatMap((id) => preds.get(id) ?? []))]
      ordered.set(lv, barycenterOrder(ids, flatPreds, prevIndex))
    }
    for (let lv = maxLayer - 1; lv >= 0; lv--) {
      const ids = ordered.get(lv) ?? []
      const next = ordered.get(lv + 1) ?? []
      const nextIndex = new Map(next.map((id, i) => [id, i]))
      const flatSuccs = [...new Set(ids.flatMap((id) => succs.get(id) ?? []))]
      ordered.set(lv, barycenterOrder(ids, flatSuccs, nextIndex))
    }
  }

  return ordered
}

/** 多入线节点（合并/关联）纵向对齐到上游节点中心 */
function alignMultiInputNodes(
  positions: Map<string, { x: number; y: number }>,
  nodes: FlowLayoutNode[],
  preds: Map<string, string[]>,
  centerYOffset: number,
): void {
  for (const n of nodes) {
    const ps = preds.get(n.id) ?? []
    if (ps.length < 2) continue
    const centers: number[] = []
    for (const p of ps) {
      const pos = positions.get(p)
      if (pos) centers.push(pos.y + centerYOffset)
    }
    if (centers.length < 2) continue
    const avg = centers.reduce((a, b) => a + b, 0) / centers.length
    const cur = positions.get(n.id)
    if (cur) positions.set(n.id, { x: cur.x, y: Math.round(avg - centerYOffset) })
  }
}

/**
 * 计算各节点左上角坐标（画布坐标系，与 FlowDesignerPage NODE_WIDTH 列间距对齐）。
 */
export function computeFlowAutoLayoutPositions(
  nodes: FlowLayoutNode[],
  edges: FlowLayoutEdge[],
  options: FlowAutoLayoutOptions = {},
): Map<string, { x: number; y: number }> {
  const colGap = options.colGap ?? 220
  const rowGap = options.rowGap ?? 76
  const originX = options.originX ?? 80
  const originY = options.originY ?? 80
  const centerYOffset = options.nodeCenterYOffset ?? 26

  if (nodes.length === 0) return new Map()

  const { preds, succs, inDeg } = buildGraph(nodes, edges)
  const inputIds = nodes.filter((n) => n.type === 'input').map((n) => n.id)
  const layer = assignLayersKahn(nodes, preds, inDeg, succs, inputIds)
  const ordered = orderLayers(nodes, layer, preds, succs)

  let maxCount = 0
  for (const ids of ordered.values()) maxCount = Math.max(maxCount, ids.length)

  const positions = new Map<string, { x: number; y: number }>()
  for (const [lv, ids] of ordered) {
    const n = ids.length
    const bandOffset = maxCount > 1 ? ((maxCount - n) * rowGap) / 2 : 0
    const x = originX + lv * colGap
    ids.forEach((id, row) => {
      positions.set(id, { x, y: originY + bandOffset + row * rowGap })
    })
  }

  alignMultiInputNodes(positions, nodes, preds, centerYOffset)

  return positions
}

/** 正交折线（左→右），用于分层排版后的连线展示 */
export function buildFlowOrthogonalPath(x1: number, y1: number, x2: number, y2: number): string {
  if (x2 <= x1 + 12) {
    const dx = Math.max(40, Math.abs(x2 - x1) * 0.45)
    const c1x = x1 + dx
    const c2x = x2 - dx
    return `M ${x1} ${y1} C ${c1x} ${y1}, ${c2x} ${y2}, ${x2} ${y2}`
  }
  const midX = Math.round(x1 + Math.max(32, (x2 - x1) * 0.5))
  return `M ${x1} ${y1} L ${midX} ${y1} L ${midX} ${y2} L ${x2} ${y2}`
}

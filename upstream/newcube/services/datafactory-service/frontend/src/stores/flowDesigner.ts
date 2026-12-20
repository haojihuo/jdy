import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { FlowEdge, FlowNode, FlowNodeType } from '../types/flow'
import type { FieldSchema } from '../types/fieldSchema'
import { getDefaultNodeName } from '../utils/nodeDefaultNames'

/** 由画布注入：根据节点 id 解析上游输出字段（清洗公式变量面板） */
export type NodeOutputSchemaResolver = (nodeId: string) => FieldSchema[]

const NODE_TYPES: FlowNodeType[] = ['input', 'join', 'union', 'aggregate', 'filter', 'field', 'row_filter', 'dedupe', 'output']

export interface LoadedFlowNodeRow {
  client_id: string
  type: string
  name: string
  pos_x?: number
  pos_y?: number
  config?: Record<string, unknown>
}

export interface LoadedFlowEdgeRow {
  client_id?: string
  from_client_id: string
  to_client_id: string
}

function newId(prefix: string): string {
  return `${prefix}_${Date.now()}_${Math.floor(Math.random() * 10000)}`
}

export const useFlowDesignerStore = defineStore('flowDesigner', () => {
  const flowName = ref('未命名数据准备')
  const nodes = ref<FlowNode[]>([])
  const edges = ref<FlowEdge[]>([])
  const selectedNodeId = ref<string | null>(null)

  /** 画布页注册：与 buildUpstreamPreviewShape 联动，禁止写死字段列表 */
  const outputSchemaResolver = ref<NodeOutputSchemaResolver | null>(null)

  const selectedNode = computed(() => nodes.value.find((n) => n.id === selectedNodeId.value) ?? null)

  function registerNodeOutputSchemaResolver(fn: NodeOutputSchemaResolver): void {
    outputSchemaResolver.value = fn
  }

  /**
   * 获取指定节点上游输出字段 schema（列名 + 推断类型），供清洗「计算字段」变量面板使用。
   */
  function getNodeOutputSchema(nodeId: string): FieldSchema[] {
    const fn = outputSchemaResolver.value
    if (!fn || !nodeId) return []
    try {
      return fn(nodeId)
    } catch {
      return []
    }
  }

  function addNode(type: FlowNodeType, name: string, x = 220, y = 120): FlowNode {
    const trimmed = name.trim()
    const displayName = (trimmed === '' ? getDefaultNodeName(type) : trimmed).slice(0, 128)
    const node: FlowNode = {
      id: newId('node'),
      type,
      name: displayName,
      x,
      y,
      status: 'normal',
      config: {},
    }
    nodes.value.push(node)
    selectedNodeId.value = node.id
    return node
  }

  function updateNodePosition(id: string, x: number, y: number): void {
    const node = nodes.value.find((n) => n.id === id)
    if (!node) return
    node.x = x
    node.y = y
  }

  function selectNode(id: string | null): void {
    selectedNodeId.value = id
  }

  function linkNodes(from: string, to: string): void {
    if (from === to) return
    const existed = edges.value.some((e) => e.from === from && e.to === to)
    if (existed) return
    edges.value.push({ id: newId('edge'), from, to })
  }

  function removeNode(id: string): void {
    nodes.value = nodes.value.filter((n) => n.id !== id)
    edges.value = edges.value.filter((e) => e.from !== id && e.to !== id)
    if (selectedNodeId.value === id) selectedNodeId.value = null
  }

  /** 按边 id 删除一条连线（画布 Delete / 程序调用） */
  function removeEdgeById(edgeId: string): void {
    edges.value = edges.value.filter((e) => e.id !== edgeId)
  }

  /** 与后端 flow_name 一致，最长 128，空则回退默认名 */
  function setFlowName(name: string): void {
    const t = name.trim()
    if (t === '') {
      flowName.value = '未命名数据准备'
      return
    }
    flowName.value = t.length > 128 ? t.slice(0, 128) : t
  }

  function normalizeNodeType(t: string): FlowNodeType {
    return NODE_TYPES.includes(t as FlowNodeType) ? (t as FlowNodeType) : 'filter'
  }

  /** 新建 / 无 flowId：清空画布与标题 */
  function resetToNewFlow(): void {
    flowName.value = '未命名数据准备'
    nodes.value = []
    edges.value = []
    selectedNodeId.value = null
  }

  /** GET 详情接口回显：覆盖 nodes / edges / flowName */
  function applyLoadedFlow(payload: {
    flow_name: string
    nodes: LoadedFlowNodeRow[]
    edges: LoadedFlowEdgeRow[]
  }): void {
    setFlowName(payload.flow_name || '未命名数据准备')
    nodes.value = payload.nodes.map((n): FlowNode => {
      const t = normalizeNodeType(String(n.type || ''))
      const raw = String(n.name ?? '').trim()
      const displayName = raw === '' ? getDefaultNodeName(t) : raw.slice(0, 128)
      return {
        id: String(n.client_id),
        type: t,
        name: displayName,
        x: typeof n.pos_x === 'number' ? n.pos_x : 0,
        y: typeof n.pos_y === 'number' ? n.pos_y : 0,
        status: 'normal',
        config: n.config && typeof n.config === 'object' ? { ...n.config } : {},
      }
    })
    edges.value = payload.edges.map(
      (e): FlowEdge => ({
        id: e.client_id && String(e.client_id).trim() !== '' ? String(e.client_id) : newId('edge'),
        from: String(e.from_client_id),
        to: String(e.to_client_id),
      }),
    )
    selectedNodeId.value = null
  }

  return {
    flowName,
    nodes,
    edges,
    selectedNodeId,
    selectedNode,
    registerNodeOutputSchemaResolver,
    getNodeOutputSchema,
    addNode,
    updateNodePosition,
    selectNode,
    linkNodes,
    removeNode,
    removeEdgeById,
    setFlowName,
    resetToNewFlow,
    applyLoadedFlow,
  }
})


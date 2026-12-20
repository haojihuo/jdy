import type { FlowEdge, FlowNode, FlowNodeType } from '../types/flow';
import { getDefaultNodeName } from './nodeDefaultNames';

/**
 * 画布上一个节点长什么样、连线从哪儿到哪儿。
 *
 * 从设计器的 useDesignerCanvas 里抽出来的纯函数部分：AI 工作台要用同一套几何和
 * 标题规则画一张只读的预览画布，但它不需要（也不该有）拖拽、连线、删除那一整套交互。
 * 抄一份的话两边迟早对不上 —— 节点宽度改了 8px，预览里的连线就会插在卡片中间。
 */

export const NODE_WIDTH = 160;

export const NODE_HEIGHT = 52;

/** 连线接在卡片竖直中点上 */
export const NODE_CENTER_Y = 26;

export type FlowCanvasBounds = {
  minX: number;
  minY: number;
  maxX: number;
  maxY: number;
  width: number;
  height: number;
};

export type FlowCanvasEdgeLine = {
  id: string;
  x1: number;
  y1: number;
  x2: number;
  y2: number;
  fromId: string;
  toId: string;
};

export function computeFlowCanvasBounds(nodes: FlowNode[]): FlowCanvasBounds {
  if (!nodes.length) return { minX: 0, minY: 0, maxX: 1000, maxY: 700, width: 1000, height: 700 };

  const minX = Math.min(...nodes.map((n) => n.x)) - 80;
  const minY = Math.min(...nodes.map((n) => n.y)) - 80;
  const maxX = Math.max(...nodes.map((n) => n.x)) + NODE_WIDTH + 80;
  const maxY = Math.max(...nodes.map((n) => n.y)) + NODE_HEIGHT + 80;

  return {
    minX,
    minY,
    maxX,
    maxY,
    width: Math.max(300, maxX - minX),
    height: Math.max(220, maxY - minY),
  };
}

/** 坐标是相对边线图层（它自己就摆在 bounds 的左上角）算的 */
export function computeFlowEdgeLines(
  nodes: FlowNode[],
  edges: FlowEdge[],
  box: { left: number; top: number },
): FlowCanvasEdgeLine[] {
  const lines: FlowCanvasEdgeLine[] = [];

  for (const edge of edges) {
    const from = nodes.find((n) => n.id === edge.from);
    const to = nodes.find((n) => n.id === edge.to);
    if (!from || !to) continue;

    lines.push({
      id: edge.id,
      x1: from.x + NODE_WIDTH - box.left,
      y1: from.y + NODE_CENTER_Y - box.top,
      x2: to.x - box.left,
      y2: to.y + NODE_CENTER_Y - box.top,
      fromId: from.id,
      toId: to.id,
    });
  }

  return lines;
}

export function displayNodeTitle(node: FlowNode): string {
  const name = (node.name ?? '').trim();
  return name === '' ? getDefaultNodeName(node.type) : node.name;
}

const NODE_SUB_LABELS: Record<FlowNodeType, string> = {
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

/** 输出节点显示它产出的数据集名（和下方配置同步），没填就退回类型说明 */
export function nodeCanvasSubtitle(node: FlowNode): string {
  if (node.type === 'output') {
    const config = node.config as Record<string, unknown> | null | undefined;
    let raw = '';

    if (config && typeof config === 'object') {
      if (
        Object.hasOwn(config, 'output_dataset_name') &&
        typeof config.output_dataset_name === 'string'
      ) {
        raw = config.output_dataset_name;
      } else if (typeof config.outputDatasetName === 'string') {
        raw = config.outputDatasetName;
      }
    }

    if (raw.trim() !== '') return raw.trim();
  }

  return (NODE_SUB_LABELS as Record<string, string>)[node.type] ?? '';
}

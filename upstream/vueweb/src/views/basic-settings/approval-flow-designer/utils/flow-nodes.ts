import type { FlowNode } from '../types';

/**
 * 去掉画布上无法渲染的坏节点。
 * 删条件分支时如果只剩空壳（没有 branches），主链上会只留下一个去不掉的 +。
 */
export function pruneBrokenFlowNodes(nodes: FlowNode[]): void {
  for (let i = nodes.length - 1; i >= 0; i -= 1) {
    const node = nodes[i];
    if (!node || (node.type !== 'approval' && node.type !== 'condition')) {
      nodes.splice(i, 1);
    } else if (node.type === 'condition') {
      if (!Array.isArray(node.branches) || node.branches.length === 0) {
        nodes.splice(i, 1);
      } else {
        node.branches.forEach((branch) => {
          if (!Array.isArray(branch.children)) {
            branch.children = [];
          }
          pruneBrokenFlowNodes(branch.children);
        });
      }
    }
  }
}

import { describe, expect, it } from 'vitest';
import type { ConditionNode, FlowNode } from '../types';
import { pruneBrokenFlowNodes } from './flow-nodes';

function approval(id: string): FlowNode {
  return { id, type: 'approval' } as FlowNode;
}

function condition(id: string, branches: ConditionNode['branches']): ConditionNode {
  return { id, type: 'condition', name: '条件分支', branches };
}

describe('pruneBrokenFlowNodes', () => {
  it('drops condition shells that have no branches', () => {
    const nodes: FlowNode[] = [
      approval('a'),
      { id: 'ghost', type: 'condition', name: '条件分支' } as FlowNode,
      approval('b'),
    ];
    pruneBrokenFlowNodes(nodes);
    expect(nodes.map((n) => n.id)).toEqual(['a', 'b']);
  });

  it('drops condition nodes with an empty branch list', () => {
    const nodes: FlowNode[] = [approval('a'), condition('ghost', []), approval('b')];
    pruneBrokenFlowNodes(nodes);
    expect(nodes.map((n) => n.id)).toEqual(['a', 'b']);
  });

  it('keeps a normal condition and prunes broken children inside branches', () => {
    const nodes: FlowNode[] = [
      condition('c', [
        {
          id: 'b1',
          name: '条件1',
          priority: 1,
          isDefault: false,
          condition: { logic: 'all', rules: [] },
          children: [approval('inner'), { id: 'bad', type: 'condition', name: 'x' } as FlowNode],
        },
        {
          id: 'b2',
          name: '条件2',
          priority: 2,
          isDefault: false,
          condition: { logic: 'all', rules: [] },
          children: [],
        },
      ]),
    ];
    pruneBrokenFlowNodes(nodes);
    expect(nodes).toHaveLength(1);
    expect((nodes[0] as ConditionNode).branches[0].children.map((n) => n.id)).toEqual(['inner']);
  });
});

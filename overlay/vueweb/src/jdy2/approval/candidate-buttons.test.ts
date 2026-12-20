import { describe, expect, it } from 'vitest';
import { candidateButtonState, emptyCandidateButtons } from './candidate-buttons';

const node = (id: string, buttons: unknown[]) => ({ id, type: 'approval', name: `节点${id}`, buttons });
const flow = [
  node('n1', [
    { key: 'transfer', label: '转交', enabled: true, candidates: [] },
    { key: 'addSign', label: '加签', enabled: true, candidates: [{ user_id: 9 }] },
  ]),
  {
    id: 'c1',
    type: 'condition',
    branches: [{ children: [node('n2', [{ key: 'addSign', label: '请人看看', enabled: true }, { key: 'transfer', enabled: false }])] }],
  },
];

describe('transfer / add-sign without people', () => {
  it('designer lists every enabled button with nobody picked, including inside branches', () => {
    expect(emptyCandidateButtons(flow)).toEqual(['「节点n1」的转交', '「节点n2」的请人看看']);
    expect(emptyCandidateButtons([])).toEqual([]);
  });

  it('approver side tells off / set / empty apart', () => {
    const snap = { nodes: flow };
    expect(candidateButtonState(snap, 'n1', 'transfer')).toBe('empty');
    expect(candidateButtonState(snap, 'n1', 'addSign')).toBe('set');
    expect(candidateButtonState(snap, 'n2', 'transfer')).toBe('off');
    expect(candidateButtonState(snap, 'n2', 'addSign')).toBe('empty');
    expect(candidateButtonState(snap, 'nx', 'addSign')).toBe('off');
    expect(candidateButtonState(null, 'n1', 'transfer')).toBe('off');
  });
});

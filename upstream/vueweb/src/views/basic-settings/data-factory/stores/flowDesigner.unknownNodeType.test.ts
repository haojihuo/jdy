import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it } from 'vitest';
import { isSupportedFlowNodeType } from '../types/flow';
import { isColumnSettingNodeType } from '../utils/columnSettingNodeType';
import { useFlowDesignerStore } from './flowDesigner';

/** ? useDesignerPersist.buildSavePayload ? type: n.type ?? */
function savePayloadTypes(store: ReturnType<typeof useFlowDesignerStore>): string[] {
  return store.nodes.map((n) => n.type);
}

describe('DF-010 unknown node type', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  it('keeps canonical types and field alias unchanged', () => {
    const store = useFlowDesignerStore();
    store.applyLoadedFlow({
      flow_name: 'ok',
      nodes: [
        { client_id: 'a', type: 'filter', name: '??', pos_x: 0, pos_y: 0 },
        { client_id: 'b', type: 'join', name: '??', pos_x: 1, pos_y: 0 },
        { client_id: 'c', type: 'union', name: '??', pos_x: 2, pos_y: 0 },
        { client_id: 'd', type: 'field', name: '???', pos_x: 3, pos_y: 0 },
      ],
      edges: [],
    });
    expect(store.nodes.map((n) => n.type)).toEqual(['filter', 'join', 'union', 'field']);
    expect(isColumnSettingNodeType('filter')).toBe(true);
    expect(isColumnSettingNodeType('field')).toBe(true);
    expect(isSupportedFlowNodeType('field')).toBe(true);
    expect(isSupportedFlowNodeType('filter')).toBe(true);
    expect(isSupportedFlowNodeType('join')).toBe(true);
  });

  it('does not rewrite unknown types to filter', () => {
    const store = useFlowDesignerStore();
    store.applyLoadedFlow({
      flow_name: 'bad',
      nodes: [
        { client_id: 'u1', type: '__df_unknown_node__', name: '??', pos_x: 0, pos_y: 0 },
        { client_id: 'u2', type: 'filter_typo', name: '??', pos_x: 1, pos_y: 0 },
      ],
      edges: [],
    });
    expect(store.nodes[0]?.type).toBe('__df_unknown_node__');
    expect(store.nodes[1]?.type).toBe('filter_typo');
    expect(store.nodes[0]?.type).not.toBe('filter');
    expect(store.nodes[1]?.type).not.toBe('filter');
    expect(store.nodes[0]?.status).toBe('error');
    expect(store.nodes[1]?.status).toBe('error');
    expect(isColumnSettingNodeType(store.nodes[0]?.type)).toBe(false);
    expect(isColumnSettingNodeType(store.nodes[1]?.type)).toBe(false);
    expect(isSupportedFlowNodeType(String(store.nodes[0]?.type))).toBe(false);
    expect(isSupportedFlowNodeType('__df_unknown_node__')).toBe(false);
  });

  it('load then save payload keeps unknown and never becomes filter', () => {
    const store = useFlowDesignerStore();
    store.applyLoadedFlow({
      flow_name: 'roundtrip',
      nodes: [
        { client_id: 'in1', type: 'input', name: 'In', pos_x: 0, pos_y: 0 },
        { client_id: 'x1', type: '__df_unknown_node__', name: '??', pos_x: 1, pos_y: 0 },
        { client_id: 'out1', type: 'output', name: 'Out', pos_x: 2, pos_y: 0 },
      ],
      edges: [
        { from_client_id: 'in1', to_client_id: 'x1' },
        { from_client_id: 'x1', to_client_id: 'out1' },
      ],
    });
    const types = savePayloadTypes(store);
    expect(types).toEqual(['input', '__df_unknown_node__', 'output']);
    expect(types).not.toContain('filter');
    const unknown = store.nodes.find((n) => n.id === 'x1');
    expect(unknown?.status).toBe('error');
  });
});

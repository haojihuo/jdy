import { describe, expect, it } from 'vitest';
import type { PickerDepartmentNode } from '../types';
import {
  buildDescendantIdMap,
  isCoveredBySelectedAncestor,
  pruneCoveredDepartmentIds,
} from './dept-descendant';

const tree: PickerDepartmentNode[] = [
  {
    id: 'co',
    name: '公司',
    parentId: null,
    children: [
      {
        id: 'tech-a',
        name: '技术a',
        parentId: 'co',
        children: [{ id: 'go', name: 'go开发组', parentId: 'tech-a' }],
      },
      { id: 'tech-b', name: '技术b', parentId: 'co' },
    ],
  },
];

describe('dept descendants', () => {
  it('buildDescendantIdMap 列出子孙不含自身', () => {
    const map = buildDescendantIdMap(tree);
    expect([...map.get('tech-a')!].sort()).toEqual(['go']);
    expect(map.get('go')?.size).toBe(0);
    expect([...map.get('co')!].sort()).toEqual(['go', 'tech-a', 'tech-b']);
  });

  it('勾了含下级后，已被上级覆盖的已选要摘掉', () => {
    const map = buildDescendantIdMap(tree);
    expect(pruneCoveredDepartmentIds(['tech-a', 'go', 'tech-b'], map)).toEqual([
      'tech-a',
      'tech-b',
    ]);
  });

  it('下级被选中的上级覆盖时不可再点', () => {
    const map = buildDescendantIdMap(tree);
    expect(isCoveredBySelectedAncestor('go', ['tech-a'], map)).toBe(true);
    expect(isCoveredBySelectedAncestor('tech-b', ['tech-a'], map)).toBe(false);
    expect(isCoveredBySelectedAncestor('tech-a', ['tech-a'], map)).toBe(false);
  });
});

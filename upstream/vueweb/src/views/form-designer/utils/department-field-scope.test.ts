import { describe, expect, it, vi } from 'vitest';
import {
  type PickerDepartmentNode,
  applyAllowSelectParent,
  filterDepartmentTreeByScope,
  flattenSelectableDepartmentNodes,
} from '@/features/department-picker';
import { resolveDepartmentFieldCandidates } from './department-field-utils';

vi.mock('@/utils/storage', () => ({ localStg: { get: () => null } }));

vi.mock('@/store/modules/auth', () => ({
  useAuthStore: () => ({
    userInfo: { userId: '', mobile: '' },
  }),
}));

vi.mock('@/service/api/org', () => ({
  fetchOrgMembers: vi.fn(),
}));

const sampleTree: PickerDepartmentNode[] = [
  {
    id: '1',
    name: '公司',
    parentId: null,
    path: '公司',
    hasChildren: true,
    children: [
      {
        id: '2',
        name: '人事部',
        parentId: '1',
        path: '公司/人事部',
        hasChildren: true,
        children: [
          {
            id: '3',
            name: '招聘组',
            parentId: '2',
            path: '公司/人事部/招聘组',
            hasChildren: false,
          },
        ],
      },
      {
        id: '4',
        name: '研发部',
        parentId: '1',
        path: '公司/研发部',
        hasChildren: true,
        children: [
          {
            id: '5',
            name: '前端组',
            parentId: '4',
            path: '公司/研发部/前端组',
            hasChildren: false,
          },
        ],
      },
    ],
  },
];

function candidateIds(input: {
  scope?: string;
  allowSelectParent?: boolean;
  currentDepartmentId?: string | null;
  tree?: PickerDepartmentNode[];
}): string[] {
  return resolveDepartmentFieldCandidates({
    tree: input.tree ?? sampleTree,
    specialSettings: {
      scope: input.scope ?? 'all',
      allowSelectParent: input.allowSelectParent,
    },
    currentDepartmentId: input.currentDepartmentId,
  }).map((dept) => dept.id);
}

describe('department field candidate scope', () => {
  it('disables only ancestors of the current department when allowSelectParent is off', () => {
    expect(candidateIds({ allowSelectParent: false, currentDepartmentId: '2' })).toEqual([
      '2',
      '3',
      '4',
      '5',
    ]);
  });

  it('keeps the current department, its descendants and other non-leaf branches selectable', () => {
    const ids = candidateIds({ allowSelectParent: false, currentDepartmentId: '3' });
    expect(ids).toEqual(['3', '4', '5']);
    expect(ids).not.toContain('1');
    expect(ids).not.toContain('2');
  });

  it('does not disable anyone when the current department is the tree root', () => {
    expect(candidateIds({ allowSelectParent: false, currentDepartmentId: '1' })).toEqual([
      '1',
      '2',
      '3',
      '4',
      '5',
    ]);
  });

  it('does not add the ancestor restriction when allowSelectParent is enabled', () => {
    expect(candidateIds({ allowSelectParent: true, currentDepartmentId: '2' })).toEqual([
      '1',
      '2',
      '3',
      '4',
      '5',
    ]);
  });

  it('still limits candidates to the current department and its descendants', () => {
    expect(
      candidateIds({
        scope: 'current_and_sub',
        allowSelectParent: false,
        currentDepartmentId: '2',
      }),
    ).toEqual(['2', '3']);
    expect(
      candidateIds({
        scope: 'current',
        allowSelectParent: false,
        currentDepartmentId: '2',
      }),
    ).toEqual(['2']);
  });

  it('blocks every new choice when the current department cannot be located', () => {
    expect(candidateIds({ allowSelectParent: false, currentDepartmentId: null })).toEqual([]);
    expect(candidateIds({ allowSelectParent: false })).toEqual([]);
    expect(candidateIds({ allowSelectParent: false, currentDepartmentId: 'missing' })).toEqual([]);
    expect(candidateIds({ allowSelectParent: true, currentDepartmentId: null })).toEqual([
      '1',
      '2',
      '3',
      '4',
      '5',
    ]);
  });

  it('uses the full tree for ancestors and matches the picker dialog pipeline', () => {
    const currentDepartmentId = '2';
    const scoped = filterDepartmentTreeByScope(sampleTree, 'all', currentDepartmentId);
    const marked = applyAllowSelectParent(scoped, false, {
      currentDepartmentId,
      ancestorSourceTree: sampleTree,
    });
    expect(flattenSelectableDepartmentNodes(marked).map((dept) => dept.id)).toEqual(
      candidateIds({ allowSelectParent: false, currentDepartmentId }),
    );
    const company = marked[0];
    expect(company?.disabled).toBe(true);
    expect(company?.children?.map((dept) => dept.id)).toEqual(['2', '4']);
  });

  it('keeps existing disabled flags and children of forbidden ancestors', () => {
    const tree: PickerDepartmentNode[] = structuredClone(sampleTree);
    const research = tree[0]?.children?.[1];
    if (research) research.disabled = true;
    const marked = applyAllowSelectParent(filterDepartmentTreeByScope(tree, 'all', '2'), false, {
      currentDepartmentId: '2',
      ancestorSourceTree: tree,
    });
    expect(marked[0]?.disabled).toBe(true);
    expect(marked[0]?.children?.[0]?.disabled).toBeUndefined();
    expect(marked[0]?.children?.[1]?.disabled).toBe(true);
    expect(marked[0]?.children?.[1]?.children?.[0]?.disabled).toBeUndefined();
    expect(flattenSelectableDepartmentNodes(marked).map((dept) => dept.id)).toEqual([
      '2',
      '3',
      '5',
    ]);
  });
});

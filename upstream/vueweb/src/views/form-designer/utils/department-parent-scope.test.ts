import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createDepartmentPickerStore } from '@/features/department-picker/composables/use-department-picker';
import { flattenDepartmentTree } from '@/features/department-picker/service/department-api';
import {
  applyDepartmentFieldRules,
  isNewDepartmentSelectionAllowed,
  restrictParentDepartments,
} from '@/features/department-picker/service/department-parent-rule';
import type {
  DepartmentPickerScope,
  PickerDepartmentNode,
} from '@/features/department-picker/types';
import type { PersistedFieldSchema } from '../types/schema';
import { flattenFields, inflateFields } from './schema-state';
import { resolvePrimaryDepartmentFromMember, retainAllowedDepartments } from './department-primary';

const tree: PickerDepartmentNode[] = [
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
            hasChildren: true,
            children: [
              { id: '6', name: '实习组', parentId: '3', path: '公司/人事部/招聘组/实习组' },
            ],
          },
        ],
      },
      {
        id: '4',
        name: '研发部',
        parentId: '1',
        path: '公司/研发部',
        hasChildren: true,
        children: [{ id: '5', name: '前端组', parentId: '4', path: '公司/研发部/前端组' }],
      },
    ],
  },
];

function selectableIds(nodes: PickerDepartmentNode[]): string[] {
  const ids: string[] = [];
  const walk = (list: PickerDepartmentNode[]) => {
    for (const node of list) {
      if (!node.disabled) ids.push(node.id);
      if (node.children?.length) walk(node.children);
    }
  };
  walk(nodes);
  return ids;
}

function findNode(nodes: PickerDepartmentNode[], id: string): PickerDepartmentNode | undefined {
  for (const node of nodes) {
    if (node.id === id) return node;
    const child = node.children?.length ? findNode(node.children, id) : undefined;
    if (child) return child;
  }
  return undefined;
}

test('disables only ancestors and keeps the current department, descendants and other branches', () => {
  const restricted = restrictParentDepartments(tree, false, {
    currentDepartmentId: '3',
    ancestorSourceTree: tree,
  });
  assert.equal(restricted.unresolved, false);
  assert.deepEqual(selectableIds(restricted.tree), ['3', '6', '4', '5']);
  const company = findNode(restricted.tree, '1');
  const hr = findNode(restricted.tree, '2');
  assert.equal(company?.disabled, true);
  assert.equal(hr?.disabled, true);
  assert.deepEqual(
    hr?.children?.map((node) => node.id),
    ['3'],
  );
  assert.equal(findNode(restricted.tree, '3')?.disabled, undefined);
  assert.equal(findNode(restricted.tree, '4')?.disabled, undefined);
});

test('keeps a root department selectable because it has no ancestors', () => {
  const restricted = restrictParentDepartments(tree, false, { currentDepartmentId: '1' });
  assert.equal(restricted.unresolved, false);
  assert.deepEqual(selectableIds(restricted.tree), ['1', '2', '3', '6', '4', '5']);
});

test('does not restrict departments when allowSelectParent stays enabled', () => {
  const restricted = restrictParentDepartments(tree, true, { currentDepartmentId: '3' });
  assert.equal(restricted.unresolved, false);
  assert.deepEqual(selectableIds(restricted.tree), ['1', '2', '3', '6', '4', '5']);
  const missing = restrictParentDepartments(tree, true, { currentDepartmentId: null });
  assert.equal(missing.unresolved, false);
  assert.deepEqual(selectableIds(missing.tree), ['1', '2', '3', '6', '4', '5']);
});

test('blocks new choices when the current department is missing or outside the tree', () => {
  for (const currentDepartmentId of [null, 'missing']) {
    const restricted = restrictParentDepartments(tree, false, { currentDepartmentId });
    assert.equal(restricted.unresolved, true);
    assert.deepEqual(selectableIds(restricted.tree), []);
    assert.equal(findNode(restricted.tree, '5')?.disabled, true);
    assert.deepEqual(
      findNode(restricted.tree, '4')?.children?.map((node) => node.id),
      ['5'],
    );
  }
});

test('dropdown search and the full dialog use the same selectable departments', () => {
  const restricted = restrictParentDepartments(tree, false, { currentDepartmentId: '3' });
  const allowed = selectableIds(restricted.tree);
  const searched = allowed.filter((id) => {
    const node = findNode(restricted.tree, id);
    return `${node?.name ?? ''}${node?.path ?? ''}`.includes('招聘') || node?.name === '研发部';
  });
  assert.deepEqual(searched, ['3', '6', '4']);
  assert.equal(isNewDepartmentSelectionAllowed(restricted.tree, '1'), false);
  assert.equal(isNewDepartmentSelectionAllowed(restricted.tree, '2'), false);
  assert.equal(isNewDepartmentSelectionAllowed(restricted.tree, '3'), true);
  assert.equal(isNewDepartmentSelectionAllowed(restricted.tree, '4'), true);
});

function selectLikePicker(
  nodes: PickerDepartmentNode[],
  selected: string[],
  input: { id: string; multiple: boolean },
): string[] {
  if (!isNewDepartmentSelectionAllowed(nodes, input.id)) return selected;
  if (!input.multiple) return [input.id];
  return selected.includes(input.id) ? selected : [...selected, input.id];
}

test('selection entry rejects disabled ancestors for single and multiple selection', () => {
  const nodes = restrictParentDepartments(tree, false, { currentDepartmentId: '3' }).tree;
  assert.deepEqual(selectLikePicker(nodes, [], { id: '1', multiple: false }), []);
  assert.deepEqual(selectLikePicker(nodes, [], { id: '3', multiple: false }), ['3']);
  assert.deepEqual(selectLikePicker(nodes, ['3'], { id: '2', multiple: false }), ['3']);
  assert.deepEqual(selectLikePicker(nodes, ['3'], { id: '1', multiple: true }), ['3']);
  assert.deepEqual(selectLikePicker(nodes, ['3'], { id: '4', multiple: true }), ['3', '4']);
  assert.deepEqual(
    selectableIds(nodes).filter((id) => isNewDepartmentSelectionAllowed(nodes, id)),
    ['3', '6', '4', '5'],
  );

  const picker = readFileSync(
    fileURLToPath(
      new URL(
        '../../../features/department-picker/composables/use-department-picker.ts',
        import.meta.url,
      ),
    ),
    'utf8',
  );
  const selectStart = picker.indexOf('function selectDepartment');
  const deselectStart = picker.indexOf('function deselectDepartment');
  const selectAllStart = picker.indexOf('function setSelectAll');
  const clearStart = picker.indexOf('function clearSelected');
  assert.match(picker.slice(selectStart, deselectStart), /isNewDepartmentSelectionAllowed/);
  assert.doesNotMatch(
    picker.slice(deselectStart, selectAllStart),
    /isNewDepartmentSelectionAllowed/,
  );
  assert.match(
    picker.slice(0, selectStart),
    /isNewDepartmentSelectionAllowed\(state\.tree, dept\.id\)/,
  );
  assert.match(picker.slice(clearStart, clearStart + 120), /selectedIds = \[\]/);

  const dialog = readFileSync(
    fileURLToPath(
      new URL('../../../features/department-picker/components/dept-tree.vue', import.meta.url),
    ),
    'utf8',
  );
  const clickStart = dialog.indexOf('function onNodeClick');
  const checkStart = dialog.indexOf('function onCheckChange');
  assert.match(dialog.slice(clickStart, checkStart), /isNodeDisabled/);
  assert.match(dialog.slice(checkStart, dialog.indexOf('function focusSearch')), /isNodeDisabled/);
});

test('uses primary_dept_id before an explicit primary mark and does not guess', () => {
  assert.deepEqual(
    resolvePrimaryDepartmentFromMember({
      primary_dept_id: 11,
      primary_department_name: '01-1',
      departments: [{ dept_id: 99, dept_name: '其他', is_primary: true }],
    }),
    { id: '11', name: '01-1' },
  );
  assert.deepEqual(
    resolvePrimaryDepartmentFromMember({
      primary_dept_id: null,
      departments: [
        { dept_id: 8, dept_name: '其他', is_primary: false },
        { dept_id: 11, dept_name: '01-1', is_primary: true },
      ],
    }),
    { id: '11', name: '01-1' },
  );
  assert.equal(
    resolvePrimaryDepartmentFromMember({
      primary_dept_id: null,
      departments: [
        { dept_id: 11, dept_name: '01-1', is_primary: true },
        { dept_id: 12, dept_name: '01-2', is_primary: true },
      ],
    }),
    null,
  );
  assert.equal(
    resolvePrimaryDepartmentFromMember({
      primary_dept_id: null,
      departments: [{ dept_id: 11, dept_name: '01-1', is_primary: false }],
    }),
    null,
  );
  assert.equal(resolvePrimaryDepartmentFromMember(null), null);
});

test('does not clear an existing department while loading, readonly, or unresolved', () => {
  const selected = [{ id: '1', name: '公司' }];
  assert.deepEqual(retainAllowedDepartments(selected, [], { loading: true }), selected);
  assert.deepEqual(retainAllowedDepartments(selected, [], { readonly: true }), selected);
  assert.deepEqual(retainAllowedDepartments(selected, [], { unresolved: true }), selected);
  assert.deepEqual(retainAllowedDepartments(selected, ['3'], {}), []);
  assert.deepEqual(
    retainAllowedDepartments(
      [
        { id: '1', name: '公司' },
        { id: '3', name: '招聘组' },
      ],
      ['3', '4'],
      {},
    ),
    [{ id: '3', name: '招聘组' }],
  );
});

test('keeps allowSelectParent false through save and reload for both department fields', () => {
  for (const type of ['department_picker', 'department_multi'] as const) {
    const loaded = inflateFields([
      {
        id: 'dept',
        parentId: null,
        order: 1,
        code: 'field_1',
        label: '部门',
        type,
        typeLabel: '部门',
        layoutSpan: '1/3',
        effectiveSpan: '1/3',
        required: false,
        readonly: false,
        visible: true,
        description: '',
        subformWidth: 'standard',
        tabId: null,
        specialSettings: { scope: 'all', allowSelectParent: false },
      } as PersistedFieldSchema,
    ]);
    assert.equal(loaded[0]?.specialSettings.allowSelectParent, false);
    const saved = flattenFields(loaded);
    assert.equal(saved[0]?.specialSettings.allowSelectParent, false);
    const reloaded = inflateFields(saved);
    assert.equal(reloaded[0]?.specialSettings.allowSelectParent, false);
  }
});

function openScopedPicker(
  scope: DepartmentPickerScope,
  currentDepartmentId: string | null,
  allowSelectParent: boolean,
) {
  const applied = applyDepartmentFieldRules({
    tree,
    scope,
    currentDepartmentId,
    allowSelectParent,
  });
  const store = createDepartmentPickerStore();
  store.state.multiple = true;
  store.state.maxSelection = null;
  store.state.scopeUnresolved = applied.unresolved;
  store.state.tree = applied.tree;
  store.state.flat = flattenDepartmentTree(applied.tree);
  return { applied, store };
}

test('current scope keeps only the current department', () => {
  const applied = applyDepartmentFieldRules({
    tree,
    scope: 'current',
    currentDepartmentId: '2',
    allowSelectParent: true,
  });
  assert.equal(applied.unresolved, false);
  assert.deepEqual(selectableIds(applied.tree), ['2']);
  assert.equal(applied.tree[0]?.children, undefined);
});

test('current and subordinate scope keeps the department and nested children only', () => {
  for (const allowSelectParent of [true, false]) {
    const applied = applyDepartmentFieldRules({
      tree,
      scope: 'current_and_sub',
      currentDepartmentId: '2',
      allowSelectParent,
    });
    assert.equal(applied.unresolved, false);
    assert.deepEqual(selectableIds(applied.tree), ['2', '3', '6']);
    assert.equal(findNode(applied.tree, '1'), undefined);
    assert.equal(findNode(applied.tree, '4'), undefined);
  }
});

test('a root department uses its own subtree instead of bypassing the scope', () => {
  const withChildren = applyDepartmentFieldRules({
    tree,
    scope: 'current_and_sub',
    currentDepartmentId: '1',
    allowSelectParent: true,
  });
  assert.equal(withChildren.unresolved, false);
  assert.deepEqual(selectableIds(withChildren.tree), ['1', '2', '3', '6', '4', '5']);
  const onlyRoot = applyDepartmentFieldRules({
    tree,
    scope: 'current',
    currentDepartmentId: '1',
    allowSelectParent: false,
  });
  assert.deepEqual(selectableIds(onlyRoot.tree), ['1']);
  assert.equal(onlyRoot.tree[0]?.children, undefined);
});

test('a restricted scope does not fall back to the full tree when the current department is missing', () => {
  for (const currentDepartmentId of [null, '   ', 'missing']) {
    for (const scope of ['current', 'current_and_sub'] as const) {
      for (const allowSelectParent of [true, false]) {
        const applied = applyDepartmentFieldRules({
          tree,
          scope,
          currentDepartmentId,
          allowSelectParent,
        });
        assert.equal(applied.unresolved, true);
        assert.deepEqual(selectableIds(applied.tree), []);
        assert.deepEqual(
          retainAllowedDepartments([{ id: '4', name: '研发部' }], [], {
            unresolved: applied.unresolved,
          }),
          [{ id: '4', name: '研发部' }],
        );
      }
    }
  }
  const allDepartments = applyDepartmentFieldRules({
    tree,
    scope: 'all',
    currentDepartmentId: null,
    allowSelectParent: true,
  });
  assert.equal(allDepartments.unresolved, false);
  assert.deepEqual(selectableIds(allDepartments.tree), ['1', '2', '3', '6', '4', '5']);
});

test('a resolved scope removes out-of-range values while an unresolved empty scope does not', () => {
  const resolved = applyDepartmentFieldRules({
    tree,
    scope: 'current',
    currentDepartmentId: '3',
    allowSelectParent: true,
  });
  assert.deepEqual(
    retainAllowedDepartments(
      [
        { id: '1', name: '公司' },
        { id: '3', name: '招聘组' },
      ],
      selectableIds(resolved.tree),
      { unresolved: resolved.unresolved },
    ),
    [{ id: '3', name: '招聘组' }],
  );
});

test('dialog selection, select-all and search stay inside the scoped tree', () => {
  const { applied, store } = openScopedPicker('current_and_sub', '2', true);
  assert.equal(applied.unresolved, false);
  store.selectDepartment('1');
  store.toggleDepartment('4', true);
  assert.deepEqual(store.state.selectedIds, []);
  store.toggleDepartment('3', true);
  store.selectDepartment('6');
  assert.deepEqual(store.state.selectedIds, ['3', '6']);
  store.setSelectAll(true);
  assert.deepEqual(store.state.selectedIds, ['2', '3', '6']);
  store.setKeyword('研发');
  assert.deepEqual(store.filteredTree.value, []);
  store.setKeyword('实习');
  assert.deepEqual(
    store.filteredTree.value.map((node) => node.id),
    ['2'],
  );
  assert.equal(store.filteredTree.value[0]?.children?.[0]?.children?.[0]?.id, '6');
  store.clearSelected();
  assert.deepEqual(store.state.selectedIds, []);

  const blocked = openScopedPicker('current_and_sub', 'missing', true);
  blocked.store.state.selectedIds = ['4'];
  blocked.store.selectDepartment('1');
  blocked.store.toggleDepartment('5', true);
  assert.deepEqual(blocked.store.state.selectedIds, ['4']);
  blocked.store.setSelectAll(true);
  assert.deepEqual(blocked.store.state.selectedIds, ['4']);
  blocked.store.setSelectAll(false);
  assert.deepEqual(blocked.store.state.selectedIds, []);
  blocked.store.state.selectedIds = ['4'];
  blocked.store.removeSelected('4');
  assert.deepEqual(blocked.store.state.selectedIds, []);
  blocked.store.state.selectedIds = ['4'];
  blocked.store.deselectDepartment('4');
  assert.deepEqual(blocked.store.state.selectedIds, []);
  blocked.store.state.multiple = false;
  blocked.store.state.selectedIds = ['4'];
  blocked.store.selectDepartment('1');
  assert.deepEqual(blocked.store.state.selectedIds, ['4']);
  blocked.store.clearSelected();
  assert.deepEqual(blocked.store.state.selectedIds, []);
});

test('select-all keeps existing ids only while the department scope is unresolved', () => {
  const unresolved = openScopedPicker('current_and_sub', 'missing', true);
  assert.equal(unresolved.applied.unresolved, true);
  assert.equal(unresolved.store.state.scopeUnresolved, true);
  unresolved.store.state.tree = tree;
  unresolved.store.state.flat = flattenDepartmentTree(tree);
  unresolved.store.setSelectAll(true);
  assert.deepEqual(unresolved.store.state.selectedIds, []);
  unresolved.store.state.selectedIds = ['4', '5'];
  unresolved.store.setSelectAll(true);
  assert.deepEqual(unresolved.store.state.selectedIds, ['4', '5']);
  unresolved.store.removeSelected('5');
  assert.deepEqual(unresolved.store.state.selectedIds, ['4']);
  unresolved.store.setSelectAll(false);
  assert.deepEqual(unresolved.store.state.selectedIds, []);
  unresolved.store.state.selectedIds = ['4'];
  unresolved.store.clearSelected();
  assert.deepEqual(unresolved.store.state.selectedIds, []);

  const resolvedEmpty = createDepartmentPickerStore();
  resolvedEmpty.state.multiple = true;
  resolvedEmpty.state.scopeUnresolved = false;
  resolvedEmpty.state.selectedIds = ['4'];
  resolvedEmpty.setSelectAll(true);
  assert.deepEqual(resolvedEmpty.state.selectedIds, []);

  const resolved = openScopedPicker('current_and_sub', '2', false);
  assert.equal(resolved.store.state.scopeUnresolved, false);
  resolved.store.state.selectedIds = ['1', '4'];
  resolved.store.setSelectAll(true);
  assert.deepEqual(resolved.store.state.selectedIds, ['2', '3', '6']);
  resolved.store.state.maxSelection = 2;
  resolved.store.setSelectAll(true);
  assert.deepEqual(resolved.store.state.selectedIds, ['2', '3']);

  resolved.store.state.scopeUnresolved = true;
  resolved.store.state.selectedIds = ['4'];
  resolved.store.resetAll();
  assert.equal(resolved.store.state.scopeUnresolved, false);
  assert.deepEqual(resolved.store.state.selectedIds, []);
  resolved.store.state.multiple = true;
  resolved.store.state.tree = resolved.applied.tree;
  resolved.store.state.flat = flattenDepartmentTree(resolved.applied.tree);
  resolved.store.setSelectAll(true);
  assert.deepEqual(resolved.store.state.selectedIds, ['2', '3', '6']);
});

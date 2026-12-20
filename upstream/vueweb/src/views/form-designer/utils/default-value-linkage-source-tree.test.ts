import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  type LinkageColumnTreeNode,
  type LinkageSourceColumnRef,
  type LinkageSourceTreeNode,
  buildLinkageSourceTree,
  filterLinkageSourceTree,
  linkageSourceTreeContainsId,
} from './default-value-linkage-source-tree';

interface Source extends LinkageSourceColumnRef {
  column_id: number;
  name: string;
  node_type: 'form' | 'flow_form';
  parent_id: number | null;
}

function source(partial: Source): Source {
  return partial;
}

function outline(nodes: LinkageSourceTreeNode<Source>[]) {
  return nodes.map((node) => ({
    id: node.id,
    name: node.name,
    kind: node.kind,
    selectable: node.selectable,
    flowForm: node.flowForm,
    columnId: node.source?.column_id ?? null,
    children: outline(node.children),
  }));
}

const columnTree: LinkageColumnTreeNode[] = [
  {
    id: '1',
    name: '销售',
    kind: 'group',
    children: [
      {
        id: '2',
        name: '国内',
        kind: 'group',
        children: [
          { id: '3', name: '订单', kind: 'form', column_id: 3 },
          { id: '4', name: '客户', kind: 'form', column_id: 4 },
        ],
      },
      { id: '5', name: '空分组', kind: 'group', children: [] },
      { id: '6', name: '销售看板', kind: 'dashboard', column_id: 6 },
    ],
  },
  { id: '7', name: '公告', kind: 'form', column_id: 7 },
  {
    id: '8',
    name: '财务',
    kind: 'group',
    children: [{ id: '9', name: '订单', kind: 'form', column_id: 9 }],
  },
  { id: '10', name: '汇总', kind: 'aggregate', column_id: 10 },
  {
    id: '11',
    name: '无表单分组',
    kind: 'group',
    children: [{ id: '12', name: '未发布', kind: 'form', column_id: 12 }],
  },
];

const sources: Source[] = [
  source({ column_id: 3, name: '订单', node_type: 'form', parent_id: 2 }),
  source({ column_id: 4, name: '客户', node_type: 'flow_form', parent_id: 2 }),
  source({ column_id: 7, name: '公告', node_type: 'form', parent_id: null }),
  source({ column_id: 9, name: '订单', node_type: 'form', parent_id: 8 }),
  source({ column_id: 13, name: '当前表单', node_type: 'form', parent_id: 1 }),
  source({ column_id: 14, name: '游离合同', node_type: 'form', parent_id: 8 }),
  source({ column_id: 15, name: '未知父级', node_type: 'flow_form', parent_id: 99 }),
];

test('keeps selectable forms with ancestor groups and drops unrelated columns', () => {
  const tree = buildLinkageSourceTree(columnTree, sources, 13);
  assert.deepEqual(outline(tree), [
    {
      id: 'group:1',
      name: '销售',
      kind: 'group',
      selectable: false,
      flowForm: false,
      columnId: null,
      children: [
        {
          id: 'group:2',
          name: '国内',
          kind: 'group',
          selectable: false,
          flowForm: false,
          columnId: null,
          children: [
            {
              id: '3',
              name: '订单',
              kind: 'form',
              selectable: true,
              flowForm: false,
              columnId: 3,
              children: [],
            },
            {
              id: '4',
              name: '客户',
              kind: 'form',
              selectable: true,
              flowForm: true,
              columnId: 4,
              children: [],
            },
          ],
        },
      ],
    },
    {
      id: '7',
      name: '公告',
      kind: 'form',
      selectable: true,
      flowForm: false,
      columnId: 7,
      children: [],
    },
    {
      id: 'group:8',
      name: '财务',
      kind: 'group',
      selectable: false,
      flowForm: false,
      columnId: null,
      children: [
        {
          id: '9',
          name: '订单',
          kind: 'form',
          selectable: true,
          flowForm: false,
          columnId: 9,
          children: [],
        },
        {
          id: '14',
          name: '游离合同',
          kind: 'form',
          selectable: true,
          flowForm: false,
          columnId: 14,
          children: [],
        },
      ],
    },
    {
      id: '15',
      name: '未知父级',
      kind: 'form',
      selectable: true,
      flowForm: true,
      columnId: 15,
      children: [],
    },
  ]);
  assert.equal(
    tree.some((node) => node.name === '当前表单' || node.id === '13'),
    false,
  );
  assert.equal(linkageSourceTreeContainsId(tree, '12'), false);
  assert.equal(linkageSourceTreeContainsId(tree, '9'), true);
});

test('search keeps ancestor groups and returns empty when nothing matches', () => {
  const tree = buildLinkageSourceTree(columnTree, sources, 13);
  assert.deepEqual(
    outline(filterLinkageSourceTree(tree, '订单')).map((node) => node.id),
    ['group:1', 'group:8'],
  );
  const matched = filterLinkageSourceTree(tree, '订单');
  assert.deepEqual(
    matched.flatMap((node) =>
      node.children.flatMap((child) => [child.id, ...child.children.map((item) => item.id)]),
    ),
    ['group:2', '3', '9'],
  );
  assert.deepEqual(filterLinkageSourceTree(tree, '不存在'), []);
  assert.equal(filterLinkageSourceTree(tree, '  ').length, tree.length);
  assert.deepEqual(filterLinkageSourceTree(tree, '销售'), []);
  assert.equal(filterLinkageSourceTree(tree, '订单')[0]?.children[0]?.children[0]?.name, '订单');
});

test('same-name forms stay selectable by their own column id', () => {
  const tree = buildLinkageSourceTree(columnTree, sources, 13);
  const forms = filterLinkageSourceTree(tree, '订单').flatMap((node) =>
    node.id === 'group:1' ? node.children[0]!.children : node.children,
  );
  assert.deepEqual(
    forms.map((node) => node.source?.column_id),
    [3, 9],
  );
  assert.equal(
    forms.every((node) => node.selectable && node.source),
    true,
  );
});

test('uses the first data source when column ids repeat', () => {
  const tree = buildLinkageSourceTree(
    [{ id: '3', name: '订单', kind: 'form', column_id: 3 }],
    [
      source({ column_id: 3, name: '订单甲', node_type: 'form', parent_id: null }),
      source({ column_id: 3, name: '订单乙', node_type: 'flow_form', parent_id: null }),
    ],
  );
  assert.equal(tree.length, 1);
  assert.equal(tree[0]?.name, '订单甲');
  assert.equal(tree[0]?.flowForm, false);
});

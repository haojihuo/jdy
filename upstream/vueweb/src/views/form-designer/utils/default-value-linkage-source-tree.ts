/**
 * 联动表单选择树。
 * 数据源接口只返回可联动表单；分组名称和层级来自系统栏目树，按 column_id 对齐。
 */

export interface LinkageColumnTreeNode {
  id: string;
  name: string;
  kind: string;
  column_id?: number;
  children?: LinkageColumnTreeNode[];
}

export interface LinkageSourceColumnRef {
  column_id: number;
  name: string;
  node_type?: string | null;
  parent_id?: number | null;
}

export interface LinkageSourceTreeNode<T> {
  id: string;
  name: string;
  kind: 'group' | 'form';
  selectable: boolean;
  flowForm: boolean;
  source: T | null;
  children: LinkageSourceTreeNode<T>[];
}

function columnIdOf(node: LinkageColumnTreeNode): number {
  if (typeof node.column_id === 'number' && Number.isFinite(node.column_id) && node.column_id > 0) {
    return node.column_id;
  }
  const parsed = Number(node.id);
  return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
}

function readParentId(source: LinkageSourceColumnRef): number {
  const parentId = Number(source.parent_id ?? 0);
  return Number.isFinite(parentId) && parentId > 0 ? parentId : 0;
}

function formDisplayName(source: LinkageSourceColumnRef, fallback: string): string {
  const text = typeof source.name === 'string' ? source.name : '';
  return text.trim() ? text : fallback;
}

function toFormNode<T extends LinkageSourceColumnRef>(
  source: T,
  fallbackName: string,
): LinkageSourceTreeNode<T> {
  return {
    id: String(source.column_id),
    name: formDisplayName(source, fallbackName),
    kind: 'form',
    selectable: true,
    flowForm: source.node_type === 'flow_form',
    source,
    children: [],
  };
}

function toGroupNode<T>(node: LinkageColumnTreeNode): LinkageSourceTreeNode<T> {
  return {
    id: `group:${node.id}`,
    name: node.name,
    kind: 'group',
    selectable: false,
    flowForm: false,
    source: null,
    children: [],
  };
}

function findColumnPath(
  nodes: LinkageColumnTreeNode[],
  columnId: number,
  trail: LinkageColumnTreeNode[] = [],
): LinkageColumnTreeNode[] | null {
  for (const node of nodes) {
    const next = [...trail, node];
    if (columnIdOf(node) === columnId) return next;
    if (node.children?.length) {
      const found = findColumnPath(node.children, columnId, next);
      if (found) return found;
    }
  }
  return null;
}

function placeMissingSource<T extends LinkageSourceColumnRef>(
  tree: LinkageSourceTreeNode<T>[],
  columnTree: LinkageColumnTreeNode[],
  source: T,
): void {
  const parentId = readParentId(source);
  const parentPath = parentId > 0 ? findColumnPath(columnTree, parentId) : null;
  const groups = parentPath?.filter((node) => node.kind === 'group') ?? [];
  const parent = groups.length ? ensureGroupChain(tree, groups) : tree;
  parent.push(toFormNode(source, source.name));
}

function ensureGroupChain<T>(
  tree: LinkageSourceTreeNode<T>[],
  groups: LinkageColumnTreeNode[],
): LinkageSourceTreeNode<T>[] {
  let level = tree;
  for (const group of groups) {
    const id = `group:${group.id}`;
    let existing = level.find((node) => node.id === id);
    if (!existing) {
      existing = toGroupNode(group);
      level.push(existing);
    }
    level = existing.children;
  }
  return level;
}

/**
 * 保留数据源返回的表单及其祖先分组。
 * 仪表盘、聚合表、空分组，以及不在数据源里的表单都去掉。
 * 栏目树里找不到的表单，优先挂到 parent_id 对应分组下，否则放在根上，避免丢掉可选项。
 */
export function buildLinkageSourceTree<T extends LinkageSourceColumnRef>(
  columnTree: LinkageColumnTreeNode[],
  sources: readonly T[],
  excludeColumnId?: number,
): LinkageSourceTreeNode<T>[] {
  const exclude = excludeColumnId && excludeColumnId > 0 ? excludeColumnId : 0;
  const sourceByColumnId = new Map<number, T>();
  for (const source of sources) {
    const columnId = Number(source.column_id);
    const usable = Number.isFinite(columnId) && columnId > 0 && columnId !== exclude;
    if (usable && !sourceByColumnId.has(columnId)) sourceByColumnId.set(columnId, source);
  }

  const used = new Set<number>();
  const walk = (nodes: LinkageColumnTreeNode[]): LinkageSourceTreeNode<T>[] =>
    nodes.flatMap((node) => {
      if (node.kind === 'group') {
        const children = walk(node.children ?? []);
        return children.length ? [{ ...toGroupNode<T>(node), children }] : [];
      }

      const branch: LinkageSourceTreeNode<T>[] = [];
      if (node.kind === 'form') {
        const columnId = columnIdOf(node);
        const source = columnId > 0 ? sourceByColumnId.get(columnId) : undefined;
        if (source && !used.has(columnId)) {
          used.add(columnId);
          branch.push(toFormNode(source, node.name));
        }
      }
      if (node.children?.length) branch.push(...walk(node.children));
      return branch;
    });

  const tree = walk(columnTree);
  for (const [columnId, source] of sourceByColumnId) {
    if (!used.has(columnId)) placeMissingSource(tree, columnTree, source);
  }
  return tree;
}

/** 只按表单名称筛选，命中后保留祖先分组。 */
export function filterLinkageSourceTree<T>(
  nodes: readonly LinkageSourceTreeNode<T>[],
  keyword: string,
): LinkageSourceTreeNode<T>[] {
  const text = keyword.trim();
  if (!text) return nodes.slice();
  const result: LinkageSourceTreeNode<T>[] = [];
  for (const node of nodes) {
    if (node.kind === 'group') {
      const children = filterLinkageSourceTree(node.children, text);
      if (children.length) result.push({ ...node, children });
    } else if (node.selectable && node.name.includes(text)) {
      result.push(node);
    }
  }
  return result;
}

export function linkageSourceTreeContainsId<T>(
  nodes: readonly LinkageSourceTreeNode<T>[],
  id: string,
): boolean {
  for (const node of nodes) {
    if (node.id === id) return true;
    if (node.children.length && linkageSourceTreeContainsId(node.children, id)) return true;
  }
  return false;
}

import { type OrgDeptNodeDto } from '@/service/api/org';
import type {
  DepartmentId,
  DepartmentPickerData,
  DepartmentPickerQueryParams,
  DepartmentPickerScope,
  PickerDepartment,
  PickerDepartmentNode,
} from '../types';
import { resolveScopedDepartmentTree } from './department-parent-rule';

export {
  DEPARTMENT_PARENT_SCOPE_UNRESOLVED_HINT,
  type AllowSelectParentContext,
  type DepartmentScopeResolution,
  type ParentDepartmentRestriction,
  applyAllowSelectParent,
  applyDepartmentFieldRules,
  collectAncestorDepartmentIds,
  findDepartmentNode,
  isNewDepartmentSelectionAllowed,
  resolveScopedDepartmentTree,
  restrictParentDepartments,
} from './department-parent-rule';

/** 开发用部门树（接口不可用时的 fallback） */
export const DEFAULT_DEPARTMENT_TREE: PickerDepartmentNode[] = [
  {
    id: 'org-1',
    name: '天津盛世安装科技有限公司',
    parentId: null,
    path: '天津盛世安装科技有限公司',
    hasChildren: true,
    children: [
      {
        id: 'org-1-1',
        name: '人事部',
        parentId: 'org-1',
        path: '天津盛世安装科技有限公司/人事部',
        hasChildren: false,
      },
      {
        id: 'org-1-2',
        name: '生产部',
        parentId: 'org-1',
        path: '天津盛世安装科技有限公司/生产部',
        hasChildren: true,
        children: [
          {
            id: 'org-1-2-1',
            name: 'A车间',
            parentId: 'org-1-2',
            path: '天津盛世安装科技有限公司/生产部/A车间',
            hasChildren: false,
          },
          {
            id: 'org-1-2-2',
            name: 'B车间',
            parentId: 'org-1-2',
            path: '天津盛世安装科技有限公司/生产部/B车间',
            hasChildren: false,
          },
        ],
      },
      {
        id: 'org-1-3',
        name: '技术部',
        parentId: 'org-1',
        path: '天津盛世安装科技有限公司/技术部',
        hasChildren: false,
      },
    ],
  },
];

function mapOrgDeptNode(dto: OrgDeptNodeDto, parentPath = ''): PickerDepartmentNode {
  const path = parentPath ? `${parentPath}/${dto.name}` : dto.name;
  const children = Array.isArray(dto.children)
    ? dto.children.map((child) => mapOrgDeptNode(child, path))
    : undefined;
  return {
    id: String(dto.id),
    name: dto.name,
    parentId: dto.parent_id === null || dto.parent_id === undefined ? null : String(dto.parent_id),
    path,
    hasChildren: Boolean(children?.length),
    children,
  };
}

export function flattenDepartmentTree(nodes: PickerDepartmentNode[]): PickerDepartment[] {
  const out: PickerDepartment[] = [];
  const walk = (list: PickerDepartmentNode[]) => {
    for (const node of list) {
      out.push({ id: node.id, name: node.name, path: node.path });
      if (node.children?.length) walk(node.children);
    }
  };
  walk(nodes);
  return out;
}

/** 扁平化可选部门（跳过 disabled 节点） */
export function flattenSelectableDepartmentNodes(
  nodes: PickerDepartmentNode[],
): PickerDepartment[] {
  const out: PickerDepartment[] = [];
  const walk = (list: PickerDepartmentNode[]) => {
    for (const node of list) {
      if (!node.disabled) {
        out.push({ id: node.id, name: node.name, path: node.path });
      }
      if (node.children?.length) walk(node.children);
    }
  };
  walk(nodes);
  return out;
}

/** 按可选范围裁剪部门树。范围无法确定时返回空树，不回退到完整部门树。 */
export function filterDepartmentTreeByScope(
  tree: PickerDepartmentNode[],
  scope: DepartmentPickerScope,
  currentDepartmentId?: DepartmentId | null,
): PickerDepartmentNode[] {
  return resolveScopedDepartmentTree(tree, scope, currentDepartmentId).tree;
}

async function fetchDepartmentTreeFromApi(): Promise<PickerDepartmentNode[]> {
  try {
    const { fetchPickerOrgDeptTree } = await import('./org-picker-data');
    const items = await fetchPickerOrgDeptTree(false);
    if (Array.isArray(items) && items.length) {
      return items.map((item) => mapOrgDeptNode(item));
    }
  } catch {
    // fallback below
  }
  return structuredClone(DEFAULT_DEPARTMENT_TREE);
}

/**
 * 拉取部门树（初始化入口）
 * - 优先走组织架构接口
 * - 失败时回退到本地默认树，保证设计器/联调可用
 */
export async function fetchDepartmentPickerData(
  _params?: DepartmentPickerQueryParams,
): Promise<DepartmentPickerData> {
  const tree = await fetchDepartmentTreeFromApi();
  return {
    tree,
    flat: flattenDepartmentTree(tree),
  };
}

export function resolveDepartmentsByIds(
  ids: DepartmentId[],
  candidates: PickerDepartment[],
  extras: PickerDepartment[] = [],
): PickerDepartment[] {
  const pool = new Map<string, PickerDepartment>();
  [...candidates, ...extras].forEach((dept) => pool.set(dept.id, dept));
  return ids.map((id) => pool.get(id)).filter((dept): dept is PickerDepartment => Boolean(dept));
}

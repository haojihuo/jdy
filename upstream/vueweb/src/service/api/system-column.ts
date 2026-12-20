import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

export type TreeNodeKind = 'group' | 'form' | 'aggregate' | 'dashboard' | 'custom_page';

/**
 * 表单栏目的子类型。与 kind 分层：kind 回答「是不是表单」，formType 回答「走不走审批」。
 * 只有 kind === 'form' 时有值，其余栏目恒为 null。
 */
export type FormSubType = 'normal' | 'flow';

export interface TreeNode {
  id: string;
  name: string;
  kind: TreeNodeKind;
  /** 表单子类型；非表单栏目为 null。刻意设为必填，避免读到 undefined 时把流程表单误判成普通表单 */
  formType: FormSubType | null;
  /** 后端栏目主键，`POST .../definitions` 等接口必填，由左侧树叶子节点带出 */
  column_id?: number;
  /** 乐观锁版本（rename / move / delete 时使用） */
  version?: number;
  children?: TreeNode[];
}

/** 后端栏目 node_type */
export type SystemColumnNodeType = 'group' | 'form' | 'dashboard' | 'aggregate' | 'flow_form' | 'custom_page';

/** 后端栏目单条（扁平 / 写操作响应） */
export interface SystemColumnDto {
  id: number;
  system_app_id: number;
  parent_id: number | null;
  node_type: SystemColumnNodeType;
  name: string;
  sort_no: number;
  code: string | null;
  status: 'draft' | 'active';
  version: number;
  client_node_id?: string | null;
  created_by_user_id?: number;
  updated_by_user_id?: number;
  created_at?: string | null;
  updated_at?: string | null;
  deleted_at?: string | null;
}

/** 后端栏目树节点 */
export interface SystemColumnTreeNodeDto extends SystemColumnDto {
  children?: SystemColumnTreeNodeDto[];
}

export interface SystemColumnCreateInput {
  node_type: SystemColumnNodeType;
  parent_id?: number;
  name?: string;
  client_node_id?: string;
}

export interface SystemColumnRenameInput {
  name: string;
  version?: number;
}

export interface SystemColumnMoveInput {
  parent_id?: number | null;
  prev_id?: number;
  next_id?: number;
  version?: number;
}

function columnHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
  };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

function apiUrl(path: string) {
  return `${getServiceBaseURL()}${path}`;
}

/** 流程表单在 UI 上仍是表单，只在 formType 上区分，避免所有「是不是表单」的判断都要认识流程 */
function toUiKind(nodeType: SystemColumnNodeType): TreeNodeKind {
  if (nodeType === 'flow_form') return 'form';
  return nodeType;
}

function toFormSubType(nodeType: SystemColumnNodeType): FormSubType | null {
  if (nodeType === 'flow_form') return 'flow';
  if (nodeType === 'form') return 'normal';
  return null;
}

function toApiNodeType(
  kind: TreeNodeKind,
  formType: FormSubType | null = null,
): SystemColumnNodeType {
  if (kind === 'form') return formType === 'flow' ? 'flow_form' : 'form';
  return kind;
}

/** 是否为流程表单栏目（唯一可配审批流、提交后走审批的栏目） */
export function isFlowFormNode(node: Pick<TreeNode, 'kind' | 'formType'>): boolean {
  return node.kind === 'form' && node.formType === 'flow';
}

export function mapSystemColumnTreeToUi(nodes: SystemColumnTreeNodeDto[]): TreeNode[] {
  return nodes.map(mapSystemColumnNodeToUi);
}

export function mapSystemColumnNodeToUi(dto: SystemColumnTreeNodeDto): TreeNode {
  const kind = toUiKind(dto.node_type);
  const node: TreeNode = {
    id: String(dto.id),
    name: dto.name,
    kind,
    formType: toFormSubType(dto.node_type),
    version: dto.version,
  };
  if (kind !== 'group') {
    node.column_id = dto.id;
  }
  if (dto.children?.length) {
    node.children = dto.children.map(mapSystemColumnNodeToUi);
  } else if (kind === 'group') {
    node.children = [];
  }
  return node;
}

export function mapSystemColumnDtoToUi(dto: SystemColumnDto): TreeNode {
  return mapSystemColumnNodeToUi(dto);
}

/** GET /api/v1/system-apps/{systemAppId}/columns/tree */
export async function fetchSystemColumnTree(systemAppId: number): Promise<TreeNode[]> {
  const res = await axios.get<SystemColumnTreeNodeDto[]>(
    apiUrl(`/api/v1/system-apps/${systemAppId}/columns/tree`),
    { headers: columnHeaders() },
  );
  return mapSystemColumnTreeToUi(res.data || []);
}

/**
 * GET /api/v1/system-apps/{systemAppId}/columns/visible-tree
 * CUBE 运行态：仅返回当前用户已发布授权可见的栏目（含祖先分组）。
 */
export async function fetchVisibleSystemColumnTree(systemAppId: number): Promise<TreeNode[]> {
  const res = await axios.get<SystemColumnTreeNodeDto[]>(
    apiUrl(`/api/v1/system-apps/${systemAppId}/columns/visible-tree`),
    { headers: columnHeaders() },
  );
  return mapSystemColumnTreeToUi(res.data || []);
}

/** GET /api/v1/system-apps/{systemAppId}/columns */
export async function fetchSystemColumnList(systemAppId: number): Promise<SystemColumnDto[]> {
  const res = await axios.get<SystemColumnDto[]>(
    apiUrl(`/api/v1/system-apps/${systemAppId}/columns`),
    { headers: columnHeaders() },
  );
  return res.data || [];
}

/** POST /api/v1/system-apps/{systemAppId}/columns */
export async function createSystemColumn(
  systemAppId: number,
  input: SystemColumnCreateInput,
): Promise<SystemColumnDto> {
  const body: Record<string, unknown> = { node_type: input.node_type };
  if (input.parent_id !== undefined && input.parent_id > 0) body.parent_id = input.parent_id;
  if (input.name?.trim()) body.name = input.name.trim();
  if (input.client_node_id?.trim()) body.client_node_id = input.client_node_id.trim();
  const res = await axios.post<SystemColumnDto>(
    apiUrl(`/api/v1/system-apps/${systemAppId}/columns`),
    body,
    { headers: columnHeaders() },
  );
  return res.data;
}

/**
 * 方案 B1：构造栏目写操作路径。
 * 传入 systemAppId(>0) 时使用嵌套路由（隔离模式必需）；否则回退旧 id-only 路由（flag-off 兼容）。
 */
function columnWritePath(columnId: number, suffix: string, systemAppId?: number): string {
  if (systemAppId !== undefined && systemAppId > 0) {
    return `/api/v1/system-apps/${systemAppId}/columns/${columnId}${suffix}`;
  }
  return `/api/v1/columns/${columnId}${suffix}`;
}

/** PUT /api/v1/system-apps/{systemAppId}/columns/{id}/name （回退 /api/v1/columns/{id}/name） */
export async function renameSystemColumn(
  columnId: number,
  input: SystemColumnRenameInput,
  systemAppId?: number,
): Promise<SystemColumnDto> {
  const body: Record<string, unknown> = { name: input.name.trim() };
  if (input.version !== undefined && input.version > 0) body.version = input.version;
  const res = await axios.put<SystemColumnDto>(
    apiUrl(columnWritePath(columnId, '/name', systemAppId)),
    body,
    { headers: columnHeaders() },
  );
  return res.data;
}

/** PUT /api/v1/system-apps/{systemAppId}/columns/{id}/move （回退 /api/v1/columns/{id}/move） */
export async function moveSystemColumn(
  columnId: number,
  input: SystemColumnMoveInput,
  systemAppId?: number,
): Promise<SystemColumnDto> {
  const body: Record<string, unknown> = {};
  if ('parent_id' in input) body.parent_id = input.parent_id;
  if (input.prev_id !== undefined && input.prev_id > 0) body.prev_id = input.prev_id;
  if (input.next_id !== undefined && input.next_id > 0) body.next_id = input.next_id;
  if (input.version !== undefined && input.version > 0) body.version = input.version;
  const res = await axios.put<SystemColumnDto>(
    apiUrl(columnWritePath(columnId, '/move', systemAppId)),
    body,
    { headers: columnHeaders() },
  );
  return res.data;
}

/** DELETE /api/v1/system-apps/{systemAppId}/columns/{id} （回退 /api/v1/columns/{id}） */
export async function deleteSystemColumn(
  columnId: number,
  options?: { cascade?: boolean },
  systemAppId?: number,
): Promise<
  SystemColumnDto & {
    push_task_stop?: { stopped: number; failed_task_ids: number[]; warning: string };
  }
> {
  const params = options?.cascade === true ? { cascade: 1 } : undefined;
  const res = await axios.delete<
    SystemColumnDto & {
      push_task_stop?: { stopped: number; failed_task_ids: number[]; warning: string };
    }
  >(apiUrl(columnWritePath(columnId, '', systemAppId)), { headers: columnHeaders(), params });
  return res.data;
}

/** POST /api/v1/system-apps/{systemAppId}/columns/{id}/restore （回退 /api/v1/columns/{id}/restore） */
export async function restoreSystemColumn(
  columnId: number,
  systemAppId?: number,
): Promise<SystemColumnDto> {
  const res = await axios.post<SystemColumnDto>(
    apiUrl(columnWritePath(columnId, '/restore', systemAppId)),
    undefined,
    { headers: columnHeaders() },
  );
  return res.data;
}

export { toApiNodeType };

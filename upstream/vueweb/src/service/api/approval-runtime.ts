import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { type SystemAppDto, fetchAccessibleSystemApps } from './system-app';

export type ApprovalInstanceStatus =
  | 'running'
  | 'approved'
  | 'rejected'
  /** 发起人主动撤回，单子作废 */
  | 'revoked'
  /** 管理员强制终止，与发起人撤回区分开 */
  | 'cancelled'
  | 'paused'
  /** 已退回给发起人，等他改完重新提交 */
  | 'returned';

/** 退回目标；发起人用这个哨兵值，它不是流程快照里的节点 */
export const ROLLBACK_TARGET_INITIATOR = '__initiator__';

export interface ApprovalRollbackTarget {
  node_id: string;
  node_name: string;
}

const APPROVAL_SYSTEM_ID_KEY = 'approval_system_id';

export interface ApprovalRuntimeTask {
  id: number;
  instance_id: number;
  system_id?: number;
  node_id: string;
  node_name: string;
  assignee_id: number;
  task_type?: 'approve' | 'cc' | string;
  status: string;
  action: string | null;
  comment: string | null;
  /** 办理时手写签名图片的 OSS 文件 id；节点没开签名或没签时为空 */
  signature_file_id?: number | null;
  /** 该任务转交给了谁；action 为 transfer 时才有 */
  transferred_to?: number | null;
  /**
   * 非空说明这条待办是加签来的。
   *
   * before 前加签（加签人先审，再回到请他的人）；after 后加签（请他的人审完才轮到他）；
   * parallel 会签节点的「新增负责人」，与原审批人平级。
   */
  sign_mode?: 'before' | 'after' | 'parallel' | null;
  /** 加签任务的宿主任务 id，即发起这次加签的那条待办 */
  parent_task_id?: number | null;
  /**
   * 这条待办为什么会落到他手上；常规轮到他审时为空。
   *
   * rollback 被退回打回来的（含发起人的重提待办）；transfer 别人转交过来的。
   * 加签不占这一栏，sign_mode 已经说清了，还多说了个方向。
   */
  source?: 'rollback' | 'transfer' | null;
  /** 抄送知会的阅读时刻，空即未读；审批任务用不上这一栏 */
  read_at?: string | null;
  seq: number;
  created_at: string | null;
  completed_at: string | null;
  form_instance_id?: string;
  column_id?: number;
  instance_status?: ApprovalInstanceStatus;
  initiator_id?: number;
  form_data?: Record<string, unknown>;
  /** 实例所用流程版本的行 id */
  flow_version_id?: number | null;
  /** 实例所用流程版本号（V1/V2…），版本已被删除时为 null */
  flow_version?: number | null;
}

export interface ApprovalAddSignRecord {
  /** 发起加签的那条待办 */
  task_id: number;
  actor_id: number;
  node_id: string;
  mode: 'before' | 'after' | 'parallel' | null;
  to_user_ids: number[];
  comment: string | null;
  signature_file_id: number | null;
  created_at: string | null;
}

export interface ApprovalRuntimeInstance {
  id: number;
  system_id: number;
  column_id: number;
  form_instance_id: string;
  status: ApprovalInstanceStatus;
  current_node_id: string | null;
  current_node_name?: string | null;
  initiator_id: number;
  started_at: string | null;
  ended_at: string | null;
  result_comment?: string | null;
  created_at?: string | null;
  form_data?: Record<string, unknown>;
  /** 实例所用流程版本的行 id */
  flow_version_id?: number | null;
  /** 实例所用流程版本号（V1/V2…），版本已被删除时为 null */
  flow_version?: number | null;
  flow_snapshot?: { nodes?: unknown[] };
  /** 提交时的表单结构版本；旧实例没有，前端回退栏目最新版 */
  form_definition_id?: number | null;
  /** 后端已按当前查看人的字段权限剪掉的字段 id；发起人查看时不下发 */
  hidden_field_ids?: string[];
  /** 当前查看人在本节点可以直接改值的字段 id；写入时后端仍会再校验一次 */
  editable_field_ids?: string[];
  node_runs?: Array<{
    node_id: string;
    node_type: string;
    node_name: string | null;
    status: string;
    result_action: string | null;
    started_at: string | null;
    ended_at: string | null;
  }>;
  tasks?: ApprovalRuntimeTask[];
  /** 每一次加签操作；加签时写的意见和签名只在这里 */
  add_signs?: ApprovalAddSignRecord[];
  pending_assignee_ids?: number[];
  /** 当前查看人在办节点可退回的目标；没有在办审批任务时为空 */
  rollback_targets?: ApprovalRollbackTarget[];
  /**
   * 当前查看人可以把待办转交给谁（平台 user_id）。
   *
   * 候选人在设计器里按节点圈定，不是全员——受让人会继承本节点的字段权限。
   */
  transfer_candidates?: number[];
  /**
   * 当前查看人可以把谁加签进来（平台 user_id）。
   *
   * 同样在设计器里按节点圈定。为空时不出加签按钮——可能是没配候选人，
   * 也可能是查看人自己就是加签来的（加签人不能再加签）。
   */
  add_sign_candidates?: number[];
  /**
   * 本节点允许的加签方式，由节点的多人审批策略决定，不是设计时单配的。
   *
   * 多人会签只有 parallel（新增负责人，无方向）；其余情形给 before / after。
   */
  add_sign_modes?: Array<'before' | 'after' | 'parallel'>;
  /** 查看人是发起人、且流程设置的撤回规则此刻允许撤回 */
  can_revoke?: boolean;
  /** 退回态下发起人重新提交后的走向 */
  resume_mode?: 'restart' | 'current' | null;
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function apiUrl(path = ''): string {
  return `${getServiceBaseURL()}/api/v1/approval-runtime${path}`;
}

/** 记住最近进入的 CUBE 系统，供审批应用默认筛选 */
export function rememberApprovalSystemId(systemId: number): void {
  if (Number.isFinite(systemId) && systemId > 0) {
    localStorage.setItem(APPROVAL_SYSTEM_ID_KEY, String(systemId));
  }
}

/** 当前偏好系统 id；未设置时返回 0（表示需聚合查询） */
export function getApprovalSystemId(): number {
  const raw = localStorage.getItem(APPROVAL_SYSTEM_ID_KEY);
  const n = raw ? Number(raw) : 0;
  return Number.isFinite(n) && n > 0 ? n : 0;
}

/**
 * 可见系统列表的在途请求；一个页面往往同时问两次（如待办要待审 + 退回重提），
 * 共用同一个 promise 就只发一次。请求结束即释放，不做跨页缓存。
 */
let accessibleSystemsInFlight: Promise<SystemAppDto[]> | null = null;

function loadAccessibleSystemsOnce(): Promise<SystemAppDto[]> {
  if (!accessibleSystemsInFlight) {
    accessibleSystemsInFlight = fetchAccessibleSystemApps().finally(() => {
      accessibleSystemsInFlight = null;
    });
  }

  return accessibleSystemsInFlight;
}

async function resolveSystemIds(preferred?: number): Promise<number[]> {
  if (preferred && preferred > 0) return [preferred];
  const remembered = getApprovalSystemId();
  try {
    const systems = await loadAccessibleSystemsOnce();
    const ids = systems.map((s) => Number(s.id)).filter((id) => id > 0);
    if (ids.length > 0) {
      if (remembered > 0 && ids.includes(remembered)) {
        return [remembered, ...ids.filter((id) => id !== remembered)];
      }
      return ids;
    }
  } catch {
    // 系统列表失败时回退
  }
  return remembered > 0 ? [remembered] : [1];
}

export async function fetchMyApprovalTasks(input?: {
  systemId?: number;
  status?: 'pending' | 'done' | 'cancelled' | 'all';
  taskType?: 'approve' | 'cc' | 'resubmit';
}): Promise<ApprovalRuntimeTask[]> {
  const systemIds = await resolveSystemIds(input?.systemId);
  // jdy2-audit: Z-130 batch —— system_ids 每批最多 50 个（后端对数量设了上限），多批并行后按后端同样的规则合并
  const JDY2_BATCH = 50;
  const JDY2_LIST_LIMIT = 200;
  const batches: number[][] = [];
  for (let i = 0; i < systemIds.length; i += JDY2_BATCH) {
    batches.push(systemIds.slice(i, i + JDY2_BATCH));
  }
  const pages = await Promise.all(
    batches.map((ids) =>
      axios.get<{ items: ApprovalRuntimeTask[] }>(apiUrl('/tasks/mine'), {
        params: {
          system_ids: ids.join(','),
          status: input?.status ?? 'pending',
          task_type: input?.taskType ?? 'approve',
        },
        headers: headers(),
      }),
    ),
  );
  if (pages.length === 1) return pages[0].data?.items ?? [];

  const merged = pages.flatMap((res) => res.data?.items ?? []);
  merged.sort((a, b) => {
    const left = String((a as { created_at?: unknown }).created_at ?? '');
    const right = String((b as { created_at?: unknown }).created_at ?? '');
    if (left === right) return 0;
    return left < right ? 1 : -1;
  });

  return merged.slice(0, JDY2_LIST_LIMIT);
}

/** 首页角标：待审 + 退回重提，一次跨系统汇总，不再按系统逐个拉列表 */
export async function fetchMyPendingTodoCount(): Promise<number> {
  try {
    const res = await axios.get<{ count: number }>(apiUrl('/tasks/mine/count'), {
      headers: headers(),
    });
    const n = Number(res.data?.count ?? 0);

    return Number.isFinite(n) && n > 0 ? Math.floor(n) : 0;
  } catch {
    return 0;
  }
}

/** 被退回待我重新提交的：退回给发起人时生成的待办 */
export async function fetchMyResubmitTasks(input?: {
  systemId?: number;
}): Promise<ApprovalRuntimeTask[]> {
  return fetchMyApprovalTasks({
    systemId: input?.systemId,
    status: 'pending',
    taskType: 'resubmit',
  });
}

/** 抄送我的：节点激活时生成的只读知会 */
export async function fetchMyCcTasks(input?: {
  systemId?: number;
}): Promise<ApprovalRuntimeTask[]> {
  return fetchMyApprovalTasks({
    systemId: input?.systemId,
    status: 'all',
    taskType: 'cc',
  });
}

export async function fetchMyInitiatedInstances(input?: {
  systemId?: number;
  status?: ApprovalInstanceStatus | 'all';
}): Promise<ApprovalRuntimeInstance[]> {
  const systemIds = await resolveSystemIds(input?.systemId);
  const res = await axios.get<{ items: ApprovalRuntimeInstance[] }>(apiUrl('/instances/mine'), {
    params: {
      system_ids: systemIds.join(','),
      status: input?.status ?? 'all',
    },
    headers: headers(),
  });

  return res.data?.items ?? [];
}

/** 数据列表上一张表单最近一条审批实例的进度；没起过审批的表单不会出现 */
export interface ApprovalFormState {
  form_instance_id: string;
  instance_id: number;
  status: ApprovalInstanceStatus;
  current_node_id: string | null;
  /** 节点记录里没名字时，已结束的单据由后端给出说明文案；仍在流转的可能为 null */
  current_node_name: string | null;
  /** 只含审批类待办，不含抄送与退回重提 */
  pending_assignee_ids: number[];
}

/** 一页数据各自的审批进度；后端一次最多收 100 个 id */
export async function fetchApprovalStatesByForms(input: {
  systemId: number;
  formInstanceIds: string[];
}): Promise<ApprovalFormState[]> {
  if (!input.formInstanceIds.length) return [];
  const res = await axios.get<{ items: ApprovalFormState[] }>(apiUrl('/instances/by-forms'), {
    params: {
      system_id: input.systemId,
      form_instance_ids: input.formInstanceIds.join(','),
    },
    headers: headers(),
  });

  return res.data?.items ?? [];
}

/**
 * 实例详情。带上 task_id 后，后端会按该任务所在节点的字段权限剪裁 form_data。
 */
export async function fetchApprovalInstance(
  id: number,
  systemId?: number,
  taskId?: number,
): Promise<ApprovalRuntimeInstance> {
  const sid = systemId && systemId > 0 ? systemId : getApprovalSystemId() || 1;
  const res = await axios.get<ApprovalRuntimeInstance>(apiUrl(`/instances/${id}`), {
    params: taskId && taskId > 0 ? { system_id: sid, task_id: taskId } : { system_id: sid },
    headers: headers(),
  });
  return res.data;
}

export async function actOnApprovalTask(input: {
  taskId: number;
  action: 'approve' | 'reject' | 'rollback' | 'transfer' | 'addsign';
  comment?: string;
  systemId?: number;
  /** 退回目标节点；发起人传 ROLLBACK_TARGET_INITIATOR */
  targetNodeId?: string;
  /** 节点配了「由退回操作人选择」时，操作人当场选的重提走向 */
  resumeMode?: 'restart' | 'current';
  /** 转交受让人的平台 user_id，必须在 transfer_candidates 之内 */
  assigneeId?: number;
  /** 加签人的平台 user_id，必须都在 add_sign_candidates 之内 */
  assigneeIds?: number[];
  /** 加签方式，必须在 add_sign_modes 之内 */
  signMode?: 'before' | 'after' | 'parallel';
  /** 手写签名图片的 OSS 文件 id */
  signatureFileId?: number;
}): Promise<{
  task: ApprovalRuntimeTask;
  instance_status: ApprovalInstanceStatus;
  node_status: string | null;
}> {
  const sid = input.systemId && input.systemId > 0 ? input.systemId : getApprovalSystemId() || 1;
  const res = await axios.post(
    apiUrl(`/tasks/${input.taskId}/actions`),
    {
      system_id: sid,
      action: input.action,
      comment: input.comment ?? null,
      ...(input.targetNodeId ? { target_node_id: input.targetNodeId } : {}),
      ...(input.resumeMode ? { resume_mode: input.resumeMode } : {}),
      ...(input.assigneeId && input.assigneeId > 0 ? { assignee_id: input.assigneeId } : {}),
      ...(input.assigneeIds?.length ? { assignee_ids: input.assigneeIds } : {}),
      ...(input.signMode ? { sign_mode: input.signMode } : {}),
      ...(input.signatureFileId && input.signatureFileId > 0
        ? { signature_file_id: input.signatureFileId }
        : {}),
    },
    { headers: headers() },
  );
  return res.data;
}

/**
 * 发起人撤回自己发起的实例。
 *
 * 不走任务动作接口：撤回的操作人没有待办，他不站在任何节点上。
 */
export async function revokeApprovalInstance(input: {
  instanceId: number;
  comment?: string;
  systemId?: number;
}): Promise<{ instance_status: ApprovalInstanceStatus }> {
  const sid = input.systemId && input.systemId > 0 ? input.systemId : getApprovalSystemId() || 1;
  const res = await axios.post(
    apiUrl(`/instances/${input.instanceId}/revoke`),
    { system_id: sid, comment: input.comment ?? null },
    { headers: headers() },
  );
  return res.data;
}

/**
 * 抄送知会标为已读，打开详情即算看过。
 *
 * 不走任务动作接口：那条路专管推动流程，抄送人在那里会被挡下来——挡得对，
 * 读没读跟流程没关系，它不该有能力改变任何进度。
 */
export async function markCcTaskRead(input: {
  taskId: number;
  systemId?: number;
}): Promise<{ read_at: string | null }> {
  const sid = input.systemId && input.systemId > 0 ? input.systemId : getApprovalSystemId() || 1;
  const res = await axios.post(
    apiUrl(`/tasks/${input.taskId}/read`),
    { system_id: sid },
    { headers: headers() },
  );
  return res.data;
}

export function extractApprovalRuntimeError(error: unknown): string {
  const err = error as {
    response?: { data?: { message?: string }; status?: number };
    message?: string;
  };
  const status = err.response?.status;
  if (status === 404) {
    return '审批运行时接口未部署或不存在，请确认后端已发布 approval-runtime';
  }
  if (status === 501) {
    return '后端未启用 remote 模式，审批运行时不可用';
  }
  if (status === 503) {
    return 'workflow-service 或租户库不可用';
  }
  return err.response?.data?.message || err.message || '请求失败';
}

/**
 * 解析表单提交返回的 approval 字段，给出用户可读提示；无问题返回 null。
 * 未配置审批流（普通表单）、未触发启流、或 skipped 时不提示。
 */
export function describeApprovalStartResult(approval: unknown): string | null {
  // 普通表单 / 更新未再次启流：响应里常无 approval，属正常
  if (approval === null || approval === undefined) {
    return null;
  }
  if (typeof approval !== 'object') return null;
  const a = approval as Record<string, unknown>;
  // 无可用审批流（未配置、空流程等）按普通表单处理
  if (a.skipped === true) {
    return null;
  }
  if (a.ok === false) {
    if (a.reverted_to_draft === true && typeof a.message === 'string') return a.message; // jdy2-p4: reverted to draft
    const body = a.body as { message?: string } | undefined;
    const detail = body?.message || a.error || a.reason || `HTTP ${a.status || ''}`.trim();
    return `审批启流失败：${detail}`;
  }
  if (a.instance || a.ok === true) return null;
  return null;
}

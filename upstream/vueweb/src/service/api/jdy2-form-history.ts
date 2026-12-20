import axios, { type AxiosError } from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 数据修改留痕（第四波 Z3）：网关 GET /api/v1/forms/instances/history[/recent]。
 *
 * 一条历史 = 某人在某时把一条记录的哪些字段从什么改成了什么。before / after 是原始值，展示时按字段类型格式化
 * （见 views/cube/system-manage/pages/data-manage/jdy2-history/format.ts）。
 * 权限和看记录详情一样：看得到这条记录才看得到它的历史；功能关了（FORMS_HISTORY_ENABLED=false）接口回 404。
 */

export type HistoryOp =
  | 'create'
  | 'update'
  | 'delete'
  | 'subform_create'
  | 'subform_update'
  | 'subform_delete'
  | 'import_create'
  | 'import_update'
  | 'system'
  | 'approval';

export type HistorySource = 'web' | 'import' | 'api' | 'docgen' | 'approval' | 'share'; // jdy2-g5: share source

export interface HistoryChange {
  code: string;
  label: string;
  type: string;
  before: unknown;
  after: unknown;
  before_truncated?: boolean;
  after_truncated?: boolean;
}

export interface HistorySubformCell extends HistoryChange {
  /** 改后第几行（从 1 开始） */
  row: number;
}

export interface HistorySubformSummary {
  subform_id: string;
  code: string;
  label: string;
  rows_before: number;
  rows_after: number;
  added: number;
  removed: number;
  modified: number;
  added_rows: number[];
  removed_rows: number[];
  cells: HistorySubformCell[];
  cells_omitted: number;
  /** 行太多没逐行比，只有行数 */
  counts_only?: boolean;
}

export interface HistoryEntry {
  id: string;
  system_id: number;
  column_id: number;
  instance_id: string;
  definition_id: number;
  op: HistoryOp;
  source: HistorySource;
  actor_user_id: number;
  actor_name: string;
  /** ISO 时间（UTC） */
  at: string;
  request_id: string;
  changes: HistoryChange[];
  subform_summary: HistorySubformSummary[];
  status_change?: { from: string; to: string };
  note?: string;
}

export interface HistoryPage {
  items: HistoryEntry[];
  total: number;
  page: number;
  per_page: number;
}

/** 接口不存在 / 功能关闭（404）时抛它，界面据此隐藏入口 */
export class HistoryUnavailable extends Error {}

function headers(systemId: number): Record<string, string> {
  const h: Record<string, string> = { 'Content-Type': 'application/json' };
  const auth = getAuthorization();
  if (auth) h.Authorization = auth;
  if (systemId > 0) h['X-System-Id'] = String(systemId);
  return h;
}

function messageOf(error: unknown): string {
  const e = error as AxiosError<{ message?: string }>;
  return e?.response?.data?.message || (e instanceof Error ? e.message : '') || '加载修改记录失败';
}

async function getPage(path: string, systemId: number, params: Record<string, unknown>): Promise<HistoryPage> {
  try {
    const res = await axios.get<HistoryPage>(`${getServiceBaseURL()}/api/v1/forms/instances/${path}`, {
      params,
      headers: headers(systemId),
    });
    const data = res.data;
    return {
      items: Array.isArray(data?.items) ? data.items : [],
      total: Number(data?.total) || 0,
      page: Number(data?.page) || 1,
      per_page: Number(data?.per_page) || 20,
    };
  } catch (error) {
    const status = (error as AxiosError)?.response?.status;
    if (status === 404 && path === 'history') {
      // 记录本身不存在也是 404：交给调用方当「没有可看的历史」处理
      throw new HistoryUnavailable(messageOf(error));
    }
    throw new Error(messageOf(error));
  }
}

export function fetchInstanceHistory(input: {
  systemId: number;
  columnId: number;
  instanceId: string;
  page?: number;
  perPage?: number;
}): Promise<HistoryPage> {
  return getPage('history', input.systemId, {
    system_id: input.systemId,
    column_id: input.columnId,
    mongo_instance_id: input.instanceId,
    page: input.page ?? 1,
    per_page: input.perPage ?? 20,
  });
}

export function fetchRecentHistory(input: {
  systemId: number;
  columnId: number;
  page?: number;
  perPage?: number;
  actorUserId?: number | null;
  field?: string | null;
  op?: HistoryOp | null;
  from?: string | null;
  to?: string | null;
}): Promise<HistoryPage> {
  const params: Record<string, unknown> = {
    system_id: input.systemId,
    column_id: input.columnId,
    page: input.page ?? 1,
    per_page: input.perPage ?? 20,
  };
  if (input.actorUserId) params.actor_user_id = input.actorUserId;
  if (input.field) params.field = input.field;
  if (input.op) params.op = input.op;
  if (input.from) params.from = input.from;
  if (input.to) params.to = input.to;
  return getPage('history/recent', input.systemId, params);
}

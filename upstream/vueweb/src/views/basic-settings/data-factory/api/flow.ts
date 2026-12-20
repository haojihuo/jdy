import { http } from './http';

/** 默认直连 datafactory-service；经 backend 网关时设为 `/api/v1/data-factory` */
export const DF_API_PREFIX =
  (import.meta.env.VITE_DF_API_PREFIX as string | undefined)?.replace(/\/$/, '') ?? '/api/v1';

/**
 * 复制数据流。
 * - 开发直连原子服务：`/api/v1/flows/{id}/copy`
 * - 走 Laravel 聚合：`.env` 设置 `VITE_API_BASE_URL` 指向 backend，并设 `VITE_DF_API_PREFIX=/api/v1/data-factory`，即 `POST /api/v1/data-factory/flows/{id}/copy`
 */
export function copyFlow(flowId: number, appId: number, flowName?: string) {
  const body: Record<string, number | string> = { app_id: appId };
  if (flowName !== undefined) {
    const t = flowName.trim();
    if (t !== '') body.flow_name = t;
  }
  return http.post(`${DF_API_PREFIX}/flows/${flowId}/copy`, body);
}

export interface FlowQuotaDto {
  used: number;
  limit: number | null;
  can_create: boolean;
  unlimited: boolean;
  message: string | null;
}

export const DATA_FACTORY_QUOTA_EXCEEDED_FALLBACK =
  '数据流数量已达到当前套餐上限，请删除现有数据流或升级套餐';

/** GET /flows/quota — 套餐数据工厂卡片用量（新建/复制预检） */
export async function fetchFlowQuota(): Promise<FlowQuotaDto> {
  const { data } = await http.get<{ ok?: boolean; data?: FlowQuotaDto; message?: string }>(
    `${DF_API_PREFIX}/flows/quota`,
  );
  const row = data?.data;
  if (!row || typeof row !== 'object') {
    throw new Error(typeof data?.message === 'string' ? data.message : '无法获取数据流套餐额度');
  }
  return {
    used: Number(row.used) || 0,
    limit: row.limit === null || row.limit === undefined ? null : Number(row.limit),
    can_create: Boolean(row.can_create),
    unlimited: Boolean(row.unlimited),
    message: typeof row.message === 'string' ? row.message : null,
  };
}

export function isDataFactoryQuotaExceededError(error: unknown): boolean {
  if (!error || typeof error !== 'object' || !('response' in error)) return false;
  const res = (error as { response?: { status?: number; data?: { code?: string } } }).response;
  return res?.status === 409 && res?.data?.code === 'PLAN_DATA_FACTORY_QUOTA_EXCEEDED';
}

export function extractDataFactoryErrorMessage(error: unknown, fallback = '请求失败'): string {
  if (error && typeof error === 'object' && 'response' in error) {
    const d = (
      error as {
        response?: { data?: { message?: string; errors?: Record<string, string[]> } };
      }
    ).response?.data;
    if (d?.message) return String(d.message);
    if (d?.errors && typeof d.errors === 'object') {
      const first = Object.values(d.errors)[0];
      if (Array.isArray(first) && first[0]) return String(first[0]);
    }
  }
  if (isDataFactoryQuotaExceededError(error)) {
    return DATA_FACTORY_QUOTA_EXCEEDED_FALLBACK;
  }
  if (error instanceof Error && error.message) return error.message;
  return fallback;
}

/**
 * 删除数据流（元数据事务删除；默认同时 DROP 物理结果表）。
 * 网关路径示例：`DELETE /api/v1/data-factory/flows/{id}`，body 同下。
 */
export function deleteFlow(flowId: number, appId: number, dropPhysicalTables = true) {
  return http.delete(`${DF_API_PREFIX}/flows/${flowId}`, {
    data: {
      app_id: appId,
      drop_physical_tables: dropPhysicalTables,
    },
  });
}

/** 调度规则：获取 / 保存 */
export function getFlowSchedule(flowId: number, appId: number) {
  return http.get(`${DF_API_PREFIX}/flows/${flowId}/schedule`, { params: { app_id: appId } });
}

export function saveFlowSchedule(flowId: number, appId: number, body: Record<string, unknown>) {
  return http.post(`${DF_API_PREFIX}/flows/${flowId}/schedule`, { app_id: appId, ...body });
}

/** 运行日志（logId 即 df_flow_runs.id）：列表 / 详情 / 手动执行 / 重跑 */
export function listFlowRunLogs(
  flowId: number,
  appId: number,
  params: { page?: number; per_page?: number; status?: string } = {},
) {
  return http.get(`${DF_API_PREFIX}/flows/${flowId}/run-logs`, {
    params: { app_id: appId, ...params },
  });
}

export function getFlowRunLogDetail(flowId: number, logId: number, appId: number) {
  return http.get(`${DF_API_PREFIX}/flows/${flowId}/run-logs/${logId}`, {
    params: { app_id: appId },
  });
}

export function runFlowNow(flowId: number, appId: number) {
  return http.post(`${DF_API_PREFIX}/flows/${flowId}/run`, { app_id: appId });
}

const POLL_INTERVAL_MS = 1500;
const POLL_MAX_ROUNDS = 120;

/**
 * 轮询运行记录直至 success / failed / cancelled 或超时（与 POST …/run 异步投递配合）。
 */
export async function pollFlowRunUntilTerminal(
  flowId: number,
  runId: number,
  appId: number,
): Promise<{ ok: true } | { ok: false; message: string }> {
  for (let i = 0; i < POLL_MAX_ROUNDS; i++) {
    const { data } = await getFlowRunLogDetail(flowId, runId, appId);
    const run = data?.data?.run as Record<string, unknown> | undefined;
    const st = typeof run?.status === 'string' ? run.status : '';
    if (st === 'success') return { ok: true };
    if (st === 'failed') {
      const msg =
        typeof run?.error_message === 'string' && run.error_message.trim() !== ''
          ? run.error_message
          : '物化执行失败';
      return { ok: false, message: msg };
    }
    if (st === 'cancelled') return { ok: false, message: '任务已取消' };
    await new Promise<void>((resolve) => {
      setTimeout(resolve, POLL_INTERVAL_MS);
    });
  }
  return { ok: false, message: '执行超时，请稍后在更新日志中查看结果' };
}

export function rerunFlowLog(flowId: number, logId: number, appId: number) {
  return http.post(`${DF_API_PREFIX}/flows/${flowId}/run-logs/${logId}/rerun`, { app_id: appId });
}

export interface FlowOutputColumn {
  code: string;
  name: string;
  /** 结果表登记的字段类型：string/text/integer/number/date/time/datetime/boolean/json */
  type?: string;
}

export interface FlowOutputDataDto {
  dataset_name: string;
  table_name: string;
  last_update_time: string | null;
  columns: FlowOutputColumn[];
  rows: Array<Record<string, unknown>>;
  pagination: {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
  };
}

/** GET /flows/{id}/output-data — paginated materialized result rows */
export function fetchFlowOutputData(
  flowId: number,
  appId: number,
  params: { page?: number; per_page?: number } = {},
) {
  return http.get<{ ok?: boolean; data?: FlowOutputDataDto; message?: string }>(
    `${DF_API_PREFIX}/flows/${flowId}/output-data`,
    { params: { app_id: appId, ...params } },
  );
}

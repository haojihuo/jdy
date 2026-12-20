/**
 * 聚合页数据源：数据工厂输出表。
 *
 * 复用数据工厂模块已有的 http 实例与接口，不另起一套请求封装：
 * - 卡片列表来自 GET /flows（含输出表名、最后更新、发布状态）
 * - 字段与行数据来自 GET /flows/{flowId}/output-data
 */
import axios from 'axios';
import { getAuthorization } from '@/service/request/shared';
import { getServiceBaseURL } from '@/utils/service';
import { DF_API_PREFIX, fetchFlowOutputData } from '@/views/basic-settings/data-factory/api/flow';
import { http } from '@/views/basic-settings/data-factory/api/http';
import { type AggregateColumnRef, normalizeAggregateFieldType } from '../types/schema';

/** 属性面板里的一张数据源卡片 */
export interface AggregateDataSourceItem {
  flowId: number;
  /** 数据流名称，卡片标题 */
  name: string;
  /** 输出表业务名称 */
  datasetName: string;
  /** 物理结果表名（df_rt_*） */
  tableName: string;
  /** 最后更新时间，取列表接口的 display_update_time（已兜底到最近一次成功运行） */
  updatedAt: string;
}

export interface AggregateOutputData {
  datasetName: string;
  tableName: string;
  columns: AggregateColumnRef[];
  rows: Array<Record<string, unknown>>;
  total: number;
  currentPage: number;
  perPage: number;
}

interface FlowListApiItem {
  id: number;
  flow_name?: string | null;
  output_table_name?: string | null;
  output_dataset_name?: string | null;
  display_update_time?: string | null;
  updated_at?: string | null;
  /** 0 未发布 1 已发布，与 df_flows.publish_status 一致 */
  publish_status?: number | null;
}

interface FlowListResponse {
  data?: FlowListApiItem[];
  pagination?: { last_page?: number };
}

/** 接口对 per_page 的上限，超过会被拒绝 */
const FLOW_LIST_PAGE_SIZE = 100;

/** 最多翻几页，数据流很多时避免无节制请求 */
const FLOW_LIST_MAX_PAGES = 5;

/** 输出表数据接口同样限制每页最多 100 条 */
const OUTPUT_DATA_MAX_PER_PAGE = 100;

/**
 * 数据工厂的应用 ID。与数据工厂模块一致：优先环境变量，缺省为 1。
 * 数据隔离实际由请求头 X-Company-Id 保证，此处仅作应用维度过滤。
 */
export function resolveDataFactoryAppId(): number {
  const raw = import.meta.env.VITE_DF_APP_ID;
  const parsed = Number(raw);
  return Number.isInteger(parsed) && parsed > 0 ? parsed : 1;
}

function text(value: unknown): string {
  return typeof value === 'string' ? value.trim() : '';
}

async function fetchFlowPage(appId: number, page: number): Promise<FlowListResponse> {
  const { data } = await http.get<FlowListResponse>(`${DF_API_PREFIX}/flows`, {
    params: { app_id: appId, status: 1, page, per_page: FLOW_LIST_PAGE_SIZE },
  });
  return data ?? {};
}

/**
 * 可选作聚合页数据源的输出表。
 *
 * 只保留已发布且已产出物理表的数据流：
 * 草稿的输出表内容未经发布确认，未保存输出节点的数据流则根本取不到数据。
 */
export async function listAggregateDataSources(): Promise<AggregateDataSourceItem[]> {
  const appId = resolveDataFactoryAppId();

  const first = await fetchFlowPage(appId, 1);
  const rows: FlowListApiItem[] = Array.isArray(first.data) ? [...first.data] : [];

  // 先拿到总页数再并行补齐剩余页，避免逐页串行等待
  const lastPage = Math.min(Number(first.pagination?.last_page) || 1, FLOW_LIST_MAX_PAGES);
  const restPages = Array.from({ length: Math.max(0, lastPage - 1) }, (_, index) => index + 2);
  const rest = await Promise.all(restPages.map((page) => fetchFlowPage(appId, page)));
  rest.forEach((res) => {
    if (Array.isArray(res.data)) rows.push(...res.data);
  });

  return rows
    .filter((row) => Number(row.publish_status) === 1)
    .map((row) => ({
      flowId: Number(row.id) || 0,
      name: text(row.flow_name) || '未命名数据流',
      datasetName: text(row.output_dataset_name),
      tableName: text(row.output_table_name),
      updatedAt: text(row.display_update_time) || text(row.updated_at),
    }))
    .filter((item) => item.flowId > 0 && item.tableName !== '');
}

/**
 * jdy2-g5: published data —— 运行态（非超管）取已发布聚合页的数据：网关核对查看人对来源表单的权限后取数，
 * 只返回页面勾选的列；没有「数据工厂」菜单的员工也能看。返回形状同 fetchAggregateOutputData。
 */
export async function fetchAggregatePublishedData(
  scope: { systemAppId: number; columnId: number },
  params: { page?: number; perPage?: number } = {},
): Promise<AggregateOutputData> {
  const perPage = Math.min(Math.max(1, params.perPage ?? 20), OUTPUT_DATA_MAX_PER_PAGE);
  const headers: Record<string, string> = { Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  let body: any;
  try {
    const res = await axios.get(
      `${getServiceBaseURL()}/api/v1/system-apps/${scope.systemAppId}/columns/${scope.columnId}/aggregate/published/data`,
      { headers, params: { page: params.page ?? 1, per_page: perPage } },
    );
    body = res.data?.data;
  } catch (error) {
    const msg = axios.isAxiosError(error) ? (error.response?.data as { message?: unknown } | undefined)?.message : '';
    throw new Error(typeof msg === 'string' && msg.trim() ? msg : '加载聚合页数据失败');
  }
  const columns = Array.isArray(body?.columns) ? body.columns : [];
  const rows = Array.isArray(body?.rows) ? body.rows : [];
  return {
    datasetName: text(body?.dataset_name),
    tableName: text(body?.table_name),
    columns: columns.map((column: any) => ({
      code: text(column?.code),
      name: text(column?.name) || text(column?.code),
      type: normalizeAggregateFieldType(column?.type),
    })),
    rows,
    total: Number(body?.pagination?.total) || rows.length,
    currentPage: Number(body?.pagination?.current_page) || 1,
    perPage: Number(body?.pagination?.per_page) || rows.length,
  };
}

/** 取某个输出表的字段与行数据。列名 code 为物理列名，name 为业务列名（行数据的 key）。 */
export async function fetchAggregateOutputData(
  flowId: number,
  params: { page?: number; perPage?: number } = {},
): Promise<AggregateOutputData> {
  const appId = resolveDataFactoryAppId();
  const perPage = Math.min(Math.max(1, params.perPage ?? 20), OUTPUT_DATA_MAX_PER_PAGE);
  const { data } = await fetchFlowOutputData(flowId, appId, {
    page: params.page ?? 1,
    per_page: perPage,
  });

  const body = data?.data;
  const columns = Array.isArray(body?.columns) ? body.columns : [];
  const rows = Array.isArray(body?.rows) ? body.rows : [];

  return {
    datasetName: text(body?.dataset_name),
    tableName: text(body?.table_name),
    columns: columns.map((column) => ({
      code: text(column?.code),
      name: text(column?.name) || text(column?.code),
      type: normalizeAggregateFieldType(column?.type),
    })),
    rows,
    total: Number(body?.pagination?.total) || rows.length,
    currentPage: Number(body?.pagination?.current_page) || 1,
    perPage: Number(body?.pagination?.per_page) || rows.length,
  };
}

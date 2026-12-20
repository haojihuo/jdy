import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { DEFINITION_ROUTE, isValidDefId } from '@/views/platform-manage/customer-center/customer-center-utils';
import { getAuthorization } from '../request/shared';

/**
 * 平台后台「客户中心」接口（W5；契约 product/admin-handoff/C0-customer-stats契约.md §4，方案 product/21 §2）。
 *
 *   /api/v1/platform/customer-center/*                       custops（W2），网关守卫只放平台企业超管 / 管理员
 *   /api/v1/platform/customers/{id}/accounts                 上游，成员姓名 / 手机（仅平台超管；手机号前端一律再脱敏）
 *   /api/v1/billing/admin/companies/{id}[/orders|/ledger]    billing（订阅、钱包、订单、流水明细；C0 §4.5 billing 行）
 *
 * 第一波只读（契约 D6）。X3（契约 23 C6 / E2）起开放少量写操作，**都只发往 custops**、都由 custops 记审计（jdy-log-client）：
 *   标签增删 / 给客户设标签、「刷新快照」（L1）、评分规则试算 / 提交变更单（复核 / 拒绝 / 撤回走通用双审组件 createReviewApi）。
 * customer-center.test.ts 守护：写请求只能经本文件的 send()，且路径必须在 WRITE_PATHS 白名单里。
 *
 * mock：仅当 `import.meta.env.DEV && VITE_CUSTOMER_CENTER_MOCK === 'Y'`（本地 `pnpm dev` 时在 .env.local 打开）走
 * views/platform-manage/customer-center/mock；生产构建里该条件恒为 false，动态 import 被摇掉，mock 不进 dist。
 */

export type CustomerRow = Api.CustomerCenter.CustomerRow;
export type CustomerListQuery = Api.CustomerCenter.ListQuery;
export type CustomerStats = Api.CustomerCenter.Stats;
export type CustomerFilters = Api.CustomerCenter.Filters;
export type CustomerTabEnvelope = Api.CustomerCenter.TabEnvelope;
export type CustomerDefinition = Api.CustomerCenter.Definition;
export type CustomerDefinitionKind = Api.CustomerCenter.DefinitionKind;
export type CustomerPaged<T> = Api.CustomerCenter.Paged<T>;
export type CustomerResult<T> = Api.CustomerCenter.Result<T>;

export const CUSTOMER_CENTER_BASE = '/api/v1/platform/customer-center';

const MOCK_ENABLED = import.meta.env.DEV && import.meta.env.VITE_CUSTOMER_CENTER_MOCK === 'Y';

/**
 * 条件必须直接写在 import() 外面（字面量替换后变成 `if (false)`），rollup 才会把 mock chunk 整个摇掉；
 * 只靠上面的 MOCK_ENABLED 常量，dist 里仍会多出一个永远不加载的 customer-center-mock-*.js。
 */
function loadMock() {
  if (import.meta.env.DEV && import.meta.env.VITE_CUSTOMER_CENTER_MOCK === 'Y') {
    return import('@/views/platform-manage/customer-center/mock/customer-center-mock');
  }
  return Promise.reject(new Error('customer-center mock disabled'));
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

/** 拆 {code, message, data}；code 不是 OK 时按错误抛出。没包信封的（上游 accounts）原样返回 */
export function unwrapEnvelope<T>(body: unknown): T {
  const env = body as Partial<Api.CustomerCenter.Envelope<T>> | null;
  if (env && typeof env === 'object' && 'code' in env && 'data' in env) {
    const c = env.code;
    if (c !== undefined && c !== null && c !== 'OK' && c !== 0 && c !== '0') {
      throw Object.assign(new Error(env.message || '加载失败'), { code: c, data: env.data });
    }
    return env.data as T;
  }
  return body as T;
}

async function getAbs<T>(path: string, params?: object): Promise<T> {
  const { data } = await axios.get(`${getServiceBaseURL()}${path}`, { headers: headers(), params });
  return unwrapEnvelope<T>(data);
}

function get<T>(path: string, params?: object): Promise<T> {
  return getAbs<T>(`${CUSTOMER_CENTER_BASE}${path}`, params);
}

/** X3：客户中心允许的写操作（只发 custops；customer-center.test.ts 核对 send() 的每个调用都在这里） */
export const WRITE_PATHS = [
  /^\/tags$/,
  /^\/tags\/\d+$/,
  /^\/customers\/\d+\/tags$/,
  /^\/customers\/\d+\/refresh$/,
  /^\/score-rules\/preview$/,
  /^\/score-rules\/changes$/,
] as const;

type WriteMethod = 'post' | 'put' | 'delete';

async function send<T>(method: WriteMethod, path: string, body?: object): Promise<T> {
  if (!WRITE_PATHS.some((re) => re.test(path))) throw new Error(`customer-center: 不允许的写操作 ${path}`);
  const { data } = await axios.request({
    method,
    url: `${getServiceBaseURL()}${CUSTOMER_CENTER_BASE}${path}`,
    headers: { ...headers(), 'Content-Type': 'application/json' },
    data: method === 'delete' ? undefined : (body ?? {}),
    timeout: 120 * 1000,
  });
  return unwrapEnvelope<T>(data);
}

/** 写操作失败的提示：优先后端给的中文 message（422 / 409 / 429 都有），否则按状态码 */
export function writeErrorMessage(err: unknown, fallback = '操作失败'): string {
  const body = (err as { response?: { data?: { message?: unknown } } })?.response?.data;
  const msg = body && typeof body.message === 'string' ? body.message : '';
  if (msg && /[\u4e00-\u9fa5]/.test(msg)) return msg;
  const own = err instanceof Error && /[\u4e00-\u9fa5]/.test(err.message) ? err.message : '';
  if (own) return own;
  return statusOf(err) ? errorReason(err) : fallback;
}

/** 列表接口可能回 {items,total} 也可能直接回数组 */
export function normalizePaged<T>(data: unknown): CustomerPaged<T> {
  if (Array.isArray(data)) return { items: data as T[], total: data.length };
  const obj = (data ?? {}) as Partial<CustomerPaged<T>>;
  const items = Array.isArray(obj.items) ? obj.items : [];
  return { ...obj, items, total: typeof obj.total === 'number' ? obj.total : items.length };
}

function statusOf(err: unknown): number | undefined {
  return (err as { response?: { status?: number } })?.response?.status;
}

/** HTTP 错误 → 「暂不可用」的中文原因（不把后端英文原文给人看；C0 §4.10） */
export function errorReason(err: unknown): string {
  const status = statusOf(err);
  if (status === 403) return '没有权限查看（需平台企业超管 / 管理员）';
  if (status === 404) return '接口未就绪或数据不存在';
  if (status === 413) return '定义过大，无法预览';
  if (status === 429) return '请求太频繁，请稍后重试';
  if (status === 502) return '数据源暂不可用，请稍后重试';
  if (status === 503) return '客户中心服务暂不可用，请稍后重试';
  if (status && status >= 500) return '数据服务出错，请稍后重试';
  if (!status) return '网络异常，请稍后重试';
  return '数据暂不可用';
}

async function attempt<T>(fn: () => Promise<T>): Promise<CustomerResult<T>> {
  try {
    const data = await fn();
    return { available: data !== null && data !== undefined, data: data ?? null, reason: null };
  } catch (err) {
    return { available: false, data: null, reason: errorReason(err) };
  }
}

// ---------------- 列表（C0 §4.3 / §4.8 / §4.9） ----------------

export async function fetchCustomers(q: CustomerListQuery): Promise<CustomerPaged<CustomerRow>> {
  if (MOCK_ENABLED) return (await loadMock()).mockList(q);
  return normalizePaged<CustomerRow>(await get('/customers', q));
}

export async function fetchCustomerStats(includeHidden = false): Promise<CustomerStats> {
  if (MOCK_ENABLED) return (await loadMock()).mockStats();
  return get<CustomerStats>('/stats', includeHidden ? { include_hidden: 1 } : undefined);
}

export async function fetchFilters(): Promise<CustomerFilters> {
  const d = MOCK_ENABLED ? (await loadMock()).mockFilters() : await get<Partial<CustomerFilters>>('/filters');
  return {
    editions: d?.editions ?? [],
    subjects: d?.subjects ?? [],
    tags: d?.tags ?? [],
    industries: d?.industries ?? [],
    regions: d?.regions ?? [],
  };
}

// ---------------- 详情（C0 §4.5） ----------------

/** 概况（独立路径）。404 CUSTOMER_NOT_FOUND 时 reason 带 notFound 标记，页面回列表 */
export async function fetchOverview(companyId: number): Promise<CustomerResult<CustomerTabEnvelope> & { notFound?: boolean }> {
  try {
    const data = MOCK_ENABLED
      ? (await loadMock()).mockOverview(companyId)
      : await get<CustomerTabEnvelope>(`/customers/${companyId}/overview`);
    if (!data) return { available: false, data: null, reason: '客户不存在', notFound: true };
    return { available: true, data, reason: null };
  } catch (err) {
    return { available: false, data: null, reason: errorReason(err), notFound: statusOf(err) === 404 };
  }
}

/** 其余页签：整个请求失败（网络 / 5xx）才整页「暂不可用」；区块级失败由页面按 sections[*].status 分块降级 */
export function fetchTab(companyId: number, tab: Api.CustomerCenter.RemoteTab): Promise<CustomerResult<CustomerTabEnvelope>> {
  return attempt(async () => {
    if (MOCK_ENABLED) return (await loadMock()).mockTab(companyId, tab);
    return get<CustomerTabEnvelope>(`/customers/${companyId}/tabs/${tab}`);
  });
}

/** 只读定义（C0 §4.6；custops 每次查看写审计 customer.definition.view） */
export function fetchDefinition(
  companyId: number,
  kind: CustomerDefinitionKind,
  defId: string | number,
  systemId?: number | null,
): Promise<CustomerResult<CustomerDefinition>> {
  if (!isValidDefId(defId)) return Promise.resolve({ available: false, data: null, reason: '定义编号不合法' });
  const route = DEFINITION_ROUTE[kind];
  const qs = typeof systemId === 'number' && Number.isInteger(systemId) && systemId > 0 ? `?system_id=${systemId}` : '';
  return attempt(async () => {
    if (MOCK_ENABLED) return (await loadMock()).mockDefinition(companyId, route.service, route.kind, String(defId));
    return get<CustomerDefinition>(`/customers/${companyId}/definitions/${route.service}/${route.kind}/${encodeURIComponent(String(defId))}${qs}`);
  });
}

// ---------------- 网关已有接口（C0 §4.5「前端另行直调」列） ----------------

/** 成员姓名 / 手机 / 级别：上游 accounts（仅平台超管；平台管理员会 403 → 区块「暂不可用」）。手机号由页面 maskMobile 后再展示 */
export function fetchAccounts(companyId: number): Promise<CustomerResult<Api.CustomerCenter.UpstreamAccounts>> {
  return attempt(async () => {
    if (MOCK_ENABLED) return (await loadMock()).mockAccounts(companyId);
    return getAbs<Api.CustomerCenter.UpstreamAccounts>(`/api/v1/platform/customers/${companyId}/accounts`);
  });
}

/** 订阅与钱包（billing admin，已有接口；形状同 typings/billing-admin.d.ts CompanyDetail） */
export function fetchBillingDetail(companyId: number): Promise<CustomerResult<Api.BillingAdmin.CompanyDetail>> {
  return attempt(async () => {
    if (MOCK_ENABLED) return (await loadMock()).mockBillingDetail(companyId);
    return getAbs<Api.BillingAdmin.CompanyDetail>(`/api/v1/billing/admin/companies/${companyId}`);
  });
}

/** 订单 / 流水（W3 给 billing admin 补的两个接口；没上线时 404 → 区块「暂不可用」） */
export function fetchBillingList<T>(companyId: number, which: 'orders' | 'ledger'): Promise<CustomerResult<CustomerPaged<T>>> {
  return attempt(async () => {
    if (MOCK_ENABLED) return (await loadMock()).mockBillingList(companyId, which) as CustomerPaged<T>;
    return normalizePaged<T>(await getAbs(`/api/v1/billing/admin/companies/${companyId}/${which}`, { page: 1, per_page: 20 }));
  });
}

// ---------------- X3：标签、刷新快照、健康度趋势 ----------------

export async function fetchTags(): Promise<Api.CustomerCenter.TagItem[]> {
  const d = await get<unknown>('/tags');
  return normalizePaged<Api.CustomerCenter.TagItem>(d).items;
}

export function createTag(name: string, color: Api.CustomerCenter.TagColor): Promise<Api.CustomerCenter.TagItem> {
  return send('post', '/tags', { name, color });
}

export function deleteTag(tagId: number): Promise<unknown> {
  return send('delete', `/tags/${Math.trunc(tagId)}`);
}

/** 整体替换某客户的标签（最多 20 个）；返回该客户现在的标签 */
export async function setCustomerTags(companyId: number, tagIds: number[]): Promise<Api.CustomerCenter.Tag[]> {
  const d = await send<{ tags?: Api.CustomerCenter.Tag[] } | Api.CustomerCenter.Tag[]>('put', `/customers/${Math.trunc(companyId)}/tags`, { tag_ids: tagIds });
  return Array.isArray(d) ? d : (d?.tags ?? []);
}

/** 单家立即重取快照（custops 30 秒内同一家只刷一次 → 429）；返回新的概况 */
export function refreshCustomer(companyId: number): Promise<Api.CustomerCenter.TabEnvelope> {
  return send('post', `/customers/${Math.trunc(companyId)}/refresh`);
}

export function fetchHealthTrend(companyId: number, days = 90): Promise<CustomerResult<Api.CustomerCenter.HealthTrend>> {
  return attempt(() => get<Api.CustomerCenter.HealthTrend>(`/customers/${companyId}/health-trend`, { days }));
}

// ---------------- X3：评分规则（版本、试算、提交变更单；复核走通用双审组件） ----------------

/** createReviewApi(SCORE_RULES_BASE) → GET {base}/changes、POST {base}/changes/{id}/approve|reject|withdraw（X4 §1） */
export const SCORE_RULES_BASE = `${CUSTOMER_CENTER_BASE}/score-rules`;

export function fetchScoreRules(): Promise<Api.CustomerCenter.ScoreRulesIndex> {
  return get<Api.CustomerCenter.ScoreRulesIndex>('/score-rules');
}

export function fetchRuleVersion(version: number): Promise<Api.CustomerCenter.RuleVersion> {
  return get<Api.CustomerCenter.RuleVersion>(`/score-rules/versions/${Math.trunc(version)}`);
}

export function previewRules(config: Api.CustomerCenter.RuleConfig): Promise<Api.CustomerCenter.RulePreviewResult> {
  return send('post', '/score-rules/preview', { config });
}

/** 提交规则变更（改参数：config；回滚：rollback_to）。返回 X4 ReviewChange */
export function submitRuleChange(body: {
  base_version: number;
  reason: string;
  title?: string;
  config?: Api.CustomerCenter.RuleConfig;
  rollback_to?: number;
}): Promise<unknown> {
  return send('post', '/score-rules/changes', body);
}

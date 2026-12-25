import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 平台端「费用」接口（契约 product/10-套餐钱包研发契约.md §5.4）。
 *
 * 路径：网关 /api/v1/billing/admin/* 原样转发到 billing-service，网关负责带上 X-Platform-Admin 等头（§2），
 * 不是平台企业管理员的人调这里会直接 403 —— 前端菜单也只对平台管理员下发（requiresServerMenu）。
 * 用默认 axios 实例：jdy2-axios-401 已经挂在它上面，掉线统一回登录页。
 *
 * 金额：接口一律「分」/「微元」，换算只在这个文件里做，页面不自己乘除，避免一处写错差 100 倍。
 */

export type BillingEdition = Api.BillingAdmin.Edition;
export type BillingEditionInput = Api.BillingAdmin.EditionInput;
export type BillingSku = Api.BillingAdmin.Sku;
export type BillingSkuInput = Api.BillingAdmin.SkuInput;
export type BillingPack = Api.BillingAdmin.Pack;
export type BillingPackInput = Api.BillingAdmin.PackInput;
export type BillingMeter = Api.BillingAdmin.Meter;
export type BillingMeterInput = Api.BillingAdmin.MeterInput;
export type BillingCompanyBrief = Api.BillingAdmin.CompanyBrief;
export type BillingCompanyDetail = Api.BillingAdmin.CompanyDetail;
export type BillingWalletAdjustment = Api.BillingAdmin.WalletAdjustment;
export type BillingAdminCredit = Api.BillingAdmin.AdminCredit;
export type BillingTransfer = Api.BillingAdmin.Transfer;
export type BillingRefund = Api.BillingAdmin.Refund;
export type BillingReviewable = Api.BillingAdmin.Reviewable;
export type BillingReviewStatus = Api.BillingAdmin.ReviewStatus;
export type BillingRevenueReport = Api.BillingAdmin.RevenueReport;
export type BillingUsageRankRow = Api.BillingAdmin.UsageRankRow;
export type BillingCostRow = Api.BillingAdmin.CostRow;
export type BillingReconcileResult = Api.BillingAdmin.ReconcileResult;
export type BillingPaged<T> = Api.BillingAdmin.Paged<T>;

const BASE = '/api/v1/billing/admin';

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

/** 拆 {code, message, data}；code 不是 OK 时按错误抛出，message 交给 jdy2ErrorMessage 判断能不能给人看 */
function unwrap<T>(body: unknown): T {
  const env = body as Partial<Api.BillingAdmin.Envelope<T>> | null;
  if (env && typeof env === 'object' && 'code' in env && 'data' in env) {
    if (env.code && env.code !== 'OK') {
      throw Object.assign(new Error(env.message || '操作失败'), { code: env.code, data: env.data });
    }
    return env.data as T;
  }
  // 兼容直接返回数据（没包信封）的情况
  return body as T;
}

async function get<T>(path: string, params?: object): Promise<T> {
  const { data } = await axios.get(`${getServiceBaseURL()}${BASE}${path}`, { headers: headers(), params });
  return unwrap<T>(data);
}

async function post<T>(path: string, body?: unknown): Promise<T> {
  const { data } = await axios.post(`${getServiceBaseURL()}${BASE}${path}`, body ?? {}, { headers: headers() });
  return unwrap<T>(data);
}

async function put<T>(path: string, body: unknown): Promise<T> {
  const { data } = await axios.put(`${getServiceBaseURL()}${BASE}${path}`, body, { headers: headers() });
  return unwrap<T>(data);
}

/** 列表接口可能回 {items,total}，也可能直接回数组；统一成 {items,total} */
function paged<T>(data: unknown): BillingPaged<T> {
  if (Array.isArray(data)) return { items: data as T[], total: data.length };
  const obj = (data ?? {}) as Partial<BillingPaged<T>>;
  const items = Array.isArray(obj.items) ? obj.items : [];
  return { items, total: typeof obj.total === 'number' ? obj.total : items.length };
}

// ---------------- 版本 / 价格 / 资源包 ----------------

export async function fetchEditions(): Promise<BillingEdition[]> {
  return paged<BillingEdition>(await get('/editions')).items;
}

/** 保存即生成新模板版本（只增不改），已售订阅仍按原版本 */
export function saveEdition(input: BillingEditionInput): Promise<BillingEdition> {
  return put('/editions', input);
}

export async function fetchSkus(): Promise<BillingSku[]> {
  return paged<BillingSku>(await get('/skus')).items;
}

export function saveSku(input: BillingSkuInput): Promise<BillingSku> {
  return put('/skus', input);
}

export async function fetchPacks(): Promise<BillingPack[]> {
  return paged<BillingPack>(await get('/packs')).items;
}

export function savePack(input: BillingPackInput): Promise<BillingPack> {
  return put('/packs', input);
}

// ---------------- 计量项 ----------------

export async function fetchMeters(): Promise<BillingMeter[]> {
  return paged<BillingMeter>(await get('/meters')).items;
}

export function saveMeter(input: BillingMeterInput): Promise<BillingMeter> {
  return put('/meters', input);
}

// ---------------- 企业 ----------------

export async function fetchCompanies(query: { keyword?: string; page?: number; per_page?: number }) {
  return paged<BillingCompanyBrief>(await get('/companies', query));
}

export function fetchCompanyDetail(id: number): Promise<BillingCompanyDetail> {
  return get(`/companies/${id}`);
}

export function assignSubscription(id: number, input: Api.BillingAdmin.AssignSubscriptionInput) {
  return post<unknown>(`/companies/${id}/subscription`, input);
}

export function grantQuota(id: number, input: Api.BillingAdmin.GrantInput) {
  return post<unknown>(`/companies/${id}/grant`, input);
}

// ---------------- 财务（双人审核） ----------------

export interface ReviewQuery {
  status?: BillingReviewStatus | '';
  keyword?: string;
  page?: number;
  per_page?: number;
}

/** 调账列表：契约只列了 POST，列表 / 驳回由 F 交接单请 A 补（GET 同路径、POST {id}/reject） */
export async function fetchWalletAdjustments(query: ReviewQuery) {
  return paged<BillingWalletAdjustment>(await get('/wallet-adjustments', query));
}

export function createWalletAdjustment(input: Api.BillingAdmin.WalletAdjustmentInput) {
  return post<BillingWalletAdjustment>('/wallet-adjustments', input);
}

export function approveWalletAdjustment(id: number) {
  return post<unknown>(`/wallet-adjustments/${id}/approve`);
}

export function rejectWalletAdjustment(id: number, reason: string) {
  return post<unknown>(`/wallet-adjustments/${id}/reject`, { reason });
}

export async function fetchAdminCredits(query: ReviewQuery) {
  return paged<BillingAdminCredit>(await get('/credits', query));
}

export function createAdminCredit(input: Api.BillingAdmin.AdminCreditInput) {
  return post<BillingAdminCredit>('/credits', input);
}

export function approveAdminCredit(id: number) {
  return post<unknown>(`/credits/${id}/approve`);
}

export function rejectAdminCredit(id: number, reason: string) {
  return post<unknown>(`/credits/${id}/reject`, { reason });
}

export async function fetchTransfers(query: { status?: string; keyword?: string; page?: number; per_page?: number }) {
  return paged<BillingTransfer>(await get('/transfers', query));
}

/** amount_cents：实际到账金额（可能与申请金额不同，以银行流水为准） */
export function approveTransfer(no: string, body: { amount_cents: number; remark?: string }) {
  return post<unknown>(`/transfers/${encodeURIComponent(no)}/approve`, body);
}

export function rejectTransfer(no: string, reason: string) {
  return post<unknown>(`/transfers/${encodeURIComponent(no)}/reject`, { reason });
}

/** toBalance：套餐 / 资源包的订单退款是不是退到企业余额并收回权益（平台开关；老版本计费服务不返回 = 不是） */
export async function fetchRefunds(query: ReviewQuery) {
  const raw = await get<{ order_refund_to_balance?: boolean }>('/refunds', query);
  return { ...paged<BillingRefund>(raw), toBalance: raw?.order_refund_to_balance === true };
}

/** 套餐 / 资源包订单退款试算 */
export function fetchOrderRefundPreview(companyId: number, orderNo: string) {
  return get<Api.BillingAdmin.OrderRefundPreview>('/refunds/order-preview', { company_id: companyId, order_no: orderNo });
}

export function createRefund(input: Api.BillingAdmin.RefundInput) {
  return post<BillingRefund>('/refunds', input);
}

export function approveRefund(id: number) {
  return post<unknown>(`/refunds/${id}/approve`);
}

export function rejectRefund(id: number, reason: string) {
  return post<unknown>(`/refunds/${id}/reject`, { reason });
}

// ---------------- 报表 ----------------

export function fetchRevenueReport(query: { from: string; to: string; group_by?: 'day' | 'month' }) {
  return get<BillingRevenueReport>('/reports/revenue', query);
}

export async function fetchUsageReport(query: { month: string; meter?: string; limit?: number }) {
  return paged<BillingUsageRankRow>(await get('/reports/usage', query)).items;
}

export async function fetchCostReport(query: { month: string }) {
  return paged<BillingCostRow>(await get('/reports/cost', query)).items;
}

export async function fetchReconcile(query: { status?: string }): Promise<BillingReconcileResult> {
  const data = await get<unknown>('/reconcile', query);
  const obj = (data ?? {}) as Partial<BillingReconcileResult>;
  return {
    last_run_at: obj.last_run_at ?? null,
    ok: obj.ok ?? null,
    items: paged<Api.BillingAdmin.ReconcileAlert>(Array.isArray(data) ? data : obj.items ?? []).items,
  };
}

// ---------------- 换算与展示（页面统一用这里的） ----------------

const MICROS_PER_YUAN = 1_000_000;

/** 分 → 「1,234.50」（不带符号） */
export function centsToYuanText(cents: number | null | undefined): string {
  if (cents === null || cents === undefined || !Number.isFinite(Number(cents))) return '-';
  return (Number(cents) / 100).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

/** 分 → 「¥1,234.50」 */
export function formatCents(cents: number | null | undefined): string {
  const t = centsToYuanText(cents);
  return t === '-' ? '-' : `¥${t}`;
}

/** 元（输入框里的数）→ 分；四舍五入到整分 */
export function yuanToCents(yuan: number | null | undefined): number {
  return Math.round(Number(yuan || 0) * 100);
}

export function centsToYuan(cents: number | null | undefined): number {
  return Number(cents || 0) / 100;
}

/** 微元 → 元（数字，最多 6 位小数） */
export function microsToYuan(micros: number | null | undefined): number | null {
  if (micros === null || micros === undefined) return null;
  return Number(micros) / MICROS_PER_YUAN;
}

/** 元 → 微元（整数） */
export function yuanToMicros(yuan: number | null | undefined): number | null {
  if (yuan === null || yuan === undefined || Number.isNaN(Number(yuan))) return null;
  return Math.round(Number(yuan) * MICROS_PER_YUAN);
}

/** 微元 → 「¥0.05」，去掉多余的 0 */
export function formatMicros(micros: number | null | undefined): string {
  const y = microsToYuan(micros);
  if (y === null) return '-';
  return `¥${y.toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 6 })}`;
}

/** 上限展示：-1 = 不限 */
export function formatLimit(value: number | null | undefined, unit = ''): string {
  if (value === null || value === undefined) return '-';
  if (Number(value) === -1) return '不限';
  return `${Number(value).toLocaleString('zh-CN')}${unit ? ` ${unit}` : ''}`;
}

export function formatTime(value: string | null | undefined): string {
  if (!value) return '-';
  return String(value).replace('T', ' ').replace(/\.\d+Z?$/, '').replace(/Z$/, '').slice(0, 19);
}

export function formatDate(value: string | null | undefined): string {
  if (!value) return '-';
  return String(value).slice(0, 10);
}

// ---------------- 字典（后端没给名字时兜底；以 /admin/meters 返回的为准） ----------------

export const EDITION_LABELS: Record<string, string> = {
  FREE: '免费版',
  BASIC: '基础版',
  PRO: '专业版',
  FLAGSHIP: '旗舰版',
  INTERNAL: '内部无限版',
};

export const CYCLE_LABELS: Record<string, string> = { MONTH: '月付', YEAR: '年付', FOREVER: '永久' };

export const METER_TYPE_LABELS: Record<string, string> = {
  STOCK: '存量',
  FLOW: '月度用量',
  CAP: '单次上限',
  RATE: '并发',
  FEATURE: '功能开关',
};

/** 契约 §3 功能开关（edition.features 的 key） */
export const FEATURE_LABELS: Record<string, string> = {
  f_ai_studio: 'AI 生成系统',
  f_ai_insight: 'AI 问数',
  f_ai_tools: 'AI 小工具',
  f_custom_page: '自定义页面',
  f_page_assist: '页面助手',
  f_data_factory: '数据工厂',
  f_docgen: '单据生成',
  f_docgen_custom: '自建生成规则',
  f_df_external: '外部数据源（连数据库、传文件）',
  f_weboffice: '在线文档',
  f_survey: '问卷',
  f_message_push: '消息推送',
  f_print_designer: '打印模板设计',
  f_form_import: '表单 Excel 导入', // 低代码第四波 Z1
  f_form_export: '表单 Excel 导出', // 低代码第四波 Z1
  f_overage: '允许「余额续用」',
};

export const SUBSCRIPTION_STATUS: Record<string, { text: string; type: 'success' | 'warning' | 'danger' | 'info' | 'primary' }> = {
  ACTIVE: { text: '生效中', type: 'success' },
  TRIAL: { text: '试用中', type: 'primary' },
  GRACE: { text: '宽限期', type: 'warning' },
  EXPIRED: { text: '已到期', type: 'danger' },
  NONE: { text: '未开通', type: 'info' },
};

export const REVIEW_STATUS: Record<string, { text: string; type: 'success' | 'warning' | 'danger' | 'info' }> = {
  PENDING: { text: '待审核', type: 'warning' },
  PENDING_REVIEW: { text: '待审核', type: 'warning' },
  APPROVED: { text: '已通过', type: 'success' },
  REJECTED: { text: '已驳回', type: 'danger' },
  CLOSED: { text: '已关闭', type: 'info' },
};

export function statusMeta<M extends { text: string; type: string }>(
  map: Record<string, M>,
  status: string | null | undefined,
): M | { text: string; type: 'info' } {
  return (status && map[status]) || { text: status || '-', type: 'info' as const };
}

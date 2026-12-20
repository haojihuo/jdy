import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { PartnerApiError } from './partner-core';

/**
 * 服务商体系 V2 · N2 推广佣金（契约 product/20 V1–V3、V6）。
 *
 *   /api/v1/partner/commission/**          伙伴端（partner-service）：概览 / 佣金明细 / 月度账单 / 提现（N1 的概览页也用 fetchCommissionOverview）
 *   /api/v1/billing/admin/commission/**    平台端（billing，网关只放平台管理员）：分成规则（带版本）/ 明细 / 计提来源 / 账单双审 / 欠款
 *
 * 两边都回 {code:'OK', message, data}，金额一律「分」。错误统一转 PartnerApiError，页面用 handlePartnerError 出提示。
 */

const PARTNER = '/api/v1/partner/commission';
const ADMIN = '/api/v1/billing/admin/commission';

export type RevenueType = 'FIRST_PURCHASE' | 'RENEWAL' | 'UPGRADE' | 'AI_POINTS' | 'RESOURCE_PACK' | 'OFFICIAL_APP' | 'THIRD_PARTY_APP';

export type ItemStatus = 'PENDING' | 'DUE' | 'IN_STATEMENT' | 'SETTLED' | 'VOID';

export type StatementStatus = 'GENERATED' | 'FIRST_APPROVED' | 'CREDITED' | 'REJECTED';

export interface CommissionOverview {
  subject_id: number;
  month: string;
  month_estimate_cents: number;
  pending_settlement_cents: number;
  cooling_cents: number;
  settled_cents: number;
  debt_cents: number;
  wallet: { wallet_code: string; available_cents: number; frozen_cents: number } | null;
  cooling_days: number;
  enabled: boolean;
  can_withdraw?: boolean;
}

export interface CommissionItem {
  id: number;
  item_no: string;
  item_type: 'ACCRUAL' | 'CLAWBACK';
  subject_id: number;
  partner_company_id: number | null;
  company_id: number;
  order_no: string;
  line_no: number | null;
  revenue_type: RevenueType;
  revenue_type_name: string;
  tier_code: string;
  tier_name: string;
  tier_source: string;
  rule_version: number;
  rate_bp: number;
  base_cents: number;
  amount_cents: number;
  original_cents: number;
  reversed_cents: number;
  status: ItemStatus;
  statement_id: number | null;
  paid_at: string;
  cooling_ends_at: string;
  created_at: string | null;
}

export interface CommissionStatement {
  id: number;
  statement_no: string;
  subject_id: number;
  partner_company_id: number | null;
  period: string;
  cutoff_at: string;
  item_count: number;
  accrual_cents: number;
  clawback_cents: number;
  net_cents: number;
  debt_offset_cents: number;
  payable_cents: number;
  new_debt_cents: number;
  status: StatementStatus;
  first_reviewer_id: number | null;
  first_reviewed_at: string | null;
  second_reviewer_id: number | null;
  second_reviewed_at: string | null;
  next_step: 'first_review' | 'second_review' | null;
  review_note: string | null;
  reject_reason: string | null;
  wallet_code: string | null;
  txn_no: string | null;
  credited_at: string | null;
  created_at: string | null;
  items?: CommissionItem[];
}

export interface CommissionSource {
  id: number;
  source_key: string;
  order_no: string;
  line_no: number | null;
  order_type: string;
  company_id: number;
  revenue_type: RevenueType;
  paid_cash_cents: number;
  base_cents: number;
  refunded_cash_cents: number;
  status: 'PENDING' | 'ACCRUED' | 'SKIPPED' | 'ERROR';
  skip_reason: string | null;
  attempts: number;
  last_error: string | null;
  paid_at: string;
}

export interface CommissionRule {
  revenue_type: RevenueType;
  tier_code: string;
  rate_bp: number;
}

export interface CommissionRuleSet {
  version: number;
  status?: string;
  note?: string | null;
  created_by?: number;
  effective_from?: string;
  rules: CommissionRule[];
  types: Record<string, string>;
  tiers: Record<string, string>;
  versions?: { version: number; status: string; note: string | null; created_by: number; effective_from: string }[];
  cooling_days?: number;
  enabled?: boolean;
  /** 每条比例上限（万分比，默认 5000 = 50%） */
  max_rate_bp?: number;
  /** 待复核的规则修改（双审：提交人以外的平台管理员复核通过才生效） */
  pending_change?: CommissionRuleChange | null;
}

export interface CommissionRuleChange {
  id: number;
  status: 'PENDING' | 'APPROVED' | 'REJECTED';
  base_version: number;
  note: string | null;
  rules: CommissionRule[];
  diff: { revenue_type: RevenueType; tier_code: string; from_bp: number | null; to_bp: number | null }[];
  requested_by: number;
  requested_by_me: boolean;
  reviewed_by: number | null;
  reviewed_at: string | null;
  review_note: string | null;
  reject_reason: string | null;
  result_version: number | null;
  created_at: string | null;
}

export interface CommissionDebt {
  id: number;
  subject_id: number;
  amount_cents: number;
  remaining_cents: number;
  origin_statement_id: number | null;
  status: 'OPEN' | 'CLEARED';
  created_at: string | null;
}

export interface Paged<T> {
  items: T[];
  total: number;
  page?: number;
  page_size?: number;
  sum_cents?: number;
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown, status?: number): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as { code: string; message?: string; data: T };
    if (env.code !== 'OK' && env.code !== 'ok') {
      throw new PartnerApiError(String(env.code), env.message || '', env.data, status);
    }
    return env.data;
  }
  return body as T;
}

function rethrow(e: unknown): never {
  if (axios.isAxiosError(e) && e.response?.data && typeof e.response.data === 'object' && 'code' in e.response.data) {
    const d = e.response.data as { code: string; message?: string; data?: unknown };
    throw new PartnerApiError(String(d.code), d.message || '', d.data, e.response.status);
  }
  throw e;
}

async function call<T>(method: 'get' | 'post' | 'put', path: string, payload?: object): Promise<T> {
  try {
    const url = `${getServiceBaseURL()}${path}`;
    const res =
      method === 'get'
        ? await axios.get(url, { headers: headers(), params: payload })
        : await axios[method](url, payload ?? {}, { headers: headers() });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    if (e instanceof PartnerApiError) throw e;
    return rethrow(e);
  }
}

function clean<T extends object>(params: T): Partial<T> {
  const out: Record<string, unknown> = {};
  Object.entries(params).forEach(([k, v]) => {
    if (v !== '' && v !== null && v !== undefined) out[k] = v;
  });
  return out as Partial<T>;
}

// ---------------------------------------------------------------- 字典
export const REVENUE_TYPES: Record<RevenueType, string> = {
  FIRST_PURCHASE: '平台首次订阅',
  RENEWAL: '续费',
  UPGRADE: '套餐升级',
  AI_POINTS: 'AI 点数充值',
  RESOURCE_PACK: '资源扩容包',
  OFFICIAL_APP: '官方收费应用',
  THIRD_PARTY_APP: '第三方应用',
};

/**
 * 明细 / 筛选用的全部收入类型 —— jdy2-site: Q5（Q4 新增两种）。
 * 不并进 REVENUE_TYPES：那张表驱动平台「分成规则」编辑行，OFFICIAL_SITE_THEME 没配时 billing 按 OFFICIAL_APP 走，
 * 若出现在编辑器里会以 0 保存覆盖；DISTRIBUTION 的比例来自订单行快照，不进规则表。
 */
export const REVENUE_TYPE_LABELS: Record<string, string> = {
  ...REVENUE_TYPES,
  OFFICIAL_SITE_THEME: '官方收费官网主题 / 区块',
  DISTRIBUTION: '商品分销佣金',
};

export const TIERS: Record<string, string> = {
  BASIC: '基础合作伙伴',
  GROWTH: '成长合作伙伴',
  CORE: '核心合作伙伴',
  STRATEGIC: '战略合作伙伴',
  '*': '所有等级',
};

export const ITEM_STATUS: Record<string, { label: string; type: 'success' | 'warning' | 'info' | 'danger' | 'primary' }> = {
  PENDING: { label: '冷静期中', type: 'warning' },
  DUE: { label: '待出账', type: 'primary' },
  IN_STATEMENT: { label: '账单审核中', type: 'primary' },
  SETTLED: { label: '已结算', type: 'success' },
  VOID: { label: '已冲销', type: 'info' },
};

export const STATEMENT_STATUS: Record<string, { label: string; type: 'success' | 'warning' | 'info' | 'danger' | 'primary' }> = {
  GENERATED: { label: '待初审', type: 'warning' },
  FIRST_APPROVED: { label: '待复核', type: 'primary' },
  CREDITED: { label: '已入账', type: 'success' },
  REJECTED: { label: '已驳回', type: 'info' },
};

export const SOURCE_STATUS: Record<string, { label: string; type: 'success' | 'warning' | 'info' | 'danger' }> = {
  PENDING: { label: '待计提', type: 'warning' },
  ACCRUED: { label: '已计提', type: 'success' },
  SKIPPED: { label: '不计提', type: 'info' },
  ERROR: { label: '失败', type: 'danger' },
};

export const SKIP_REASONS: Record<string, string> = {
  no_binding: '没有推荐归属',
  orphan: '归属已成孤儿',
  unbound: '归属已解绑',
  bound_after_payment: '付款早于绑定',
  subject_inactive: '伙伴已被拉黑',
  subject_missing: '伙伴主体不存在',
  self_referral: '伙伴自己的企业',
  no_tier: '取不到等级',
  no_rule: '没有对应规则',
  zero_amount: '佣金不足 1 分',
  refunded: '计提前已全额退款',
  not_partner_at_payment: '付款时伙伴还没有合作等级',
};

export function bpText(bp: number): string {
  return `${(bp / 100).toFixed(bp % 100 === 0 ? 0 : 2)}%`;
}

export function yuan(cents: number | null | undefined): string {
  const v = Number(cents ?? 0) / 100;
  return `¥${v.toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export function fmtTime(v?: string | null): string {
  if (!v) return '—';
  return String(v).replace('T', ' ').slice(0, 16);
}

// ---------------------------------------------------------------- 伙伴端
export const fetchCommissionOverview = () => call<CommissionOverview>('get', `${PARTNER}/overview`);
export const fetchCommissionItems = (params: { status?: string; revenue_type?: string; statement_id?: number; page?: number; page_size?: number }) =>
  call<Paged<CommissionItem>>('get', `${PARTNER}/items`, clean(params));
export const fetchCommissionStatements = (params: { page?: number; page_size?: number }) =>
  call<Paged<CommissionStatement>>('get', `${PARTNER}/statements`, clean(params));
export const fetchCommissionStatement = (id: number) => call<CommissionStatement>('get', `${PARTNER}/statements/${id}`);
export const withdrawCommission = (amountCents: number, idempotencyKey: string) =>
  call<{ status: string; admin_request_id: number | null; amount_cents: number }>('post', `${PARTNER}/withdraw`, {
    amount_cents: amountCents,
    idempotency_key: idempotencyKey,
  });

// ---------------------------------------------------------------- 平台端
export const fetchAdminCommissionRules = () => call<CommissionRuleSet>('get', `${ADMIN}/rules`);
export const fetchAdminCommissionRuleVersion = (version: number) => call<CommissionRuleSet>('get', `${ADMIN}/rules/versions/${version}`);
/** 提交规则修改（不立即生效，等另一位平台管理员复核） */
export const saveAdminCommissionRules = (rules: CommissionRule[], note: string, baseVersion: number) =>
  call<CommissionRuleChange>('put', `${ADMIN}/rules`, { rules, note, base_version: baseVersion });
export const fetchAdminCommissionRuleChanges = () => call<{ items: CommissionRuleChange[] }>('get', `${ADMIN}/rules/changes`);
export const approveAdminCommissionRuleChange = (id: number, note?: string) =>
  call<CommissionRuleChange & { rule_set: CommissionRuleSet }>('post', `${ADMIN}/rules/changes/${id}/approve`, { note });
export const rejectAdminCommissionRuleChange = (id: number, reason: string) =>
  call<CommissionRuleChange>('post', `${ADMIN}/rules/changes/${id}/reject`, { reason });
export const fetchAdminCommissionSummary = () =>
  call<{
    by_status: Record<string, { count: number; amount_cents: number }>;
    by_revenue_type: Record<string, { count: number; amount_cents: number }>;
    sources: Record<string, number>;
    statements_pending: number;
    credited_cents: number;
    debt_cents: number;
    enabled: boolean;
  }>('get', `${ADMIN}/summary`);
export const fetchAdminCommissionItems = (params: {
  subject_id?: number | string;
  company_id?: number | string;
  status?: string;
  revenue_type?: string;
  order_no?: string;
  statement_id?: number;
  page?: number;
  page_size?: number;
}) => call<Paged<CommissionItem>>('get', `${ADMIN}/items`, clean(params));
export const fetchAdminCommissionSources = (params: { status?: string; company_id?: number | string; order_no?: string; page?: number; page_size?: number }) =>
  call<Paged<CommissionSource>>('get', `${ADMIN}/sources`, clean(params));
export const retryAdminCommissionSource = (id: number) => call<{ result: string; source: CommissionSource }>('post', `${ADMIN}/sources/${id}/retry`);
export const fetchAdminCommissionStatements = (params: { status?: string; subject_id?: number | string; period?: string; page?: number; page_size?: number }) =>
  call<Paged<CommissionStatement>>('get', `${ADMIN}/statements`, clean(params));
export const fetchAdminCommissionStatement = (id: number) => call<CommissionStatement>('get', `${ADMIN}/statements/${id}`);
export const generateAdminCommissionStatements = (body: { period?: string; subject_id?: number; dry_run?: boolean }) =>
  call<{ period: string; generated: number; skipped: number; statements: CommissionStatement[] }>('post', `${ADMIN}/statements/generate`, clean(body));
export const approveAdminCommissionStatement = (id: number, note?: string) =>
  call<CommissionStatement>('post', `${ADMIN}/statements/${id}/approve`, clean({ note }));
export const rejectAdminCommissionStatement = (id: number, reason: string) =>
  call<CommissionStatement>('post', `${ADMIN}/statements/${id}/reject`, { reason });
export const fetchAdminCommissionDebts = (params: { subject_id?: number | string; status?: string }) =>
  call<{ items: CommissionDebt[] }>('get', `${ADMIN}/debts`, clean(params));

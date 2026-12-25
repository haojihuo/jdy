import { mkGet, mkSend, toMkPaged } from './market-partner';

/** 退款规则（契约 product/69 §7）：能不能退、规则原文、开关、特批、财务审批页的提醒。钱都由服务端算，这里不拼金额规则 */

export interface RefundPolicyLine {
  line_no: number;
  title: string;
  status: string;
  can_refund: boolean;
  kind: Api.Market.AfterSaleKind | null;
  /** 现在能选的退款类型，排在最前的默认选中 */
  kinds?: Api.Market.AfterSaleKind[];
  refundable_cents: number;
  code: string;
  text: string;
  next: string | null;
  first_installed_at: string | null;
  can_repair: boolean;
}

export interface RefundPolicy {
  order_no: string;
  old_rules: boolean;
  lines: RefundPolicyLine[];
}

export interface RefundTerms {
  version: string;
  text: string;
  required: boolean;
}

export interface RefundSwitch {
  category: string;
  name: string;
  on: boolean;
  default: boolean;
  locked: boolean;
  next: string;
  updated_at: string | null;
}

/** 退款开关的名字，和服务端 RefundSwitches::CATEGORIES 一致 */
export const REFUND_SWITCH_NAMES: Record<string, string> = {
  unused: '没安装',
  bundle_partial: '组合里退一部分',
  managed_no_reason: '装后 7 天无理由',
  quality: '质量问题退款',
  sub_cancel: '年付中途退订',
  aftersale_timeout_agree: '48 小时没人理就算同意',
  service_not_started: '人工服务没开工',
  service_terminate: '人工服务开工后终止退款',
  service_manday: '人天用少了退差额',
  promo_late: '推广费付晚了',
  promo_reject: '平台驳回推广',
  compensation: '先行赔付',
};

export type SpecialMode = 'REVOKE' | 'MONEY_ONLY';

/** 卸载卡住时能做什么：RETRY 重新核对、REJECT 驳回、RESIDUALS 去残留清理、MONEY_ONLY 改走只退钱特批、null 只是说明 */
export interface RefundStuck {
  code: string;
  at: string;
  can: { do: 'RETRY' | 'REJECT' | 'RESIDUALS' | 'MONEY_ONLY' | null; text: string }[];
}

export interface RefundNote {
  id: number;
  refund_key: string;
  phase: string | null;
  restored?: { titles: string[]; text: string };
  stuck?: RefundStuck;
}

export interface RefundPrep {
  id: number;
  refund_key: string;
  order_no: string;
  status: string;
  amount_cents: number;
  phase: string | null;
  stuck: RefundStuck | null;
}

export interface SpecialRefund {
  id: number;
  special_no: string;
  order_no: string;
  company_id: number;
  lines: { line_no: number; amount_cents: number }[];
  amount_cents: number;
  mode: SpecialMode;
  reason_code: string;
  reason_name: string;
  reason: string;
  internal_note: string | null;
  evidence: { note?: string; files?: { url?: string; name?: string }[] } | null;
  responsible: 'PARTNER' | 'PLATFORM';
  status: string;
  review_id: number | null;
  requested_by: number;
  approved_by: number | null;
  created_at: string;
  finished_at: string | null;
  refund?: RefundPrep | null;
}

export interface SpecialRefundInput {
  order_no: string;
  lines: { line_no: number; amount_cents: number }[];
  mode: SpecialMode;
  reason_code: string;
  reason: string;
  internal_note?: string;
  evidence_note?: string;
  responsible: 'PARTNER' | 'PLATFORM';
}

export interface SpecialRefundSummary {
  month: string;
  count: number;
  amount_cents: number;
  by_reason: { reason_code: string; name: string; count: number; amount_cents: number }[];
}

const M = '/market';
const MA = '/market/admin';

// ---------- 企业端 ----------

export function fetchRefundPolicy(orderNo: string) {
  return mkGet<RefundPolicy>(`${M}/orders/${encodeURIComponent(orderNo)}/refund-policy`);
}

export function fetchRefundTerms() {
  return mkGet<RefundTerms>(`${M}/refund-terms`);
}

// ---------- 平台端 ----------

export function fetchRefundSwitches() {
  return mkGet<{ items: RefundSwitch[]; effective_at: string | null }>(`${MA}/refund-switches`);
}

/** 只是发起，另一位平台管理员批准后才生效 */
export function requestRefundSwitch(body: { category: string; on: boolean; reason: string }) {
  return mkSend<{ review_id: number }>('post', `${MA}/refund-switches`, body);
}

export async function fetchSpecialRefunds(params?: Record<string, unknown>) {
  return toMkPaged<SpecialRefund>(await mkGet(`${MA}/special-refunds`, params));
}

export function fetchSpecialRefund(id: number) {
  return mkGet<SpecialRefund>(`${MA}/special-refunds/${id}`);
}

export function createSpecialRefund(body: SpecialRefundInput) {
  return mkSend<SpecialRefund>('post', `${MA}/special-refunds`, body);
}

export function fetchSpecialRefundSummary(month: string) {
  return mkGet<SpecialRefundSummary>(`${MA}/special-refunds/summary`, { month });
}

/** 待审退款有什么要提醒的；一次最多 100 个，没有要说的不返回 */
export async function fetchRefundNotes(keys: string[]): Promise<RefundNote[]> {
  const parts: string[][] = [];
  for (let i = 0; i < keys.length; i += 100) parts.push(keys.slice(i, i + 100));
  const res = await Promise.all(parts.map((refund_keys) => mkSend<{ items: RefundNote[] }>('post', `${MA}/refunds/notes`, { refund_keys })));
  return res.flatMap((r) => r.items ?? []);
}

/** 重新核对：没卸干净的再卸一次，干净了才能批准 */
export function retryRefundClean(id: number) {
  return mkSend<RefundPrep>('post', `${MA}/refunds/${id}/clean-retry`);
}

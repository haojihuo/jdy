import { mkGet, mkIdemKey, mkSend, toMkList, toMkPaged } from './market-partner';

/**
 * 应用市场 · 伙伴结算接口（MF2；后端 MH billing-service 已交付，见 product/market-handoff/MH.md §1「路由」）。
 *
 *   伙伴端 /api/v1/billing/partner/*：settlement-summary、settlement-items、statements[/{id}]、statements/{id}/confirm|dispute|invoice|offset、debts
 *     伙伴身份由 billing 调 seller-context 从 X-Company-Id 推导；企业财务权限（billing.finance）。
 *   平台端 /api/v1/billing/admin/settlements*、/api/v1/billing/admin/market-refunds*（平台管理员）。
 *     付款、扣保证金、调账 / 异议改判、确认收到应付平台款都是「发起 → 另一人在 ops 里审批」，返回 op；审批人 ≠ 发起人（409 DUAL_REVIEW_REQUIRED）。
 *     「生成复核」默认 dry_run=true 只预览，必须显式 dry_run=false 才出单。
 * billing 回包同样是 {code:'OK', message, data}，复用 market-partner.ts 的请求工具。
 */

type Q = Record<string, any>;
type P<T> = Api.MarketPartner.Paged<T>;
const BP = '/billing/partner';
const BA = '/billing/admin';

// ======================= 伙伴端 =======================

export async function fetchSettlementSummary(): Promise<Api.MarketSettlement.Summary> {
  return mkGet(`${BP}/settlement-summary`);
}

export async function fetchSettlementItems(params?: Q): Promise<P<Api.MarketSettlement.Item>> {
  return toMkPaged(await mkGet(`${BP}/settlement-items`, params));
}

export async function fetchStatements(params?: Q): Promise<P<Api.MarketSettlement.Statement>> {
  return toMkPaged(await mkGet(`${BP}/statements`, params));
}

export async function fetchStatement(id: number): Promise<Api.MarketSettlement.Statement> {
  return mkGet(`${BP}/statements/${id}`);
}

export async function confirmStatement(id: number): Promise<Api.MarketSettlement.Statement> {
  return mkSend('post', `${BP}/statements/${id}/confirm`);
}

/** 按行异议：异议行剔出走争议，不卡整单 */
export async function disputeStatement(id: number, body: { item_ids: number[]; reason: string }): Promise<Api.MarketSettlement.Statement> {
  return mkSend('post', `${BP}/statements/${id}/dispute`, body);
}

/** 上传采购发票（伙伴 → 平台）：金额必须等于需开票金额（INVOICE_AMOUNT_MISMATCH） */
export async function submitStatementInvoice(
  id: number,
  body: { invoice_no: string; amount_cents: number; tax_code?: string | null; tax_rate_bp?: number | null; file_id?: string | null; url?: string | null },
): Promise<Api.MarketSettlement.Statement> {
  return mkSend('post', `${BP}/statements/${id}/invoice`, body);
}

/** 转预存款 / 补保证金（只能在已验票的单上；不可转回现金） */
export async function offsetStatement(id: number, body: { amount_cents: number; wallet_code: string }): Promise<Api.MarketSettlement.Statement> {
  return mkSend('post', `${BP}/statements/${id}/offset`, { ...body, idempotency_key: mkIdemKey('offset') });
}

export async function fetchPartnerDebts(): Promise<Api.MarketSettlement.Debt[]> {
  return toMkList(await mkGet(`${BP}/debts`));
}

/** 伙伴类型化钱包（选择抵销目标；只 PREPAID / DEPOSIT 可抵） */
export async function fetchTypedWallets(): Promise<{ code: string; name?: string; [k: string]: any }[]> {
  return toMkList(await mkGet('/billing/typed-wallets'));
}

// ======================= 平台端：结算单 =======================

export async function fetchAdminStatements(params?: Q): Promise<P<Api.MarketSettlement.Statement>> {
  return toMkPaged(await mkGet(`${BA}/settlements`, params));
}

export async function fetchAdminStatement(id: number): Promise<Api.MarketSettlement.Statement> {
  return mkGet(`${BA}/settlements/${id}`);
}

/** 生成复核：默认只预览（dry_run=true） */
export async function generateStatements(body: { date?: string | null; partner_subject_id?: number | null; force?: boolean; dry_run: boolean }) {
  return mkSend<Api.MarketSettlement.GenerateResult>('post', `${BA}/settlements/generate`, body);
}

export async function fetchAdminSettlementItems(params?: Q): Promise<P<Api.MarketSettlement.Item>> {
  return toMkPaged(await mkGet(`${BA}/settlements/items`, params));
}

/** 异议裁定：KEEP 单人；VOID / ADJUST 发起双人操作单 */
export async function resolveItemDispute(itemId: number, body: { outcome: 'KEEP' | 'VOID' | 'ADJUST'; amount_cents?: number; reason: string }) {
  return mkSend<Api.MarketSettlement.Item | Api.MarketSettlement.Op>('post', `${BA}/settlements/items/${itemId}/resolve-dispute`, body);
}

/** 调账（双人）：{partner_subject_id, amount_cents(可负), reason} */
export async function requestAdjustment(body: { partner_subject_id: number; amount_cents: number; reason: string }) {
  return mkSend<Api.MarketSettlement.Op>('post', `${BA}/settlements/adjustments`, body);
}

export async function reviewStatement(id: number): Promise<Api.MarketSettlement.Statement> {
  return mkSend('post', `${BA}/settlements/${id}/review`);
}

export async function verifyStatementInvoice(id: number, body: { approve: boolean; note?: string }): Promise<Api.MarketSettlement.Statement> {
  return mkSend('post', `${BA}/settlements/${id}/verify-invoice`, body);
}

/** 付款发起（双人；审批时录银行流水号） */
export async function requestStatementPay(id: number, note?: string): Promise<Api.MarketSettlement.Op> {
  return mkSend('post', `${BA}/settlements/${id}/pay-request`, { note });
}

/** 确认收到应付平台款（反向结算单，双人） */
export async function requestReceivableReceived(id: number, body: { amount_cents: number; bank_serial_no: string; note?: string }) {
  return mkSend<Api.MarketSettlement.Op>('post', `${BA}/settlements/${id}/receivable-received`, body);
}

export async function closeStatement(id: number): Promise<Api.MarketSettlement.Statement> {
  return mkSend('post', `${BA}/settlements/${id}/close`);
}

// ======================= 平台端：操作单 / 欠款 / 对账 =======================

export async function fetchSettlementOps(params?: Q): Promise<Api.MarketSettlement.Op[]> {
  return toMkList(await mkGet(`${BA}/settlements/ops`, params));
}

/** 付款类审批必须带 bank_serial_no（BANK_SERIAL_REQUIRED） */
export async function approveSettlementOp(opNo: string, body: { bank_serial_no?: string; note?: string }) {
  return mkSend<Api.MarketSettlement.Op>('post', `${BA}/settlements/ops/${encodeURIComponent(opNo)}/approve`, body);
}

export async function rejectSettlementOp(opNo: string, note?: string) {
  return mkSend<Api.MarketSettlement.Op>('post', `${BA}/settlements/ops/${encodeURIComponent(opNo)}/reject`, { note });
}

export async function fetchAdminDebts(params?: Q): Promise<Api.MarketSettlement.Debt[]> {
  return toMkList(await mkGet(`${BA}/settlements/debts`, params));
}

/** 扣保证金（双人发起） */
export async function requestDepositDeduct(debtId: number, note?: string): Promise<Api.MarketSettlement.Op> {
  return mkSend('post', `${BA}/settlements/debts/${debtId}/deduct-deposit`, { note });
}

/** 出反向结算单（应付平台款）；保证金未扣时 409 DEPOSIT_FIRST */
export async function issueReceivable(debtId: number): Promise<Api.MarketSettlement.Statement> {
  return mkSend('post', `${BA}/settlements/debts/${debtId}/receivable`);
}

export async function fetchSettlementReconcile(): Promise<{ ok: boolean; issues: any[] }> {
  return mkGet(`${BA}/settlements/reconcile`);
}

export async function fetchAdminPartnerSummary(subjectId: number): Promise<Api.MarketSettlement.Summary> {
  return mkGet(`${BA}/settlements/partners/${subjectId}/summary`);
}

// ======================= 平台端：市场退款审批（MH3） =======================

export async function fetchMarketRefunds(params?: Q): Promise<Api.MarketSettlement.MarketRefund[]> {
  return toMkList(await mkGet(`${BA}/market-refunds`, params));
}

export async function approveMarketRefund(no: string, note?: string) {
  return mkSend<Api.MarketSettlement.MarketRefund>('post', `${BA}/market-refunds/${encodeURIComponent(no)}/approve`, { note });
}

/** 驳回必须写原因 */
export async function rejectMarketRefund(no: string, note: string) {
  return mkSend<Api.MarketSettlement.MarketRefund>('post', `${BA}/market-refunds/${encodeURIComponent(no)}/reject`, { note });
}

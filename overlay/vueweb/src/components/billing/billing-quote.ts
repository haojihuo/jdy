/**
 * 报价 / 订单里的「订阅（或资源包）到期日」（E06 P1-1）。
 * billing-service 的 /billing/quote、/billing/orders 顶层 expires_at 是报价本身的有效期（约 30 分钟）/ 订单支付窗口，
 * 真正的到期日在 breakdown.expires_at（续费是 breakdown.to_expires_at）。无依赖，单测：npx tsx --test src/components/billing/billing-quote.test.ts
 */
export function quoteServiceExpiry(q: { breakdown?: { expires_at?: string | null; to_expires_at?: string | null } | null } | null | undefined): string | null {
  const b = q?.breakdown;
  if (!b || typeof b !== 'object') return null;
  const v = b.expires_at || b.to_expires_at;
  return typeof v === 'string' && v.trim() !== '' ? v : null;
}

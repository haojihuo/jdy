import { formatCents, formatDate, formatDateTime, remainingDays } from '@/components/billing/billing-format';
import { PRICING_MODE } from './market-dict';

/**
 * 市场页面通用小工具：金额、SKU 价格文案、跨页的「待下单」暂存。
 * 金额只做展示（全部以服务端返回为准），不在前端算价。
 */

export { formatCents, formatDate, formatDateTime, remainingDays };

/** 0 分显示「免费」 */
export function priceText(cents: number | null | undefined, free = '免费'): string {
  if (cents === null || cents === undefined) return '—';
  return cents <= 0 ? free : formatCents(cents);
}

/** 优惠券面额：「减 ¥50.00」「减 10%，最多 ¥100.00」 */
export function couponValueText(rules?: Api.Market.AnyRec | null): string {
  const v = Number(rules?.value ?? 0);
  if (rules?.type !== 'PERCENT') return `减 ${formatCents(v)}`;
  return `减 ${v}%${rules?.max_off_cents ? `，最多 ${formatCents(Number(rules.max_off_cents))}` : ''}`;
}

export function couponThresholdText(rules?: Api.Market.AnyRec | null): string {
  const t = Number(rules?.threshold_cents ?? 0);
  return t > 0 ? `满 ${formatCents(t)} 可用` : '无门槛';
}

/** SKU 周期后缀：订阅「/ 年」「/ 月」、按席位「/ 人·年」、按人天「/ 人天」 */
export function skuUnit(sku: Pick<Api.Market.Sku, 'pricing_mode' | 'period_months'>): string {
  const months = sku.period_months ?? 0;
  const period = months === 12 ? '年' : months === 1 ? '月' : months ? `${months} 个月` : '';
  if (sku.pricing_mode === 'PER_SEAT') return period ? ` / 人·${period}` : ' / 人';
  if (sku.pricing_mode === 'SUBSCRIPTION') return period ? ` / ${period}` : '';
  if (sku.pricing_mode === 'PER_MANDAY') return ' / 人天';
  return '';
}

/** SKU 实际展示价：限时价优先 */
export function skuShowPrice(sku: Api.Market.Sku): { now: number; original: number | null; flash: boolean } {
  const flash = sku.flash && typeof sku.flash.price_cents === 'number' ? sku.flash.price_cents : null;
  const now = flash ?? sku.list_price_cents;
  // 划线价：K10 只认系统按近 30 天最低成交价算的 original_price_cents；有限时价时标价也可作划线
  const original = flash !== null ? sku.list_price_cents : (sku.original_price_cents ?? null);
  return { now, original: original !== null && original > now ? original : null, flash: flash !== null };
}

/** 多个 SKU 的起售价 */
export function minSkuPrice(skus: Api.Market.Sku[]): number | null {
  if (!skus.length) return null;
  return Math.min(...skus.map((s) => skuShowPrice(s).now));
}

export function pricingModeText(mode?: string | null): string {
  return (mode && PRICING_MODE[mode]) || '';
}

/** 卡片价格文案 */
export function cardPriceText(p: Api.Market.ProductCard): string {
  if (p.pricing_mode === 'FREE' || p.price_from_cents === 0) return '免费';
  if (p.pricing_mode === 'QUOTE') return '询价';
  const v = p.flash_price_cents ?? p.price_from_cents;
  if (v === null || v === undefined) return '查看详情';
  return `${formatCents(v)}${p.pricing_mode === 'SUBSCRIPTION' || p.pricing_mode === 'PER_SEAT' ? ' 起' : ''}`;
}

/** 系统 id 列表兜底（后端可能回 JSON 字符串） */
export function toIds(v: unknown): number[] {
  if (Array.isArray(v)) return v.map(Number).filter((x) => Number.isFinite(x) && x > 0);
  if (typeof v === 'string') {
    try {
      return toIds(JSON.parse(v));
    } catch {
      return [];
    }
  }
  return [];
}

// ---------------- 确认订单的入参暂存 ----------------
// 详情页 / 采购清单 / 采购申请 / 续费 都跳到同一个确认订单页。入参可能含组合可选项（bundle_options），
// 塞进 URL 不好看也容易被改，所以放 sessionStorage（同一标签页内有效，刷新不丢），URL 只带一个短键。

const CHECKOUT_KEY = 'jdy2-market-checkout:';

export type CheckoutSource =
  | { from: 'items'; input: Api.Market.CheckoutInput; productCode?: string }
  | { from: 'cart' }
  | { from: 'pr'; id: number }
  | { from: 'renew' | 'change' | 'update'; licenseId: number; skuId?: number | null; seats?: number | null; qty?: number };

export function stashCheckout(src: CheckoutSource): string {
  const k = Math.random().toString(36).slice(2, 10);
  try {
    sessionStorage.setItem(CHECKOUT_KEY + k, JSON.stringify(src));
  } catch {
    // 无痕模式写不进 sessionStorage：页面会按 URL 兜底参数重来
  }
  return k;
}

export function readCheckout(k: string | null | undefined): CheckoutSource | null {
  if (!k) return null;
  try {
    const raw = sessionStorage.getItem(CHECKOUT_KEY + k);
    return raw ? (JSON.parse(raw) as CheckoutSource) : null;
  } catch {
    return null;
  }
}

/** 复制到剪贴板（分享链接） */
export async function copyText(text: string): Promise<boolean> {
  try {
    await navigator.clipboard.writeText(text);
    return true;
  } catch {
    return false;
  }
}

// ---------------- 安装绑定：页面形状 ↔ MI 形状 ----------------

/**
 * 页面里的 {roles, departments} → MI 的 {"role:x": [{id, name}], "dept:d1": [部门 id…]}。
 * 角色选「安装人」时不写（MI 默认绑给安装人）；部门没选时不写（MI 把它列进待办 kind=department）。
 * 成员 id 用选人弹框的 id（iam_user_id，与 MI defaultRoles 的口径一致）。
 */
export function toInstallerBindings(b: Api.Market.Bindings): Api.Market.InstallerBindings {
  const out: Api.Market.InstallerBindings = {};
  Object.entries(b.roles ?? {}).forEach(([k, r]) => {
    if (r.mode === 'members' && r.members?.length) out[k] = r.members.map((m) => ({ id: /^\d+$/.test(m.id) ? Number(m.id) : m.id, name: m.name }));
  });
  Object.entries(b.departments ?? {}).forEach(([k, d]) => {
    if (d.dept_ids?.length) out[k] = d.dept_ids.map((x) => (typeof x === 'string' && /^\d+$/.test(x) ? Number(x) : x));
  });
  return out;
}

/** MI 形状（实例上回显的已有绑定）→ 页面形状；部门名从本企业部门列表里补 */
export function fromInstallerBindings(raw: unknown, deptNames: Map<string, string> = new Map()): Api.Market.Bindings {
  const out: Api.Market.Bindings = { roles: {}, departments: {} };
  if (!raw || typeof raw !== 'object') return out;
  const rec = raw as Record<string, unknown>;
  // 兼容页面形状直接回显
  if (rec.roles || rec.departments) {
    return { roles: { ...((rec.roles as Api.Market.Bindings['roles']) ?? {}) }, departments: { ...((rec.departments as Api.Market.Bindings['departments']) ?? {}) } };
  }
  Object.entries(rec).forEach(([k, v]) => {
    if (!Array.isArray(v)) return;
    if (k.startsWith('dept:')) {
      const ids = v.map((x) => x as number | string);
      out.departments[k] = { dept_ids: ids, names: ids.map((id) => deptNames.get(String(id)) ?? String(id)) };
    } else {
      const members = v
        .filter((m): m is { id: number | string; name?: string } => Boolean(m) && typeof m === 'object' && 'id' in (m as object))
        .map((m) => ({ id: String(m.id), name: m.name ?? String(m.id) }));
      if (members.length) out.roles[k] = { mode: 'members', user_ids: members.map((m) => m.id), members };
    }
  });
  return out;
}

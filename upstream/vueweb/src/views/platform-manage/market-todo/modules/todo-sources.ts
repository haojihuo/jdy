/** 待我处理的取数规则（纯函数，node:test 直接跑） */

type Loader = (() => Promise<any>) | null;

/** 各读各的：没权限（403）、后端还没有（404）归 denied，不报错；缺哪个权限点记在 perms；其余失败归 failed */
export async function settle(loaders: Record<string, Loader>): Promise<{ ok: Record<string, any>; failed: string[]; denied: string[]; perms: Record<string, string> }> {
  const ok: Record<string, any> = {};
  const failed: string[] = [];
  const denied: string[] = [];
  const perms: Record<string, string> = {};
  await Promise.all(
    Object.entries(loaders).map(async ([k, fn]) => {
      if (!fn) return;
      try {
        ok[k] = await fn();
      } catch (e) {
        const x = e as { status?: number; code?: string; data?: any; response?: { status?: number } };
        const s = x?.status ?? x?.response?.status;
        if (s === 403 || s === 404 || ['OPS_FORBIDDEN', 'NOT_READY', 'FEATURE_DISABLED'].includes(String(x?.code))) {
          denied.push(k);
          if (x?.code === 'OPS_FORBIDDEN') perms[k] = String(x.data?.perm ?? '');
        } else failed.push(k);
      }
    }),
  );
  return { ok, failed, denied, perms };
}

const K = (n: string) => `platform-manage_market-${n}`;

/**
 * 「其他审批」只列这个人原来在旧页面里就看得到的几类，不因为搬到一起就多看到：
 * 订单页原来是全平台队列；售后、定价、组合、商品各看各的。返回 null = 一类都没有。
 */
export function dualFilter(granted: ReadonlySet<string>): { actions?: string[]; prefix?: string[] } | null {
  if (granted.has(K('orders'))) return {};
  const actions: string[] = [];
  const prefix: string[] = [];
  if (granted.has(K('after-sales'))) actions.push('COMPENSATION', 'REFUND_SPECIAL', 'REFUND_SWITCH');
  if (granted.has(K('products'))) actions.push('LISTING_SECURITY_UPDATE');
  if (granted.has(K('price-rules'))) prefix.push('PRICE');
  if (granted.has(K('bundles'))) prefix.push('CURATED', 'BUNDLE');
  if (!actions.length && !prefix.length) return null;
  return { ...(actions.length ? { actions } : {}), ...(prefix.length ? { prefix } : {}) };
}

/** 伙伴服务的审批单里，只有「会让伙伴商品全部停售」的才放到市场这边；其他仍在「合作伙伴」里批 */
export function partnerActionName(r: Record<string, any>): string {
  const flag = String(r.payload?.flag ?? '');
  if (r.action === 'FLAG_ON') return flag === 'EXPELLED' ? '清退伙伴' : '冻结伙伴';
  return r.action === 'DEACTIVATE' ? '停用伙伴' : '';
}

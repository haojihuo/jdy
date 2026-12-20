/**
 * Q5 分销页面共用的纯函数（有单测 distribution-view.test.ts）。
 */

export const DISTRIBUTION_ROUTE = { routeKey: 'partner-center_distribution', title: '分销中心', localIcon: 'menu-product-listing' } as const;

export const DISTRIBUTION_REPORT_ROUTE = { routeKey: 'platform-manage_distribution-report', title: '分销报表', localIcon: 'menu-data-factory' } as const;

/** 相对链接补成绝对地址（二维码要绝对地址）；非 http(s) / 非站内路径一律给空串 */
export function absoluteLink(link: string, origin: string): string {
  if (/^https?:\/\//i.test(link)) return link;
  if (link.startsWith('/') && !link.startsWith('//') && /^https?:\/\//i.test(origin)) return origin.replace(/\/+$/, '') + link;
  return '';
}

/** 海报标题按字数折行，最多 3 行，超出加省略号 */
export function posterLines(title: string, perLine: number): string[] {
  const chars = Array.from(title.trim());
  const out: string[] = [];
  for (let i = 0; i < chars.length && out.length < 3; i += perLine) out.push(chars.slice(i, i + perLine).join(''));
  if (chars.length > perLine * 3 && out.length === 3) out[2] = `${Array.from(out[2]).slice(0, perLine - 1).join('')}…`;
  return out.length ? out : [''];
}

/**
 * 预估单笔佣金（分）：J6 口径 = 平台抽成先算，再从卖家到手部分扣分销比例。
 * 平台抽成比例前端不知道（各卖家等级不同），服务端给了 est_commission_cents 就用它；没给只按售价 × 比例给「最多」。
 */
export function estimateText(est: number | null, priceCents: number | null, ratePercent: number): string {
  if (est !== null) return `约 ¥${(est / 100).toFixed(2)}`;
  if (priceCents === null || ratePercent <= 0) return '—';
  return `最多 ¥${((priceCents * ratePercent) / 10000).toFixed(2)}`;
}

/** 卖家改比例：整数 0–30；返回错误文案或空串 */
export function rateError(v: unknown): string {
  const n = Number(v);
  if (!Number.isFinite(n) || !Number.isInteger(n)) return '请填整数百分比';
  if (n < 0 || n > 30) return '分销比例只能是 0–30%';
  return '';
}

/**
 * FD7：打开商品详情。Q4 的 catalog / links 回 product_code（市场商品编码），详情页 /app-market/detail?code= 优先用它；
 * 没有（旧数据 / 旧接口）时退回数字 id（market 详情接口按数字 id 也能查）。都不合格 → null（不给链接）。
 */
export function productDetailTarget(productCode: unknown, productId: unknown): { path: string; query: { code: string } } | null {
  const code = typeof productCode === 'string' ? productCode.trim() : '';
  if (/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/.test(code)) return { path: '/app-market/detail', query: { code } };
  const id = typeof productId === 'number' ? String(productId) : typeof productId === 'string' ? productId : '';
  return /^[1-9]\d{0,17}$/.test(id) ? { path: '/app-market/detail', query: { code: id } } : null;
}

/** 分销落地（/app-market/product/:id?dist=）的重定向目标；码不合格只跳详情，id 不合格回首页 */
export const DIST_CODE_RE = /^[a-z0-9]{16}$/;

export function distLandTarget(id: unknown, dist: unknown): { path: string; query: Record<string, string> } {
  const pid = typeof id === 'string' && /^[1-9]\d{0,17}$/.test(id) ? id : '';
  if (!pid) return { path: '/', query: {} };
  const code = typeof dist === 'string' ? dist.trim().toLowerCase() : '';
  return { path: '/app-market/detail', query: DIST_CODE_RE.test(code) ? { code: pid, dist: code } : { code: pid } };
}

/**
 * 官网素材工作台的「能不能提交到应用市场」判断（F3 修复 E07 P1-3）。纯函数，便于单测。
 * 数据来自市场 GET /market/partner/overview（读接口在开关关时照常可用）：
 *   - listing_enabled=false（MARKET_PARTNER_LISTING_ENABLED 关）→ 平台暂未开放服务商上架：不能提交，也不要引导去「商品管理」（那里打不开）；
 *   - whitelisted=false → 还没有上架资格（市场会回 403 LISTING_FORBIDDEN，原来页面只显示「未送达」）；
 *   - 其他闸门没过（标准档、身份冻结、保证金…）→ 能提交草稿，但提示补齐后才能提审。
 * 取不到 overview（不是伙伴 / 市场不通）→ null，不拦，沿用原来的流程。
 */
export interface ListingOverviewLike {
  listing_enabled?: boolean;
  whitelisted?: boolean;
  gates?: { key: string; label?: string; passed: boolean; detail?: string | null }[];
}

export interface ListingGate {
  /** true = 不能提交（按钮置灰） */
  blocked: boolean;
  /** 开关关：隐藏「去商品管理」类入口 */
  listingClosed: boolean;
  title: string;
  detail: string;
}

export const LISTING_CLOSED_TITLE = '平台暂未开放服务商上架';

export function listingGateOf(ov: ListingOverviewLike | null | undefined): ListingGate | null {
  if (!ov || typeof ov !== 'object') return null;
  if (ov.listing_enabled === false) {
    return {
      blocked: true,
      listingClosed: true,
      title: LISTING_CLOSED_TITLE,
      detail: '素材可以继续制作、检查、预览和导出 zip；平台开放后再在这里提交到应用市场。已提交的版本暂时不会送达应用市场。',
    };
  }
  if (ov.whitelisted === false) {
    const g = (ov.gates ?? []).find((x) => x.key === 'WHITELIST');
    return {
      blocked: true,
      listingClosed: false,
      title: '还没有应用市场上架资格（不在上架白名单）',
      detail: `${g?.detail || '提交「申请上架资格」或等平台邀请'}；取得资格后再提交，或在「版本」里点「重新发送」。`,
    };
  }
  const failed = (ov.gates ?? []).filter((x) => x && x.passed === false && x.key !== 'WHITELIST');
  if (failed.length) {
    return {
      blocked: false,
      listingClosed: false,
      title: `上架条件还差 ${failed.length} 项：${failed.map((x) => x.label || x.key).join('、')}`,
      detail: failed.map((x) => x.detail).filter(Boolean).join('；') || '可以先提交，补齐后才能在应用市场提审。',
    };
  }
  return null;
}

/** 版本列表「应用市场」列：停在 submitted 且没有市场回包时，按闸门给出原因，而不是只写「未送达」 */
export function undeliveredText(gate: ListingGate | null): string {
  if (gate?.listingClosed) return `未送达：${LISTING_CLOSED_TITLE}`;
  if (gate?.blocked) return `未送达：${gate.title}`;
  return '未送达（应用市场暂时不通或没有上架资格，可点「重新发送」）';
}

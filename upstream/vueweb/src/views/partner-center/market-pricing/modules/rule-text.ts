import { formatCents } from '@/components/billing/billing-format';
import { PRICING_MODES, RULE_FIELD_FALLBACK, labelOf } from '@/components/market-seller';

/**
 * 定价规则字段值 → 给伙伴看的人话（M2 §7.1「以可读文字列出对我生效的全部字段」）。
 * 后端给了 text 就用 text；没给按字段注册表（seller-dict 兜底）的类型格式化。
 */

const ENUM_TEXT: Record<string, string> = {
  EXCLUDED: '买家另付算力点',
  INCLUDED: '售价已含算力消耗',
  MIN_30D_DEAL: '近 30 天最低成交价',
  LIST_PRICE: '标价',
  MONTH: '月',
  QUARTER: '季',
  YEAR: '年',
};

export function fieldMeta(code: string) {
  return RULE_FIELD_FALLBACK.find((f) => f.code === code);
}

export function fieldGroup(f: { field: string; group?: string }): string {
  return (f.group ?? fieldMeta(f.field)?.group ?? 'L').toString().slice(0, 1).toUpperCase();
}

export function fieldLabel(f: { field: string; label?: string }): string {
  return f.label ?? fieldMeta(f.field)?.label ?? f.field;
}

function structText(code: string, v: Record<string, any>): string {
  switch (code) {
    case 'price_change_limit':
      return `30 天内最多改价 ${v.max_changes_per_30d ?? '—'} 次，两次间隔 ≥ ${v.min_interval_hours ?? '—'} 小时，涨价后 ${v.raise_cooldown_days ?? '—'} 天内不得再涨`;
    case 'price_review_threshold':
      return `涨价超过 ${v.raise_pct ?? v.max_raise_pct ?? '—'}% 或低于近 90 天最低价 ${v.below_min_pct ?? '—'}% 时转人工复核`;
    case 'trial_rule':
      return v.allowed === false
        ? '不允许试用'
        : `可试用${v.max_days ? ` ${v.max_days} 天` : ''}${v.max_runs ? `、AI 工具 ${v.max_runs} 次` : ''}，算力由${v.cost_bearer === 'PARTNER' ? '伙伴' : '平台'}承担${v.per_company_once ? '，每家企业一次' : ''}`;
    case 'milestone_rule':
      return `最多 ${v.max_count ?? '—'} 个里程碑，首期 ≤ ${v.first_max_pct ?? '—'}%，单期 ≤ ${v.each_max_pct ?? '—'}%，尾款 ≥ ${v.final_min_pct ?? '—'}%，${v.auto_accept_days ?? '—'} 天未验收自动通过`;
    case 'suggested_price':
      if (v.method === 'CATEGORY_MEDIAN') return '同类目成交价中位数';
      if (v.method === 'CATEGORY_P25_P75') return '同类目 P25 ~ P75 区间';
      return v.cents !== undefined ? formatCents(v.cents) : JSON.stringify(v);
    case 'commission_ladder':
      if (Array.isArray(v.tiers)) {
        return `${v.type === 'CUMULATIVE_GMV' ? '按累计成交额' : '按伙伴等级'}：${v.tiers
          .map((t: any) => `${t.name ?? t.level ?? t.from ?? ''} ${((t.rate_bp ?? t.bp ?? 0) / 100).toFixed(0)}%`)
          .join(' / ')}`;
      }
      return JSON.stringify(v);
    case 'rating_float':
      return `按${v.metric === 'product_score' ? '商品' : '伙伴'}评分浮动，封顶 ±${((v.cap_bp ?? 0) / 100).toFixed(0)}%`;
    case 'renewal_price_rule':
      return `续费${v.mode === 'SAME' ? '同原价' : v.mode === 'LIST_AT_RENEWAL' ? '按续费时标价' : `锁定 ${v.lock_terms ?? 1} 期`}，单期涨幅 ≤ ${v.max_raise_pct_per_term ?? '—'}%`;
    default:
      return JSON.stringify(v);
  }
}

export function valueText(f: { field: string; value: any; text?: string }): string {
  if (f.text) return f.text;
  const v = f.value;
  if (v === null || v === undefined || v === '') return '未设置';
  const type = fieldMeta(f.field)?.type;
  switch (type) {
    case 'cents':
      return formatCents(Number(v));
    case 'bp':
      return `${(Number(v) / 100).toFixed(Number(v) % 100 ? 2 : 0)}%`;
    case 'pct':
      return `${v}%`;
    case 'days':
      return `${v} 天`;
    case 'bool':
      return v ? '是' : '否';
    case 'number':
      return String(v);
    case 'set':
      return Array.isArray(v) ? v.map((x) => labelOf(PRICING_MODES, x) !== x ? labelOf(PRICING_MODES, x) : (ENUM_TEXT[x] ?? x)).join('、') : String(v);
    case 'enum':
      return ENUM_TEXT[String(v)] ?? String(v);
    case 'range':
      return Array.isArray(v) ? `${formatCents(v[0])} ~ ${formatCents(v[1])}` : typeof v === 'object' ? `${formatCents(v.min)} ~ ${formatCents(v.max)}` : String(v);
    default:
      return typeof v === 'object' ? structText(f.field, v) : String(v);
  }
}

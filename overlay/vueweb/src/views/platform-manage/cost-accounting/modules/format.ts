import type { CostStatus } from '@/service/api/cost-accounting';

/** 成本核算页面的显示小工具：金额、倍数、毛利率、状态标签都在这里统一，页面不各写各的 */

export function yuan(v: number | null | undefined, digits = 2): string {
  if (v === null || v === undefined || Number.isNaN(v)) return '—';
  const d = Math.abs(v) > 0 && Math.abs(v) < 0.01 ? 4 : digits;
  return `${v < 0 ? '-' : ''}¥${Math.abs(v).toLocaleString('zh-CN', { minimumFractionDigits: d, maximumFractionDigits: d })}`;
}

export function num(v: number | null | undefined, digits = 0): string {
  if (v === null || v === undefined || Number.isNaN(v)) return '—';
  return v.toLocaleString('zh-CN', { maximumFractionDigits: digits });
}

export function pct(v: number | null | undefined): string {
  return v === null || v === undefined ? '—' : `${(v * 100).toFixed(1)}%`;
}

export function times(v: number | null | undefined): string {
  return v === null || v === undefined ? '—' : `${v} 倍`;
}

export function tokens(v: number): string {
  if (v >= 10_000) return `${(v / 10_000).toFixed(1)} 万`;
  return String(v);
}

export const STATUS_LABEL: Record<CostStatus, { text: string; type: 'success' | 'warning' | 'danger' | 'info' }> = {
  ok: { text: '够', type: 'success' },
  low: { text: '偏低', type: 'warning' },
  loss: { text: '亏本', type: 'danger' },
  free: { text: '不扣点', type: 'info' },
  internal: { text: '内部不收费', type: 'info' },
};

export const BASIS_LABEL: Record<string, string> = {
  run: '每次',
  form: '每张表单',
  qty: '按数量',
  free: '不扣点',
};

export function ymNow(): string {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

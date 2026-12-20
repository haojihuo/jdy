/** 结构化块里的数字 / 百分比格式化 */

export type CellFormat = 'text' | 'number' | 'pct';

const numberFmt = new Intl.NumberFormat('zh-CN', { maximumFractionDigits: 2 });

export function formatNumber(v: unknown): string {
  if (v === null || v === undefined || v === '') return '—';
  const n = typeof v === 'number' ? v : Number(String(v).replace(/[,，\s]/g, ''));
  if (!Number.isFinite(n)) return String(v);
  return numberFmt.format(n);
}

export function formatPct(v: unknown): string {
  if (v === null || v === undefined || v === '') return '—';
  const n = typeof v === 'number' ? v : Number(String(v).replace(/[%\s,，]/g, ''));
  if (!Number.isFinite(n)) return String(v);
  const sign = n > 0 ? '+' : '';
  return `${sign}${numberFmt.format(Math.round(n * 10) / 10)}%`;
}

export function formatCell(v: unknown, format: CellFormat | undefined): string {
  if (format === 'number') return formatNumber(v);
  if (format === 'pct') return formatPct(v);
  if (v === null || v === undefined || v === '') return '—';
  return String(v);
}

export function cellNumber(v: unknown): number | null {
  if (typeof v === 'number') return Number.isFinite(v) ? v : null;
  if (v === null || v === undefined) return null;
  const n = Number(String(v).replace(/[,，\s%]/g, ''));
  return Number.isFinite(n) && String(v).trim() !== '' ? n : null;
}

/** 没给 formats 时（流式期间模型自己写的块）从数据推断：整列都是数字就当数字 */
export function inferFormats(columns: string[], rows: unknown[][]): CellFormat[] {
  return columns.map((_, i) => {
    if (i === 0) return 'text';
    const vals = rows.map((r) => r[i]).filter((v) => v !== null && v !== undefined && v !== '');
    if (!vals.length) return 'text';
    if (vals.every((v) => typeof v === 'string' && /%\s*$/.test(v))) return 'pct';
    return vals.every((v) => cellNumber(v) !== null) ? 'number' : 'text';
  });
}

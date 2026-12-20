import type { CostExportSheet } from '@/service/api/cost-accounting';

/** 导出 Excel：接口给每张表的数据，这里在浏览器里拼成一个 xlsx（xlsx 按需加载，不进首屏包） */

const DANGEROUS_PREFIX = /^[=+\-@\t\r]/;

/** 防公式注入：文字以 = + - @ 开头的前面加单引号（企业名称是客户填的） */
function safe(v: string | number | null): string | number | null {
  return typeof v === 'string' && DANGEROUS_PREFIX.test(v) ? `'${v}` : v;
}

export async function downloadCostWorkbook(filename: string, sheets: CostExportSheet[]): Promise<void> {
  const XLSX = await import('xlsx');
  const wb = XLSX.utils.book_new();
  for (const s of sheets) {
    const ws = XLSX.utils.aoa_to_sheet([s.columns, ...s.rows.map((r) => r.map(safe))]);
    ws['!cols'] = s.columns.map((c, i) => ({ wch: Math.min(40, Math.max(8, c.length * 2, ...s.rows.slice(0, 50).map((r) => String(r[i] ?? '').length + 2))) }));
    XLSX.utils.book_append_sheet(wb, ws, s.name.slice(0, 31));
  }
  XLSX.writeFile(wb, filename.replace(/[\\/:*?"<>|]+/g, ''));
}

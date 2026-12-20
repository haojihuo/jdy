/**
 * 将接口返回的开始/结束时间格式化为「YYYY-MM-DD HH:mm:ss」，便于列表单行展示。
 * 支持 ISO8601（含 Z / +00:00）、MySQL datetime 字符串；无效或空值返回「-」。
 */
export function formatRunDateTime(value: unknown): string {
  if (value === null || value === undefined) return '-';
  const raw = String(value).trim();
  if (raw === '') return '-';

  const d = new Date(raw);
  if (Number.isNaN(d.getTime())) return raw;

  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}

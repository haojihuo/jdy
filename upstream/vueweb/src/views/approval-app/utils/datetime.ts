/** 审批时间展示：接口无时区后缀时按 UTC 解析，统一显示为东八区墙钟时间 */

function pad2(n: number): string {
  return String(n).padStart(2, '0');
}

export function formatApprovalDateTime(raw: string | null | undefined): string {
  if (raw === null || raw === undefined) return '-';
  const s = String(raw).trim();
  if (!s) return '-';

  const hasTz = /(?:[zZ]|[+-]\d{2}:?\d{2})$/.test(s);
  const iso = hasTz ? s : `${s.replace(' ', 'T')}Z`;
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return s;

  const parts = new Intl.DateTimeFormat('en-US', {
    timeZone: 'Asia/Shanghai',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hour12: false,
  }).formatToParts(date);

  const get = (type: Intl.DateTimeFormatPartTypes): string =>
    parts.find((p) => p.type === type)?.value || '';

  const hourRaw = get('hour');
  // Some engines emit "24" for midnight; normalize to 00
  const hour = hourRaw === '24' ? '00' : pad2(Number(hourRaw) || 0);

  return `${get('year')}-${get('month')}-${get('day')} ${hour}:${get('minute')}:${get('second')}`;
}

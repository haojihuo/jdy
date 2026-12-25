/** 整包导出的纯函数（契约 product/67 §18.4、§18.10）。不引 vue，node 里可单测。看不懂的一律当没有，不猜。 */
export type ExportStatus = 'QUEUED' | 'RUNNING' | 'READY' | 'FAILED' | 'CANCELLED' | 'EXPIRED';
export interface ExportFlag {
  can: boolean;
  has_items: boolean;
}
/** 不包含的内容：名称和说明都用接口给的，页面不自己写名单 */
export interface ExportExclude {
  label: string;
  note: string;
}
export interface ExportPart {
  no: number;
  bytes: number;
  sha256: string;
  chunks: string[];
}
export interface ExportItem {
  id: number;
  status: ExportStatus;
  done: number;
  step: string | null;
  cutoff_at: string | null;
  created_at: string | null;
  expires_at: string | null;
  total_bytes: number | null;
  counts: { forms: number | null; records: number | null; files: number | null; missing: number | null };
  chunk_bytes: number;
  parts: ExportPart[];
  error: string | null;
  /** 这一份当时的名单；null = 没查到 */
  excludes: ExportExclude[] | null;
}
export interface ExportList {
  can: boolean;
  reason: string | null;
  limit: { used: number; max: number; window_days: number } | null;
  items: ExportItem[];
  /** 现在发起会缺哪些；null = 没查到，不给发起 */
  excludes: ExportExclude[] | null;
}

const STATUS = new Map<unknown, string>([['QUEUED', '排队中'], ['RUNNING', '正在打包'], ['READY', '可以下载'], ['FAILED', '没做成'], ['CANCELLED', '已取消'], ['EXPIRED', '已过期']]);
const STEPS = new Map<unknown, string>([['ORG', '组织和人员'], ['FORMS', '表单数据'], ['FLOWS', '流程记录'], ['SURVEY', '问卷'], ['PAGES', '页面'], ['DOCS', '文档'], ['RESOLVE', '附件'], ['PACK', '压缩包']]);
type Rec = Record<string, unknown>;
const rec = (v: unknown): Rec => (v && typeof v === 'object' && !Array.isArray(v) ? (v as Rec) : {});
const int = (v: unknown): number | null => (typeof v === 'number' && Number.isInteger(v) && v >= 0 ? v : null);
const str = (v: unknown): string | null => (typeof v === 'string' && v !== '' ? v : null);
const SHA = /^[0-9a-f]{64}$/;

/** release/me 里的 export 字段；没带 = 没有这个功能（开关关着、不是超级管理员、功能没就绪）。清除中、已清除不能再下载，不给入口 */
export function normalizeFlag(data: unknown): ExportFlag | null {
  const d = rec(data);
  const e = rec(d.export);
  if (typeof e.can !== 'boolean' || typeof e.has_items !== 'boolean') return null;
  if (d.stage === 'PURGING' || d.stage === 'PURGED') return null;
  return d.active === true || e.has_items ? { can: e.can, has_items: e.has_items } : null;
}

/** 没带、看不懂都是 null，不能当成「什么都包含」；空数组才是都包含 */
export function normalizeExcludes(v: unknown): ExportExclude[] | null {
  if (!Array.isArray(v)) return null;
  const out: ExportExclude[] = [];
  for (const x of v) {
    const r = rec(x);
    const label = str(r.label)?.trim();
    if (!label) return null;
    out.push({ label, note: str(r.note)?.trim() ?? '' });
  }
  return out;
}

/** 说明一样的归成一行；没写说明的按找不回来提醒 */
export function excludeLines(list: ExportExclude[]): { labels: string; note: string }[] {
  const m = new Map<string, string[]>();
  for (const x of list) {
    const note = x.note || '到期清除后可能找不回来，需要的请先自己保存';
    m.set(note, [...(m.get(note) ?? []), x.label]);
  }
  return [...m].map(([note, labels]) => ({ labels: labels.join('、'), note: note.replace(/。$/, '') }));
}

function normalizePart(v: unknown): ExportPart | null {
  const p = rec(v);
  const no = int(p.no);
  const bytes = int(p.bytes);
  if (!no || !bytes || typeof p.sha256 !== 'string' || !SHA.test(p.sha256)) return null;
  const chunks = Array.isArray(p.chunks) && p.chunks.every((c) => typeof c === 'string' && SHA.test(c)) ? (p.chunks as string[]) : [];
  return { no, bytes, sha256: p.sha256, chunks };
}

export function normalizeItem(v: unknown): ExportItem | null {
  const r = rec(v);
  const id = int(r.id);
  if (!id || !STATUS.has(r.status)) return null;
  const c = rec(r.counts);
  const g = rec(r.progress);
  const parts = Array.isArray(r.parts) ? r.parts.map(normalizePart) : [];
  return {
    id,
    status: r.status as ExportStatus,
    done: Math.min(100, int(g.done) ?? 0),
    step: str(g.step),
    cutoff_at: str(r.cutoff_at),
    created_at: str(r.created_at),
    expires_at: str(r.expires_at),
    total_bytes: int(r.total_bytes),
    counts: { forms: int(c.forms), records: int(c.records), files: int(c.files), missing: int(c.missing) },
    chunk_bytes: int(r.chunk_bytes) ?? 0,
    parts: parts.includes(null) ? [] : (parts as ExportPart[]),
    error: str(r.error),
    excludes: normalizeExcludes(r.excludes),
  };
}

export function normalizeList(v: unknown): ExportList | null {
  const r = rec(v);
  if (typeof r.can !== 'boolean' || !Array.isArray(r.items)) return null;
  const l = rec(r.limit);
  const [used, max, days] = [int(l.used), int(l.max), int(l.window_days)];
  return { can: r.can, reason: str(r.reason), excludes: normalizeExcludes(r.excludes), limit: used !== null && max !== null && days !== null ? { used, max, window_days: days } : null, items: r.items.map(normalizeItem).filter((x): x is ExportItem => x !== null) };
}

export const isLive = (i: ExportItem): boolean => i.status === 'QUEUED' || i.status === 'RUNNING';
export const statusText = (i: ExportItem): string => STATUS.get(i.status) ?? '';

export function progressText(i: ExportItem): string {
  if (i.status === 'QUEUED') return i.error ?? '排队中，轮到了会自动开始。可以关掉这个页面。';
  return `正在整理${STEPS.get(i.step) ?? '数据'}。数据多的时候要几个小时，可以关掉这个页面。`;
}

/** 为什么现在不能发起；能发起返回空 */
export function reasonText(l: ExportList): string {
  if (l.can) return '';
  switch (l.reason) {
    case 'EXPORT_RUNNING':
      return '已经有一个在做，做完或取消后才能再发起。';
    case 'EXPORT_LIMIT':
      return l.limit ? `${l.limit.window_days} 天内最多发起 ${l.limit.max} 次，已经用完，请过几天再试。` : '最近发起的次数已经用完，请过几天再试。';
    case 'EXPORT_NOT_NEEDED':
      return '套餐正常使用中，不用整包导出；已经做好的，过期前还能下载。';
    case 'EXPORT_FORBIDDEN':
      return '只有企业超级管理员本人可以导出全部数据。';
    case 'COMPANY_RELEASED':
      return '数据已经在清除或清除完毕，不能再导出。';
    default:
      return '现在不能发起，请稍后再试。';
  }
}

export function sizeText(b: number | null): string {
  if (b === null) return '大小未知';
  const u = ['B', 'KB', 'MB', 'GB', 'TB'];
  let n = b;
  let i = 0;
  while (n >= 1024 && i < u.length - 1) {
    n /= 1024;
    i += 1;
  }
  return `${i === 0 || n >= 100 ? Math.round(n) : n.toFixed(1)} ${u[i]}`;
}

/** 一律显示北京时间，和电脑所在时区无关；没写时区的、看不懂的显示「—」 */
export function timeText(v: string | null): string {
  const t = v && /(Z|[+-]\d{2}:?\d{2})$/.test(v) ? Date.parse(v) : Number.NaN;
  return Number.isNaN(t) ? '—' : new Date(t + 8 * 3600_000).toISOString().slice(0, 16).replace('T', ' ');
}

export function countsText(i: ExportItem): string {
  const n = (v: number | null) => (v === null ? '—' : v.toLocaleString('zh-CN'));
  return `表单 ${n(i.counts.forms)} 张，数据 ${n(i.counts.records)} 条，附件 ${n(i.counts.files)} 个`;
}

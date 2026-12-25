/**
 * 官网自有域名 D3：平台「CDN 与域名」的纯函数（不引 vue / element，node:test 可直接跑）。
 */
export type TagType = 'success' | 'warning' | 'danger' | 'info' | 'primary';

const DAY = 86_400_000;

export function parseTime(v: string | null | undefined): Date | null {
  if (!v) return null;
  const d = new Date(v.includes('T') ? v : v.replace(' ', 'T'));
  return Number.isNaN(d.getTime()) ? null : d;
}

export function formatTime(v: string | null | undefined): string {
  const d = parseTime(v);
  if (!d) return v || '—';
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

export interface KeyExpiry {
  level: 'none' | 'ok' | 'soon' | 'expired';
  text: string;
}

/** CDN 的新密钥默认 90 天过期，过期后开通、续证书、解绑都会失败。daysLeft 以后端为准，没给再按日期算 */
export function keyExpiry(expiresOn: string | null | undefined, daysLeft?: number | null, now = Date.now()): KeyExpiry {
  if (!expiresOn) return { level: 'none', text: '还没填到期日，到期前没法提醒你。请照着 CDN 后台显示的日期填上。' };
  const day = expiresOn.slice(0, 10);
  const end = parseTime(`${day}T23:59:59`);
  const left = typeof daysLeft === 'number' ? daysLeft : end ? Math.floor((end.getTime() - now) / DAY) : 0;
  if (left < 0) return { level: 'expired', text: `密钥已在 ${day} 到期，现在不能开通、续证书或解绑域名。请到 CDN 后台建一个新密钥，填到第 2 步。` };
  if (left <= 14) return { level: 'soon', text: `密钥 ${day} 到期，${left === 0 ? '就是今天' : `只剩 ${left} 天`}。请到 CDN 后台建一个新密钥，填到第 2 步。` };
  return { level: 'ok', text: `密钥 ${day} 到期，还有 ${left} 天。` };
}

/** 官网机地址打码：平台页也不直接露出真实地址 */
export function maskHost(host: string): string {
  if (/^\d{1,3}(\.\d{1,3}){3}$/.test(host)) return `*.*.*.${host.split('.')[3]}`;
  if (host.includes(':')) return `****:${host.split(':').pop()}`;
  return host.length <= 4 ? '****' : `${host.slice(0, 2)}****${host.slice(-2)}`;
}

const MISSING: Record<string, string> = {
  'origin.host': '官网机地址（第 4 步）',
  credentials: '密钥（第 2 步）',
  access_key_id: '密钥（第 2 步）',
  access_key_secret: '密钥（第 2 步）',
  cluster_id: '集群（第 3 步）',
  billing_source_id: '套餐（第 3 步）',
  billing_method: '套餐（第 3 步）',
  le_email: '证书邮箱',
};
export function missingText(k: string): string {
  return MISSING[k] ?? k;
}

export function billingMethodText(m: string): string {
  return ({ package: '已购套餐', traffic_package: '已购流量包' } as Record<string, string>)[m] ?? (m || '—');
}

export function formatBytes(n: number | null | undefined): string {
  if (n === null || n === undefined || !Number.isFinite(n)) return '—';
  if (n < 1024) return `${n} B`;
  const u = ['KB', 'MB', 'GB', 'TB'];
  let v = n / 1024;
  let i = 0;
  while (v >= 1024 && i < u.length - 1) {
    v /= 1024;
    i += 1;
  }
  return `${v >= 100 ? Math.round(v) : Math.round(v * 100) / 100} ${u[i]}`;
}

export function usagePercent(used: number | null, total: number | null): number | null {
  if (used === null || total === null || total <= 0) return null;
  return Math.min(100, Math.round((used / total) * 1000) / 10);
}

export function usageLevel(p: number | null): '' | 'warning' | 'exception' {
  if (p === null || p < 80) return '';
  return p < 95 ? 'warning' : 'exception';
}

const STATUS: Record<string, { text: string; type: TagType }> = {
  pending_txt: { text: '等客户加验证记录', type: 'warning' },
  verified: { text: '已验证，等开通', type: 'primary' },
  cdn_creating: { text: '正在开通', type: 'primary' },
  pending_cname: { text: '等客户加解析', type: 'warning' },
  cert_issuing: { text: '正在办证书', type: 'primary' },
  active: { text: '已生效', type: 'success' },
  failed: { text: '没成功', type: 'danger' },
  suspended: { text: '已停用', type: 'danger' },
  removing: { text: '正在解绑', type: 'info' },
  removed: { text: '已解绑', type: 'info' },
};
export const DOMAIN_STATUS_OPTIONS = Object.entries(STATUS).filter(([k]) => k !== 'removed').map(([value, v]) => ({ value, label: v.text }));
export function statusMeta(status: string | null | undefined): { text: string; type: TagType } {
  return STATUS[String(status ?? '')] ?? { text: status || '—', type: 'info' };
}

/** 备案只有「平台人员看过」，系统不核实真伪，所以不能写「已核实」 */
export function icpReviewMeta(v: string): { text: string; type: TagType } {
  return ({
    pending: { text: '等平台确认', type: 'warning' },
    approved: { text: '平台已确认', type: 'success' },
    rejected: { text: '平台没通过', type: 'danger' },
    not_required: { text: '不需要确认', type: 'info' },
  } as Record<string, { text: string; type: TagType }>)[v] ?? { text: v || '—', type: 'info' };
}

const ACTORS: Record<string, string> = { system: '系统', company: '企业', user: '企业', tenant: '企业', platform: '平台', admin: '平台' };
export function actorText(a: { type: string; user_id: number | null } | null): string {
  if (!a) return '—';
  return `${ACTORS[a.type] ?? a.type}${a.user_id ? ` #${a.user_id}` : ''}`;
}

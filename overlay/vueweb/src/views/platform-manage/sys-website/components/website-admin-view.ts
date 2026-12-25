/**
 * 企业官网 S5：平台「企业官网」页的纯函数（不引 vue / element，node:test 可直接跑）。
 */

export const WEBSITE_ADMIN_PAGE = {
  routeKey: 'platform-manage_sys-website',
  title: '企业官网',
  localIcon: 'menu-product-listing',
} as const;

export type WebsiteAdminTab = 'sites' | 'safety' | 'themes' | 'sections' | 'industries' | 'domains';

export const WEBSITE_ADMIN_TABS: Array<{ key: WebsiteAdminTab; label: string }> = [
  { key: 'sites', label: '站点管理' },
  { key: 'safety', label: '内容安全' },
  { key: 'themes', label: '主题库' },
  { key: 'sections', label: '区块库' },
  { key: 'industries', label: '行业起稿模板' },
  { key: 'domains', label: 'CDN 与域名' },
];

type TagType = 'success' | 'warning' | 'danger' | 'info' | 'primary';

const SITE_STATUS: Record<string, { label: string; type: TagType }> = {
  online: { label: '上线', type: 'success' },
  published: { label: '上线', type: 'success' },
  draft: { label: '编辑中', type: 'info' },
  pending_review: { label: '待审核', type: 'warning' },
  rejected: { label: '审核驳回', type: 'danger' },
  offline: { label: '已下线', type: 'danger' },
  suspended: { label: '维护中', type: 'warning' },
};

export function siteStatusMeta(status: string | null | undefined): { label: string; type: TagType } {
  return SITE_STATUS[String(status ?? '')] ?? { label: String(status || '未知'), type: 'info' };
}

export const SITE_STATUS_FILTERS: Array<{ value: string; label: string }> = [
  { value: '', label: '全部状态' },
  { value: 'online', label: '上线' },
  { value: 'pending_review', label: '待审核' },
  { value: 'draft', label: '编辑中' },
  { value: 'offline', label: '已下线' },
];

/** built_by / owner：self | platform | partner:<id> */
export function builtByText(v: string | null | undefined): string {
  const s = String(v ?? '');
  if (s === '' || s === 'self') return '企业自建';
  if (s === 'platform') return '平台代建';
  if (s.startsWith('partner:')) return `服务商 #${s.slice(8)} 代建`;
  return s;
}

export function ownerText(v: string | null | undefined): string {
  const s = String(v ?? 'platform');
  if (s === 'platform') return '平台';
  if (s.startsWith('partner:')) return `服务商 #${s.slice(8)}`;
  return s;
}

const LIB_STATUS: Record<string, { label: string; type: TagType }> = {
  listed: { label: '已上架', type: 'success' },
  draft: { label: '草稿', type: 'info' },
  review: { label: '审核中', type: 'warning' },
  offline: { label: '已下架', type: 'danger' },
};

export function libraryStatusMeta(status: string | null | undefined): { label: string; type: TagType } {
  return LIB_STATUS[String(status ?? '')] ?? { label: String(status || '—'), type: 'info' };
}

/** 下线 / 恢复按钮：哪些状态可以发起哪种动作 */
export function statusActions(row: { status: string; flags?: { pending_change?: boolean; admin_offline?: boolean } }): {
  offline: boolean;
  restore: boolean;
  blocked: string;
} {
  if (row.flags?.pending_change) return { offline: false, restore: false, blocked: '已有待复核的下线 / 恢复单' };
  const offline = row.status === 'offline' || row.flags?.admin_offline === true;
  return { offline: !offline, restore: offline, blocked: '' };
}

/** 发起原因 4–500 字 */
export function reasonError(reason: string): string {
  const n = reason.trim().length;
  if (n < 4) return '请写明原因（至少 4 个字）';
  if (n > 500) return '原因最多 500 字';
  return '';
}

/** 词库批量添加：按行 / 逗号 / 顿号拆，去空去重，单词 1–50 字 */
export function splitWords(text: string): string[] {
  const out: string[] = [];
  const seen = new Set<string>();
  for (const raw of text.split(/[\n\r,，、;；]+/)) {
    const w = raw.trim();
    if (w === '' || w.length > 50 || seen.has(w)) continue;
    seen.add(w);
    out.push(w);
  }
  return out;
}

/** 域名规则输入：去协议、路径、端口，小写；不合法返回空串 */
export function normalizeDomain(input: string): string {
  let s = input.trim().toLowerCase();
  s = s.replace(/^[a-z][a-z0-9+.-]*:\/\//, '');
  s = s.split(/[/?#]/)[0] ?? '';
  s = s.replace(/:\d+$/, '');
  if (s.startsWith('*.')) s = s.slice(2);
  if (!/^(?=.{3,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/.test(s)) return '';
  return s;
}

export function hitLevelText(level: string): string {
  return level === 'block' ? '禁止' : '需人工审核';
}

export function hitKindText(kind: string): string {
  return kind === 'link' ? '外链' : '敏感词';
}

/** 代客调整：JSON 文本 → 对象；错误给中文 */
export function parseConfigJson(text: string): { ok: true; value: Record<string, unknown> } | { ok: false; error: string } {
  try {
    const v = JSON.parse(text) as unknown;
    if (v === null || typeof v !== 'object' || Array.isArray(v)) return { ok: false, error: '站点配置必须是一个 JSON 对象' };
    return { ok: true, value: v as Record<string, unknown> };
  } catch (e) {
    return { ok: false, error: `JSON 格式不对：${(e as Error).message}` };
  }
}

export function remainingText(seconds: number): string {
  if (!seconds || seconds <= 0) return '已过期';
  const m = Math.floor(seconds / 60);
  if (m < 60) return `${m} 分钟`;
  return `${Math.floor(m / 60)} 小时 ${m % 60} 分钟`;
}

import type {
  AnalyticsProvider,
  LeadMapKey,
  NavItem,
  PageConfig,
  SectionSource,
  SiteConfig,
  SiteDto,
  SourceFilter,
} from '@/service/api/website';

/**
 * 企业官网 S3：页面之间共用的纯函数与常量（有单测 website-view.test.ts）。
 * 规则抄 S1-接口 §2 的校验口径，只做即时提示；服务端 ConfigValidator 为准。
 */

export const WEBSITE_ROUTES = {
  overview: 'website_overview',
  editor: 'website_editor',
  style: 'website_style',
  content: 'website_content',
  settings: 'website_settings',
  publish: 'website_publish',
  /** S4 的开通向导（views/website/wizard/index.vue）按路径跳，S4 未交付时不至于编译不过 */
  wizardPath: '/website/wizard',
} as const;

type TagType = 'success' | 'info' | 'warning' | 'danger' | 'primary';

/** 站点对外状态：平台下线 > 维护中 > 审核中 / 驳回 > 发布状态 */
export function siteStatus(site: Pick<SiteDto, 'status' | 'offline' | 'maintenance' | 'review_status'> | null): { text: string; type: TagType } {
  if (!site) return { text: '未开通', type: 'info' };
  if (site.offline) return { text: '已被平台下线', type: 'danger' };
  if (site.maintenance) return { text: '维护中（企业停用 / 欠费）', type: 'warning' };
  if (site.review_status === 'pending') return { text: '待平台审核', type: 'warning' };
  if (site.review_status === 'rejected') return { text: '审核未通过', type: 'danger' };
  if (site.status === 'published') return { text: '已上线', type: 'success' };
  if (site.status === 'unpublished') return { text: '已撤回', type: 'info' };
  return { text: '未发布', type: 'info' };
}

export const VERSION_STATUS_TEXT: Record<string, { text: string; type: TagType }> = {
  live: { text: '线上', type: 'success' },
  ready: { text: '历史', type: 'info' },
  superseded: { text: '历史', type: 'info' },
  pending_review: { text: '待审核', type: 'warning' },
  rejected: { text: '已驳回', type: 'danger' },
  building: { text: '生成中', type: 'warning' },
  failed: { text: '失败', type: 'danger' },
};

export function versionStatus(status: string): { text: string; type: TagType } {
  return VERSION_STATUS_TEXT[status] || { text: status || '—', type: 'info' };
}

/** 能回滚到的版本：生成成功、不是当前线上、没被驳回 */
export function canRollbackTo(status: string): boolean {
  return status === 'ready' || status === 'superseded';
}

// ------------------------------------------------------------------ slug（H1）

/** 前端只做提示的保留词（服务端黑名单为准） */
export const RESERVED_SLUGS = [
  'www', 'admin', 'api', 'site', 'sites', 'site-api', 'site-preview', 'static', 'assets', 'app', 'apps', 'mail', 'ftp',
  'cdn', 'img', 'jdy2', 'jindianyun', 'platform', 'test', 'dev', 'staging', 'help', 'support', 'login', 'register',
  'root', 'system', 'preview',
];

export function slugError(slug: string): string {
  const s = slug.trim();
  if (s === '') return '请填写访问地址';
  if (s.length < 3 || s.length > 32) return '长度 3–32 位';
  if (!/^[a-z0-9-]+$/.test(s)) return '只能用小写字母、数字和 -';
  if (s.startsWith('-') || s.endsWith('-')) return '不能以 - 开头或结尾';
  if (s.includes('--')) return '不能有连续的 -';
  if (RESERVED_SLUGS.includes(s)) return '这是平台保留词，请换一个';
  return '';
}

/** 新 slug 的预览地址：把访问地址里的旧 slug 换掉（路径模式 /site/<slug>/ 或子域名模式 <slug>.<domain>） */
export function previewUrlForSlug(url: string | null, oldSlug: string, newSlug: string): string {
  if (!url || !oldSlug || !newSlug) return '';
  const path = `/site/${oldSlug}/`;
  if (url.includes(path)) return url.replace(path, `/site/${newSlug}/`);
  const host = `//${oldSlug}.`;
  if (url.includes(host)) return url.replace(host, `//${newSlug}.`);
  return '';
}

// ------------------------------------------------------------------ 站点设置

/** ICP 备案号：京ICP备12345678号、津ICP备12345678号-1、沪ICP证123456号 */
export function icpError(icp: string): string {
  const s = icp.trim();
  if (s === '') return 'ICP 备案号必填（发布时检查；未备案的网站不能在大陆公开访问）';
  if (Array.from(s).length > 40) return '太长了';
  if (!/^[一-龥]{1,2}ICP[备证]\d{4,12}号(-\d{1,4})?$/.test(s)) return '格式应类似「津ICP备12345678号-1」';
  return '';
}

export function policeError(v: string): string {
  const s = v.trim();
  if (s === '') return '';
  if (Array.from(s).length > 40) return '太长了';
  if (!/^[一-龥]{1,4}公网安备\s?\d{8,16}号$/.test(s)) return '格式应类似「津公网安备12010000000000号」';
  return '';
}

export const ANALYTICS_OPTIONS: { value: AnalyticsProvider | 'none'; label: string; hint: string }[] = [
  { value: 'none', label: '不使用', hint: '' },
  { value: 'baidu', label: '百度统计', hint: '只填统计代码里 hm.js? 后面那串 32 位 ID' },
  { value: '51la', label: '51.la', hint: '只填 51.la 后台的统计 ID' },
];

/** 统计代码只收 ID，不收脚本（H7）；服务端规则 ^[A-Za-z0-9_-]{4,64}$ */
export function analyticsIdError(provider: AnalyticsProvider | 'none', id: string): string {
  const s = id.trim();
  if (provider === 'none') return '';
  if (s === '') return '请填写统计 ID';
  if (/[<>"'\s=;]/.test(s)) return '只填 ID，不要粘贴整段代码';
  if (!/^[A-Za-z0-9_-]{4,64}$/.test(s)) return 'ID 只能是 4–64 位字母、数字、_ 或 -';
  if (provider === 'baidu' && !/^[0-9a-f]{32}$/i.test(s)) return '百度统计 ID 一般是 32 位字母数字，请核对';
  return '';
}

/** 留言字段（S1 lead_form.map 的键） */
export const LEAD_FIELDS: { key: LeadMapKey; label: string; required?: boolean }[] = [
  { key: 'name', label: '姓名', required: true },
  { key: 'phone', label: '电话', required: true },
  { key: 'company', label: '公司名称' },
  { key: 'email', label: '邮箱' },
  { key: 'need', label: '需要的服务' },
  { key: 'message', label: '留言内容' },
  { key: 'source', label: '来源（自动填「官网」）' },
];

/** 主题没声明字体选项时的兜底（S1：font 只能取主题 customizable.font.enum） */
export const FONT_FALLBACK = [
  { key: 'sans', title: '黑体（无衬线）' },
  { key: 'serif', title: '宋体（衬线）' },
];

/** 导航校验（S1：≤ 12 项、title ≤ 12、只两级、link 合法） */
export function navErrors(items: NavItem[], isLink: (v: string) => boolean, depth = 1): string[] {
  const out: string[] = [];
  if (items.length > 12) out.push(`${depth === 1 ? '' : '子'}菜单最多 12 项`);
  items.forEach((n, i) => {
    const where = `${depth === 1 ? '菜单' : '子菜单'}第 ${i + 1} 项`;
    const title = (n.title || '').trim();
    if (!title) out.push(`${where}：标题必填`);
    else if (Array.from(title).length > 12) out.push(`${where}：标题最多 12 字`);
    const link = (n.link || '').trim();
    const hasChildren = Boolean(n.children && n.children.length);
    if (!link && !hasChildren) out.push(`${where}：请选择页面或填写链接`);
    if (link && !isLink(link)) out.push(`${where}：链接只能是本站页面或 http(s) 地址`);
    if (hasChildren) {
      if (depth >= 2) out.push(`${where}：最多两级菜单`);
      else out.push(...navErrors(n.children || [], isLink, depth + 1));
    }
  });
  return out;
}

/** 导航里引用了已不存在的页面 */
export function navDeadPages(items: NavItem[], pageKeys: string[]): string[] {
  const out: string[] = [];
  const walk = (list: NavItem[]) =>
    list.forEach((n) => {
      const m = /^page:([a-z][a-z0-9-]*)/.exec(n.link || '');
      if (m && !pageKeys.includes(m[1])) out.push(n.title || m[1]);
      if (n.children) walk(n.children);
    });
  walk(items);
  return out;
}

// ------------------------------------------------------------------ 页面

export interface PageTreeNode {
  key: string;
  title: string;
  depth: number;
  visible: boolean;
}

/** 页面列表（首页第一，其余保持配置顺序） */
export function pageNodes(pages: PageConfig[]): PageTreeNode[] {
  const home = pages.filter((p) => p.key === 'home');
  const rest = pages.filter((p) => p.key !== 'home');
  return [...home, ...rest].map((p) => ({ key: p.key, title: p.title, depth: 0, visible: p.visible }));
}

/** 页面标识 / 路径：^[a-z][a-z0-9-]{0,31}$；保留段 _assets _media site-api item p */
export function pageKeyError(key: string, existing: string[]): string {
  const s = key.trim();
  if (!/^[a-z][a-z0-9-]{0,31}$/.test(s)) return '只能用小写字母开头的字母、数字、-，最长 32 位';
  if (['item', 'p', 'site-api', 'home'].includes(s)) return '这是保留名，请换一个';
  if (existing.includes(s)) return '已有同名页面';
  return '';
}

export function suggestPageKey(existing: string[]): string {
  let i = existing.length;
  let key = '';
  do {
    i += 1;
    key = `page-${i}`;
  } while (existing.includes(key));
  return key;
}

export function newSectionId(existing: string[]): string {
  let id = '';
  do {
    id = `s${Math.random().toString(36).slice(2, 8)}`;
  } while (existing.includes(id));
  return id;
}

/** 全站已用的区块 id（区块 id 站内唯一） */
export function allSectionIds(config: SiteConfig): string[] {
  return config.pages.flatMap((p) => p.sections.map((s) => s.id));
}

// ------------------------------------------------------------------ 内容源

export interface SourceUsage {
  page_key: string;
  page_title: string;
  section_id: string;
  section_type: string;
  source: SectionSource;
}

export function collectSources(config: SiteConfig): SourceUsage[] {
  const out: SourceUsage[] = [];
  config.pages.forEach((p) =>
    p.sections.forEach((s) => {
      if (s.source && s.source.system_id && s.source.column_id) {
        out.push({ page_key: p.key, page_title: p.title, section_id: s.id, section_type: s.type, source: s.source });
      }
    }),
  );
  return out;
}

const OP_TEXT: Record<string, string> = {
  eq: '=',
  ne: '≠',
  in: '属于',
  contains: '包含',
  gt: '>',
  gte: '≥',
  lt: '<',
  lte: '≤',
  empty: '为空',
  not_empty: '不为空',
};

export const SOURCE_OPS = Object.entries(OP_TEXT).map(([value, label]) => ({ value, label }));

export function describeFilter(filter: SourceFilter[] | undefined, fieldName: (id: string) => string = (c) => c): string {
  const parts = (filter || []).map((f) => {
    const op = OP_TEXT[f.op] || f.op;
    if (f.op === 'empty' || f.op === 'not_empty') return `「${fieldName(f.field)}」${op}`;
    const v = Array.isArray(f.value) ? f.value.join('、') : String(f.value ?? '');
    return `「${fieldName(f.field)}」${op} ${v}`;
  });
  return parts.length ? parts.join('，') : '不筛选';
}

export function describeSort(sort: SectionSource['sort'], fieldName: (id: string) => string = (c) => c): string {
  if (!sort || !sort.field) return '默认顺序';
  return `按「${fieldName(sort.field)}」${sort.order === 'desc' ? '倒序' : '正序'}`;
}

// ------------------------------------------------------------------ 发布前（本地补充检查）

/** 配置里还在用平台示例图（static:）的数量 */
export function countSampleImages(value: unknown): number {
  if (typeof value === 'string') return /^static:/.test(value) ? 1 : 0;
  if (Array.isArray(value)) return value.reduce((n: number, v) => n + countSampleImages(v), 0);
  if (value && typeof value === 'object') return Object.values(value).reduce((n: number, v) => n + countSampleImages(v), 0);
  return 0;
}

export function formatTime(v: string | null | undefined): string {
  if (!v) return '—';
  const d = new Date(v);
  if (Number.isNaN(d.getTime())) return v;
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

/** 回滚原因：2–200 字 */
export function reasonError(reason: string): string {
  const n = Array.from(reason.trim()).length;
  if (n < 2) return '请写明原因（至少 2 个字）';
  if (n > 200) return '原因最多 200 字';
  return '';
}

/** 服务端 422 路径 → 编辑器能定位的位置 */
export function locateErrorPath(
  path: string,
  config: SiteConfig,
): { area: 'section'; page: string; section: string; field: string } | { area: 'site'; part: string; field: string } | null {
  const m = /^pages\.(\d+)\.sections\.(\d+)\.(?:props\.)?(.*)$/.exec(path);
  if (m) {
    const page = config.pages[Number(m[1])];
    const sec = page?.sections[Number(m[2])];
    if (page && sec) return { area: 'section', page: page.key, section: sec.id, field: m[3] };
    return null;
  }
  const h = /^(header|footer)\.(?:props\.)?(.*)$/.exec(path);
  if (h) return { area: 'site', part: h[1], field: h[2] };
  const s = /^([a-z_]+)\.?(.*)$/.exec(path);
  if (s) return { area: 'site', part: s[1], field: s[2] };
  return null;
}

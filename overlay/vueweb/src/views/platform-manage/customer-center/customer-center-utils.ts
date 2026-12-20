/**
 * 客户中心（W5）纯函数：标签文案、脱敏、格式化、列配置、筛选 → 查询参数、区块降级判断、定义路由。
 * 不引 vue / element-plus / axios，供页面与单测（customer-center.test.ts）共用。字段口径见 C0 契约 §4。
 */

export type CustomerRow = Api.CustomerCenter.CustomerRow;
export type ListQuery = Api.CustomerCenter.ListQuery;
/** 详情页签：W5 的 11 个 + Y2「运维」（ops 只在前端，不对应 custops tab；类型在这里扩，不改 typings） */
export type TabKey = Api.CustomerCenter.TabKey | 'ops';

export type TagType = 'success' | 'warning' | 'danger' | 'info' | 'primary';

export interface LabelMeta {
  text: string;
  type: TagType;
}

export const SUB_STATUS: Record<Api.CustomerCenter.SubStatus, LabelMeta> = {
  trial: { text: '试用', type: 'primary' },
  active: { text: '正常', type: 'success' },
  grace: { text: '宽限', type: 'warning' },
  expired: { text: '过期', type: 'danger' },
  frozen: { text: '冻结', type: 'info' },
  none: { text: '无订阅', type: 'info' },
};

export const COMPANY_STATUS: Record<Api.CustomerCenter.CompanyStatus, LabelMeta> = {
  active: { text: '正常', type: 'success' },
  suspended: { text: '已暂停', type: 'warning' },
  cancelled: { text: '已注销', type: 'info' },
};

export const SOURCE_LABELS: Record<Api.CustomerCenter.Source, string> = {
  natural: '自然注册',
  partner: '服务商推荐',
  bridge: '身份桥',
  market: '应用市场',
  platform: '平台创建',
};

export const ACTIVITY: Record<Api.CustomerCenter.Activity, LabelMeta> = {
  active: { text: '活跃', type: 'success' },
  low: { text: '低活', type: 'warning' },
  dormant: { text: '沉睡', type: 'info' },
  lost: { text: '流失', type: 'danger' },
  unknown: { text: '数据不足', type: 'info' },
};

export const LEVEL3: Record<Api.CustomerCenter.Level3, LabelMeta> = {
  high: { text: '高', type: 'danger' },
  medium: { text: '中', type: 'warning' },
  low: { text: '低', type: 'success' },
};

/** 付费潜力的「高」是好事，颜色和风险反过来 */
export const POTENTIAL: Record<Api.CustomerCenter.Level3, LabelMeta> = {
  high: { text: '高', type: 'success' },
  medium: { text: '中', type: 'warning' },
  low: { text: '低', type: 'info' },
};

export const CERT_STATUS: Record<Api.CustomerCenter.CertStatus, LabelMeta> = {
  none: { text: '未认证', type: 'info' },
  pending: { text: '认证审核中', type: 'warning' },
  approved: { text: '已认证', type: 'success' },
  rejected: { text: '认证被驳回', type: 'danger' },
};

/** C0 §4.7 */
export const RISK_REASONS: Record<string, string> = {
  expire_30d: '30 天内到期',
  expire_60d: '60 天内到期',
  overage: '有欠费',
  inactive_14d: '连续 14 天无活跃',
  activity_drop: '活跃天数环比降 ≥50%',
  low_activity: '活跃度偏低',
  complaint_high: '有高等级未结投诉',
  complaint_open: '有未结投诉',
  install_failed: '近 90 天有失败安装任务',
};

export function riskReasonText(code: string): string {
  return RISK_REASONS[code] ?? code;
}

export const MEMBER_LEVEL: Record<string, string> = {
  super_admin: '超管',
  admin: '管理员',
  employee: '成员',
  member: '成员',
};

export const CYCLE_LABELS: Record<string, string> = {
  MONTH: '月付',
  YEAR: '年付',
  FOREVER: '长期',
};

/** C0 区块名 / 服务名 → 中文（「暂不可用」提示用） */
export const SERVICE_NAMES: Record<string, string> = {
  snapshot: '快照',
  health_trend: '健康分日快照',
  company: '企业服务',
  users: '用户服务',
  accounts: '成员账号',
  billing: '计费',
  billing_admin: '计费明细',
  partner: '伙伴',
  activity: '活跃数据',
  market: '市场',
  installer: '安装器',
  forms: '表单',
  workflow: '审批流',
  print: '打印',
  datafactory: '数据工厂',
  oss: '文件存储',
  ai: 'AI',
  page: '自定义页面',
  survey: '问卷',
  docgen: '单据生成',
  weboffice: '在线文档',
  trend: '趋势',
  tags: '标签',
  audit: '平台审计',
};

export function serviceName(s: string): string {
  return SERVICE_NAMES[s] ?? s;
}

export function cycleText(v: unknown): string {
  return (typeof v === 'string' && CYCLE_LABELS[v.toUpperCase()]) || '-';
}

export function sourceText(v: unknown): string {
  if (typeof v !== 'string' || !v) return '-';
  return SOURCE_LABELS[v.toLowerCase() as Api.CustomerCenter.Source] ?? v;
}

/** 枚举值统一按小写查表（后端偶尔给大写原值也能认） */
export function labelOf(map: Record<string, LabelMeta>, key: string | null | undefined): LabelMeta {
  const k = typeof key === 'string' ? key.toLowerCase() : '';
  if (k && map[k]) return map[k];
  return { text: key ? String(key) : '-', type: 'info' };
}

/** 详情 11 个页签（product/21 §2 定稿）与 custops 的 tab 对应（C0 §4.5）；Y2 追加第 12 个「运维」 */
export const DETAIL_TABS: { key: TabKey; label: string; hint: string; remote: Api.CustomerCenter.RemoteTab | null }[] = [
  { key: 'overview', label: '概况', hint: '企业名片、版本到期、健康分、标签与跟进人、风险、30 天活跃趋势', remote: null },
  { key: 'members', label: '成员与组织', hint: '成员、部门、管理员、最近进入（手机号一律脱敏）', remote: 'members' },
  { key: 'billing', label: '套餐与账单', hint: '订阅、钱包、用量与趋势、资源包、订单、流水（只认 billing）', remote: 'billing' },
  { key: 'apps', label: '已装应用', hint: '市场授权、市场订单、安装实例、安装任务', remote: 'apps' },
  { key: 'build', label: '搭建内容', hint: '系统 → 栏目 → 表单 / 流程 / 打印等，只读查看定义，不看记录正文', remote: 'build' },
  { key: 'ai', label: 'AI 用量', hint: '本月按场景、模型统计调用、点数、失败；AI 生成会话只看状态', remote: 'ai' },
  { key: 'storage', label: '存储', hint: '文件、表单数据、租户库、数据工厂结果、在线文档，近 30 天趋势', remote: 'storage' },
  { key: 'partner', label: '服务商与合作', hint: '推荐归属、改绑记录、委托、活跃', remote: 'partner' },
  { key: 'tickets', label: '工单与投诉', hint: '投诉、市场售后（只元数据）', remote: 'tickets' },
  { key: 'logs', label: '日志', hint: '本企业的登录与操作时间线在日志中心按企业过滤查看', remote: null },
  { key: 'platform-ops', label: '平台操作记录', hint: '平台对这家企业做过的操作（客户运营审计）', remote: 'logs' },
  { key: 'ops', label: '运维', hint: '暂停 / 冻结 / 延期 / 赠送 / 改版本 / 撤销服务商授权 / 重置超管：发起 → 复核 → 执行（Y2）', remote: null },
];

export function isTabKey(v: unknown): v is TabKey {
  return typeof v === 'string' && DETAIL_TABS.some((t) => t.key === v);
}

/** 定义种类 → custops 路径段 service/kind（C0 §4.6） */
export const DEFINITION_ROUTE: Record<Api.CustomerCenter.DefinitionKind, { service: string; kind: string }> = {
  form: { service: 'forms', kind: 'form_schema' },
  flow: { service: 'workflow', kind: 'flow' },
  print: { service: 'print', kind: 'print_template' },
  df: { service: 'datafactory', kind: 'df_flow' },
  dashboard: { service: 'company', kind: 'dashboard' },
  aggregate: { service: 'company', kind: 'aggregate' },
  page: { service: 'page', kind: 'page' },
};

/** defId 只允许 1–64 位 [A-Za-z0-9_-]（C0 §4.6），前端先挡一次 */
export function isValidDefId(v: unknown): boolean {
  return /^[A-Za-z0-9_-]{1,64}$/.test(String(v ?? ''));
}

// ---------------- 脱敏与格式化 ----------------

/**
 * 手机号脱敏：custops 不返回手机号；成员页签的手机号来自上游 accounts（原值），前端一律只展示 138****1234。
 * 已含 * 的视为已脱敏原样返回；其他长串数字保留前 3 后 4；短串全部打码。
 */
export function maskMobile(v: unknown): string {
  if (v === null || v === undefined) return '-';
  const s = String(v).trim();
  if (!s) return '-';
  if (s.includes('*')) return s;
  const digits = s.replace(/[\s-]/g, '');
  const m = /^(?:\+?86)?(1\d{10})$/.exec(digits);
  if (m) return `${m[1].slice(0, 3)}****${m[1].slice(7)}`;
  if (digits.length >= 7) return `${digits.slice(0, 3)}****${digits.slice(-4)}`;
  return '****';
}

export function isBlank(v: unknown): boolean {
  return v === null || v === undefined || v === '' || (typeof v === 'number' && Number.isNaN(v));
}

/** C0 §6：null 显示「—」 */
export const DASH = '—';

export function formatNum(v: unknown): string {
  if (isBlank(v)) return DASH;
  const n = Number(v);
  return Number.isFinite(n) ? n.toLocaleString('zh-CN') : DASH;
}

export function formatCents(v: unknown): string {
  if (isBlank(v)) return DASH;
  const n = Number(v);
  if (!Number.isFinite(n)) return DASH;
  return `¥${(n / 100).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export function formatMb(v: unknown): string {
  if (isBlank(v)) return DASH;
  const n = Number(v);
  if (!Number.isFinite(n)) return DASH;
  if (n >= 1024) return `${(n / 1024).toFixed(n >= 10240 ? 0 : 1)} GB`;
  return `${n.toFixed(n >= 100 ? 0 : n >= 1 ? 1 : 2)} MB`;
}

export function formatDate(v: unknown): string {
  if (isBlank(v)) return DASH;
  return String(v).slice(0, 10);
}

/** ISO（带 +08:00）→ `YYYY-MM-DD HH:mm:ss`；契约约定后端已按北京时间输出，这里只去掉 T 和偏移 */
export function formatTime(v: unknown): string {
  if (isBlank(v)) return DASH;
  return String(v).replace('T', ' ').replace(/(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/, '').slice(0, 19);
}

export function formatPercent(v: unknown): string {
  if (isBlank(v)) return DASH;
  const n = Number(v);
  return Number.isFinite(n) ? `${(n * 100).toFixed(1)}%` : DASH;
}

/** 健康分颜色：优先用后端 health_color（gray = 数据不足）；没有就按分数算：绿 ≥70 / 黄 40–69 / 红 <40 */
export function healthLevel(score: number | null | undefined, color?: string | null): 'green' | 'yellow' | 'red' | 'gray' {
  if (color === 'green' || color === 'yellow' || color === 'red' || color === 'gray') return color;
  if (score === null || score === undefined || !Number.isFinite(Number(score))) return 'gray';
  const n = Number(score);
  if (n >= 70) return 'green';
  if (n >= 40) return 'yellow';
  return 'red';
}

/** 剩余天数文案 */
export function daysLeftText(days: number | null | undefined, expiresAt: string | null | undefined): string {
  if (!expiresAt) return '永不过期';
  if (days === null || days === undefined) return formatDate(expiresAt);
  if (days < 0) return `已过期 ${-days} 天`;
  return `剩 ${days} 天`;
}

// ---------------- 列配置 ----------------

export interface ListColumn {
  key: string;
  label: string;
  /** 默认显示 */
  visible: boolean;
  /** 不可隐藏（企业名） */
  fixed?: boolean;
  /** 后端排序列名（C0 §4.4 标 S 的列）；没有 = 不可排序 */
  sort?: string;
  width?: number;
  minWidth?: number;
}

/** A2 §3.1 默认列 + C0 §4.4 字段 */
export const LIST_COLUMNS: ListColumn[] = [
  { key: 'company', label: '企业', visible: true, fixed: true, minWidth: 210, sort: 'name' },
  { key: 'company_status', label: '状态', visible: true, width: 90, sort: 'company_status' },
  { key: 'edition', label: '版本 / 周期', visible: true, width: 130, sort: 'edition_code' },
  { key: 'sub_status', label: '订阅', visible: true, width: 90, sort: 'sub_status' },
  { key: 'expires_at', label: '到期', visible: true, width: 130, sort: 'expires_at' },
  { key: 'wallet_balance_cents', label: '钱包余额', visible: true, width: 120, sort: 'wallet_balance_cents' },
  { key: 'members', label: '成员(30天活跃/总)', visible: true, width: 150, sort: 'members_total' },
  { key: 'active_days_30d', label: '30天活跃天数', visible: true, width: 120, sort: 'active_days_30d' },
  { key: 'last_active_at', label: '最近活跃', visible: true, width: 160, sort: 'last_active_at' },
  { key: 'build', label: '系统/表单/记录', visible: true, width: 150 },
  { key: 'ai_points_month', label: 'AI 点(本月)', visible: true, width: 110, sort: 'ai_points_month' },
  { key: 'storage_mb', label: '存储', visible: true, width: 100, sort: 'storage_mb' },
  { key: 'source', label: '来源', visible: true, width: 100 },
  { key: 'subject_name', label: '服务商', visible: true, width: 140 },
  { key: 'health_score', label: '健康分', visible: true, width: 90, sort: 'health_score' },
  { key: 'risk', label: '风险', visible: true, minWidth: 180, sort: 'risk' },
  { key: 'follower_names', label: '跟进人', visible: true, width: 110 },
  { key: 'activity', label: '活跃度', visible: false, width: 90, sort: 'activity_score' },
  { key: 'potential', label: '付费潜力', visible: false, width: 90 },
  { key: 'tags', label: '标签', visible: false, minWidth: 140 },
  { key: 'cert_status', label: '认证', visible: false, width: 110 },
  { key: 'licenses_active', label: '有效授权', visible: false, width: 90, sort: 'licenses_active' },
  { key: 'complaints_open', label: '未结投诉', visible: false, width: 90, sort: 'complaints_open' },
  { key: 'registered_at', label: '注册时间', visible: false, width: 120, sort: 'registered_at' },
  { key: 'industry', label: '行业 / 地区', visible: false, width: 160 },
];

export const COLUMN_PREF_KEY = 'jdy2-customer-center-columns-v1';

interface StorageLike {
  getItem(key: string): string | null;
  setItem(key: string, value: string): void;
}

/** 读列配置：只认已知列 key，固定列永远显示；坏数据回到默认 */
export function loadColumnPrefs(storage: StorageLike | null | undefined): string[] {
  const defaults = LIST_COLUMNS.filter((c) => c.visible).map((c) => c.key);
  if (!storage) return defaults;
  try {
    const raw = storage.getItem(COLUMN_PREF_KEY);
    if (!raw) return defaults;
    const parsed = JSON.parse(raw) as unknown;
    if (!Array.isArray(parsed)) return defaults;
    const known = new Set(LIST_COLUMNS.map((c) => c.key));
    const picked = parsed.filter((k): k is string => typeof k === 'string' && known.has(k));
    const fixed = LIST_COLUMNS.filter((c) => c.fixed).map((c) => c.key);
    return [...new Set([...fixed, ...picked])];
  } catch {
    return defaults;
  }
}

export function saveColumnPrefs(storage: StorageLike | null | undefined, keys: string[]): void {
  if (!storage) return;
  try {
    storage.setItem(COLUMN_PREF_KEY, JSON.stringify(keys));
  } catch {
    /* 隐私模式等写不进去，忽略 */
  }
}

/** 表格列 key → 后端排序列名 */
export function sortColumnOf(columnKey: string | null | undefined): string | null {
  return LIST_COLUMNS.find((c) => c.key === columnKey)?.sort ?? null;
}

// ---------------- 筛选 → 查询参数（C0 §4.3） ----------------

export interface ListFilters {
  keyword: string;
  edition: string[];
  sub_status: string[];
  company_status: string[];
  source: string[];
  subject_id: number | null;
  activity: string[];
  expire_within: number | null;
  health: [number, number] | null;
  risk: string[];
  tag_id: number[];
  registered: [string, string] | null;
  cert_status: string;
  wallet_min: number | null;
  wallet_max: number | null;
  has_apps: '' | '0' | '1';
  has_open_complaints: '' | '0' | '1';
  industry: string;
  region: string;
  include_hidden: boolean;
}

export function emptyFilters(): ListFilters {
  return {
    keyword: '',
    edition: [],
    sub_status: [],
    company_status: [],
    source: [],
    subject_id: null,
    activity: [],
    expire_within: null,
    health: null,
    risk: [],
    tag_id: [],
    registered: null,
    cert_status: '',
    wallet_min: null,
    wallet_max: null,
    has_apps: '',
    has_open_complaints: '',
    industry: '',
    region: '',
    include_hidden: false,
  };
}

const joinList = (v: (string | number)[]) => v.map(String).filter(Boolean).join(',');

/** 只带有值的条件；多选用逗号拼；钱包按「元」传（后端换算分） */
export function buildListQuery(
  f: ListFilters,
  page: number,
  pageSize: number,
  sort?: { prop: string; order: 'asc' | 'desc' } | null,
): ListQuery {
  const q: ListQuery = { page, page_size: pageSize };
  const kw = f.keyword.trim();
  if (kw) q.keyword = kw;
  if (f.edition.length) q.edition = joinList(f.edition);
  if (f.sub_status.length) q.sub_status = joinList(f.sub_status);
  if (f.company_status.length) q.company_status = joinList(f.company_status);
  if (f.source.length) q.source = joinList(f.source);
  if (f.subject_id) q.subject_id = f.subject_id;
  if (f.activity.length) q.activity = joinList(f.activity);
  if (f.expire_within) q.expire_within = f.expire_within;
  if (f.health) {
    const [lo, hi] = f.health;
    if (lo > 0) q.health_min = lo;
    if (hi < 100) q.health_max = hi;
  }
  if (f.risk.length) q.risk = joinList(f.risk);
  if (f.tag_id.length) q.tag_id = joinList(f.tag_id);
  if (f.registered && f.registered[0] && f.registered[1]) {
    q.registered_from = f.registered[0];
    q.registered_to = f.registered[1];
  }
  if (f.cert_status) q.cert_status = f.cert_status;
  if (f.wallet_min !== null && f.wallet_min !== undefined) q.wallet_min = f.wallet_min;
  if (f.wallet_max !== null && f.wallet_max !== undefined) q.wallet_max = f.wallet_max;
  if (f.has_apps) q.has_apps = f.has_apps === '1' ? 1 : 0;
  if (f.has_open_complaints) q.has_open_complaints = f.has_open_complaints === '1' ? 1 : 0;
  if (f.industry) q.industry = f.industry;
  if (f.region) q.region = f.region;
  if (f.include_hidden) q.include_hidden = 1;
  if (sort?.prop) {
    q.sort = sort.prop;
    q.order = sort.order;
  }
  return q;
}

/** 已生效的高级筛选个数（「更多筛选」按钮上的角标） */
export function countAdvancedFilters(f: ListFilters): number {
  const adv: (keyof ListFilters)[] = [
    'company_status',
    'subject_id',
    'health',
    'risk',
    'tag_id',
    'registered',
    'cert_status',
    'wallet_min',
    'wallet_max',
    'has_apps',
    'has_open_complaints',
    'industry',
    'region',
    'include_hidden',
  ];
  return adv.filter((k) => {
    const v = f[k];
    if (Array.isArray(v)) return v.length > 0;
    return !(v === '' || v === null || v === undefined || v === false);
  }).length;
}

// ---------------- 区块降级（C0 §4.5） ----------------

export type SectionView = { state: 'ok' } | { state: 'not_configured' | 'unavailable'; text: string };

/** 区块状态 → 前端展示：ok 照常；not_configured 显示「未接入」；其他（timeout / error / circuit_open / 缺失）显示「暂不可用」 */
export function sectionView(section: Api.CustomerCenter.Section | null | undefined): SectionView {
  if (!section) return { state: 'unavailable', text: '暂不可用' };
  if (section.status === 'ok' && section.data !== null && section.data !== undefined) return { state: 'ok' };
  if (section.status === 'not_configured') return { state: 'not_configured', text: '未接入' };
  return { state: 'unavailable', text: '暂不可用' };
}

/** 取某个 ok 区块的 data（不 ok 返回 null） */
export function sectionData<T>(env: Api.CustomerCenter.TabEnvelope | null | undefined, key: string): T | null {
  const s = env?.sections?.[key];
  return sectionView(s).state === 'ok' ? (s!.data as T) : null;
}

/** 不 ok 的区块名（页签顶部「部分数据暂不可用」提示用；未接入的不算失败） */
export function failedSections(env: Api.CustomerCenter.TabEnvelope | null | undefined): string[] {
  return Object.entries(env?.sections ?? {})
    .filter(([, s]) => sectionView(s).state === 'unavailable')
    .map(([k]) => k);
}

/** 路由 query → 客户 ID（非法值返回 0 = 回列表） */
export function parseCompanyId(v: unknown): number {
  const raw = Array.isArray(v) ? v[0] : v;
  const n = Number(raw);
  return Number.isSafeInteger(n) && n > 0 ? n : 0;
}

/** company 栏目平铺（parent_id）→ 树；父不存在的挂到系统根下 */
export interface ColumnTreeNode {
  id: number;
  name: string;
  node_type: string;
  updated_at: string | null;
  children: ColumnTreeNode[];
}

export function buildColumnTree(columns: Api.CustomerCenter.CompanyColumn[]): ColumnTreeNode[] {
  const nodes = new Map<number, ColumnTreeNode>();
  const sorted = [...columns].sort((a, b) => (a.sort ?? 0) - (b.sort ?? 0) || a.id - b.id);
  for (const c of sorted) nodes.set(c.id, { id: c.id, name: c.name, node_type: c.node_type, updated_at: c.updated_at ?? null, children: [] });
  const roots: ColumnTreeNode[] = [];
  for (const c of sorted) {
    const node = nodes.get(c.id)!;
    const parent = c.parent_id && c.parent_id !== c.id ? nodes.get(c.parent_id) : undefined;
    if (parent) parent.children.push(node);
    else roots.push(node);
  }
  return roots;
}

/** 栏目类型 → 可以查看的定义 */
export function definitionsForNodeType(nodeType: string): Api.CustomerCenter.DefinitionKind[] {
  switch (nodeType) {
    case 'form':
      return ['form'];
    case 'flow_form':
      return ['form', 'flow'];
    case 'dashboard':
      return ['dashboard'];
    case 'aggregate':
      return ['aggregate'];
    default:
      return [];
  }
}

// ---------------- X3：标签色、子分、评分规则表单 ----------------

/** custops 标签色 → ElTag type（default 走 ElTag 自己的默认色） */
export const TAG_COLOR_OPTIONS: { value: Api.CustomerCenter.TagColor; text: string; type: TagType | undefined }[] = [
  { value: 'default', text: '默认', type: undefined },
  { value: 'primary', text: '蓝', type: 'primary' },
  { value: 'success', text: '绿', type: 'success' },
  { value: 'warning', text: '橙', type: 'warning' },
  { value: 'error', text: '红', type: 'danger' },
  { value: 'info', text: '灰', type: 'info' },
];

export function tagType(color: string | null | undefined): TagType | undefined {
  return TAG_COLOR_OPTIONS.find((o) => o.value === color)?.type;
}

/** 五个子分（A2 §3.3） */
export const PART_LABELS: { key: Api.CustomerCenter.ScorePartKey; label: string; hint: string }[] = [
  { key: 'A', label: '活跃', hint: '30 天活跃天数与活跃成员占比' },
  { key: 'U', label: '使用深度', hint: '记录量、AI 用量在全平台的位置' },
  { key: 'B', label: '搭建', hint: '表单数、系统数、流程表单占比' },
  { key: 'P', label: '付费', hint: '是否付费、无待结超额、到期是否充裕' },
  { key: 'E', label: '体验', hint: '投诉与失败任务扣分' },
];

export function partsList(parts: Api.CustomerCenter.ScoreParts | null | undefined): { key: string; label: string; hint: string; value: number | null }[] {
  return PART_LABELS.map((p) => {
    const v = parts?.[p.key];
    return { ...p, value: typeof v === 'number' && Number.isFinite(v) ? v : null };
  });
}

export const TREND_DAYS = [30, 90, 180, 365] as const;

/** 规则参数按 group 分组（保持后端 schema 顺序） */
export function groupRuleSchema(schema: Api.CustomerCenter.RuleSchemaItem[]): { group: string; items: Api.CustomerCenter.RuleSchemaItem[] }[] {
  const out: { group: string; items: Api.CustomerCenter.RuleSchemaItem[] }[] = [];
  for (const s of schema) {
    let g = out.find((x) => x.group === s.group);
    if (!g) {
      g = { group: s.group, items: [] };
      out.push(g);
    }
    g.items.push(s);
  }
  return out;
}

/** 'weights.A' → config.weights.A */
export function ruleValue(config: Api.CustomerCenter.RuleConfig | null | undefined, key: string): number | null {
  const [g, k] = key.split('.');
  const v = config?.[g]?.[k];
  return typeof v === 'number' && Number.isFinite(v) ? v : null;
}

/** 规则配置 → 扁平表单值 { 'weights.A': 0.35, ... } */
export function flattenRules(config: Api.CustomerCenter.RuleConfig | null | undefined): Record<string, number | null> {
  const out: Record<string, number | null> = {};
  for (const [g, obj] of Object.entries(config ?? {})) {
    for (const [k, v] of Object.entries(obj ?? {})) out[`${g}.${k}`] = typeof v === 'number' ? v : null;
  }
  return out;
}

/** 只取和生效规则不同的项，组装成后端 normalize 认的嵌套形状（没改的项后端按生效规则补齐） */
export function changedRules(active: Record<string, number | null>, draft: Record<string, number | null>): Api.CustomerCenter.RuleConfig {
  const out: Api.CustomerCenter.RuleConfig = {};
  for (const [key, v] of Object.entries(draft)) {
    if (v === null || v === undefined || !Number.isFinite(v)) continue;
    const a = active[key];
    if (a !== null && a !== undefined && Math.abs(a - v) < 1e-9) continue;
    const [g, k] = key.split('.');
    if (!g || !k) continue;
    out[g] = { ...(out[g] ?? {}), [k]: v };
  }
  return out;
}

export const RULE_SOURCE: Record<string, string> = { seed: '初始', change: '变更', rollback: '回滚' };

export const DIST_LABELS: Record<'health_color' | 'risk' | 'potential' | 'activity', { title: string; keys: [string, string][] }> = {
  health_color: { title: '健康度', keys: [['green', '绿'], ['yellow', '黄'], ['red', '红'], ['gray', '数据不足']] },
  risk: { title: '流失风险', keys: [['high', '高'], ['medium', '中'], ['low', '低']] },
  potential: { title: '付费潜力', keys: [['high', '高'], ['medium', '中'], ['low', '低']] },
  activity: { title: '活跃度', keys: [['active', '活跃'], ['low', '低活跃'], ['dormant', '沉睡'], ['lost', '流失'], ['unknown', '未知']] },
};

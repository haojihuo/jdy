/**
 * 日志中心字典、列与筛选定义（平台后台 X2）。纯 TS，不引 vue，log-center.test.ts 直接测。
 * 平台端 10 页 + 企业端「安全」4 页 + 个人中心「我的登录记录」的路由 meta 也从这里出（log-routes.ts）。
 */

export interface LogPageDef {
  routeKey: string;
  title: string;
  localIcon: string;
  desc: string;
}

/** 平台端「日志与审计」组（顺序 = 网关 InjectLogCenterMenu::ITEMS = 分组表 g-audit） */
export const PLATFORM_LOG_PAGES: LogPageDef[] = [
  { routeKey: 'platform-manage_log-timeline', title: '企业 / 用户时间线', localIcon: 'menu-customer-manage', desc: '按企业或用户把登录、操作、业务事件串成一条时间线' },
  { routeKey: 'platform-manage_log-login', title: '登录日志', localIcon: 'menu-internal-org', desc: '密码 / 短信 / 微信 / 委托进入，成功与失败' },
  { routeKey: 'platform-manage_log-audit', title: '操作审计', localIcon: 'menu-enterprise-audit', desc: '企业侧与平台侧的写操作、敏感读，含级别与原因' },
  { routeKey: 'platform-manage_log-events', title: '业务事件', localIcon: 'menu-approval-flow', desc: '审批、安装、推广、短信、单据等业务事件索引' },
  { routeKey: 'platform-manage_log-ai', title: 'AI 调用', localIcon: 'menu-cube-dynamic-system', desc: 'AI 生成、用量与扣点' },
  { routeKey: 'platform-manage_log-billing', title: '计费流水', localIcon: 'menu-package-config', desc: '钱包流水与月度用量（直接查 billing，财务以 billing 为准）' },
  { routeKey: 'platform-manage_log-security', title: '安全事件', localIcon: 'menu-admin-permission', desc: '登录爆破、越权、审计积压丢弃等' },
  { routeKey: 'platform-manage_log-system', title: '系统运行', localIcon: 'menu-system-manage', desc: '错误 Top、慢接口、定时任务、服务健康' },
  { routeKey: 'platform-manage_log-tail', title: '最近日志', localIcon: 'menu-data-factory', desc: '白名单日志文件的脱敏尾部快照' },
  { routeKey: 'platform-manage_log-access', title: '谁看过日志', localIcon: 'menu-external-permission', desc: '每次查询与导出日志的人、条件、行数' },
];

/** 企业端「安全」（网关 InjectLogCenterMenu::TENANT_ITEMS） */
export const TENANT_LOG_PAGES: LogPageDef[] = [
  { routeKey: 'org-security_login-log', title: '登录日志', localIcon: 'menu-internal-org', desc: '本企业成员的登录记录' },
  { routeKey: 'org-security_operation-log', title: '操作日志', localIcon: 'menu-enterprise-audit', desc: '本企业成员的操作记录' },
  { routeKey: 'org-security_platform-ops', title: '平台操作记录', localIcon: 'menu-admin-permission', desc: '平台工作人员对本企业做过的敏感操作' },
  { routeKey: 'org-security_delegation-ops', title: '委托操作', localIcon: 'menu-external-permission', desc: '服务商在委托期间的每一步操作' },
];

export const MY_LOGIN_ROUTE = 'user-center_my-login';

export interface Option {
  label: string;
  value: string;
}

const opts = (m: Record<string, string>): Option[] => Object.entries(m).map(([value, label]) => ({ value, label }));

export const RESULT_LABEL: Record<string, string> = { success: '成功', fail: '失败', denied: '拒绝' };
export const LOGIN_METHOD_LABEL: Record<string, string> = {
  password: '密码',
  sms: '短信',
  wechat_oa: '公众号',
  wechat_open: '微信扫码',
  wechat_mp: '小程序',
  sso: '单点登录',
  delegate: '委托进入',
  token: '令牌',
  other: '其他',
};
export const LOGIN_EVENT_LABEL: Record<string, string> = {
  login: '登录',
  logout: '登出',
  verify: '验证',
  change_password: '改密',
  reset_password: '重置密码',
  register: '注册',
  token_exchange: '换票',
};
export const SIDE_LABEL: Record<string, string> = { tenant: '企业侧', platform: '平台侧', delegate: '委托', system: '系统' };
export const SEVERITY_LABEL: Record<string, string> = { low: '低', medium: '中', high: '高', critical: '严重' };
export const LEVEL_LABEL: Record<string, string> = { '1': 'L1 普通', '2': 'L2 敏感', '3': 'L3 平台写', '4': 'L4 资金 / 密钥' };
export const ACCESS_ENDPOINT_LABEL: Record<string, string> = { login: '登录日志', audit: '操作审计', events: '业务事件', security: '安全事件', access: '谁看过日志' };
/**
 * 企业端「平台操作记录」/「操作日志」的动作中文名（FD5：Y2 客户运维动作、Y3 代查看）。没登记的动作原样显示。
 * Y2：custops 执行成功记 `customer_ops.<动作>`（L3）；Y3：custops 记 `support.<步骤>`，网关代查看会话记 `support.view|denied|exit`。
 */
export const ACTION_LABEL: Record<string, string> = {
  'customer_ops.suspend': '暂停企业',
  'customer_ops.resume': '恢复企业',
  'customer_ops.freeze': '冻结计费',
  'customer_ops.unfreeze': '解冻计费',
  'customer_ops.extend': '延期订阅',
  'customer_ops.gift': '赠送（点数 / 资源包 / 天数）',
  'customer_ops.change-edition': '调整套餐版本',
  'customer_ops.revoke-partner': '撤销服务商授权',
  'customer_ops.reset-admin': '向超管发送重置密码链接',
  'support.grant_create': '授权平台协助（只读代查看）',
  'support.grant_revoke': '撤销平台协助授权',
  'support.request_submit': '平台发起代查看申请',
  'support.request_approve': '平台复核通过代查看申请',
  'support.request_reject': '平台驳回代查看申请',
  'support.request_withdraw': '平台撤回代查看申请',
  'support.session_enter': '平台进入只读代查看',
  'support.session_reenter': '平台重新进入只读代查看',
  'support.token_exchange': '代查看会话换取只读凭证',
  'support.session_end': '平台结束代查看',
  'support.view': '代查看：查看页面',
  'support.denied': '代查看：被拦截的请求',
  'support.exit': '代查看：退出',
  'member.grants_revoked': '收回成员的旧授权',
};

/** 动作中文名：登记过的给中文，否则原样 */
export function actionText(v: unknown): string {
  return label(ACTION_LABEL, v);
}

export const EXPORT_STATUS_LABEL: Record<string, string> = { pending: '排队中', running: '生成中', done: '已完成', failed: '失败', expired: '已过期' };

export function label(map: Record<string, string>, v: unknown): string {
  if (v === null || v === undefined || v === '') return '—';
  const s = String(v);
  return map[s] ?? s;
}

export function resultTagType(v: unknown): 'success' | 'danger' | 'warning' | 'info' {
  if (v === 'success') return 'success';
  if (v === 'fail') return 'danger';
  if (v === 'denied') return 'warning';
  return 'info';
}

export function severityTagType(v: unknown): 'danger' | 'warning' | 'info' | 'primary' {
  if (v === 'critical' || v === 'high') return 'danger';
  if (v === 'medium') return 'warning';
  if (v === 'low') return 'info';
  return 'primary';
}

/** 「2026-12-08T10:00:00.000+08:00」→「2026-12-08 10:00:00」 */
export function fmtAt(v: unknown): string {
  if (typeof v !== 'string' || v === '') return '—';
  const m = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})/.exec(v);
  return m ? `${m[1]} ${m[2]}` : v;
}

export function shortJson(v: unknown, max = 120): string {
  if (v === null || v === undefined) return '—';
  const s = typeof v === 'string' ? v : JSON.stringify(v);
  return s.length > max ? `${s.slice(0, max)}…` : s;
}

export function fmtBytes(n: number): string {
  if (!n) return '—';
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / 1024 / 1024).toFixed(1)} MB`;
}

export function fmtCents(v: unknown): string {
  const n = Number(v);
  if (!Number.isFinite(n)) return '—';
  return (n / 100).toFixed(2);
}

/** 平台操作记录 / 审计的「对象」一栏 */
export function targetText(row: Record<string, any>): string {
  const t = row.target_type ? String(row.target_type) : '';
  const id = row.target_id ? ` #${row.target_id}` : '';
  const name = row.target_name ? ` ${row.target_name}` : '';
  const s = `${t}${id}${name}`.trim();
  return s || '—';
}

// ------------------------------------------------------------------ 筛选

export interface FilterField {
  key: string;
  label: string;
  type: 'text' | 'select';
  options?: Option[];
  placeholder?: string;
  width?: number;
  /** 企业端：只给超管 / 管理员 */
  adminOnly?: boolean;
}

const f = (key: string, lbl: string, extra: Partial<FilterField> = {}): FilterField => ({ key, label: lbl, type: 'text', ...extra });
const sel = (key: string, lbl: string, options: Option[], extra: Partial<FilterField> = {}): FilterField => ({
  key,
  label: lbl,
  type: 'select',
  options,
  ...extra,
});

export const PLATFORM_FILTERS: Record<string, FilterField[]> = {
  login: [
    f('company_id', '企业ID', { width: 110 }),
    f('user_id', '用户ID', { width: 110 }),
    f('account', '账号', { placeholder: '手机号 / 用户名（精确）', width: 170 }),
    f('ip', 'IP', { placeholder: '精确或 10.0.*', width: 150 }),
    sel('result', '结果', opts({ success: '成功', fail: '失败' })),
    sel('method', '方式', opts(LOGIN_METHOD_LABEL)),
    sel('event', '事件', opts(LOGIN_EVENT_LABEL)),
    f('request_id', '请求号', { width: 200 }),
  ],
  audit: [
    f('company_id', '企业ID', { width: 110 }),
    f('user_id', '操作人ID', { width: 110 }),
    sel('side', '侧', opts(SIDE_LABEL)),
    f('module', '模块', { width: 120 }),
    f('action', '动作', { placeholder: '如 form.* 前缀', width: 160 }),
    sel('result', '结果', opts(RESULT_LABEL)),
    sel('level', '级别（≥）', opts(LEVEL_LABEL)),
    f('target_type', '对象类型', { width: 120 }),
    f('target_id', '对象ID', { width: 110 }),
    f('ip', 'IP', { width: 150 }),
    f('request_id', '请求号', { width: 200 }),
    f('source', '来源服务', { width: 120 }),
  ],
  events: [
    f('company_id', '企业ID', { width: 110 }),
    f('user_id', '用户ID', { width: 110 }),
    f('type', '类型', { placeholder: '如 market.* 前缀', width: 160 }),
    f('ref_service', '来源服务', { width: 120 }),
    f('request_id', '请求号', { width: 200 }),
  ],
  ai: [
    f('company_id', '企业ID', { width: 110 }),
    f('user_id', '用户ID', { width: 110 }),
    sel('type', '类型', opts({ 'ai.*': '全部 AI', 'ai.usage': 'AI 用量', 'ai.gen*': 'AI 生成' })),
  ],
  security: [
    f('company_id', '企业ID', { width: 110 }),
    f('user_id', '用户ID', { width: 110 }),
    f('type', '类型', { placeholder: '如 login_bruteforce*', width: 170 }),
    sel('severity', '级别', opts(SEVERITY_LABEL)),
    f('ip', 'IP', { width: 150 }),
    f('source', '来源服务', { width: 120 }),
  ],
  access: [f('user_id', '查看人ID', { width: 110 }), sel('endpoint', '查询类别', opts(ACCESS_ENDPOINT_LABEL))],
};

export const TENANT_FILTERS: Record<string, FilterField[]> = {
  login: [
    f('user_id', '成员ID', { width: 110, adminOnly: true }),
    f('account', '账号', { placeholder: '手机号 / 用户名（精确）', width: 170, adminOnly: true }),
    f('ip', 'IP', { width: 150 }),
    sel('result', '结果', opts({ success: '成功', fail: '失败' })),
    sel('method', '方式', opts(LOGIN_METHOD_LABEL)),
  ],
  'my-login': [sel('result', '结果', opts({ success: '成功', fail: '失败' })), sel('method', '方式', opts(LOGIN_METHOD_LABEL))],
  audit: [
    f('user_id', '操作人ID', { width: 110, adminOnly: true }),
    f('module', '模块', { width: 120 }),
    f('action', '动作', { placeholder: '如 form.* 前缀', width: 160 }),
    sel('result', '结果', opts(RESULT_LABEL)),
    f('ip', 'IP', { width: 150 }),
  ],
  'platform-ops': [f('module', '模块', { width: 120 }), f('action', '动作', { width: 160 }), sel('result', '结果', opts(RESULT_LABEL))],
};

// ------------------------------------------------------------------ 列

export type ColRender = 'at' | 'result' | 'severity' | 'side' | 'level' | 'method' | 'event' | 'json' | 'target' | 'actor' | 'endpoint' | 'cents' | 'action' | 'text';

export interface ColumnDef {
  key: string;
  label: string;
  width?: number;
  minWidth?: number;
  render?: ColRender;
}

const c = (key: string, lbl: string, render: ColRender = 'text', width?: number, minWidth?: number): ColumnDef => ({ key, label: lbl, render, width, minWidth });

const AT = c('at', '时间', 'at', 160);

export const PLATFORM_COLUMNS: Record<string, ColumnDef[]> = {
  login: [
    AT,
    c('user_id', '用户', 'text', 80),
    c('company_id', '企业', 'text', 80),
    c('account_masked', '账号', 'text', 130),
    c('event', '事件', 'event', 80),
    c('method', '方式', 'method', 90),
    c('client', '端', 'text', 60),
    c('result', '结果', 'result', 70),
    c('fail_reason', '失败原因', 'text', 120),
    c('ip', 'IP', 'text', 130),
    c('ua', '设备 / UA', 'text', undefined, 180),
  ],
  audit: [
    AT,
    c('side', '侧', 'side', 76),
    c('company_id', '企业', 'text', 76),
    c('actor_name', '操作人', 'actor', 120),
    c('action', '动作', 'text', undefined, 170),
    c('target_type', '对象', 'target', undefined, 150),
    c('result', '结果', 'result', 70),
    c('level', '级别', 'level', 100),
    c('status', '状态码', 'text', 70),
    c('ip', 'IP', 'text', 130),
    c('reason', '原因', 'text', 140),
  ],
  events: [
    AT,
    c('company_id', '企业', 'text', 80),
    c('user_id', '用户', 'text', 80),
    c('type', '类型', 'text', 150),
    c('summary', '摘要', 'text', undefined, 220),
    c('qty', '数量', 'text', 80),
    c('amount', '金额(元)', 'cents', 90),
    c('ref_service', '来源', 'text', 110),
  ],
  security: [
    AT,
    c('type', '类型', 'text', 190),
    c('severity', '级别', 'severity', 70),
    c('company_id', '企业', 'text', 80),
    c('user_id', '用户', 'text', 80),
    c('ip', 'IP', 'text', 130),
    c('detail', '详情', 'json', undefined, 220),
    c('handled_by', '处理人', 'text', 80),
  ],
  access: [
    AT,
    c('user_id', '查看人', 'text', 90),
    c('company_id', '所在企业', 'text', 90),
    c('endpoint', '查询类别', 'endpoint', 110),
    c('filters', '条件', 'json', undefined, 260),
    c('rows', '返回行数', 'text', 90),
    c('total', '命中', 'text', 80),
    c('ip', 'IP', 'text', 130),
  ],
};
PLATFORM_COLUMNS.ai = PLATFORM_COLUMNS.events;

export const TENANT_COLUMNS: Record<string, ColumnDef[]> = {
  login: [
    AT,
    c('user_id', '成员ID', 'text', 90),
    c('account_masked', '账号', 'text', 130),
    c('event', '事件', 'event', 80),
    c('method', '方式', 'method', 90),
    c('result', '结果', 'result', 70),
    c('fail_reason', '失败原因', 'text', 120),
    c('ip', 'IP', 'text', 130),
    c('ua', '设备 / UA', 'text', undefined, 180),
  ],
  'my-login': [
    AT,
    c('company_id', '企业', 'text', 80),
    c('event', '事件', 'event', 80),
    c('method', '方式', 'method', 90),
    c('result', '结果', 'result', 70),
    c('fail_reason', '失败原因', 'text', 120),
    c('ip', 'IP', 'text', 130),
    c('ua', '设备 / UA', 'text', undefined, 180),
  ],
  audit: [
    AT,
    c('actor_name', '操作人', 'actor', 120),
    c('action', '动作', 'action', undefined, 170),
    c('target_type', '对象', 'target', undefined, 160),
    c('result', '结果', 'result', 70),
    c('status', '状态码', 'text', 70),
    c('ip', 'IP', 'text', 130),
  ],
  'platform-ops': [
    AT,
    c('actor_display', '操作人', 'text', 130),
    c('action', '动作', 'action', undefined, 180),
    c('target_type', '对象', 'target', undefined, 160),
    c('result', '结果', 'result', 70),
    c('level', '级别', 'level', 100),
    c('reason', '原因', 'text', undefined, 160),
  ],
};

/** 详情抽屉里字段的中文名（没有的显示原键名） */
export const FIELD_LABEL: Record<string, string> = {
  id: '编号',
  at: '时间（北京）',
  at_utc: '时间（UTC）',
  request_id: '请求号',
  source: '来源服务',
  user_id: '用户ID',
  company_id: '企业ID',
  account_masked: '账号',
  event: '事件',
  method: '方式 / 方法',
  client: '客户端',
  result: '结果',
  fail_reason: '失败原因',
  ip: 'IP',
  ip_region: '地区',
  ua: 'UA',
  device: '设备',
  side: '侧',
  actor_user_id: '操作人ID',
  actor_name: '操作人',
  actor_display: '操作人',
  actor_company_id: '操作人企业ID',
  acting_as: '代理身份',
  module: '模块',
  action: '动作',
  target_type: '对象类型',
  target_id: '对象ID',
  target_name: '对象名称',
  route: '路径',
  status: '状态码',
  error_code: '错误码',
  level: '级别',
  reason: '原因',
  approval_id: '审批单',
  diff: '变更摘要',
  duration_ms: '耗时（ms）',
  type: '类型',
  ref_service: '来源服务',
  ref_table: '来源表',
  ref_id: '来源记录',
  summary: '摘要',
  amount: '金额（分）',
  qty: '数量',
  severity: '级别',
  detail: '详情',
  handled_by: '处理人',
  handled_at: '处理时间',
  endpoint: '查询类别',
  filters: '查询条件',
  rows: '返回行数',
  total: '命中总数',
};

/** 时间线：把登录 / 审计 / 事件合成一列，按时间倒序 */
export interface TimelineItem {
  key: string;
  at: string;
  kind: 'login' | 'audit' | 'event';
  title: string;
  sub: string;
  tag: 'success' | 'danger' | 'warning' | 'info' | 'primary';
  row: LogRowLike;
}

type LogRowLike = Record<string, any>;

export function toTimeline(login: LogRowLike[], audit: LogRowLike[], events: LogRowLike[]): TimelineItem[] {
  const out: TimelineItem[] = [];
  login.forEach((r) =>
    out.push({
      key: `l-${r.id}`,
      at: String(r.at ?? ''),
      kind: 'login',
      title: `${label(LOGIN_EVENT_LABEL, r.event ?? 'login')}${r.result === 'fail' ? '失败' : ''}（${label(LOGIN_METHOD_LABEL, r.method)}）`,
      sub: [r.user_id ? `用户 #${r.user_id}` : r.account_masked, r.ip, r.fail_reason].filter(Boolean).join(' · '),
      tag: r.result === 'fail' ? 'danger' : 'success',
      row: r,
    }),
  );
  audit.forEach((r) =>
    out.push({
      key: `a-${r.id}`,
      at: String(r.at ?? ''),
      kind: 'audit',
      title: `${label(SIDE_LABEL, r.side)} · ${r.action ?? r.module ?? '操作'}`,
      sub: [r.actor_name || (r.actor_user_id ? `#${r.actor_user_id}` : ''), targetText(r) === '—' ? '' : targetText(r), label(RESULT_LABEL, r.result)]
        .filter(Boolean)
        .join(' · '),
      tag: r.side === 'platform' ? 'warning' : resultTagType(r.result) === 'success' ? 'primary' : resultTagType(r.result),
      row: r,
    }),
  );
  events.forEach((r) =>
    out.push({
      key: `e-${r.id}`,
      at: String(r.at ?? ''),
      kind: 'event',
      title: String(r.type ?? '事件'),
      sub: [r.summary, r.user_id ? `用户 #${r.user_id}` : ''].filter(Boolean).join(' · '),
      tag: 'info',
      row: r,
    }),
  );
  return out.sort((a, b) => (a.at < b.at ? 1 : a.at > b.at ? -1 : 0));
}

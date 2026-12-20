/**
 * 客户中心 mock 数据（W5 开发 / 单测 / 浏览器联调假后端用）。形状按 C0 契约 §4（custops）+ §3（各区块 data）。
 *
 * 隔离方式：
 *  - 生产构建：service/api/customer-center.ts 只在 `import.meta.env.DEV && VITE_CUSTOMER_CENTER_MOCK === 'Y'` 时动态 import 本文件，
 *    生产构建里这个条件恒为 false，整段连同动态 import 被摇掉，本文件不进 dist（W5 交接单有 grep 验证）。
 *  - 单测 / 假后端：直接 import（纯函数，不引 vue / axios）。
 *
 * 数据全是编的；custops 不给手机号，只有上游 accounts 给（这里也是编的号码，页面必须脱敏后展示）。
 * 刻意放了几种降级：
 *  - 1003：套餐与账单的 billing 区块 timeout、AI 页签的 ai 区块 circuit_open（区块级「暂不可用」）；
 *  - 1004：搭建内容整个请求 503（页签级「暂不可用」）；成员页签上游 accounts 403；
 *  - 所有企业：hardsys / weboffice 区块 not_configured（「未接入」）；定义 defId = 404 → 404。
 */

type Row = Api.CustomerCenter.CustomerRow;
type Env = Api.CustomerCenter.TabEnvelope;
type Section = Api.CustomerCenter.Section;

export class MockHttpError extends Error {
  response: { status: number; data: unknown };

  constructor(status: number, code: string) {
    super(code);
    this.response = { status, data: { code, message: code, data: null } };
  }
}

const EDITIONS = [
  { code: 'FREE', name: '免费版' },
  { code: 'TEAM', name: '团队版' },
  { code: 'PRO', name: '专业版' },
  { code: 'ENTERPRISE', name: '企业版' },
];
const SUBJECTS = [
  { id: 501, name: '杭州云构科技' },
  { id: 502, name: '成都数智伙伴' },
  { id: 503, name: '深圳低代码服务中心' },
];
const TAGS: Api.CustomerCenter.Tag[] = [
  { id: 1, name: '重点客户', color: '#f56c6c' },
  { id: 2, name: '续费关注', color: '#e6a23c' },
  { id: 3, name: '标杆案例', color: '#67c23a' },
  { id: 4, name: '需培训', color: '#409eff' },
];
const NAMES = [
  '杭州明远机电', '宁波海川物流', '苏州锦程纺织', '上海启航教育', '南京恒信建设', '合肥青禾农业', '成都安和医疗器械', '重庆渝丰汽配',
  '武汉长江环保', '西安秦岭新材料', '广州南粤餐饮', '深圳前海智造', '厦门鹭岛贸易', '福州闽江水务', '济南泉城制药', '青岛海晨食品',
  '天津渤海船舶', '北京燕园咨询', '长沙湘江传媒', '昆明滇池花卉', '贵阳黔云数据', '南宁绿城物业', '郑州中原粮油', '太原晋商酒业',
  '沈阳盛京重工', '大连星海港务', '哈尔滨冰城乳业', '石家庄冀北建材', '兰州金城化工', '乌鲁木齐天山棉业', '温州瓯江鞋业', '绍兴越州黄酒',
  '嘉兴南湖电子', '金华婺城五金', '台州椒江医药', '湖州太湖茶业', '无锡太湖装备', '常州龙城新能源', '徐州彭城矿机', '扬州运河文旅',
  '佛山顺德家电', '东莞松山湖科技', '中山伟业灯饰', '珠海横琴金融', '汕头潮汕玩具', '惠州西湖锂电', '江门侨乡陶瓷', '湛江南海水产',
  '洛阳牡丹石化', '烟台葡萄酒庄', '潍坊风筝文创', '泉州晋江运动', '漳州芗城果业', '赣州脐橙合作社', '九江庐山旅游', '芜湖奇瑞配套',
  '蚌埠玻璃研究所',
];
const INDUSTRIES = ['制造业', '物流', '教育', '建筑', '农业', '医疗', '零售', '政务'];
const REGIONS = ['浙江省 杭州市', '江苏省 苏州市', '上海市', '广东省 深圳市', '四川省 成都市', '湖北省 武汉市', '山东省 济南市', '北京市'];
const SUBS = ['trial', 'active', 'active', 'active', 'grace', 'expired', 'frozen'];
const SOURCES = ['natural', 'partner', 'partner', 'natural', 'market', 'bridge', 'platform'];
const ACTS = ['active', 'active', 'low', 'dormant', 'lost'];

/** 固定种子伪随机：同一企业每次结果一样 */
function rnd(seed: number): () => number {
  let s = (seed * 7919 + 12345) % 2147483647;
  if (s <= 0) s += 2147483646;
  // 相邻种子的前几次输出几乎相同（Park-Miller），先空转几次
  for (let k = 0; k < 4; k += 1) s = (s * 16807) % 2147483647;
  return () => {
    s = (s * 16807) % 2147483647;
    return (s - 1) / 2147483646;
  };
}

const TODAY = Date.parse('2026-12-08T10:00:00+08:00');

function day(offset: number): string {
  return new Date(TODAY + 8 * 3600_000 + offset * 86_400_000).toISOString().slice(0, 10);
}

function time(offsetDays: number, hour = 10): string {
  const mm = String((Math.abs(offsetDays) * 7 + hour * 13) % 60).padStart(2, '0');
  return `${day(offsetDays)}T${String(hour).padStart(2, '0')}:${mm}:00+08:00`;
}

function buildRow(i: number): Row {
  const id = 1001 + i;
  const r = rnd(id * 97);
  const ed = EDITIONS[i % EDITIONS.length];
  const sub = ed.code === 'FREE' ? 'trial' : SUBS[i % SUBS.length];
  const source = SOURCES[i % SOURCES.length];
  const subject = source === 'partner' ? SUBJECTS[i % SUBJECTS.length] : null;
  const act = ACTS[i % ACTS.length];
  const total = 3 + Math.floor(r() * 120);
  const active = act === 'lost' ? 0 : Math.max(1, Math.floor(total * (act === 'active' ? 0.7 : act === 'low' ? 0.3 : 0.05)));
  const days = sub === 'expired' ? -Math.floor(r() * 40) - 1 : Math.floor(r() * 400) - 5;
  const health = act === 'active' ? 70 + Math.floor(r() * 30) : act === 'low' ? 40 + Math.floor(r() * 30) : Math.floor(r() * 40);
  const reasons: string[] = [];
  if (days >= 0 && days <= 30) reasons.push('expire_30d');
  else if (days > 30 && days <= 60) reasons.push('expire_60d');
  if (act === 'dormant' || act === 'lost') reasons.push('inactive_14d');
  if (i % 9 === 4) reasons.push('complaint_open');
  if (i % 11 === 3) reasons.push('overage');
  if (i % 13 === 6) reasons.push('install_failed');
  const gaps = i % 10 === 7 ? ['ai'] : [];
  return {
    company_id: id,
    name: NAMES[i % NAMES.length],
    code: `C${id}`,
    company_status: i % 13 === 7 ? 'suspended' : 'active',
    registered_at: time(-30 - i * 9),
    cert_status: i % 3 === 2 ? 'none' : i % 7 === 1 ? 'pending' : 'approved',
    industry: INDUSTRIES[i % INDUSTRIES.length],
    region: REGIONS[i % REGIONS.length],
    edition_code: ed.code,
    edition_name: ed.name,
    cycle: ed.code === 'FREE' ? null : i % 2 ? 'YEAR' : 'MONTH',
    sub_status: sub,
    is_trial: sub === 'trial',
    is_paid: ed.code !== 'FREE' && sub !== 'trial',
    expires_at: ed.code === 'FREE' ? null : time(days, 23),
    days_left: ed.code === 'FREE' ? null : days,
    wallet_balance_cents: Math.floor(r() * 5_000_000),
    overage_pending_cents: reasons.includes('overage') ? 12_300 : 0,
    members_total: total,
    members_active_30d: active,
    active_days_30d: act === 'lost' ? 0 : act === 'dormant' ? 1 + Math.floor(r() * 3) : 8 + Math.floor(r() * 22),
    last_active_at: act === 'lost' ? time(-45 - i) : time(-Math.floor(r() * 6), 9 + (i % 9)),
    systems: 1 + Math.floor(r() * 8),
    forms_total: 2 + Math.floor(r() * 60),
    records_total: Math.floor(r() * 300_000),
    ai_points_month: gaps.includes('ai') ? null : Math.floor(r() * 20_000),
    storage_mb: Math.round(r() * 3_000_000) / 100,
    licenses_active: i % 4 === 1 ? 0 : 2,
    complaints_open: i % 9 === 4 ? 1 : 0,
    source,
    subject_id: subject?.id ?? null,
    subject_name: subject?.name ?? null,
    activity: i % 17 === 5 ? 'unknown' : act,
    activity_score: health,
    health_score: i % 17 === 5 ? null : health,
    health_color: i % 17 === 5 ? 'gray' : health >= 70 ? 'green' : health >= 40 ? 'yellow' : 'red',
    risk: health < 40 ? 'high' : health < 60 ? 'medium' : 'low',
    potential: ed.code === 'FREE' && act === 'active' ? 'high' : ed.code === 'TEAM' ? 'medium' : 'low',
    risk_reasons: reasons,
    tags: i % 4 === 0 ? [TAGS[i % TAGS.length]] : [],
    follower_names: i % 3 === 0 ? [] : [['王运营', '李客服', '赵经理'][i % 3]],
    hidden_kind: null,
    data_gaps: gaps,
    snapshot_at: time(0, 2),
  };
}

export const MOCK_ROWS: Row[] = NAMES.map((_, i) => buildRow(i));
/** 平台企业（默认隐藏，include_hidden=1 才出现） */
const PLATFORM_ROW: Row = { ...buildRow(0), company_id: 1, name: '平台运营企业', hidden_kind: 'platform', source: 'platform', tags: [], risk_reasons: [] };

export function findRow(id: number): Row | undefined {
  return id === 1 ? PLATFORM_ROW : MOCK_ROWS.find((r) => r.company_id === id);
}

// ---------------- 列表 ----------------

const csv = (v: unknown) =>
  String(v ?? '')
    .split(',')
    .map((s) => s.trim())
    .filter(Boolean);

export function mockList(q: Api.CustomerCenter.ListQuery): Api.CustomerCenter.Paged<Row> {
  let rows = Number(q.include_hidden) === 1 ? [PLATFORM_ROW, ...MOCK_ROWS] : MOCK_ROWS.slice();
  const kw = String(q.keyword ?? '').trim();
  if (kw) rows = rows.filter((r) => r.name.includes(kw) || String(r.company_id) === kw || r.code === kw);
  const inList = (key: keyof Row, v: unknown) => {
    const list = csv(v);
    if (list.length) rows = rows.filter((r) => list.includes(String(r[key])));
  };
  inList('edition_code', q.edition);
  inList('sub_status', q.sub_status);
  inList('company_status', q.company_status);
  inList('source', q.source);
  inList('activity', q.activity);
  inList('risk', q.risk);
  if (q.subject_id) rows = rows.filter((r) => r.subject_id === Number(q.subject_id));
  if (q.expire_within) rows = rows.filter((r) => r.days_left !== null && r.days_left >= 0 && r.days_left <= Number(q.expire_within));
  if (q.health_min !== undefined) rows = rows.filter((r) => (r.health_score ?? -1) >= Number(q.health_min));
  if (q.health_max !== undefined) rows = rows.filter((r) => (r.health_score ?? 101) <= Number(q.health_max));
  const tagIds = csv(q.tag_id).map(Number);
  if (tagIds.length) rows = rows.filter((r) => r.tags.some((t) => tagIds.includes(t.id)));
  if (q.cert_status) rows = rows.filter((r) => r.cert_status === q.cert_status);
  if (q.wallet_min !== undefined) rows = rows.filter((r) => (r.wallet_balance_cents ?? 0) >= Number(q.wallet_min) * 100);
  if (q.wallet_max !== undefined) rows = rows.filter((r) => (r.wallet_balance_cents ?? 0) <= Number(q.wallet_max) * 100);
  if (q.has_apps !== undefined) rows = rows.filter((r) => ((r.licenses_active ?? 0) > 0) === (Number(q.has_apps) === 1));
  if (q.has_open_complaints !== undefined) rows = rows.filter((r) => ((r.complaints_open ?? 0) > 0) === (Number(q.has_open_complaints) === 1));
  if (q.industry) rows = rows.filter((r) => r.industry === q.industry);
  if (q.region) rows = rows.filter((r) => r.region === q.region);
  if (q.registered_from) rows = rows.filter((r) => (r.registered_at ?? '').slice(0, 10) >= String(q.registered_from));
  if (q.registered_to) rows = rows.filter((r) => (r.registered_at ?? '').slice(0, 10) <= String(q.registered_to));
  const key = String(q.sort || 'registered_at');
  const dir = q.order === 'asc' ? 1 : -1;
  rows.sort((a, b) => {
    const x = (a as unknown as Record<string, unknown>)[key];
    const y = (b as unknown as Record<string, unknown>)[key];
    if (x === y) return a.company_id - b.company_id;
    if (x === null || x === undefined) return 1;
    if (y === null || y === undefined) return -1;
    return (x < y ? -1 : 1) * dir;
  });
  const page = Math.max(1, Number(q.page ?? 1));
  const size = Math.max(1, Math.min(100, Number(q.page_size ?? 20)));
  return { items: rows.slice((page - 1) * size, page * size), total: rows.length, page, page_size: size, snapshot_date: day(0), snapshot_at: time(0, 2) };
}

export function mockStats(): Api.CustomerCenter.Stats {
  return {
    total: MOCK_ROWS.length,
    new_this_month: MOCK_ROWS.filter((r) => (r.registered_at ?? '') >= '2026-12-01').length + 3,
    paid: MOCK_ROWS.filter((r) => r.is_paid).length,
    trial: MOCK_ROWS.filter((r) => r.sub_status === 'trial').length,
    expiring_30d: MOCK_ROWS.filter((r) => r.days_left !== null && r.days_left >= 0 && r.days_left <= 30).length,
    high_risk: MOCK_ROWS.filter((r) => r.risk === 'high').length,
    dormant: MOCK_ROWS.filter((r) => r.activity === 'dormant').length,
    snapshot_date: day(0),
  };
}

export function mockFilters(): Api.CustomerCenter.Filters {
  return { editions: EDITIONS, subjects: SUBJECTS, tags: TAGS, industries: INDUSTRIES, regions: REGIONS };
}

// ---------------- 详情 ----------------

const ok = (data: unknown): Section => ({ status: 'ok', data, fetched_at: time(0, 10) });
const down = (status: string, message = '暂不可用'): Section => ({ status, data: null, message });

function env(id: number, tab: string, sections: Record<string, Section>): Env {
  return { company_id: id, tab, partial: Object.values(sections).some((s) => s.status !== 'ok'), sections };
}

function need(id: number): Row {
  const row = findRow(id);
  if (!row) throw new MockHttpError(404, 'CUSTOMER_NOT_FOUND');
  return row;
}

function billingStats(row: Row): Api.CustomerCenter.BillingStats {
  return {
    edition_code: row.edition_code,
    edition_name: row.edition_name,
    cycle: row.cycle,
    sub_status: row.sub_status,
    is_trial: row.is_trial,
    is_paid: row.is_paid,
    expires_at: row.expires_at,
    grace_ends_at: row.sub_status === 'grace' ? time(5) : null,
    wallet_cash_cents: Math.round((row.wallet_balance_cents ?? 0) * 0.9),
    wallet_gift_cents: Math.round((row.wallet_balance_cents ?? 0) * 0.1),
    wallet_frozen_cents: 0,
    overage_pending_cents: row.overage_pending_cents ?? 0,
    ai_points_month: row.ai_points_month,
    ai_points_limit: 20_000,
    paid_12m_cents: row.is_paid ? 1_980_000 : 0,
    quota_max_ratio: 0.42,
  };
}

function partnerInventory(row: Row): Api.CustomerCenter.PartnerInventory {
  const r = rnd(row.company_id * 31);
  const id = row.company_id;
  return {
    summary: {
      source: row.source === 'partner' ? 'partner' : 'natural',
      subject_id: row.subject_id,
      subject_name: row.subject_name,
      active_days_30d: row.active_days_30d,
      active_days_prev_30d: Math.min(30, (row.active_days_30d ?? 0) + 3),
      dau: Math.round((row.members_active_30d ?? 0) * 0.4),
      wau: Math.round((row.members_active_30d ?? 0) * 0.7),
      mau: row.members_active_30d,
      last_active_day: (row.last_active_at ?? '').slice(0, 10) || null,
      complaints_open: row.complaints_open,
      complaints_open_high: 0,
      delegations_active: row.subject_id ? 1 : 0,
      sandboxes: 0,
    },
    binding: row.subject_id
      ? { subject_id: row.subject_id, subject_name: row.subject_name ?? null, source: 'invite_code', status: 'ACTIVE', bound_at: row.registered_at, effective_at: row.registered_at }
      : null,
    binding_changes: row.subject_id
      ? [{ id: id * 2, action: 'bind', from_subject_id: null, to_subject_id: row.subject_id, status: 'APPROVED', created_at: row.registered_at ?? time(-60) }]
      : [],
    delegations: row.subject_id
      ? [{ id: id * 3, partner_subject_id: row.subject_id, partner_name: row.subject_name ?? null, status: 'ACTIVE', scope: 'build', started_at: time(-10), ended_at: null }]
      : [],
    complaints: (row.complaints_open ?? 0) > 0 ? [{ id: id * 5, status: 'OPEN', severity: 'medium', created_at: time(-4) }] : [],
    active_trend_30d: Array.from({ length: 30 }, (_, k) => ({
      day: day(k - 29),
      users: row.activity === 'lost' ? 0 : Math.max(0, Math.round((row.members_active_30d ?? 0) * (0.3 + r() * 0.6))),
    })),
  };
}

export function mockOverview(id: number): Env | null {
  const row = findRow(id);
  if (!row) return null;
  return env(id, 'overview', {
    snapshot: ok(row),
    company: ok({
      id,
      name: row.name,
      code: row.code,
      status: row.company_status,
      registered_at: row.registered_at,
      provision_status: 'ready',
      cert_status: row.cert_status,
      industry: row.industry,
      region: row.region,
      follower_names: row.follower_names,
    } satisfies Api.CustomerCenter.CompanyMaster),
    activity: id === 1003 ? down('timeout') : ok(partnerInventory(row)),
    billing: ok(billingStats(row)),
  });
}

function companyStats(row: Row): Api.CustomerCenter.CompanyStats {
  return {
    exists: true,
    tenant_db: true,
    systems: 2,
    columns_total: 9,
    columns_by_type: { group: 1, form: 2, flow_form: 3, dashboard: 1, aggregate: 1, custom_page: 1, other: 0 },
    members: row.members_total,
    admins: Math.min(3, row.members_total ?? 0),
    depts: 6,
    dashboards: 1,
    aggregates: 1,
    qr_codes: 6,
    msg_tasks: 2,
    tenant_db_mb: 12.35,
    owner_user_id: row.company_id * 1000,
    max_employees: row.edition_code === 'FREE' ? 10 : 200,
  };
}

function companyInventory(row: Row): Api.CustomerCenter.CompanyInventory {
  const b = row.company_id * 100;
  const c = (id: number, parent: number, name: string, node_type: string, sort: number): Api.CustomerCenter.CompanyColumn => ({
    id: b + id,
    parent_id: parent ? b + parent : 0,
    name,
    node_type,
    sort,
    updated_at: time(-(id % 20)),
  });
  return {
    summary: companyStats(row),
    systems: [
      {
        id: b + 90,
        name: '设备管理',
        sort: 1,
        updated_at: time(-3),
        columns: [c(1, 0, '日常巡检', 'group', 1), c(2, 1, '设备台账', 'form', 1), c(3, 1, '设备巡检单', 'flow_form', 2), c(4, 1, '维修申请', 'flow_form', 3), c(5, 0, '设备看板', 'dashboard', 2), c(6, 0, '设备一览', 'aggregate', 3)],
      },
      {
        id: b + 91,
        name: '进销存',
        sort: 2,
        updated_at: time(-12),
        columns: [c(11, 0, '商品档案', 'form', 1), c(12, 0, '采购申请', 'flow_form', 2), c(13, 0, '库存大屏', 'custom_page', 3)],
      },
    ],
    counts: { qr_codes: 6, msg_tasks: 2 },
    truncated: false,
  };
}

function formsInventory(row: Row): Api.CustomerCenter.FormsInventory {
  const b = row.company_id * 100;
  const cols: Api.CustomerCenter.FormsInventory['columns'] = {};
  for (const id of [2, 3, 4, 11, 12]) {
    cols[String(b + id)] = { records: ((b + id) * 37) % 5000, records_30d: id * 3, versions: 1 + (id % 4), last_record_at: time(-(id % 5)), updated_at: time(-(id % 20)) };
  }
  return { summary: { forms_total: 5, records_total: row.records_total, records_30d: 88, last_record_at: time(-1), mongo_mb: 3.21 }, columns: cols };
}

function workflowInventory(row: Row): Api.CustomerCenter.WorkflowInventory {
  const b = row.company_id * 100;
  const cols: Api.CustomerCenter.WorkflowInventory['columns'] = {};
  for (const id of [3, 4, 12]) cols[String(b + id)] = { flows: 1, instances: id * 13, instances_30d: id, flow_updated_at: time(-id) };
  return { summary: { flows: 3, instances_total: 247, instances_30d: 19, todo_open: 4 }, columns: cols };
}

function buildSections(row: Row): Record<string, Section> {
  const b = row.company_id * 100;
  return {
    company: ok(companyInventory(row)),
    forms: ok(formsInventory(row)),
    workflow: ok(workflowInventory(row)),
    print: ok({
      summary: { templates: 2 },
      templates: [
        { id: b + 71, name: '巡检单打印', system_id: b + 90, column_id: b + 3, updated_at: time(-5) },
        { id: b + 72, name: '采购单（A5）', system_id: b + 91, column_id: b + 12, updated_at: time(-40) },
      ],
    } satisfies Api.CustomerCenter.PrintInventory),
    datafactory: ok({
      summary: { flows: 1, flows_published: 1, schedules: 1, runs_30d: 30, runs_failed_30d: 1, result_tables: 1, result_rows: 3650 },
      flows: [{ id: b + 81, name: '每日库存汇总', status: 'published', published: true, scheduled: true, runs_30d: 30, runs_failed_30d: 1, last_run_at: time(0, 2), updated_at: time(-20) }],
    } satisfies Api.CustomerCenter.DfInventory),
    page: ok({
      summary: { pages: 1, pages_published: 1 },
      pages: [{ id: b + 13, title: '库存大屏', status: 'published', published_at: time(-9), updated_at: time(-9), versions: 3 }],
    } satisfies Api.CustomerCenter.PageInventory),
    ai: ok({ summary: { tools: 1, tool_runs_30d: 54 }, by_scene: [], by_model: [], top_users: [], gen_sessions: [], tools: [{ id: b + 91, name: '巡检报告生成', status: 'active', visibility: 'company', runs_30d: 54 }] }),
    survey: ok({
      summary: { surveys: 1, surveys_published: 1, responses: 128, responses_30d: 12 },
      surveys: [{ id: b + 92, title: '客户满意度', status: 'published', responses: 128, updated_at: time(-30) }],
    } satisfies Api.CustomerCenter.SurveyInventory),
    docgen: ok({
      summary: { rules: 1, rules_enabled: 1, jobs_30d: 17, jobs_failed_30d: 0 },
      rules: [{ id: b + 94, name: '采购申请 → 采购单', enabled: true, source_column_id: b + 12, target_column_id: b + 11, updated_at: time(-50) }],
    } satisfies Api.CustomerCenter.DocgenInventory),
  };
}

export function mockTab(id: number, tab: Api.CustomerCenter.RemoteTab): Env {
  const row = need(id);
  const b = id * 100;
  switch (tab) {
    case 'members':
      return env(id, tab, {
        users: ok({
          summary: { memberships: row.members_total, members_active: row.members_total, members_frozen: 1, last_entered_at: row.last_active_at, last_login_at: row.last_active_at, owner_user_id: id * 1000 },
          members: Array.from({ length: Math.min(row.members_total ?? 0, 60) }, (_, k) => ({
            user_id: id * 1000 + k,
            member_status: k % 17 === 9 ? 'frozen' : 'active',
            is_owner: k === 0,
            joined_at: time(-200 + k),
            last_entered_at: k % 5 === 4 ? null : time(-(k % 20), 9),
          })),
        } satisfies Api.CustomerCenter.UsersInventory),
        company: ok(companyStats(row)),
      });
    case 'billing':
    case 'usage':
      return env(id, tab, {
        billing:
          id === 1003
            ? down('timeout')
            : ok({
                summary: billingStats(row),
                meters: [
                  { meter_key: 'members', name: '成员数', used: row.members_total, limit: row.edition_code === 'FREE' ? 10 : 200, overage: 0 },
                  { meter_key: 'systems', name: '系统数', used: row.systems, limit: 20, overage: 0 },
                  { meter_key: 'max_records', name: '记录数', used: row.records_total, limit: 500_000, overage: 0 },
                  { meter_key: 'storage_mb', name: '存储(MB)', used: row.storage_mb, limit: 51_200, overage: 0 },
                  { meter_key: 'ai_points', name: 'AI 点数', used: row.ai_points_month, limit: 20_000, overage: 0 },
                  { meter_key: 'api_calls', name: '开放接口调用', used: 1200, limit: null, overage: 0 },
                ],
                usage_trend: Array.from({ length: 6 }, (_, k) => ({
                  month: `2026-${String(7 + k).padStart(2, '0')}`,
                  ai_points: Math.round((row.ai_points_month ?? 0) * (0.4 + k * 0.12)),
                  max_records: Math.round((row.records_total ?? 0) * (0.5 + k * 0.1)),
                  storage_mb: Math.round((row.storage_mb ?? 0) * (0.5 + k * 0.1) * 100) / 100,
                })),
                packs: [{ id: b + 1, name: 'AI 点 10 万', remaining: 43_210, expires_at: time(120) }],
              } satisfies Api.CustomerCenter.BillingInventory),
      });
    case 'apps':
      return env(id, tab, {
        market: ok({
          summary: { licenses: 2, licenses_active: row.licenses_active, orders: 2, orders_paid_cents: 299_800, after_sales_open: 0 },
          licenses: row.licenses_active
            ? [
                { id: b + 1, product_code: 'jxc', product_name: '进销存模板', state: 'active', expires_at: time(200), seats: 50 },
                { id: b + 2, product_code: 'xunjian', product_name: '设备巡检', state: 'trial', expires_at: time(6), seats: null },
              ]
            : [],
          orders: [{ id: b + 3, order_no: `MO${id}001`, status: 'paid', amount_cents: 199_900, created_at: time(-100) }],
          after_sales: [],
        } satisfies Api.CustomerCenter.MarketInventory),
        installer: ok({
          summary: { installations: 2, installations_active: 2, tasks_failed_90d: 1, residuals: 0 },
          installations: [
            { id: b + 4, product_code: 'jxc', version: '2.3.0', system_id: b + 91, mode: 'formal', status: 'installed', sandbox: false, demo: false, readonly: false, updated_at: time(-100) },
            { id: b + 5, product_code: 'xunjian', version: '1.1.0', system_id: b + 90, mode: 'trial', status: 'installed', sandbox: false, demo: true, readonly: false, updated_at: time(-8) },
          ],
          tasks: [
            { id: b + 6, type: 'install', status: 'succeeded', created_at: time(-8), finished_at: time(-8) },
            { id: b + 7, type: 'install', status: 'failed', created_at: time(-20), finished_at: time(-20) },
          ],
        } satisfies Api.CustomerCenter.InstallerInventory),
      });
    case 'build':
      if (id === 1004) throw new MockHttpError(503, 'CUSTOPS_UNAVAILABLE');
      return env(id, tab, buildSections(row));
    case 'ai': {
      const m = row.ai_points_month ?? 0;
      return env(id, tab, {
        ai:
          id === 1003
            ? down('circuit_open')
            : ok({
                summary: { points_month: m, calls_month: 336, failed_month: 6, gen_sessions: 12, insight_sessions: 230, tools: 1, tool_runs_30d: 54 },
                by_scene: [
                  { scene: 'generate', calls: 12, points: Math.round(m * 0.5), failed: 1 },
                  { scene: 'insight', calls: 230, points: Math.round(m * 0.2), failed: 2 },
                  { scene: 'tool', calls: 54, points: Math.round(m * 0.2), failed: 0 },
                  { scene: 'ocr', calls: 40, points: Math.round(m * 0.1), failed: 3 },
                ],
                by_model: [
                  { model: 'primary', calls: 280, points: Math.round(m * 0.8), tokens: 1_203_000 },
                  { model: 'backup', calls: 56, points: Math.round(m * 0.2), tokens: 210_000 },
                ],
                top_users: [
                  { user_id: id * 1000, points: Math.round(m * 0.3) },
                  { user_id: id * 1000 + 3, points: Math.round(m * 0.2) },
                ],
                gen_sessions: [
                  { id: `${id}-1`, status: 'succeeded', created_at: time(-2), duration_s: 84 },
                  { id: `${id}-2`, status: 'failed', created_at: time(-6), duration_s: 12 },
                ],
                tools: [{ id: b + 91, name: '巡检报告生成', status: 'active', visibility: 'company', runs_30d: 54 }],
              } satisfies Api.CustomerCenter.AiInventory),
      });
    }
    case 'storage': {
      const s = row.storage_mb ?? 0;
      return env(id, tab, {
        oss: ok({ files: 4230, storage_mb: Math.round(s * 70) / 100, recycle_files: 12, recycle_mb: 3.5 }),
        forms: ok({ records_total: row.records_total, mongo_mb: Math.round(s * 20) / 100 }),
        company: ok({ tenant_db_mb: Math.round(s * 5) / 100 }),
        weboffice: down('not_configured', '未接入'),
        datafactory: ok({ result_tables: 1, result_rows: 3650 }),
        trend: ok(
          Array.from({ length: 30 }, (_, k) => ({ date: day(k - 29), storage_mb: Math.round(s * (0.8 + k * 0.007) * 100) / 100, records_total: Math.round((row.records_total ?? 0) * (0.9 + k * 0.0035)) })),
        ),
      });
    }
    case 'partner':
      return env(id, tab, { partner: ok(partnerInventory(row)) });
    case 'tickets': {
      const p = partnerInventory(row);
      return env(id, tab, {
        partner: ok({ complaints: p.complaints }),
        market: ok({ after_sales: row.licenses_active ? [{ id: b + 8, status: 'processing', created_at: time(-15) }] : [] }),
      });
    }
    case 'followup':
      return env(id, tab, { tags: ok(row.tags), company: ok({ follower_names: row.follower_names }) });
    case 'logs':
      return env(id, tab, {
        audit: ok([
          { at: time(0, 9), actor_user_id: 7, actor_name: '平台-王运营', action: 'customer.detail.view', target: `${id}:overview`, result: 'success' },
          { at: time(-1, 15), actor_user_id: 8, actor_name: '平台-赵经理', action: 'customer.definition.view', target: `forms:form_schema:${b + 3}`, result: 'success' },
          { at: time(-3, 11), actor_user_id: 8, actor_name: '平台-赵经理', action: 'customer.tags.update', target: String(id), result: 'success' },
        ] satisfies Api.CustomerCenter.AuditItem[]),
      });
    default:
      throw new MockHttpError(404, 'TAB_UNKNOWN');
  }
}

// ---------------- 网关已有接口（accounts / billing admin） ----------------

const SURNAMES = '王李张刘陈杨赵黄周吴徐孙马朱胡郭何高林罗';

export function mockAccounts(id: number): Api.CustomerCenter.UpstreamAccounts {
  const row = need(id);
  if (id === 1004) throw new MockHttpError(403, 'FORBIDDEN');
  const r = rnd(id * 7);
  const n = Math.min(row.members_total ?? 0, 60);
  const items = Array.from({ length: n }, (_, k) => ({
    iam_user_id: k + 1,
    user_id: id * 1000 + k,
    display_name: `${SURNAMES[(k * 7 + id) % SURNAMES.length]}${['伟', '芳', '娜', '敏', '静', '强', '磊', '洋'][k % 8]}`,
    // 上游 accounts 给的是原值（这里编一个 11 位号）：页面必须 maskMobile 后展示
    mobile: `1${3 + Math.floor(r() * 7)}${String(Math.floor(r() * 1e9)).padStart(9, '0')}`,
    wechat_bound: k % 3 === 0,
    permission_level: k === 0 ? 'super_admin' : k < 3 ? 'admin' : 'employee',
    is_creator: k === 0,
  }));
  return {
    company_id: id,
    company_name: row.name,
    summary: { total: n, super_admin_count: n ? 1 : 0, admin_count: Math.min(2, Math.max(0, n - 1)), employee_count: Math.max(0, n - 3) },
    items,
  };
}

export function mockBillingDetail(id: number): Api.BillingAdmin.CompanyDetail {
  const row = need(id);
  if (id === 1003) throw new MockHttpError(504, 'TIMEOUT');
  const s = billingStats(row);
  return {
    company: { id, name: row.name },
    subscription: {
      edition_code: s.edition_code,
      edition_name: s.edition_name,
      status: s.sub_status.toUpperCase(),
      cycle: (s.cycle as Api.BillingAdmin.Cycle | null) ?? null,
      started_at: time(-300),
      expires_at: s.expires_at,
      grace_until: s.grace_ends_at ?? null,
    },
    wallet: { cash_cents: s.wallet_cash_cents ?? 0, gift_cents: s.wallet_gift_cents ?? 0, frozen_cents: 0 },
    meters: {},
    grants: [],
  } as Api.BillingAdmin.CompanyDetail;
}

export function mockBillingList(id: number, which: 'orders' | 'ledger'): Api.CustomerCenter.Paged<unknown> {
  need(id);
  if (which === 'orders') {
    return {
      items: [
        { id: 1, order_no: `BO${id}0001`, kind: '版本购买', amount_cents: 1_980_000, status: 'PAID', created_at: time(-300), paid_at: time(-300) },
        { id: 2, order_no: `BO${id}0002`, kind: '资源包', amount_cents: 99_900, status: 'PAID', created_at: time(-60), paid_at: time(-60) },
      ],
      total: 2,
    };
  }
  // 流水接口模拟「W3 还没补上」：404
  throw new MockHttpError(404, 'NOT_FOUND');
}

// ---------------- 只读定义（C0 §1.3 / §3.3–3.6 / §3.13） ----------------

function formDefinition(): unknown {
  return {
    version: 4,
    published_at: time(-5),
    fields: [
      { key: 'field_1', label: '设备名称', type: 'input_text', required: true },
      { key: 'field_2', label: '巡检结果', type: 'radio', required: true, options: [{ label: '正常', value: '正常' }, { label: '异常', value: '异常' }] },
      { key: 'field_3', label: '巡检日期', type: 'date_time', required: false },
      { key: 'field_4', label: '异常说明', type: 'textarea', required: false },
      { key: 'field_5', label: '负责人', type: 'member_picker', required: false },
      {
        key: 'field_6',
        label: '更换配件',
        type: 'subform',
        required: false,
        sub_fields: [
          { key: 'field_7', label: '配件名', type: 'input_text', required: true },
          { key: 'field_8', label: '数量', type: 'number', required: false },
        ],
      },
    ],
  };
}

function flowDefinition(): unknown {
  return {
    version: 3,
    nodes: [
      {
        id: 'appr_1',
        type: 'approval',
        name: '班组长审核',
        approver: { mode: 'deptLeader', members: [], roles: [], deptLeaderLevel: 1, strategy: 'any' },
        fields: [{ fieldId: 'field_2', label: '巡检结果', visibility: 'readonly' }],
      },
      {
        id: 'cond_1',
        type: 'condition',
        name: '条件分支',
        branches: [
          {
            id: 'br_1',
            name: '异常',
            priority: 1,
            isDefault: false,
            condition: { logic: 'all', rules: [{ fieldId: 'field_2', fieldLabel: '巡检结果', fieldType: 'radio', isSubfield: false, operator: 'eq', value: '异常' }] },
            children: [{ id: 'appr_2', type: 'approval', name: '设备主管审核', approver: { mode: 'role', members: [], roles: [{ id: 3, name: '设备主管' }], strategy: 'all' } }],
          },
          { id: 'br_2', name: '其他情况', priority: 2, isDefault: true, condition: { logic: 'all', rules: [] }, children: [] },
        ],
      },
    ],
    edges: [],
    settings: { revokeRule: 'before_approve' },
  };
}

function printDefinition(name: string): unknown {
  const cell = (value: string, style: Record<string, unknown> = {}) => ({ value, style, merge: null, binding: null });
  const bd = { borderTop: '1px solid #333', borderBottom: '1px solid #333', borderLeft: '1px solid #333', borderRight: '1px solid #333' };
  return {
    cells: [
      [cell(name, { fontSize: 18, fontWeight: 'bold', textAlign: 'center' }), cell(''), cell(''), cell('')],
      [cell('设备名称', bd), cell('{{设备名称}}', bd), cell('巡检日期', bd), cell('{{巡检日期}}', bd)],
      [cell('巡检结果', bd), cell('{{巡检结果}}', bd), cell('', bd), cell('', bd)],
      [cell('异常说明', bd), cell('{{异常说明}}', bd), cell('', bd), cell('', bd)],
      [cell('检查人签字：'), cell(''), cell('日期：'), cell('')],
    ],
    rowHeights: [40, 28, 28, 60, 32],
    colWidths: [110, 180, 110, 180],
    merges: [
      { r1: 0, c1: 0, r2: 0, c2: 3 },
      { r1: 2, c1: 1, r2: 2, c2: 3 },
      { r1: 3, c1: 1, r2: 3, c2: 3 },
    ],
    printOptions: {},
    paper: { type: 'A4', orientation: 'portrait' },
  };
}

export function mockDefinition(id: number, service: string, kind: string, defId: string): Api.CustomerCenter.Definition {
  need(id);
  if (defId === '404') throw new MockHttpError(404, 'NOT_FOUND');
  let name = '定义';
  let definition: unknown;
  if (service === 'forms' && kind === 'form_schema') {
    name = '设备巡检单';
    definition = formDefinition();
  } else if (service === 'workflow' && kind === 'flow') {
    name = '设备巡检单';
    definition = flowDefinition();
  } else if (service === 'print' && kind === 'print_template') {
    name = '巡检单打印';
    definition = printDefinition(name);
  } else if (service === 'datafactory' && kind === 'df_flow') {
    name = '每日库存汇总';
    definition = {
      nodes: [
        { id: 'n1', type: 'source', label: '商品档案', connection: { connection_id: 3, type: 'internal' } },
        { id: 'n2', type: 'aggregate', label: '按仓库汇总', group_by: ['仓库'] },
        { id: 'n3', type: 'output', label: '结果表 stock_daily' },
      ],
      edges: [
        { from: 'n1', to: 'n2' },
        { from: 'n2', to: 'n3' },
      ],
      schedule: { cron: '0 2 * * *', enabled: true },
    };
  } else if (service === 'page' && kind === 'page') {
    name = '库存大屏';
    definition = {
      version: 3,
      components_summary: [
        { type: 'chart', count: 4 },
        { type: 'table', count: 1 },
        { type: 'text', count: 6 },
      ],
      source_digest: '<template>\n  <div class="screen">\n    <StockChart :source="商品档案" />\n  </div>\n</template>',
    };
  } else if (service === 'company' && (kind === 'dashboard' || kind === 'aggregate')) {
    name = kind === 'dashboard' ? '设备看板' : '设备一览';
    definition = { layout: 'grid-2', widgets: [{ type: 'number', title: '设备总数', source: '设备台账' }, { type: 'bar', title: '巡检结果分布', source: '设备巡检单' }] };
  } else {
    throw new MockHttpError(404, 'DEFINITION_KIND_UNKNOWN');
  }
  return { service, company_id: id, kind, id: defId, name, updated_at: time(-5), definition };
}

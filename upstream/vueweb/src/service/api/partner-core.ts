import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 合作伙伴核心接口（J 包前端；后端 A 包 partner-service Core 模块、H 包 billing 钱包类型）。
 *
 * 路由前缀（契约 §3）：
 *   /api/v1/partner/{me, role-types, plans, memberships, wallets, todos, notifications, team, files, gifts}  伙伴端
 *   /api/v1/partner/admin/**                                                                             平台端（网关要求平台管理员）
 *   /api/v1/partner/admin/flow/**                                                                        B 包：门槛集、流程下拉
 *   /api/v1/billing/admin/wallet-types                                                                   H3：全局钱包类型
 *
 * 为什么用裸 axios：partner-service 统一返回 {code, message, data}，code = 'OK' 才成功；
 * service/request 的 request 实例按 '0000' 判成功，不能用。这里自己拆信封，code 不是 OK 就抛 PartnerApiError（带 code / data / status），
 * 页面用 components/partner/use-partner-error.ts 统一出弹窗或文案。HTTP 4xx/5xx 的回包同样带 {code, data}，
 * 保持 axios 原错误，usePartnerError 两种都认。
 *
 * 后端字段与 P1 文档的叫法不完全一致的地方（hold_flags / flags、items / data 分页……）都在本文件 normalize，页面只认 typings/partner-core.d.ts。
 */

const BASE = '/api/v1/partner';

export class PartnerApiError extends Error {
  code: string;

  data: unknown;

  status?: number;

  constructor(code: string, message: string, data?: unknown, status?: number) {
    super(message || code);
    this.name = 'PartnerApiError';
    this.code = code;
    this.data = data;
    this.status = status;
  }
}

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown, status?: number): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as Api.PartnerCore.Envelope<T>;
    if (env.code !== 'OK' && env.code !== 'ok' && env.code !== '0000') {
      throw new PartnerApiError(String(env.code), env.message || '', env.data, status);
    }
    return env.data;
  }
  return body as T;
}

function url(path: string, base = BASE) {
  return `${getServiceBaseURL()}${base}${path}`;
}

async function get<T>(path: string, params?: object, base = BASE): Promise<T> {
  const res = await axios.get(url(path, base), { headers: headers(), params });
  return unwrap<T>(res.data, res.status);
}

async function send<T>(method: 'post' | 'put' | 'delete', path: string, body?: unknown, base = BASE): Promise<T> {
  const res =
    method === 'delete'
      ? await axios.delete(url(path, base), { headers: headers(), data: body })
      : await axios[method](url(path, base), body ?? {}, { headers: headers() });
  return unwrap<T>(res.data, res.status);
}

function arr<T>(v: unknown): T[] {
  return Array.isArray(v) ? (v as T[]) : [];
}

/** 列表接口可能回 {items,total}、{data,total}、Laravel 分页或直接数组 */
export function toPaged<T>(data: unknown): Api.PartnerCore.Paged<T> {
  if (Array.isArray(data)) return { items: data as T[], total: data.length };
  const obj = (data ?? {}) as Record<string, unknown>;
  const items = arr<T>(obj.items ?? obj.data ?? obj.list);
  const total = Number(obj.total ?? (obj.meta as Record<string, unknown> | undefined)?.total ?? items.length);
  return { items, total: Number.isFinite(total) ? total : items.length };
}

function toList<T>(data: unknown): T[] {
  return toPaged<T>(data).items;
}

// ---------------- normalize ----------------

export function normalizeMembership(raw: Record<string, any>): Api.PartnerCore.Membership {
  const role = (raw.role_type ?? {}) as Record<string, any>;
  const plan = (raw.plan ?? {}) as Record<string, any>;
  // A 的 capabilities 是角色类型配置的能力，effective_capabilities 是扣掉状态与限制标记后真正可用的；页面按可用的展示与筛选
  let caps: unknown = raw.effective_capabilities ?? raw.capabilities ?? [];
  // 内部快照的形状是 {code: params}；伙伴端只需要编码列表
  if (caps && !Array.isArray(caps) && typeof caps === 'object') caps = Object.keys(caps as object);
  let ents: unknown = raw.entitlements;
  if (ents && !Array.isArray(ents) && typeof ents === 'object') {
    ents = Object.entries(ents as Record<string, any>).map(([key, v]) =>
      // A 的快照形状 {key: {name, type, value, used}}：value 即有效上限
      v && typeof v === 'object' ? { key, ...v, limit: v.limit ?? v.value } : { key, limit: v },
    );
  }
  return {
    ...raw,
    id: Number(raw.id),
    role_type_code: String(raw.role_type_code ?? role.code ?? ''),
    role_type_name: String(raw.role_type_name ?? role.name ?? raw.role_type_code ?? role.code ?? ''),
    plan_code: (raw.plan_code ?? plan.code ?? null) as string | null,
    plan_name: (raw.plan_name ?? plan.name ?? null) as string | null,
    tier_rank: (raw.tier_rank ?? plan.tier_rank ?? null) as number | null,
    status: String(raw.status ?? '') as Api.PartnerCore.MembershipStatus,
    flags: arr<Api.PartnerCore.HoldFlag>(raw.flags ?? raw.hold_flags),
    capabilities: arr<string>(caps),
    entitlements: Array.isArray(ents) ? (ents as Api.PartnerCore.EntitlementUsage[]) : undefined,
    auto_renew: raw.auto_renew === undefined ? undefined : Boolean(raw.auto_renew),
  } as Api.PartnerCore.Membership;
}

/** A 的权益快照 {key:{name,type,value,used}}（按主体合并）→ 列表 */
function usageList(v: unknown): Api.PartnerCore.EntitlementUsage[] | undefined {
  if (Array.isArray(v)) return v as Api.PartnerCore.EntitlementUsage[];
  if (!v || typeof v !== 'object') return undefined;
  return Object.entries(v as Record<string, any>).map(([key, e]) =>
    e && typeof e === 'object'
      ? { key, name: e.name, type: e.type, limit: e.limit ?? e.value ?? null, used: e.used ?? null }
      : { key, limit: e as number },
  );
}

function normalizeMe(raw: Record<string, any> | null): Api.PartnerCore.Me {
  const r = raw ?? {};
  const entitlements = usageList(r.entitlements);
  return {
    subject: (r.subject ?? null) as Api.PartnerCore.Subject | null,
    // 计数按主体（A.md 不一致 2），每个身份的「权益用量」都展示主体级合并结果
    memberships: arr<Record<string, any>>(r.memberships).map((m) =>
      normalizeMembership(m.entitlements || !entitlements ? m : { ...m, entitlements }),
    ),
    person_subject: (r.person_subject ?? null) as Api.PartnerCore.Subject | null,
    person_memberships: arr<Record<string, any>>(r.person_memberships).map((m) => normalizeMembership(m)),
    staff_roles: arr<Api.PartnerCore.StaffRole>(r.staff_roles),
    // A 叫 can_join（超管、非平台 / 桥接企业、未拉黑）
    can_apply: r.can_apply !== undefined ? Boolean(r.can_apply) : r.can_join !== undefined ? Boolean(r.can_join) : undefined,
    is_platform: Boolean(r.is_platform),
    todo_count: typeof r.todo_count === 'number' ? r.todo_count : undefined,
    last_rejection: (r.last_rejection ?? null) as Api.PartnerCore.Rejection | null,
  };
}

/** 是不是「当前企业还不是伙伴」（契约 §2 PARTNER_NOT_FOUND） */
export function isPartnerNotFound(error: unknown): boolean {
  if (error instanceof PartnerApiError) return error.code === 'PARTNER_NOT_FOUND';
  if (axios.isAxiosError(error)) {
    const code = (error.response?.data as { code?: string } | undefined)?.code;
    return code === 'PARTNER_NOT_FOUND';
  }
  return false;
}

// ---------------- 伙伴端 ----------------

/** 当前企业的伙伴主体与身份；不是伙伴时 A 返回 200 + subject:null（旧约定的 404 PARTNER_NOT_FOUND 也兼容） */
export async function fetchPartnerMe(): Promise<Api.PartnerCore.Me> {
  try {
    return normalizeMe(await get<Record<string, any>>('/me'));
  } catch (e) {
    if (isPartnerNotFound(e)) return { subject: null, memberships: [], staff_roles: [] };
    throw e;
  }
}

/** A 返回 {membership, entitlements(主体快照), open_change(未完成变更单), timeline…} */
export async function fetchMembership(id: number): Promise<Api.PartnerCore.Membership> {
  const raw = await get<Record<string, any>>(`/memberships/${id}`);
  const base = (raw.membership ?? raw) as Record<string, any>;
  const oc = raw.open_change as Record<string, any> | null | undefined;
  return normalizeMembership({
    ...base,
    entitlements: usageList(raw.entitlements) ?? base.entitlements,
    pending_change: oc
      ? {
          id: Number(oc.id),
          type: String(oc.type ?? ''),
          to_plan_code: oc.to_plan_code ?? oc.to_plan ?? null,
          to_plan_name: oc.to_plan_name ?? null,
          status: String(oc.status ?? ''),
          effective_at: oc.effective_at ?? null,
        }
      : (base.pending_change ?? null),
  });
}

export async function fetchMembershipEvents(id: number): Promise<Api.PartnerCore.AuditEvent[]> {
  return toList(await get(`/memberships/${id}/events`));
}

export function setMembershipAutoRenew(id: number, autoRenew: boolean) {
  return send<unknown>('put', `/memberships/${id}/auto-renew`, { auto_renew: autoRenew });
}

/** 撤销已排期的降级 / 未完成的变更单 */
export function cancelMembershipChange(id: number) {
  return send<unknown>('post', `/memberships/${id}/cancel-change`);
}

export async function fetchPartnerRoleTypes(): Promise<Api.PartnerCore.RoleType[]> {
  return toList(await get('/role-types'));
}

export async function fetchPartnerPlans(params?: { role_type?: string }): Promise<Api.PartnerCore.Plan[]> {
  return toList(await get('/plans', params));
}

export async function fetchPartnerWallets(): Promise<Api.PartnerCore.Wallet[]> {
  return toList(await get('/wallets'));
}

/** 流水直接读 billing 企业端 GET /api/v1/billing/typed-wallets/{code}/transactions（A 不代理，H 已提供） */
export async function fetchPartnerWalletTxns(code: string, params: { page?: number; per_page?: number }) {
  const r = toPaged<Record<string, any>>(
    await get(`/typed-wallets/${encodeURIComponent(code)}/transactions`, { page: params.page, page_size: params.per_page }, '/api/v1/billing'),
  );
  return {
    total: r.total,
    items: r.items.map(
      (t): Api.PartnerCore.WalletTxn => ({
        id: t.id ?? t.txn_no,
        created_at: String(t.created_at ?? ''),
        type: String(t.biz_type ?? t.type ?? ''),
        type_name: [t.title, t.bucket && t.bucket !== 'AVAILABLE' ? `（${BUCKET_NAMES[t.bucket] ?? t.bucket}）` : '']
          .filter(Boolean)
          .join(''),
        amount_cents: Number(t.change_cents ?? t.amount_cents ?? 0),
        balance_cents: t.balance_cents ?? null,
        remark: t.memo ?? null,
        ref_no: t.biz_no ?? t.txn_no ?? null,
      }),
    ),
  };
}

const BUCKET_NAMES: Record<string, string> = { AVAILABLE: '可用', GIFT: '赠送', FROZEN: '冻结' };

/** 违约账单的统一归一：A 的 /wallets/penalties 与平台伙伴详情 penalties 同形（K 包与 E 对齐） */
export function normalizePenalty(p: Record<string, any>): Api.PartnerCore.Penalty {
  return {
    ...p,
    // E 的账单号（PB 开头）是申诉 / 撤销用的号；billing 的 PENALTY 单号（order_no）只是扣款凭据
    bill_no: p.bill_no ? String(p.bill_no) : null,
    penalty_no: String(p.bill_no ?? p.penalty_no ?? p.order_no ?? p.no ?? ''),
    order_no: p.order_no ?? null,
    amount_cents: Number(p.amount_cents ?? 0),
    frozen_cents: p.frozen_cents ?? undefined,
    unpaid_cents: p.unpaid_cents ?? p.arrears_cents ?? p.outstanding_cents ?? undefined,
    reason: String(p.reason ?? p.title ?? p.memo ?? ''),
    status: String(p.status ?? ''),
    appeal_until: p.appeal_until ?? p.appeal_ends_at ?? null,
  };
}

/** 冻结中 / 待缴的违约账单（以 E 的 ps_penalty_bills 为主，billing 应收按单号合并；A 的钱包视图读出） */
export async function fetchPartnerPenalties(): Promise<Api.PartnerCore.Penalty[]> {
  return toList<Record<string, any>>(await get('/wallets/penalties')).map(normalizePenalty);
}

/**
 * 预存款充值 / 保证金补缴：partner-service 调 billing H1 建 WALLET_TOPUP 订单，返回订单号，
 * 前端用已上线的收银台 components/billing/billing-checkout.vue（orderNo 模式）付款。
 */
export function createWalletTopup(code: string, amountCents: number, purpose: 'RECHARGE' | 'SHORTFALL' = 'RECHARGE') {
  return send<{ order_no: string }>('post', `/wallets/${encodeURIComponent(code)}/topup`, {
    amount_cents: amountCents,
    purpose,
  });
}

export async function fetchPartnerTodos(params?: { status?: string }): Promise<Api.PartnerCore.Todo[]> {
  return toList(await get('/todos', params));
}

export async function fetchPartnerNotifications(params?: { page?: number; per_page?: number }) {
  return toPaged<Api.PartnerCore.Notification>(await get('/notifications', params));
}

export function markPartnerNotificationRead(id: number) {
  return send<unknown>('post', `/notifications/${id}/read`);
}

export async function fetchPartnerGifts(): Promise<Api.PartnerCore.Gift[]> {
  return toList<Record<string, any>>(await get('/gifts')).map(normalizeGift);
}

function normalizeGift(g: Record<string, any>): Api.PartnerCore.Gift {
  const item = (typeof g.item === 'string' ? safeJson(g.item) : g.item) as Record<string, any> | null;
  return {
    ...g,
    id: Number(g.id),
    bundle_item_code: String(g.bundle_item_code ?? g.item_code ?? ''),
    name: g.name ?? item?.name ?? null,
    item_type: String(g.item_type ?? item?.item_type ?? ''),
    amount: g.amount ?? item?.amount ?? null,
    status: String(g.status ?? ''),
  } as Api.PartnerCore.Gift;
}

function safeJson(v: string): unknown {
  try {
    return JSON.parse(v);
  } catch {
    return null;
  }
}

/** A 返回 {members:[{user_id, display_name, roles, locked}], items:原始行}；姓名只有添加时前端带过去的 display_name */
export async function fetchPartnerTeam(): Promise<Api.PartnerCore.TeamMember[]> {
  const raw = await get<Record<string, any>>('/team');
  const list = Array.isArray(raw) ? raw : arr<Record<string, any>>(raw?.members ?? raw?.items);
  return list.map((m) => ({
    ...m,
    user_id: Number(m.user_id),
    name: String(m.name ?? m.display_name ?? ''),
    roles: arr<Api.PartnerCore.StaffRole>(m.roles ?? (m.role ? [m.role] : [])),
    locked: Boolean(m.locked),
  })) as Api.PartnerCore.TeamMember[];
}

export function addPartnerTeamMember(userId: number, roles: Api.PartnerCore.StaffRole[], displayName?: string) {
  return send<unknown>('post', '/team', { user_id: userId, roles, display_name: displayName || undefined });
}

export function updatePartnerTeamMember(userId: number, roles: Api.PartnerCore.StaffRole[], displayName?: string) {
  return send<unknown>('put', `/team/${userId}`, { roles, display_name: displayName || undefined });
}

export function removePartnerTeamMember(userId: number) {
  return send<unknown>('delete', `/team/${userId}`);
}

/** E 包评分摘要（可选：未就绪时页面不显示评分卡） */
export async function fetchPartnerScoreSummary(): Promise<{ score: number | null; tier?: string | null; tags?: string[] } | null> {
  try {
    return await get('/score/summary');
  } catch {
    return null;
  }
}

// ---------------- 平台端：角色类型、能力、权益字典 ----------------

/** A 的能力分组是英文码，页面分组用中文（CAPABILITY_GROUPS） */
const CAP_GROUP_NAMES: Record<string, string> = {
  BASE: '基础',
  EXPOSURE: '曝光',
  MATCH: '撮合',
  DELEGATION: '委托',
  BUILD: '搭建',
  MARKET: '市场',
  SERVICE: '服务',
  CHANNEL: '渠道',
  SETTLEMENT: '结算',
};

function strList(v: unknown): string[] {
  return arr<unknown>(v).filter((x): x is string => typeof x === 'string');
}

/**
 * 能力行。A 现在下发 system_requires（全部都要）/ requires_any（至少其一）两个数组；
 * 兼容旧形状：system_requires 是 JSON 字符串或 {any_of, all_of, certified_company, wallet} 对象（R3 P1-2）。
 */
export function normalizeCapability(c: Record<string, any>): Api.PartnerCore.Capability {
  let req: unknown = c.system_requires;
  if (typeof req === 'string') req = safeJson(req);
  const obj = req && typeof req === 'object' && !Array.isArray(req) ? (req as Record<string, unknown>) : null;
  const systemRequires = obj ? strList(obj.all_of) : strList(req);
  const requiresAny = strList(c.requires_any).length ? strList(c.requires_any) : obj ? strList(obj.any_of) : [];
  return {
    ...c,
    code: String(c.code),
    name: String(c.name ?? c.code),
    group: CAP_GROUP_NAMES[String(c.group)] ?? String(c.group ?? ''),
    risk_level: c.risk_level === 'MID' ? 'MEDIUM' : c.risk_level,
    system_requires: systemRequires,
    requires_any: requiresAny,
    requires_certified_company: Boolean(c.requires_certified_company ?? obj?.certified_company ?? false),
    requires_wallet: (c.requires_wallet ?? obj?.wallet ?? null) as string | null,
    enabled: c.enabled === undefined ? true : Boolean(Number(c.enabled)),
  } as Api.PartnerCore.Capability;
}

export async function fetchAdminCapabilities(): Promise<Api.PartnerCore.Capability[]> {
  return toList<Record<string, any>>(await get('/admin/capabilities')).map(normalizeCapability);
}

/** 权益键：enum_options / required_caps 兼容 JSON 字符串（R3 P1-3） */
export function normalizeEntitlementKey(k: Record<string, any>): Api.PartnerCore.EntitlementKey {
  const opts = typeof k.enum_options === 'string' ? safeJson(k.enum_options) : k.enum_options;
  const caps = typeof k.required_caps === 'string' ? safeJson(k.required_caps) : k.required_caps;
  return {
    ...k,
    key: String(k.key),
    enum_options: Array.isArray(opts) ? opts : null,
    required_caps: Array.isArray(caps) ? caps : null,
  } as Api.PartnerCore.EntitlementKey;
}

export async function fetchAdminEntitlementKeys(): Promise<Api.PartnerCore.EntitlementKey[]> {
  return toList<Record<string, any>>(await get('/admin/entitlement-keys')).map(normalizeEntitlementKey);
}

/** 0/1、"0"/"1"、true/false 统一成布尔 */
function bool(v: unknown, dft = false): boolean {
  if (v === null || v === undefined || v === '') return dft;
  return v === true || v === 1 || v === '1' || v === 'true';
}

function jsonOr<T>(v: unknown, dft: T): T {
  if (typeof v === 'string') return (safeJson(v) as T) ?? dft;
  return (v as T) ?? dft;
}

/**
 * 资质要求：A 存的是 map {主体类型: [材料编码]}（种子形状），也可能是 {主体类型: {documents, remark}}；
 * 页面用数组 [{subject_type, documents, remark}]。读时转数组，存时转回 map，不改存储形状（R3 P2）。
 */
function qualificationsFrom(v: unknown): Api.PartnerCore.Qualification[] {
  if (Array.isArray(v)) return v as Api.PartnerCore.Qualification[];
  if (!v || typeof v !== 'object') return [];
  return Object.entries(v as Record<string, unknown>).map(([st, val]) => {
    if (Array.isArray(val)) return { subject_type: st, documents: strList(val), remark: '' };
    const o = (val ?? {}) as Record<string, unknown>;
    return { subject_type: st, documents: strList(o.documents), remark: (o.remark as string) ?? '' };
  }) as Api.PartnerCore.Qualification[];
}

function qualificationsTo(list: unknown): Record<string, unknown> | unknown {
  if (!Array.isArray(list)) return list;
  const out: Record<string, unknown> = {};
  for (const q of list as Api.PartnerCore.Qualification[]) {
    if (!q?.subject_type) continue;
    const docs = strList(q.documents);
    out[q.subject_type] = q.remark ? { documents: docs, remark: q.remark } : docs;
  }
  return out;
}

/**
 * A 的角色类型形状：原始行（subject_types / qualifications 是 JSON 字符串）+ subject_types_list、qualifications_map、
 * capabilities[{code, params}]、relations[{other_role_type_id, relation}]。关系按 id 存，页面按编码选，用列表互查。
 */
function normalizeRoleType(r: Record<string, any>, all: Record<string, any>[] = []): Api.PartnerCore.RoleType {
  const codeOf = (id: unknown) => all.find((x) => Number(x.id) === Number(id))?.code;
  return {
    ...r,
    id: Number(r.id),
    sort: r.sort === null || r.sort === undefined ? undefined : Number(r.sort),
    self_apply: bool(r.self_apply, true),
    version: r.version === null || r.version === undefined ? undefined : Number(r.version),
    subject_types: arr(r.subject_types_list ?? jsonOr(r.subject_types, [])),
    qualifications: qualificationsFrom(r.qualifications_map ?? jsonOr(r.qualifications, [])),
    capabilities: arr<Record<string, any>>(r.capabilities).map((c) => ({ code: String(c.code), params: c.params ?? null })),
    relations: arr<Record<string, any>>(r.relations)
      .map((x) => ({
        other_role_type_code: String(x.other_role_type_code ?? codeOf(x.other_role_type_id) ?? ''),
        relation: x.relation,
      }))
      .filter((x) => x.other_role_type_code),
    // 草稿版本号大于已发布版本号 = 有未发布的改动
    has_draft_changes:
      r.has_draft_changes ?? (r.published_version !== undefined && Number(r.version) > Number(r.published_version ?? 0)),
    membership_count: r.membership_count ?? r.live_memberships,
  } as Api.PartnerCore.RoleType;
}

export async function fetchAdminRoleTypes(): Promise<Api.PartnerCore.RoleType[]> {
  const rows = toList<Record<string, any>>(await get('/admin/role-types'));
  return rows.map((r) => normalizeRoleType(r, rows));
}

export async function fetchAdminRoleType(id: number): Promise<Api.PartnerCore.RoleType> {
  const [row, all] = await Promise.all([
    get<Record<string, any>>(`/admin/role-types/${id}`),
    get<unknown>('/admin/role-types').then((d) => toList<Record<string, any>>(d)),
  ]);
  return normalizeRoleType(row, all);
}

/**
 * 保存角色类型：A 的 PUT 禁止带 code，关系走单独的 PUT /relations（按 id）。
 * 新建时先 POST 拿到 id，再写关系；关系写失败时整体报错，草稿已保存可重试。
 */
export async function saveAdminRoleType(input: Api.PartnerCore.RoleTypeInput): Promise<Api.PartnerCore.RoleType> {
  const { id, relations, code, ...rest } = input as Api.PartnerCore.RoleTypeInput & Record<string, any>;
  const body: Record<string, unknown> = { ...rest };
  // A 只认这些字段；多带的展示字段（published_capabilities 等）不发
  [
    'subject_types_list',
    'qualifications_map',
    'published_capabilities',
    'published_version',
    'live_memberships',
    'created_at',
  ].forEach((k) => delete body[k]);
  if ('qualifications' in body) body.qualifications = qualificationsTo(body.qualifications);
  const saved = id
    ? await send<Record<string, any>>('put', `/admin/role-types/${id}`, body)
    : await send<Record<string, any>>('post', '/admin/role-types', { ...body, code });
  const rid = Number(saved?.id ?? id);
  const all = toList<Record<string, any>>(await get('/admin/role-types'));
  const items = (relations ?? [])
    .map((x) => ({ other_role_type_id: all.find((r) => r.code === x.other_role_type_code)?.id, relation: x.relation }))
    .filter((x) => x.other_role_type_id);
  await send('put', `/admin/role-types/${rid}/relations`, { items });
  const fresh = await get<Record<string, any>>(`/admin/role-types/${rid}`);
  return normalizeRoleType(fresh, all);
}

/** 发布前预览影响：A 返回 {added, removed, affected_memberships, version, published_version} */
export async function fetchRoleTypePublishImpact(id: number): Promise<Api.PartnerCore.PublishImpact> {
  const r = await get<Record<string, any>>(`/admin/role-types/${id}/publish-impact`);
  return {
    ...r,
    added_capabilities: arr(r.added_capabilities ?? r.added),
    removed_capabilities: arr(r.removed_capabilities ?? r.removed),
    affected_memberships: Number(r.affected_memberships ?? 0),
  };
}

export function publishAdminRoleType(id: number, body: { removal_mode?: string; reason?: string }) {
  return send<Api.PartnerCore.RoleType>('post', `/admin/role-types/${id}/publish`, body);
}

export function offlineAdminRoleType(id: number, reason: string) {
  return send<Api.PartnerCore.RoleType>('post', `/admin/role-types/${id}/offline`, { reason });
}

// ---------------- 平台端：伙伴套餐 ----------------

/** 套餐上 A 支持绑定的流程用途：界面键 ↔ A 的 flows 键（其余用途的绑定走 B 的 /admin/flow/bindings） */
const PLAN_FLOW_KEYS: [Api.PartnerCore.FlowPurpose, string][] = [
  ['onboard', 'onboarding'],
  ['renew', 'renew'],
  ['upgrade', 'upgrade'],
  ['exit', 'exit'],
];

function normalizePlan(p: Record<string, any>): Api.PartnerCore.Plan {
  const rawFlows = (p.flows ?? {}) as Record<string, string | null>;
  const flows: Partial<Record<Api.PartnerCore.FlowPurpose, string | null>> = {};
  PLAN_FLOW_KEYS.forEach(([ui, api]) => {
    flows[ui] = rawFlows[api] ?? p[`${api}_flow_code`] ?? null;
  });
  return {
    ...p,
    id: Number(p.id),
    role_type_id: Number(p.role_type_id),
    tier_rank: Number(p.tier_rank ?? 1),
    visible: bool(p.visible, true),
    applicable: bool(p.applicable, true),
    auto_renew_default: bool(p.auto_renew_default, true),
    grace_days: Number(p.grace_days ?? 0),
    suspend_days: Number(p.suspend_days ?? 0),
    deactivated_hold_days: Number(p.deactivated_hold_days ?? 0),
    deposit_required_cents: Number(p.deposit_required_cents ?? 0),
    prepay_required_cents: Number(p.prepay_required_cents ?? 0),
    prices: arr<Record<string, any>>(p.prices).map((x) => ({
      months: Number(x.months),
      price_cents: Number(x.price_cents ?? 0),
      first_price_cents: x.first_price_cents === null || x.first_price_cents === undefined ? null : Number(x.first_price_cents),
    })),
    // A：value 是整数（-1 = 不限），枚举 / 字符串放 value_str
    entitlements: arr<Record<string, any>>(p.entitlements).map((e) => ({
      key: String(e.key),
      source: e.source ?? (String(e.key).startsWith('p_') ? 'PARTNER' : 'BILLING'),
      value: e.value_str !== null && e.value_str !== undefined && e.value_str !== '' ? e.value_str : e.value ?? null,
      combine_mode: e.combine_mode ?? null,
    })),
    gift_bundle_id: p.gift_bundle_id === null || p.gift_bundle_id === undefined ? null : Number(p.gift_bundle_id),
    gift_items: arr<Record<string, any>>(p.gift_items).map(normalizeBundleItem),
    threshold_set_code: p.threshold_set_code ?? p.threshold_code ?? null,
    flows,
    membership_count: p.membership_count ?? p.live_memberships,
  } as Api.PartnerCore.Plan;
}

function normalizeBundleItem(g: Record<string, any>): Api.PartnerCore.GiftItem {
  return {
    item_code: String(g.item_code ?? ''),
    item_type: g.item_type,
    meter_key: g.meter_key ?? null,
    edition_code: g.edition_code ?? null,
    wallet_code: g.wallet_code ?? null,
    amount: Number(g.amount ?? 0),
    validity_days: g.validity_days === null || g.validity_days === undefined ? null : Number(g.validity_days),
    release_timing: g.release_timing ?? 'ON_ACTIVATE',
    release_after_days: g.release_after_days === null || g.release_after_days === undefined ? null : Number(g.release_after_days),
    clawback: g.clawback ?? 'UNUSED',
  };
}

/** 页面形状 → A 的请求体：flows 键改回 onboarding/…，权益值拆 value / value_str，修改时不带 code / role_type_id */
function toPlanPayload(input: Api.PartnerCore.PlanInput): Record<string, unknown> {
  const { id, gift_items: _g, flows, entitlements, code, role_type_id, role_type_code: _rc, status: _s, ...rest } =
    input as Api.PartnerCore.PlanInput & Record<string, any>;
  const body: Record<string, unknown> = { ...rest };
  if (!id) Object.assign(body, { code, role_type_id });
  // A 的 deposit_wallet_code 不收 null
  if (!body.deposit_wallet_code) delete body.deposit_wallet_code;
  const apiFlows: Record<string, string | null> = {};
  PLAN_FLOW_KEYS.forEach(([ui, api]) => {
    apiFlows[api] = flows?.[ui] || null;
  });
  body.flows = apiFlows;
  body.entitlements = (entitlements ?? []).map((e) => {
    const v = e.value;
    const base = { key: e.key, source: e.source, combine_mode: e.source === 'BILLING' ? e.combine_mode ?? 'ADD' : null };
    if (typeof v === 'boolean') return { ...base, value: v ? 1 : 0, value_str: null };
    if (typeof v === 'number' && Number.isFinite(v)) return { ...base, value: Math.trunc(v), value_str: null };
    if (v === null || v === undefined || v === '') return { ...base, value: 0, value_str: null };
    return { ...base, value: 0, value_str: String(v) };
  });
  return body;
}

export async function fetchAdminPlans(params?: { role_type_id?: number }): Promise<Api.PartnerCore.Plan[]> {
  return toList<Record<string, any>>(await get('/admin/plans', params)).map(normalizePlan);
}

export async function saveAdminPlan(input: Api.PartnerCore.PlanInput): Promise<Api.PartnerCore.Plan> {
  const body = toPlanPayload(input);
  const saved = input.id
    ? await send<Record<string, any>>('put', `/admin/plans/${input.id}`, body)
    : await send<Record<string, any>>('post', '/admin/plans', body);
  const pid = Number(saved?.id ?? input.id);
  return normalizePlan(saved?.code ? saved : await get<Record<string, any>>(`/admin/plans/${pid}`));
}

export function publishAdminPlan(id: number) {
  return send<unknown>('post', `/admin/plans/${id}/publish`, {});
}

/** 礼包（A：pt_gift_bundles，套餐用 gift_bundle_id 引用；同一礼包可被多个套餐共用） */
export async function fetchGiftBundles(): Promise<Api.PartnerCore.GiftBundle[]> {
  return toList<Record<string, any>>(await get('/admin/gift-bundles')).map((b) => ({
    id: Number(b.id),
    code: String(b.code ?? ''),
    name: String(b.name ?? b.code ?? ''),
    items: arr<Record<string, any>>(b.items).map(normalizeBundleItem),
  }));
}

/** 新建 POST（code 必填）；修改 PUT /{id}（整体替换礼包项）。返回礼包 id */
export async function saveGiftBundle(b: { id?: number | null; code?: string; name: string; items: Api.PartnerCore.GiftItem[] }) {
  const items = b.items.map((g) => ({
    item_code: g.item_code.trim(),
    item_type: g.item_type,
    meter_key: g.item_type === 'METER_PACK' ? g.meter_key : null,
    edition_code: g.item_type === 'EDITION_MONTHS' ? g.edition_code : null,
    wallet_code: g.item_type === 'TYPED_WALLET_GIFT' ? g.wallet_code : null,
    amount: Math.round(g.amount),
    validity_days: g.validity_days || null,
    release_timing: g.release_timing,
    release_after_days: g.release_timing === 'AFTER_DAYS' ? g.release_after_days || null : null,
    clawback: g.clawback ?? 'UNUSED',
  }));
  const r = b.id
    ? await send<{ id: number }>('put', `/admin/gift-bundles/${b.id}`, { name: b.name, items })
    : await send<{ id: number }>('post', '/admin/gift-bundles', { code: b.code, name: b.name, items });
  return Number(r?.id ?? b.id);
}

export function offlineAdminPlan(id: number, body: { successor_plan_code?: string | null; reason: string }) {
  return send<Api.PartnerCore.Plan>('post', `/admin/plans/${id}/offline`, body);
}

/**
 * B 包下拉数据：门槛集与流程定义。B 未就绪（404 / 503）时返回 null，页面允许手填 code。
 * 路径按契约 §3「/api/v1/partner/admin/flow/**」+ P2 §8 的资源名；两种常见叫法都试一次。
 */
async function tryList(paths: string[], params?: object): Promise<Api.PartnerCore.FlowOption[] | null> {
  for (const p of paths) {
    try {
      const rows = toList<Record<string, any>>(await get(p, params));
      return rows.map((r) => ({
        code: String(r.code ?? r.flow_code ?? r.set_code ?? r.id ?? ''),
        name: String(r.name ?? r.title ?? r.code ?? r.flow_code ?? ''),
        purpose: (r.purpose ?? null) as string | null,
      }));
    } catch {
      // 换下一个路径
    }
  }
  return null;
}

export function fetchFlowOptions() {
  return tryList(['/admin/flow/flows']);
}

export function fetchThresholdSetOptions() {
  return tryList(['/admin/flow/condition-sets', '/admin/flow/threshold-sets']);
}

// ---------------- 平台端：伙伴列表与详情 ----------------

/** 列表筛选：页面字段名 → A 的查询参数名 */
export async function fetchAdminSubjects(query: Api.PartnerCore.SubjectQuery) {
  const { role_type, plan, expire_from, expire_to, ...rest } = query;
  const params = {
    ...rest,
    role_type_code: role_type || undefined,
    plan_code: plan || undefined,
    expires_from: expire_from || undefined,
    expires_to: expire_to || undefined,
  };
  const r = toPaged<Record<string, any>>(await get('/admin/subjects', params));
  return {
    total: r.total,
    items: r.items.map(
      (s) =>
        ({
          ...s,
          id: Number(s.id),
          name: String(s.name ?? s.display_name ?? ''),
          memberships: arr<Record<string, any>>(s.memberships).map(normalizeMembership),
        }) as unknown as Api.PartnerCore.SubjectRow,
    ),
  };
}

/** A 的复核单：requested_by → initiator_id；payload 可能是 JSON 字符串（详情接口给的是原始行） */
function normalizeReview(r: Record<string, any>): Api.PartnerCore.PendingReview {
  const payload = jsonOr<Record<string, unknown> | null>(r.payload, null);
  const mid = r.membership_id ?? payload?.membership_id ?? (r.target_type === 'membership' ? r.target_id : null);
  return {
    ...r,
    id: Number(r.id),
    action: String(r.action ?? ''),
    payload,
    membership_id: mid === null || mid === undefined ? null : Number(mid),
    initiator_id: r.initiator_id ?? r.requested_by ?? null,
    status: String(r.status ?? ''),
  } as Api.PartnerCore.PendingReview;
}

/** billing 原样的类型化钱包 → 页面钱包卡片形状（只读展示） */
function normalizeRawWallet(w: Record<string, any>): Api.PartnerCore.Wallet {
  return {
    ...w,
    code: String(w.code ?? w.wallet_code ?? ''),
    name: String(w.name ?? w.wallet_name ?? w.wallet_code ?? ''),
    available_cents: Number(w.available_cents ?? 0),
    gift_cents: Number(w.gift_cents ?? 0),
    frozen_cents: Number(w.frozen_cents ?? 0),
  } as Api.PartnerCore.Wallet;
}

export async function fetchAdminSubject(id: number): Promise<Api.PartnerCore.SubjectDetail> {
  const raw = await get<Record<string, any>>(`/admin/subjects/${id}`);
  const subject = (raw.subject ?? raw) as Record<string, any>;
  // 身份时间线（pt_membership_events）在前，平台审计在后，按时间倒序合并
  const events: Record<string, any>[] = [
    ...arr<Record<string, any>>(raw.timeline ?? raw.events),
    ...arr<Record<string, any>>(raw.audit).map((a): Record<string, any> => ({
      ...a,
      membership_id: a.target_type === 'membership' ? Number(a.target_id) : null,
      operator_type: a.operator_type ?? 'PLATFORM',
      operator_id: a.operator_id ?? a.user_id ?? null,
    })),
  ].sort((a: Record<string, any>, b: Record<string, any>) => String(b.created_at ?? '').localeCompare(String(a.created_at ?? '')));
  return {
    subject: { ...subject, name: subject.name ?? subject.display_name } as Api.PartnerCore.Subject,
    memberships: arr<Record<string, any>>(raw.memberships).map(normalizeMembership),
    // billing 不可用时 A 给 null
    wallets: arr<Record<string, any>>(raw.wallets).map(normalizeRawWallet),
    gifts: arr<Record<string, any>>(raw.gifts).map(normalizeGift),
    events: events as Api.PartnerCore.AuditEvent[],
    reviews: arr<Record<string, any>>(raw.admin_requests ?? raw.reviews).map(normalizeReview),
    penalties: arr<Record<string, any>>(raw.penalties).map(normalizePenalty),
  };
}

/** 身份操作：全部要求填原因；资金相关 / 强制退出 / 清退走双人（返回待复核单） */
export function adminMembershipOp(id: number, op: Api.PartnerCore.MembershipOp, body: Record<string, unknown>) {
  return send<{ review?: Api.PartnerCore.PendingReview } | Record<string, unknown>>(
    'post',
    `/admin/memberships/${id}/${op}`,
    body,
  );
}

/** 手动打 / 撤限制标记 */
export function adminSetFlag(id: number, body: { flag: Api.PartnerCore.HoldFlag; on: boolean; reason: string }) {
  return send<unknown>('post', `/admin/memberships/${id}/flags`, body);
}

/** 复核：A 的意见字段叫 note；发起人不能复核自己的单（A 返回 403） */
export function approveAdminReview(id: number, comment?: string) {
  return send<unknown>('post', `/admin/reviews/${id}/approve`, { note: comment });
}

export function rejectAdminReview(id: number, reason: string) {
  return send<unknown>('post', `/admin/reviews/${id}/reject`, { note: reason });
}

/** 默认只列 PENDING；status=ALL 看全部（A 不支持按主体筛，subject_id 在前端过滤） */
export async function fetchAdminReviews(params?: { status?: string; subject_id?: number }) {
  return toList<Record<string, any>>(await get('/admin/reviews', { status: params?.status })).map(normalizeReview);
}

/** Y：资金审核岗在岗情况（A 的 DualReview::postStatus） */
export interface ReviewPostStatus {
  post: string;
  enforced: boolean;
  exists: boolean;
  members: number;
  enough: boolean;
  message: string | null;
}

/** Y：平台全部待审单（含钱包退回 / 保证金退回 / 违约账单撤销退回等不挂在身份上的单）+ 审核岗在岗情况 */
export async function fetchAdminReviewQueue(status = 'PENDING') {
  const raw = await get<Record<string, any>>('/admin/reviews', { status });
  return {
    items: toList<Record<string, any>>(raw).map(normalizeReview),
    reviewPost: (raw && typeof raw === 'object' && !Array.isArray(raw) ? (raw.review_post ?? null) : null) as ReviewPostStatus | null,
  };
}

// ---------------- 平台端：报表 ----------------

export function fetchAdminReport(kind: string, params: { from: string; to: string }) {
  return get<Api.PartnerCore.Report>(`/admin/reports/${kind}`, params);
}

// ---------------- billing：钱包类型（H3） ----------------

const BILLING_ADMIN = '/api/v1/billing/admin';

export async function fetchWalletTypes(): Promise<Api.PartnerCore.WalletType[]> {
  return toList(await get('/wallet-types', undefined, BILLING_ADMIN));
}

/** 新建走 POST；修改走 PUT /wallet-types/{id 或 code}（编码创建后不可改，H 包两种都认时用哪个都行） */
export function saveWalletType(input: Api.PartnerCore.WalletType, isNew: boolean) {
  return isNew
    ? send<Api.PartnerCore.WalletType>('post', '/wallet-types', input, BILLING_ADMIN)
    : send<Api.PartnerCore.WalletType>(
        'put',
        `/wallet-types/${encodeURIComponent(String(input.id ?? input.code))}`,
        input,
        BILLING_ADMIN,
      );
}
